# Changelog

## [Unreleased]

### Changed

- Blocked counts, the blocked-article log and the dedup set moved out of the
  user configuration into `state.json` in the extension's user data folder
  (written once per request under a file lock). Feed refreshes no longer
  rewrite the user configuration, so saving rules while a refresh runs can't
  be overwritten, and `config.php` no longer grows with the dedup set.
  Existing data is migrated automatically; the old `log`/`blocked_seen`
  keys are removed on the next configuration save.
- Patterns now match with the `u` modifier (UTF-8 aware case folding).
- Requires FreshRSS 1.29.0+ (was wrongly declared as 1.20.0+).
- Assets load only on the extension settings pages.

### Fixed

- A title cut mid-character at 300 bytes made `json_encode` fail and
  silently wiped the whole log. Text is now cut on character boundaries and
  invalid UTF-8 is substituted.
- Removing a rule, then adding one, could reuse a saved rule's form index,
  so the new card overwrote (or, if left empty, deleted) that rule on save.
- A `~` in a pattern (e.g. `sponsor~ed`) broke the regex; it is now escaped.
- A regex that hits the PCRE backtrack limit is no longer logged as
  "invalid"; the real PCRE error is logged.
- Errors (not only exceptions) in the import hook are caught, so a bug can't
  abort a feed refresh.
- The log no longer renders non-http(s) article links as clickable links.

- A blocked article inflated its rule's Blocked counter (and the log) on
  every feed refresh, not once — since a blocked entry is never inserted,
  FreshRSS has no dedup record for it and retries the same article on the
  next poll, forever. Now deduped per article (by feed + guid) so a repeat
  block of the same article is silently ignored after the first time.

### Added

- Blocked Articles Log — every article blocked by a rule now records a
  timestamped entry (rule, feed, which field/pattern matched, article title
  and link) in the configuration UI, so you can audit for false
  positives/negatives instead of trusting the per-rule counter alone. Capped
  at the 200 most recent blocks; a "Clear Log" button resets it.
- A rule's Regex Pattern field now accepts multiple patterns, one per line,
  matched with OR semantics — a rule matches if any of its lines match. An
  invalid line is skipped without disabling the rule's other lines.
- Feed scope now accepts multiple feeds (a multi-select), not just one
  specific feed or all feeds. Leave the selection empty for "all feeds".

## [2.0.0] - 2026-08-26

### Added

- Named rules (list, not a single global pattern), each with its own regex
- Per-rule match field: Title only, Content only, Title + Content, or Author
- Per-rule feed scope: a specific subscribed feed, or all feeds
- Inline "Test Regex" tester in the configuration UI (client-side, live match/no-match)
- Per-rule blocked-article counter

### Fixed

- Extension called several methods/functions that don't exist on FreshRSS's real
  API (`getConfig`/`setConfig`/`isPost`/`getPost`, the global `_log()`,
  `$this->includeFile()`, `$entry->getTitle()/getContent()`), and registered its
  hook with a bare method-name string instead of `[$this, 'method']` — meaning
  the block hook likely never actually fired. Rewritten against the real
  `Minz_Extension`/`Minz_Request`/`Minz_Log`/`FreshRSS_Entry` APIs.
- Regex delimiter changed from `/` to `~` so patterns containing a literal `/`
  (e.g. URL patterns) work correctly
- Content matched against a pattern is now capped at 10000 characters to avoid
  catastrophic-backtracking patterns hanging the import worker

### Changed

- Configuration format is not backwards compatible with 1.0.0 — existing
  `global_patterns` are not migrated; re-create them as rules

## [1.0.0] - 2024-01-XX

### Added

- Initial release
- Global regex pattern filtering at import time
- Case-insensitive pattern matching
- Title and content matching
- Statistics tracking
- Configuration UI with form
- Comprehensive documentation

### Features

- **EntryBeforeInsert hook** integration for early filtering
- **Fail-safe design** — invalid patterns don't block all articles
- **JSON statistics** tracking of blocked articles
- **Per-user configuration** storage
- **Development mode logging** for debugging
