<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class RegexBlacklistTest extends TestCase {

    private string $userPath = '';

    protected function setUp(): void {
        $this->userPath = sys_get_temp_dir() . '/regexblacklist-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void {
        Minz_Request::_resetTest();
        foreach (glob($this->userPath . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->userPath)) {
            rmdir($this->userPath);
        }
    }

    public function testBlocksArticleMatchingEnabledRule(): void {
        $entry = $this->createMockEntry('Sponsored Content: Check This Out', 'This is sponsored content');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        $this->assertNull($extension->filterEntryOnImport($entry), 'Article should be blocked for matching sponsor pattern');
    }

    public function testAllowsArticleNotMatchingAnyRule(): void {
        $entry = $this->createMockEntry('Regular Tech News', 'This is legitimate tech news');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        $this->assertSame($entry, $extension->filterEntryOnImport($entry), 'Article should be allowed when not matching any rule');
    }

    public function testCaseInsensitiveMatching(): void {
        $entry = $this->createMockEntry('SPONSORED CONTENT', 'Not important');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        $this->assertNull($extension->filterEntryOnImport($entry), 'Should match case-insensitively');
    }

    public function testRegexAlternation(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'clickbait|click-bait|clck-bait')]);

        $entry1 = $this->createMockEntry('clickbait headline', '');
        $entry2 = $this->createMockEntry('click-bait article', '');
        $entry3 = $this->createMockEntry('legitimate news', '');

        $this->assertNull($extension->filterEntryOnImport($entry1));
        $this->assertNull($extension->filterEntryOnImport($entry2));
        $this->assertSame($entry3, $extension->filterEntryOnImport($entry3));
    }

    public function testAnchorPatterns(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: '^\\[AD\\]')]);

        $entry1 = $this->createMockEntry('[AD] Something', '');
        $entry2 = $this->createMockEntry('Something [AD]', '');

        $this->assertNull($extension->filterEntryOnImport($entry1), 'Should match at start');
        $this->assertSame($entry2, $extension->filterEntryOnImport($entry2), 'Should not match in middle');
    }

    public function testMultipleRulesAnyMatchBlocks(): void {
        $extension = $this->createMockExtension([
            $this->rule(name: 'sponsor', pattern: 'sponsor'),
            $this->rule(name: 'advertise', pattern: 'advertise'),
            $this->rule(name: 'ad-tag', pattern: '\\[ad\\]'),
        ]);

        $entryA = $this->createMockEntry('sponsored content', '');
        $entryB = $this->createMockEntry('advertisement', '');
        $entryC = $this->createMockEntry('[ad] link', '');
        $entryD = $this->createMockEntry('real news', '');

        $this->assertNull($extension->filterEntryOnImport($entryA));
        $this->assertNull($extension->filterEntryOnImport($entryB));
        $this->assertNull($extension->filterEntryOnImport($entryC));
        $this->assertSame($entryD, $extension->filterEntryOnImport($entryD));
    }

    public function testMultiplePatternsInOneRuleAnyLineMatches(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: "sponsor\nadvertise\n\\[ad\\]")]);

        $entryA = $this->createMockEntry('sponsored content', '');
        $entryB = $this->createMockEntry('advertisement', '');
        $entryC = $this->createMockEntry('[ad] link', '');
        $entryD = $this->createMockEntry('real news', '');

        $this->assertNull($extension->filterEntryOnImport($entryA));
        $this->assertNull($extension->filterEntryOnImport($entryB));
        $this->assertNull($extension->filterEntryOnImport($entryC));
        $this->assertSame($entryD, $extension->filterEntryOnImport($entryD));
    }

    public function testInvalidPatternLineDoesNotSuppressOtherLinesInSameRule(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: "[invalid(regex\nsponsor")]);

        $entry = $this->createMockEntry('sponsored content', '');

        $this->assertNull($extension->filterEntryOnImport($entry), 'A bad line should be skipped, not disable the whole rule');
    }

    public function testMatchFieldTitleOnlyIgnoresContent(): void {
        $entry = $this->createMockEntry('Interesting Article', 'sponsored mention buried in content');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', matchField: 'title')]);

        $this->assertSame($entry, $extension->filterEntryOnImport($entry), 'Title-only rule should ignore a content-only match');
    }

    public function testMatchFieldContentOnlyIgnoresTitle(): void {
        $entry = $this->createMockEntry('Sponsored Headline', 'unrelated body text');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', matchField: 'content')]);

        $this->assertSame($entry, $extension->filterEntryOnImport($entry), 'Content-only rule should ignore a title-only match');
    }

    public function testMatchFieldAuthorMatchesAuthorOnly(): void {
        $entry = $this->createMockEntry('Regular title', 'Regular content', 'PromoBot');
        $extension = $this->createMockExtension([$this->rule(pattern: 'promobot', matchField: 'author')]);

        $this->assertNull($extension->filterEntryOnImport($entry), 'Author-field rule should match on author');
    }

    public function testMatchFieldBothChecksTitleAndContent(): void {
        $entry = $this->createMockEntry('Interesting Article', 'Some text here with sponsored mention');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', matchField: 'both')]);

        $this->assertNull($extension->filterEntryOnImport($entry), 'Should match in content when field is "both"');
    }

    public function testFeedScopeRestrictsToSpecificFeed(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', feedIds: [42])]);

        $entryOnScopedFeed = $this->createMockEntry('sponsored post', '', '', 42);
        $entryOnOtherFeed = $this->createMockEntry('sponsored post', '', '', 7);

        $this->assertNull($extension->filterEntryOnImport($entryOnScopedFeed), 'Rule should apply to its scoped feed');
        $this->assertSame($entryOnOtherFeed, $extension->filterEntryOnImport($entryOnOtherFeed), 'Rule should not apply to a different feed');
    }

    public function testFeedScopeMultipleFeedsAppliesToAnyOfThem(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', feedIds: [42, 43])]);

        $entryOnFirstFeed = $this->createMockEntry('sponsored post', '', '', 42);
        $entryOnSecondFeed = $this->createMockEntry('sponsored post', '', '', 43);
        $entryOnOtherFeed = $this->createMockEntry('sponsored post', '', '', 7);

        $this->assertNull($extension->filterEntryOnImport($entryOnFirstFeed));
        $this->assertNull($extension->filterEntryOnImport($entryOnSecondFeed));
        $this->assertSame($entryOnOtherFeed, $extension->filterEntryOnImport($entryOnOtherFeed));
    }

    public function testFeedScopeEmptyMeansAllFeeds(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', feedIds: [])]);

        $entry = $this->createMockEntry('sponsored post', '', '', 999);

        $this->assertNull($extension->filterEntryOnImport($entry), 'An empty feed_ids list should mean "all feeds"');
    }

    public function testDisabledRuleNeverBlocks(): void {
        $entry = $this->createMockEntry('sponsored content', '');
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', enabled: false)]);

        $this->assertSame($entry, $extension->filterEntryOnImport($entry), 'Disabled rule should not block');
    }

    public function testHandlesNullEntry(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'pattern')]);

        $this->assertNull($extension->filterEntryOnImport(null), 'Should return null for null entry');
    }

    public function testHandlesInvalidRegex(): void {
        $entry = $this->createMockEntry('Title', 'Content');
        $extension = $this->createMockExtension([$this->rule(pattern: '[invalid(regex')]);

        $this->assertNotNull($extension->filterEntryOnImport($entry), 'Should return entry for invalid regex (fail-safe)');
    }

    public function testPatternContainingSlashMatches(): void {
        $entry = $this->createMockEntry('Interesting article', 'Read more at https://ads.example.com/promo');
        $extension = $this->createMockExtension([$this->rule(pattern: 'https?://ads\\.example\\.com')]);

        $this->assertNull($extension->filterEntryOnImport($entry), 'Pattern containing literal slashes should still match content');
    }

    public function testBlockedCountIncrementsOnMatch(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor')]);

        $extension->filterEntryOnImport($this->createMockEntry('sponsored', ''));
        $extension->filterEntryOnImport($this->createMockEntry('sponsored again', ''));
        $extension->filterEntryOnImport($this->createMockEntry('unrelated', ''));

        $this->assertSame(['r1' => 2], $this->counts($extension));
    }

    public function testHandleConfigureActionSavesRulesAndPreservesBlockedCount(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', name: 'Old', pattern: 'sponsor')]);
        $extension->filterEntryOnImport($this->createMockEntry('sponsored', ''));
        $extension->flushPendingBlocks();

        Minz_Request::_setTestParams([
            'rules' => [
                0 => ['id' => 'r1', 'name' => 'Renamed', 'pattern' => 'sponsor', 'match_field' => 'both', 'feed_ids' => '', 'enabled' => '1'],
            ],
        ]);

        $extension->handleConfigureAction();

        $rules = json_decode($extension->getUserConfigurationString('rules') ?? '[]', true);
        $this->assertCount(1, $rules);
        $this->assertSame('Renamed', $rules[0]['name']);
        $this->assertSame(['r1' => 1], $extension->getBlockedCounts(), 'Blocked count should carry over when the rule id is unchanged');
    }

    public function testHandleConfigureActionSkipsBlankPatternRows(): void {
        $extension = $this->createMockExtension([]);

        Minz_Request::_setTestParams([
            'rules' => [
                0 => ['id' => '', 'name' => 'Empty row from Add Rule', 'pattern' => '', 'match_field' => 'both', 'feed_ids' => ''],
                1 => ['id' => '', 'name' => 'Real rule', 'pattern' => 'sponsor', 'match_field' => 'both', 'feed_ids' => '', 'enabled' => '1'],
            ],
        ]);

        $extension->handleConfigureAction();

        $rules = json_decode($extension->getUserConfigurationString('rules') ?? '[]', true);
        $this->assertCount(1, $rules, 'Row with an empty pattern should be dropped');
        $this->assertSame('Real rule', $rules[0]['name']);
    }

    public function testReimportOfSameArticleDoesNotInflateCountOrLog(): void {
        // FreshRSS retries import of a blocked entry on every feed refresh, since
        // a blocked entry is never inserted and so never gets a dedup record.
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor')]);

        $entry = $this->createMockEntry('Sponsored Content', '');
        $entry->_guid('article-guid-1');

        $extension->filterEntryOnImport($entry);
        $extension->filterEntryOnImport($entry);
        $extension->filterEntryOnImport($entry);

        $log = $this->log($extension);
        $this->assertSame(['r1' => 1], $extension->getBlockedCounts(), 'Re-blocking the same article should only count once');
        $this->assertCount(1, $log, 'Re-blocking the same article should only log once');
    }

    public function testDifferentArticlesWithSameTitleButDifferentGuidBothCount(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor')]);

        $entryA = $this->createMockEntry('Sponsored Content', '');
        $entryA->_guid('guid-a');
        $entryB = $this->createMockEntry('Sponsored Content', '');
        $entryB->_guid('guid-b');

        $extension->filterEntryOnImport($entryA);
        $extension->filterEntryOnImport($entryB);

        $this->assertSame(['r1' => 2], $this->counts($extension));
    }

    public function testSameGuidOnDifferentFeedsCountsSeparately(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor', feedIds: [])]);

        $entryFeed1 = $this->createMockEntry('sponsored post', '', '', 1);
        $entryFeed1->_guid('shared-guid');
        $entryFeed2 = $this->createMockEntry('sponsored post', '', '', 2);
        $entryFeed2->_guid('shared-guid');

        $extension->filterEntryOnImport($entryFeed1);
        $extension->filterEntryOnImport($entryFeed2);

        $this->assertSame(['r1' => 2], $this->counts($extension), 'Same guid on different feeds should not be treated as a dupe');
    }

    public function testBlockedEntryIsRecordedInLog(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', name: 'Sponsor rule', pattern: "advertise\nsponsor", feedIds: [42])]);

        $entry = $this->createMockEntry('Sponsored Content', 'body text', 'PromoBot', 42);
        $entry->_link('https://example.com/article');

        $extension->filterEntryOnImport($entry);

        $log = $this->log($extension);
        $this->assertCount(1, $log);
        $this->assertSame('r1', $log[0]['rule_id']);
        $this->assertSame('Sponsor rule', $log[0]['rule_name']);
        $this->assertSame(42, $log[0]['feed_id']);
        $this->assertSame('Sponsored Content', $log[0]['title']);
        $this->assertSame('https://example.com/article', $log[0]['link']);
        $this->assertSame('title', $log[0]['matched_field'], 'Should attribute the match to the specific field, not the rule\'s "both" setting');
        $this->assertSame('sponsor', $log[0]['matched_pattern'], 'Should record the specific pattern line that matched');
    }

    public function testAllowedEntryIsNotRecordedInLog(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        $extension->filterEntryOnImport($this->createMockEntry('Regular Tech News', ''));

        $log = $this->log($extension);
        $this->assertSame([], $log);
    }

    public function testLogIsPrependedNewestFirstAndCapped(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        for ($i = 0; $i < 205; $i++) {
            $extension->filterEntryOnImport($this->createMockEntry('sponsored #' . $i, ''));
        }

        $log = $this->log($extension);
        $this->assertCount(200, $log, 'Log should be capped at MAX_LOG_ENTRIES');
        $this->assertSame('sponsored #204', $log[0]['title'], 'Newest blocked article should be first');
    }

    public function testClearLogRemovesAllEntriesWithoutTouchingRules(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', name: 'Keep me', pattern: 'sponsor')]);
        $extension->filterEntryOnImport($this->createMockEntry('sponsored', ''));
        $extension->flushPendingBlocks();

        Minz_Request::_setTestParams(['clear_log' => '1']);
        $extension->handleConfigureAction();

        $log = $this->log($extension);
        $rules = json_decode($extension->getUserConfigurationString('rules') ?? '[]', true);
        $this->assertSame([], $log);
        $this->assertCount(1, $rules, 'Rules should be untouched by a clear-log submission');
        $this->assertSame('Keep me', $rules[0]['name']);
        $this->assertSame(['r1' => 1], $extension->getBlockedCounts(), 'Clearing the log should keep counts');
    }

    public function testHandleConfigureActionParsesCommaSeparatedFeedIds(): void {
        $extension = $this->createMockExtension([]);

        Minz_Request::_setTestParams([
            'rules' => [
                0 => ['id' => '', 'name' => 'Scoped rule', 'pattern' => 'sponsor', 'match_field' => 'both', 'feed_ids' => '5, 12,7', 'enabled' => '1'],
            ],
        ]);

        $extension->handleConfigureAction();

        $rules = json_decode($extension->getUserConfigurationString('rules') ?? '[]', true);
        $this->assertSame([5, 12, 7], $rules[0]['feed_ids']);
    }

    public function testMultibyteTitleCutAtLimitStillLogged(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        // 9 ASCII bytes + 200 × 'ü' (2 bytes each): byte 300 falls in the middle of a character.
        $title = 'sponsor a' . str_repeat('ü', 200);
        $extension->filterEntryOnImport($this->createMockEntry($title, ''));

        $log = $this->log($extension);
        $this->assertCount(1, $log, 'A title cut mid-character must not wipe the log');
        $this->assertSame(1, preg_match('//u', $log[0]['title']), 'Logged title must be valid UTF-8');
        $this->assertStringEndsWith('…', $log[0]['title']);
    }

    public function testInvalidUtf8InEntryDoesNotBreakState(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor')]);

        $extension->filterEntryOnImport($this->createMockEntry("sponsored \xC3", "body \xFF"));

        $this->assertSame(['r1' => 1], $this->counts($extension));
        $this->assertCount(1, $extension->getLog());
    }

    public function testPatternContainingTildeMatches(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: "sponsor~ed\nalready\\~escaped")]);

        $this->assertNull($extension->filterEntryOnImport($this->createMockEntry('sponsor~ed post', '')));
        $this->assertNull($extension->filterEntryOnImport($this->createMockEntry('already~escaped', '')));
    }

    public function testUnicodeCaseInsensitiveMatching(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'für')]);

        $this->assertNull($extension->filterEntryOnImport($this->createMockEntry('ANGEBOT FÜR SIE', '')));
    }

    public function testContentCutMidCharacterStillMatches(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor', matchField: 'content')]);

        // 'sponsor' + 'ü' × 5000 = 10007 bytes: the 10000-byte cut lands mid-character.
        $content = 'sponsor' . str_repeat('ü', 5000);

        $this->assertNull($extension->filterEntryOnImport($this->createMockEntry('t', $content)));
    }

    public function testUnsafeLinkIsNotLogged(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);

        $entry = $this->createMockEntry('sponsored', '');
        $entry->_link('javascript:alert(1)');
        $extension->filterEntryOnImport($entry);

        $this->assertSame('', $this->log($extension)[0]['link']);
        $this->assertFalse($extension->isSafeLink('javascript:alert(1)'));
        $this->assertTrue($extension->isSafeLink('https://example.com/a'));
    }

    public function testImportHookDoesNotWriteUserConfiguration(): void {
        $extension = $this->createMockExtension([$this->rule(pattern: 'sponsor')]);
        $before = $extension->testGetUserConfiguration();

        $extension->filterEntryOnImport($this->createMockEntry('sponsored', ''));
        $extension->flushPendingBlocks();

        $this->assertSame($before, $extension->testGetUserConfiguration(), 'Refresh must not rewrite the user configuration');
    }

    public function testBlocksAreSharedAcrossInstancesViaStateFile(): void {
        $rules = [$this->rule(id: 'r1', pattern: 'sponsor')];
        $first = $this->createMockExtension($rules);
        $second = $this->createMockExtension($rules);

        $entry = $this->createMockEntry('sponsored', '');
        $entry->_guid('g1');
        $first->filterEntryOnImport($entry);
        $first->flushPendingBlocks();
        $second->filterEntryOnImport($entry);

        $this->assertSame(['r1' => 1], $this->counts($second), 'An article already recorded by another request is not counted again');
    }

    public function testLegacyConfigurationIsMigrated(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor', blockedCount: 4)]);
        $extension->testSetUserConfiguration('log', json_encode([['title' => 'old entry', 'rule_id' => 'r1']]));
        $extension->testSetUserConfiguration('blocked_seen', json_encode(['1|old-guid']));

        $this->assertSame(['r1' => 4], $extension->getBlockedCounts());
        $this->assertSame('old entry', $extension->getLog()[0]['title']);

        $old = $this->createMockEntry('sponsored', '');
        $old->_guid('old-guid');
        $extension->filterEntryOnImport($old);
        $extension->filterEntryOnImport($this->createMockEntry('sponsored new', ''));

        $this->assertSame(['r1' => 5], $this->counts($extension), 'Legacy seen set should still dedup');
        $this->assertCount(2, $extension->getLog());

        Minz_Request::_setTestParams([
            'rules' => [0 => ['id' => 'r1', 'name' => 'n', 'pattern' => 'sponsor', 'match_field' => 'both', 'feed_ids' => '', 'enabled' => '1']],
        ]);
        $extension->handleConfigureAction();

        $this->assertNull($extension->getUserConfigurationString('log'));
        $this->assertNull($extension->getUserConfigurationString('blocked_seen'));
        $this->assertArrayNotHasKey('blocked_count', json_decode($extension->getUserConfigurationString('rules') ?? '[]', true)[0]);
        $this->assertSame(['r1' => 5], $extension->getBlockedCounts());
    }

    public function testCountsOfRemovedRulesArePruned(): void {
        $extension = $this->createMockExtension([$this->rule(id: 'r1', pattern: 'sponsor'), $this->rule(id: 'r2', pattern: 'advert')]);
        $extension->filterEntryOnImport($this->createMockEntry('sponsored', ''));
        $extension->filterEntryOnImport($this->createMockEntry('advert', ''));
        $extension->flushPendingBlocks();

        Minz_Request::_setTestParams([
            'rules' => [0 => ['id' => 'r2', 'name' => 'n', 'pattern' => 'advert', 'match_field' => 'both', 'feed_ids' => '', 'enabled' => '1']],
        ]);
        $extension->handleConfigureAction();

        $this->assertSame(['r2' => 1], $extension->getBlockedCounts());
    }

    /**
     * @param int[] $feedIds
     * @return array<string,mixed>
     */
    private function rule(
        ?string $id = null,
        string $name = 'Test rule',
        string $pattern = '',
        string $matchField = 'both',
        array $feedIds = [],
        bool $enabled = true,
        int $blockedCount = 0
    ): array {
        return [
            'id' => $id ?? bin2hex(random_bytes(4)),
            'name' => $name,
            'pattern' => $pattern,
            'match_field' => $matchField,
            'feed_ids' => $feedIds,
            'enabled' => $enabled,
        ] + ($blockedCount > 0 ? ['blocked_count' => $blockedCount] : []);
    }

    /** @return array<string,int> */
    private function counts(RegexBlacklistExtension $extension): array {
        $extension->flushPendingBlocks();
        return $extension->getBlockedCounts();
    }

    /** @return array<int,array<string,mixed>> */
    private function log(RegexBlacklistExtension $extension): array {
        $extension->flushPendingBlocks();
        return $extension->getLog();
    }

    private function createMockEntry(string $title, string $content, string $author = '', int $feedId = 1): FreshRSS_Entry {
        $entry = new FreshRSS_Entry();
        $entry->_title($title);
        $entry->_content($content);
        $entry->_author($author);
        $entry->_feedId($feedId);
        return $entry;
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     */
    private function createMockExtension(array $rules): RegexBlacklistExtension {
        $extension = new RegexBlacklistExtension();
        $extension->testSetUserPath($this->userPath);
        $extension->testSetUserConfiguration('rules', json_encode($rules));
        return $extension;
    }
}
