<?php

declare(strict_types=1);

/**
 * Regex Blacklist Extension for FreshRSS
 *
 * Prevents articles from being imported based on regex pattern matching.
 * Rules are named, each with one or more patterns (one per line, matched
 * with OR semantics), which entry field(s) to match against (title /
 * content / both / author), and an optional feed scope (one or more
 * specific feeds, or all feeds). The first matching enabled rule blocks
 * the article from import (return null).
 *
 * Storage: rules live in the user configuration (they only change when the
 * user saves the configure form). Per-rule blocked counts, the blocked-article
 * log and the dedup "seen" set live in a separate JSON file in the
 * extension's user data folder, updated under an exclusive file lock once at
 * the end of each request. The feed-refresh hook therefore never rewrites the
 * user configuration: a refresh running in the background can't overwrite
 * rules the user saved while it was running, and config.php stays small.
 *
 * @package FreshRSS
 * @subpackage Extensions
 * @license AGPL-3.0-or-later
 */
final class RegexBlacklistExtension extends Minz_Extension {

    private const RULES_KEY = 'rules';
    /** Legacy (≤ 2.0.x) user-configuration keys, migrated into STATE_FILE. */
    private const LEGACY_LOG_KEY = 'log';
    private const LEGACY_SEEN_KEY = 'blocked_seen';
    private const STATE_FILE = 'state.json';
    private const MAX_MATCH_LENGTH = 10000;
    private const MAX_LOG_ENTRIES = 200;
    private const MAX_LOG_TITLE_LENGTH = 300;
    private const MAX_SEEN_ENTRIES = 5000;
    private const MATCH_FIELDS = ['title', 'content', 'both', 'author'];
    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * Blocks detected during this request, not yet written to STATE_FILE.
     *
     * @var array<int,array{key:string,rule_id:string,log:array<string,mixed>}>
     */
    private array $pendingBlocks = [];

    /** @var array<string,true>|null Dedup keys known as blocked (from STATE_FILE + this request) */
    private ?array $seenIndex = null;

    /** State file path captured while the user context is known (shutdown may run without it). */
    private ?string $statePath = null;

    private bool $flushRegistered = false;

    /**
     * Initialize the extension
     */
    public function init(): void {
        $this->registerHook(
            Minz_HookType::EntryBeforeInsert,
            [$this, 'filterEntryOnImport']
        );

        // Assets are only needed by the configure panel, which FreshRSS
        // renders on the extension controller's pages.
        if (Minz_Request::controllerName() !== 'extension') {
            return;
        }
        // async: false — a deferred (non-async) script runs in document order,
        // guaranteed before DOMContentLoaded. With async (the default), the
        // script can finish loading and execute *after* DOMContentLoaded has
        // already fired on a fast-parsing page, silently skipping the
        // 'DOMContentLoaded' listener registered inside it.
        Minz_View::appendScript($this->getFileUrl('script.js'), false, true, false);
        Minz_View::appendStyle($this->getFileUrl('style.css'));
    }

    /**
     * Hook handler for EntryBeforeInsert
     *
     * @param FreshRSS_Entry|null $entry The entry to evaluate
     * @return FreshRSS_Entry|null The entry if allowed, null to block
     */
    public function filterEntryOnImport(?FreshRSS_Entry $entry): ?FreshRSS_Entry {
        if ($entry === null) {
            return null;
        }

        try {
            $rules = $this->getRules();
            $match = $this->findMatchingRule($entry, $rules);

            if ($match === null) {
                return $entry;
            }

            [$index, $matchedField, $matchedPattern] = $match;
            $this->queueBlock($entry, $rules[$index], $matchedField, $matchedPattern);
            return null;

        } catch (Throwable $e) {
            Minz_Log::error('[RegexBlacklist] Exception during filtering: ' . $e->getMessage());
            return $entry;
        }
    }

    /**
     * Exposed for configure.phtml, since the view script runs outside the
     * class body and can't reach a private const via self:: or $this::.
     */
    public function getMaxLogEntries(): int {
        return self::MAX_LOG_ENTRIES;
    }

    /**
     * Blocked-article log, most recent first (for configure.phtml).
     *
     * @return array<int,array<string,mixed>>
     */
    public function getLog(): array {
        return $this->readState()['log'];
    }

    /**
     * Articles blocked per rule id (for configure.phtml).
     *
     * @return array<string,int>
     */
    public function getBlockedCounts(): array {
        return $this->readState()['counts'];
    }

    /**
     * True if $url is safe to render as a clickable link (http/https only),
     * so a feed can't plant e.g. a javascript: URL in the log.
     */
    public function isSafeLink(string $url): bool {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * Load rules from configuration
     *
     * @return array<int,array<string,mixed>>
     */
    public function getRules(): array {
        $raw = $this->getUserConfigurationString(self::RULES_KEY) ?? '[]';
        $rules = json_decode($raw, true);
        return is_array($rules) ? array_values($rules) : [];
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     */
    private function saveRules(array $rules): void {
        $this->setUserConfigurationValue(self::RULES_KEY, json_encode($rules, self::JSON_FLAGS));
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     * @return array{0:int,1:string,2:string}|null Matched rule index, the specific
     *         haystack field that matched ('title'/'content'/'author' — never
     *         'both', even if the rule's match_field is 'both'), and the pattern line that matched.
     */
    private function findMatchingRule(FreshRSS_Entry $entry, array $rules): ?array {
        foreach ($rules as $index => $rule) {
            $match = $this->matchesRule($entry, $rule);
            if ($match !== null) {
                return [$index, $match[0], $match[1]];
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $rule
     * @return array{0:string,1:string}|null The matched haystack field and pattern line, or null if no match.
     */
    private function matchesRule(FreshRSS_Entry $entry, array $rule): ?array {
        if (!(bool) ($rule['enabled'] ?? true)) {
            return null;
        }

        $patterns = $this->splitPatterns((string) ($rule['pattern'] ?? ''));
        if (empty($patterns)) {
            return null;
        }

        $feedIds = array_map('intval', (array) ($rule['feed_ids'] ?? []));
        if (!empty($feedIds) && !in_array($entry->feedId(), $feedIds, true)) {
            return null;
        }

        $matchField = (string) ($rule['match_field'] ?? 'both');
        if (!in_array($matchField, self::MATCH_FIELDS, true)) {
            $matchField = 'both';
        }

        $haystacks = $this->getHaystacks($entry, $matchField);

        foreach ($patterns as $pattern) {
            $regex = self::toRegex($pattern);

            foreach ($haystacks as $field => $haystack) {
                $result = @preg_match($regex, $haystack);
                if ($result === false) {
                    Minz_Log::warning('[RegexBlacklist] Pattern skipped in rule "' . ($rule['name'] ?? '') . '" ('
                        . preg_last_error_msg() . '): ' . $pattern);
                    continue 2; // skip this one bad pattern, keep checking the rule's other patterns
                }
                if ($result === 1) {
                    return [$field, $pattern];
                }
            }
        }

        return null;
    }

    /**
     * Wraps a user pattern in delimiters. Any '~' not already escaped is
     * escaped so it can't end the pattern early (e.g. "sponsor~ed").
     * Modifiers: i = case-insensitive, u = UTF-8 aware (so "für" matches "FÜR").
     */
    private static function toRegex(string $pattern): string {
        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern) ?? $pattern;
        return '~' . $escaped . '~iu';
    }

    /**
     * Splits a rule's pattern field into individual patterns — one per
     * (non-blank) line, matched with OR semantics.
     *
     * @return string[]
     */
    private function splitPatterns(string $raw): array {
        $lines = array_map('trim', explode("\n", $raw));
        return array_values(array_filter($lines, static function (string $line): bool {
            return $line !== '';
        }));
    }

    /**
     * Parses the comma-separated feed id list submitted by the configure
     * form (see configure.phtml / script.js — a hidden field kept in sync
     * with a <select multiple>, since Minz_Request::paramArray() only
     * supports two levels of nesting and can't carry a per-rule array of
     * feed ids directly).
     *
     * @return int[]
     */
    private function parseFeedIdsCsv(string $csv): array {
        $ids = array_map('intval', array_filter(array_map('trim', explode(',', $csv)), static function (string $v): bool {
            return $v !== '';
        }));
        return array_values(array_unique(array_filter($ids, static function (int $id): bool {
            return $id > 0;
        })));
    }

    /**
     * Valid UTF-8 (required by the /u modifier and by json_encode), cut to at
     * most $maxBytes without splitting a multibyte character.
     */
    private static function utf8Clip(string $text, int $maxBytes): string {
        $text = mb_scrub($text, 'UTF-8');
        return strlen($text) > $maxBytes ? mb_strcut($text, 0, $maxBytes, 'UTF-8') : $text;
    }

    /**
     * @return array<string,string> Keyed by the specific field the text came from
     *         ('title'/'content'/'author'), so a match can be attributed precisely
     *         even when the rule's match_field is 'both'.
     */
    private function getHaystacks(FreshRSS_Entry $entry, string $matchField): array {
        $title = static fn (): string => mb_scrub($entry->title(), 'UTF-8');
        $content = static fn (): string => self::utf8Clip($entry->content(), self::MAX_MATCH_LENGTH);

        switch ($matchField) {
            case 'title':
                return ['title' => $title()];
            case 'content':
                return ['content' => $content()];
            case 'author':
                return ['author' => mb_scrub($entry->author(), 'UTF-8')];
            default:
                return ['title' => $title(), 'content' => $content()];
        }
    }

    /**
     * A stable per-article key: guid is what FreshRSS itself uses to recognize
     * "the same entry" across repeated feed refreshes, scoped to the feed since
     * guids are only guaranteed unique within a feed.
     */
    private function dedupKey(FreshRSS_Entry $entry): string {
        $guid = $entry->guid();
        if ($guid === '') {
            $guid = $entry->link() . '|' . $entry->title(); // fallback for a feed with no/empty guid
        }
        return mb_scrub($entry->feedId() . '|' . $guid, 'UTF-8');
    }

    /**
     * Records a block in memory. FreshRSS retries import of a blocked entry on
     * every feed refresh — since it's never inserted, there's no dedup record
     * to recognize it as "already seen" next time — so an article already
     * known as blocked is ignored instead of inflating the count/log again.
     *
     * @param array<string,mixed> $rule
     */
    private function queueBlock(FreshRSS_Entry $entry, array $rule, string $matchedField, string $matchedPattern): void {
        if ($this->seenIndex === null) {
            $this->statePath = $this->getExtensionUserPath() . '/' . self::STATE_FILE;
            $this->seenIndex = array_fill_keys($this->readState()['seen'], true);
        }

        $key = $this->dedupKey($entry);
        if (isset($this->seenIndex[$key])) {
            return;
        }
        $this->seenIndex[$key] = true;

        $link = $entry->link();
        $this->pendingBlocks[] = [
            'key' => $key,
            'rule_id' => (string) ($rule['id'] ?? ''),
            'log' => [
                'time' => time(),
                'rule_id' => (string) ($rule['id'] ?? ''),
                'rule_name' => (string) ($rule['name'] ?? ''),
                'feed_id' => $entry->feedId(),
                'title' => $this->clipTitle($entry->title()),
                'author' => self::utf8Clip($entry->author(), self::MAX_LOG_TITLE_LENGTH),
                'link' => $this->isSafeLink($link) ? $link : '',
                'matched_field' => $matchedField,
                'matched_pattern' => $matchedPattern,
            ],
        ];

        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            register_shutdown_function([$this, 'flushPendingBlocks']);
        }
    }

    private function clipTitle(string $title): string {
        $clipped = self::utf8Clip($title, self::MAX_LOG_TITLE_LENGTH);
        return $clipped === mb_scrub($title, 'UTF-8') ? $clipped : $clipped . '…';
    }

    /**
     * Writes this request's blocks to STATE_FILE in one locked
     * read-modify-write. Registered as a shutdown function; public so tests
     * (and callers that can't wait for shutdown) can flush explicitly.
     */
    public function flushPendingBlocks(): void {
        if ($this->pendingBlocks === []) {
            return;
        }
        $pending = $this->pendingBlocks;
        $this->pendingBlocks = [];

        try {
            $this->updateState(static function (array $state) use ($pending): array {
                $seen = array_fill_keys($state['seen'], true);
                foreach ($pending as $block) {
                    if (isset($seen[$block['key']])) {
                        continue; // a concurrent refresh already recorded it
                    }
                    $seen[$block['key']] = true;
                    $state['seen'][] = $block['key'];
                    $state['counts'][$block['rule_id']] = ($state['counts'][$block['rule_id']] ?? 0) + 1;
                    array_unshift($state['log'], $block['log']);
                }
                return $state;
            });
        } catch (Throwable $e) {
            Minz_Log::error('[RegexBlacklist] Could not save blocked-article state: ' . $e->getMessage());
        }
    }

    /**
     * @return array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]}
     */
    private function readState(): array {
        $path = $this->statePath ?? ($this->getExtensionUserPath() . '/' . self::STATE_FILE);
        if (!is_file($path)) {
            return $this->legacyState();
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return $this->normalizeState([]);
        }
        try {
            flock($handle, LOCK_SH);
            $raw = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        return $this->decodeState(is_string($raw) ? $raw : '');
    }

    /**
     * Locked read-modify-write of STATE_FILE.
     *
     * @param callable(array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]}):array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]} $mutate
     */
    private function updateState(callable $mutate): void {
        $path = $this->statePath ?? ($this->getExtensionUserPath() . '/' . self::STATE_FILE);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('cannot create ' . $dir);
        }

        $isNew = !is_file($path);
        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('cannot open ' . $path);
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('cannot lock ' . $path);
            }
            $raw = stream_get_contents($handle);
            $raw = is_string($raw) ? $raw : '';
            // First write after upgrading from ≤ 2.0.x: start from the data
            // that used to live in the user configuration.
            $state = ($isNew && trim($raw) === '') ? $this->legacyState() : $this->decodeState($raw);

            $state = $this->normalizeState($mutate($state));
            $state['log'] = array_slice($state['log'], 0, self::MAX_LOG_ENTRIES);
            if (count($state['seen']) > self::MAX_SEEN_ENTRIES) {
                $state['seen'] = array_slice($state['seen'], -self::MAX_SEEN_ENTRIES);
            }

            $json = json_encode($state, self::JSON_FLAGS);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]}
     */
    private function decodeState(string $raw): array {
        $data = json_decode($raw, true);
        return $this->normalizeState(is_array($data) ? $data : []);
    }

    /**
     * @param array<mixed> $data
     * @return array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]}
     */
    private function normalizeState(array $data): array {
        $counts = [];
        foreach ((array) ($data['counts'] ?? []) as $id => $n) {
            $counts[(string) $id] = (int) $n;
        }
        $log = array_values(array_filter((array) ($data['log'] ?? []), 'is_array'));
        $seen = array_values(array_map('strval', array_filter((array) ($data['seen'] ?? []), 'is_scalar')));
        return ['counts' => $counts, 'log' => $log, 'seen' => $seen];
    }

    /**
     * State as stored by ≤ 2.0.x: counts inside each rule, log and seen set as
     * JSON strings in the user configuration.
     *
     * @return array{counts:array<string,int>,log:array<int,array<string,mixed>>,seen:string[]}
     */
    private function legacyState(): array {
        $counts = [];
        foreach ($this->getRules() as $rule) {
            if (isset($rule['id']) && (int) ($rule['blocked_count'] ?? 0) > 0) {
                $counts[(string) $rule['id']] = (int) $rule['blocked_count'];
            }
        }
        $log = json_decode($this->getUserConfigurationString(self::LEGACY_LOG_KEY) ?? '[]', true);
        $seen = json_decode($this->getUserConfigurationString(self::LEGACY_SEEN_KEY) ?? '[]', true);
        return $this->normalizeState([
            'counts' => $counts,
            'log' => is_array($log) ? $log : [],
            'seen' => is_array($seen) ? $seen : [],
        ]);
    }

    /**
     * Handle configuration form submission
     */
    public function handleConfigureAction(): void {
        if (!Minz_Request::isPost()) {
            return;
        }

        if (Minz_Request::paramString('clear_log') !== '') {
            try {
                $this->updateState(static function (array $state): array {
                    $state['log'] = [];
                    return $state;
                });
                Minz_Log::notice('[RegexBlacklist] Blocked-article log cleared');
            } catch (Throwable $e) {
                Minz_Log::error('[RegexBlacklist] Could not clear log: ' . $e->getMessage());
            }
            return;
        }

        $existingById = [];
        foreach ($this->getRules() as $rule) {
            if (isset($rule['id'])) {
                $existingById[(string) $rule['id']] = $rule;
            }
        }

        $submitted = Minz_Request::paramArray('rules', plaintext: true);
        $rules = [];

        foreach ($submitted as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $pattern = trim((string) ($raw['pattern'] ?? ''));
            if (empty($this->splitPatterns($pattern))) {
                continue; // skip rows with no non-blank pattern line (e.g. an unfilled "Add Rule" row)
            }

            $id = (string) ($raw['id'] ?? '');
            if ($id === '' || !isset($existingById[$id])) {
                $id = bin2hex(random_bytes(6));
            }

            $matchField = (string) ($raw['match_field'] ?? 'both');
            if (!in_array($matchField, self::MATCH_FIELDS, true)) {
                $matchField = 'both';
            }

            $rules[] = [
                'id' => $id,
                'name' => trim((string) ($raw['name'] ?? '')) ?: 'Unnamed rule',
                'pattern' => $pattern,
                'match_field' => $matchField,
                'feed_ids' => $this->parseFeedIdsCsv((string) ($raw['feed_ids'] ?? '')),
                'enabled' => !empty($raw['enabled']),
            ];
        }

        // Migrate legacy data into the state file and drop counts of removed rules.
        // Must run before saveRules(): legacyState() reads blocked_count from the old rules.
        $keepIds = array_fill_keys(array_column($rules, 'id'), true);
        $migrated = true;
        try {
            $this->updateState(static function (array $state) use ($keepIds): array {
                $state['counts'] = array_intersect_key($state['counts'], $keepIds);
                return $state;
            });
        } catch (Throwable $e) {
            $migrated = false; // keep legacy keys so nothing is lost; rules are still saved below
            Minz_Log::error('[RegexBlacklist] Could not save blocked-article state: ' . $e->getMessage());
        }

        $this->saveRules($rules);
        if ($migrated) {
            foreach ([self::LEGACY_LOG_KEY, self::LEGACY_SEEN_KEY] as $legacyKey) {
                if ($this->getUserConfigurationString($legacyKey) !== null) {
                    $this->setUserConfigurationValue($legacyKey, null);
                }
            }
        }

        Minz_Log::notice('[RegexBlacklist] Configuration updated (' . count($rules) . ' rule(s))');
    }
}
