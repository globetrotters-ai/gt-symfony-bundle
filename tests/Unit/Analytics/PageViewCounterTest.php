<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Unit\Analytics;

use Globetrotters\AiPresenceBundle\Analytics\BufferDirectory;
use Globetrotters\AiPresenceBundle\Analytics\PageViewCounter;
use Globetrotters\AiPresenceBundle\Analytics\PageViewRules;
use Globetrotters\AiPresenceBundle\Analytics\ProducerInputs;
use Globetrotters\AiPresenceBundle\Tests\Support\TempDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PageViewCounterTest extends TestCase
{
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private string $dir;
    private PageViewCounter $counter;

    protected function setUp(): void
    {
        $this->dir = TempDirectory::make();
        $this->counter = new PageViewCounter(new BufferDirectory($this->dir));
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->dir);
    }

    public function testIncrementsPerDayPathAndBucket(): void
    {
        self::assertTrue($this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER));
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_AI_BROWSER);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-27', '/a', PageViewRules::BUCKET_BROWSER);

        self::assertSame([
            "browser\t/a" => 2,
            "ai_browser\t/a" => 1,
            "browser\t/b" => 1,
        ], $this->counter->counts('2026-09-26'));
        self::assertSame(["browser\t/a" => 1], $this->counter->counts('2026-09-27'));
        self::assertFileExists($this->dir.'/pageviews-2026-09-26.json');
    }

    public function testThe2001stDistinctPathOfADayGoesToOther(): void
    {
        for ($i = 0; $i < PageViewCounter::MAX_PATHS_PER_DAY; ++$i) {
            $this->counter->increment('2026-09-26', '/p'.$i, PageViewRules::BUCKET_BROWSER);
        }

        $this->counter->increment('2026-09-26', '/new-path', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/another', PageViewRules::BUCKET_AI_BROWSER);
        // A path already counted keeps counting under its own name.
        $this->counter->increment('2026-09-26', '/p0', PageViewRules::BUCKET_BROWSER);
        // …and in a bucket it had not been seen in: the cap is on paths, not keys.
        $this->counter->increment('2026-09-26', '/p1', PageViewRules::BUCKET_AI_BROWSER);

        $counts = $this->counter->counts('2026-09-26');
        self::assertArrayNotHasKey("browser\t/new-path", $counts);
        self::assertSame(1, $counts["browser\t(other)"]);
        self::assertSame(1, $counts["ai_browser\t(other)"]);
        self::assertSame(2, $counts["browser\t/p0"]);
        self::assertSame(1, $counts["ai_browser\t/p1"]);
    }

    public function testAnUnusableDirectoryDegradesWithoutThrowing(): void
    {
        $file = $this->dir.'/not-a-dir';
        file_put_contents($file, 'x');
        $counter = new PageViewCounter(new BufferDirectory($file.'/nested'));

        self::assertFalse($counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER));
        self::assertSame([], $counter->counts('2026-09-26'));
        self::assertSame(0, $counter->seal('2026-09-27'));
        self::assertSame([], $counter->pending(10));
        self::assertSame(0, $counter->remove(['x']));
        self::assertFalse($counter->hasReportable('2026-09-27'));
    }

    public function testSealsOnlyClosedDays(): void
    {
        $this->counter->increment('2026-09-25', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-27', '/today', PageViewRules::BUCKET_BROWSER);

        self::assertSame(2, $this->counter->seal('2026-09-27'));

        $pending = $this->counter->pending(10);
        self::assertSame(['2026-09-25', '2026-09-26'], array_column($pending, 'day'));
        self::assertSame(['/a', '/b'], array_column($pending, 'path'));
        self::assertSame([1, 1], array_column($pending, 'count'));
        self::assertSame(['browser', 'browser'], array_column($pending, 'bucket'));
        foreach ($pending as $record) {
            self::assertMatchesRegularExpression(self::UUID_V4, $record['id']);
        }
        // Today is still open, and still counting.
        self::assertSame(["browser\t/today" => 1], $this->counter->counts('2026-09-27'));
        self::assertFileDoesNotExist($this->dir.'/pageviews-2026-09-26.json');
    }

    public function testSealingAssignsIdsOnceSoARetryResendsTheSameIds(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');
        $first = $this->counter->pending(10);

        // A second flush (the retry after a rejected one) seals again first.
        self::assertSame(0, $this->counter->seal('2026-09-27'));
        self::assertSame($first, $this->counter->pending(10));

        // And a fresh object over the same directory reads the same records.
        self::assertSame($first, (new PageViewCounter(new BufferDirectory($this->dir)))->pending(10));
    }

    /**
     * A request that computed its day just before midnight can increment after
     * that day was sealed. Those views are added as new records rather than
     * overwriting (and re-identifying) the ones already sealed.
     */
    public function testALateIncrementAfterSealingAddsRecordsWithoutTouchingSealedOnes(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');
        $sealed = $this->counter->pending(10);

        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');

        $pending = $this->counter->pending(10);
        self::assertCount(2, $pending);
        self::assertSame($sealed[0], $pending[0]);
        self::assertNotSame($sealed[0]['id'], $pending[1]['id']);
        self::assertSame(1, $pending[1]['count']);
    }

    /**
     * The crash window: the sealed file was written but the process died
     * before the open file was unlinked. Re-sealing it under fresh UUIDs would
     * make the backend (which dedupes on id) count the day twice.
     */
    public function testReSealingAnOpenFileThatWasAlreadySealedAddsNothing(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_AI_BROWSER);
        $open = $this->dir.'/pageviews-2026-09-26.json';
        clearstatcache(true, $open);
        $stat = stat($open);
        self::assertIsArray($stat);
        $source = PageViewCounter::fingerprint($stat, (string) file_get_contents($open));

        // What the sealed file looks like after the rename, before the unlink.
        $sealed = [
            ['id' => '00000000-0000-4000-8000-000000000001', 'day' => '2026-09-26', 'path' => '/a', 'bucket' => 'browser', 'count' => 1, 'src' => $source],
            ['id' => '00000000-0000-4000-8000-000000000002', 'day' => '2026-09-26', 'path' => '/b', 'bucket' => 'ai_browser', 'count' => 1, 'src' => $source],
        ];
        file_put_contents($this->dir.'/pageviews-sealed-2026-09-26.json', json_encode($sealed));

        self::assertSame(0, $this->counter->seal('2026-09-27'));

        self::assertSame(
            ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002'],
            array_column($this->counter->pending(10), 'id'),
        );
        self::assertFileDoesNotExist($open, 'the already-sealed open file is removed');
    }

    /**
     * Linux (ext4, tmpfs) reuses a freed inode at once, and mtime is to the
     * second: a late-view file recreated right after sealing can match the
     * sealed one on inode, mtime *and* bytes. Each open file's random
     * generation is what tells them apart, so the late views still seal.
     */
    public function testALateFileWithTheSameInodeMtimeAndCountsStillSeals(): void
    {
        $this->counter->increment('2026-09-26', '/x', PageViewRules::BUCKET_BROWSER);
        $open = $this->dir.'/pageviews-2026-09-26.json';
        clearstatcache(true, $open);
        $stat = stat($open);
        self::assertIsArray($stat);
        $source = PageViewCounter::fingerprint($stat, (string) file_get_contents($open));
        file_put_contents($this->dir.'/pageviews-sealed-2026-09-26.json', json_encode([
            ['id' => '00000000-0000-4000-8000-000000000001', 'day' => '2026-09-26', 'path' => '/x', 'bucket' => 'browser', 'count' => 1, 'src' => $source],
        ]));

        // The same inode (rewritten in place), the same mtime, the same counts
        // — only the generation differs, as for a file created afresh.
        $late = (array) json_decode((string) file_get_contents($open), true);
        self::assertArrayHasKey(PageViewCounter::GENERATION_KEY, $late, 'a new open file carries a generation');
        ++$late[PageViewCounter::GENERATION_KEY];
        file_put_contents($open, json_encode((object) $late));
        touch($open, $stat['mtime']);
        clearstatcache(true, $open);
        self::assertSame($stat['ino'], stat($open)['ino'] ?? null);

        self::assertSame(1, $this->counter->seal('2026-09-27'));

        $pending = $this->counter->pending(10);
        self::assertCount(2, $pending);
        self::assertSame('00000000-0000-4000-8000-000000000001', $pending[0]['id']);
        self::assertSame(['/x', '/x'], array_column($pending, 'path'));
    }

    public function testTheGenerationIsNeitherACountNorAPath(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);

        self::assertSame(["browser\t/a" => 2], $this->counter->counts('2026-09-26'));
        self::assertSame(2, $this->counter->openViews());

        $this->counter->seal('2026-09-27');
        self::assertCount(1, $this->counter->pending(10));
    }

    public function testTheGenerationIsSetOnceForTheLifeOfAnOpenFile(): void
    {
        $open = $this->dir.'/pageviews-2026-09-26.json';
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $first = (array) json_decode((string) file_get_contents($open), true);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $second = (array) json_decode((string) file_get_contents($open), true);

        self::assertIsInt($first[PageViewCounter::GENERATION_KEY]);
        self::assertSame($first[PageViewCounter::GENERATION_KEY], $second[PageViewCounter::GENERATION_KEY]);
    }

    public function testTheSourceFingerprintIsNeverSent(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');

        $raw = json_decode((string) file_get_contents($this->dir.'/pageviews-sealed-2026-09-26.json'), true);
        self::assertIsArray($raw);
        self::assertIsString($raw[0]['src'], 'the sealed file carries the fingerprint');
        self::assertSame(['id', 'day', 'path', 'bucket', 'platform', 'count'], array_keys($this->counter->pending(10)[0]));
    }

    public function testRemovingSomeRecordsKeepsTheFingerprintOnTheRest(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');

        $this->counter->remove([$this->counter->pending(1)[0]['id']]);

        $raw = json_decode((string) file_get_contents($this->dir.'/pageviews-sealed-2026-09-26.json'), true);
        self::assertIsArray($raw);
        self::assertCount(1, $raw);
        self::assertIsString($raw[0]['src']);
    }

    /**
     * A blocking lock would queue every PHP-FPM worker behind a slow writer
     * (or the flusher sealing the day). The increment waits a few milliseconds
     * at most, then drops the view.
     */
    public function testALockedFileDropsTheViewInsteadOfQueueing(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $handle = fopen($this->dir.'/pageviews-2026-09-26.json', 'c+');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, \LOCK_EX));

        try {
            $started = hrtime(true);
            self::assertFalse($this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER));
            self::assertLessThan(500, (hrtime(true) - $started) / 1e6, 'bounded, in milliseconds');
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }

        self::assertSame(["browser\t/a" => 1], $this->counter->counts('2026-09-26'));
    }

    /**
     * An increment writes a new file and renames it over the old one, so an
     * interrupted write cannot truncate the day. Simulated for real: a child
     * process with a zero file-size limit is killed by SIGXFSZ on its first
     * byte written — as a worker is by a full disk or a kill mid-write.
     */
    public function testAWriteKilledHalfwayLeavesThePreviousCountsIntact(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $before = (string) file_get_contents($this->dir.'/pageviews-2026-09-26.json');

        $script = \sprintf(
            'require %s; (new %s(new %s(%s)))->increment("2026-09-26", "/a", "browser");',
            var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true),
            PageViewCounter::class,
            BufferDirectory::class,
            var_export($this->dir, true),
        );
        exec('ulimit -f 0; '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($script).' 2>/dev/null', $output, $status);
        self::assertNotSame(0, $status, 'the child was killed mid-write');

        self::assertSame($before, file_get_contents($this->dir.'/pageviews-2026-09-26.json'));
        self::assertSame(["browser\t/a" => 1], $this->counter->counts('2026-09-26'));
    }

    public function testAnIncrementReplacesTheFileAndKeepsItsGeneration(): void
    {
        $open = $this->dir.'/pageviews-2026-09-26.json';
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        clearstatcache(true, $open);
        $inode = fileinode($open);
        $generation = json_decode((string) file_get_contents($open), true)[PageViewCounter::GENERATION_KEY];

        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);

        clearstatcache(true, $open);
        self::assertNotSame($inode, fileinode($open), 'renamed over, not rewritten in place');
        self::assertSame($generation, json_decode((string) file_get_contents($open), true)[PageViewCounter::GENERATION_KEY]);
        self::assertSame(["browser\t/a" => 1, "browser\t/b" => 1], $this->counter->counts('2026-09-26'));
    }

    public function testPruneRemovesTemporaryFilesOlderThanADay(): void
    {
        $stale = $this->dir.'/pageviews-sealed-2026-09-26.json.0a1b2c.tmp';
        $fresh = $this->dir.'/pageviews-2026-09-27.json.3d4e5f.tmp';
        $other = $this->dir.'/events.ndjson.tmp';
        foreach ([$stale, $fresh, $other] as $file) {
            file_put_contents($file, '{}');
        }
        touch($stale, time() - 2 * 86400);
        touch($other, time() - 2 * 86400);

        $this->counter->prune('2026-09-27');

        self::assertFileDoesNotExist($stale);
        self::assertFileExists($fresh, 'may be a write in flight');
        self::assertFileExists($other, 'not the counter\'s file');
    }

    public function testRemovesOnlyTheGivenIds(): void
    {
        $this->counter->increment('2026-09-25', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/c', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');
        $pending = $this->counter->pending(10);

        self::assertSame(2, $this->counter->remove([$pending[0]['id'], $pending[1]['id']]));

        self::assertSame([$pending[2]], $this->counter->pending(10));
        self::assertFileDoesNotExist($this->dir.'/pageviews-sealed-2026-09-25.json', 'an emptied day is deleted');
    }

    public function testPendingHonoursTheLimitOldestDayFirst(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->counter->increment('2026-09-26', '/b'.$i, PageViewRules::BUCKET_BROWSER);
            $this->counter->increment('2026-09-25', '/a'.$i, PageViewRules::BUCKET_BROWSER);
        }
        $this->counter->seal('2026-09-27');

        $pending = $this->counter->pending(7);

        self::assertCount(7, $pending);
        self::assertSame(array_merge(array_fill(0, 5, '2026-09-25'), ['2026-09-26', '2026-09-26']), array_column($pending, 'day'));
        self::assertSame(10, $this->counter->pendingRecords());
    }

    /**
     * The backend accepts yesterday back to seven days ago, and drops the rest:
     * sending an older day only wastes the batch, so it is deleted instead.
     */
    public function testPrunesDaysTheBackendWouldDrop(): void
    {
        $this->counter->increment('2026-09-19', '/too-old', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-20', '/oldest-kept', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-21');
        $this->counter->increment('2026-09-18', '/too-old-open', PageViewRules::BUCKET_BROWSER);

        self::assertSame(2, $this->counter->prune('2026-09-27'));

        self::assertSame(['/oldest-kept'], array_column($this->counter->pending(10), 'path'));
        self::assertSame([], $this->counter->counts('2026-09-18'));
    }

    public function testReportsWhetherAnythingIsReportable(): void
    {
        self::assertFalse($this->counter->hasReportable('2026-09-27'));

        $this->counter->increment('2026-09-27', '/today', PageViewRules::BUCKET_BROWSER);
        self::assertFalse($this->counter->hasReportable('2026-09-27'), 'today is still open');
        self::assertSame(1, $this->counter->openViews());

        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        self::assertTrue($this->counter->hasReportable('2026-09-27'), 'a closed day waiting to be sealed');

        $this->counter->seal('2026-09-27');
        self::assertTrue($this->counter->hasReportable('2026-09-27'), 'a sealed record waiting to be sent');

        $this->counter->remove(array_column($this->counter->pending(10), 'id'));
        self::assertFalse($this->counter->hasReportable('2026-09-27'));
    }

    /**
     * Privacy by construction: what lands on disk is a day, a path, a bucket,
     * a platform and a count — nothing that identifies a visitor. The one
     * other field is ``src``, a sha1 of the random generation of the open file
     * it was sealed from, which is bookkeeping about a file, not a visitor.
     */
    public function testWritesNothingButDayPathBucketPlatformAndCount(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->seal('2026-09-27');

        $files = array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
        self::assertSame(['pageviews-sealed-2026-09-26.json'], $files);

        $records = json_decode((string) file_get_contents($this->dir.'/'.$files[0]), true);
        self::assertIsArray($records);
        self::assertSame(['id', 'day', 'path', 'bucket', 'platform', 'count', 'src'], array_keys($records[0]));
        self::assertSame(PageViewRules::PLATFORM_NONE, $records[0]['platform']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $records[0]['src']);
    }

    /**
     * An unmatched view keeps the 0.8.x key, byte for byte, so an open day
     * written before the upgrade keeps counting into the same row after it.
     */
    public function testCountsAPlatformInItsOwnRowAndNoneUnderTheOldKey(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, PageViewRules::PLATFORM_NONE);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, 'chatgpt');
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, 'chatgpt');
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, 'claude');

        self::assertSame([
            "browser\t/a" => 2,
            "browser@chatgpt\t/a" => 2,
            "browser@claude\t/a" => 1,
        ], $this->counter->counts('2026-09-26'));
        self::assertSame(5, $this->counter->openViews());
    }

    /**
     * A platform is a short slug; anything else would corrupt the key or the
     * wire, so it is counted — as ``none``.
     *
     * @return iterable<string, array{string}>
     */
    public static function malformedPlatforms(): iterable
    {
        yield 'empty' => [''];
        yield 'a tab' => ["chatgpt\t/evil"];
        yield 'the separator' => ['chat@gpt'];
        yield 'upper case' => ['ChatGPT'];
        yield 'too long' => [str_repeat('p', 33)];
    }

    #[DataProvider('malformedPlatforms')]
    public function testAMalformedPlatformCountsAsNone(string $platform): void
    {
        self::assertTrue($this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, $platform));

        self::assertSame(["browser\t/a" => 1], $this->counter->counts('2026-09-26'));
    }

    public function testSealsThePlatformIntoEachRecord(): void
    {
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, 'chatgpt');
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_AI_BROWSER);

        self::assertSame(3, $this->counter->seal('2026-09-27'));

        $records = array_map(static fn (array $record): array => \array_slice($record, 1), $this->counter->pending(10));
        self::assertSame([
            ['day' => '2026-09-26', 'path' => '/a', 'bucket' => 'browser', 'platform' => 'none', 'count' => 1],
            ['day' => '2026-09-26', 'path' => '/a', 'bucket' => 'browser', 'platform' => 'chatgpt', 'count' => 1],
            ['day' => '2026-09-26', 'path' => '/a', 'bucket' => 'ai_browser', 'platform' => 'none', 'count' => 1],
        ], $records);
    }

    /**
     * The cap counts paths, not rows: a path's platform rows are kept or
     * folded into ``(other)`` together, and a folded row keeps its platform.
     */
    public function testAPathsPlatformRowsAreKeptOrFoldedTogether(): void
    {
        for ($i = 0; $i < PageViewCounter::MAX_PATHS_PER_DAY; ++$i) {
            $this->counter->increment('2026-09-26', '/p'.$i, PageViewRules::BUCKET_BROWSER);
        }

        // A counted path gains a platform row without taking a slot.
        $this->counter->increment('2026-09-26', '/p0', PageViewRules::BUCKET_BROWSER, 'chatgpt');
        // A new path is folded, in its platform's own (other) row.
        $this->counter->increment('2026-09-26', '/new-path', PageViewRules::BUCKET_BROWSER, 'chatgpt');
        $this->counter->increment('2026-09-26', '/new-path', PageViewRules::BUCKET_BROWSER);

        $counts = $this->counter->counts('2026-09-26');
        self::assertSame(1, $counts["browser@chatgpt\t/p0"]);
        self::assertSame(1, $counts["browser@chatgpt\t(other)"]);
        self::assertSame(1, $counts["browser\t(other)"]);
        self::assertArrayNotHasKey("browser@chatgpt\t/new-path", $counts);
        self::assertArrayNotHasKey("browser\t/new-path", $counts);
    }

    public function testAPlatformRowCountsTowardsTheCapAsItsPath(): void
    {
        for ($i = 0; $i < PageViewCounter::MAX_PATHS_PER_DAY - 1; ++$i) {
            $this->counter->increment('2026-09-26', '/p'.$i, PageViewRules::BUCKET_BROWSER);
        }
        // The 2000th distinct path arrives only as a platform row.
        $this->counter->increment('2026-09-26', '/last', PageViewRules::BUCKET_BROWSER, 'claude');
        $this->counter->increment('2026-09-26', '/last', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/one-too-many', PageViewRules::BUCKET_BROWSER);

        $counts = $this->counter->counts('2026-09-26');
        self::assertSame(1, $counts["browser@claude\t/last"]);
        self::assertSame(1, $counts["browser\t/last"], 'the same path in another row takes no new slot');
        self::assertSame(1, $counts["browser\t(other)"]);
    }

    /**
     * An open day written by 0.8.x, before platforms, keeps counting and seals
     * as ``none``.
     */
    public function testAnOpenDayWrittenBy08xKeepsCounting(): void
    {
        file_put_contents($this->dir.'/pageviews-2026-09-26.json', '{"#gen":12345,"browser\t/a":3,"ai_browser\t/a":1}');

        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        $this->counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER, 'chatgpt');

        self::assertSame(["browser\t/a" => 4, "ai_browser\t/a" => 1, "browser@chatgpt\t/a" => 1], $this->counter->counts('2026-09-26'));
        $this->counter->seal('2026-09-27');
        self::assertSame(
            [['browser', 'none', 4], ['ai_browser', 'none', 1], ['browser', 'chatgpt', 1]],
            array_map(static fn (array $record): array => [$record['bucket'], $record['platform'], $record['count']], $this->counter->pending(10)),
        );
    }

    /**
     * A platform is checked where it enters and again where it is read back,
     * so a key or a sealed record edited by hand never puts anything but a
     * slug on the wire.
     */
    public function testAMalformedPlatformOnDiskIsSentAsNone(): void
    {
        file_put_contents($this->dir.'/pageviews-2026-09-25.json', '{"#gen":7,"browser@\t/a":2,"browser@Chat GPT\t/b":1}');
        file_put_contents(
            $this->dir.'/pageviews-sealed-2026-09-26.json',
            '[{"id":"0b5e3c2a-1f4d-4e6b-9a8c-7d2e1f0a3b4c","day":"2026-09-26","path":"/c","bucket":"browser","platform":"chat\tgpt","count":1},'
            .'{"id":"1b5e3c2a-1f4d-4e6b-9a8c-7d2e1f0a3b4c","day":"2026-09-26","path":"/d","bucket":"browser","platform":42,"count":1}]',
        );

        $this->counter->seal('2026-09-27');

        self::assertSame(
            [['/a', 'none'], ['/b', 'none'], ['/c', 'none'], ['/d', 'none']],
            array_map(static fn (array $record): array => [$record['path'], $record['platform']], $this->counter->pending(10)),
        );
    }

    /**
     * A day 0.8.x sealed but did not send before the upgrade goes out as
     * ``none``, with the id it was sealed under.
     */
    public function testARecordSealedBy08xIsSentAsNone(): void
    {
        $id = '0b5e3c2a-1f4d-4e6b-9a8c-7d2e1f0a3b4c';
        file_put_contents(
            $this->dir.'/pageviews-sealed-2026-09-26.json',
            '[{"id":"'.$id.'","day":"2026-09-26","path":"/a","bucket":"browser","count":3,"src":"'.sha1('x').'"}]',
        );

        self::assertSame(
            [['id' => $id, 'day' => '2026-09-26', 'path' => '/a', 'bucket' => 'browser', 'platform' => 'none', 'count' => 3]],
            $this->counter->pending(10),
        );
        self::assertSame(1, $this->counter->remove([$id]));
    }

    public function testAPathTakesAtMost120ViewsAMinute(): void
    {
        $clock = new MockClock('2026-09-26 10:00:00', 'UTC');
        $counter = new PageViewCounter(new BufferDirectory($this->dir), null, $clock);

        for ($i = 0; $i < 120; ++$i) {
            self::assertTrue($counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER));
        }
        self::assertFalse($counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER), 'the 121st view this minute');
        self::assertFalse($counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_AI_BROWSER), 'every bucket shares the path\'s allowance');
        self::assertTrue($counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER), 'another path has its own');
        self::assertSame(["browser\t/a" => 120, "browser\t/b" => 1], $counter->counts('2026-09-26'));

        $clock->modify('+60 seconds');
        self::assertTrue($counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER), 'a new minute');
        self::assertSame(121, $counter->counts('2026-09-26')["browser\t/a"]);
    }

    public function testTheRateWindowNeverReachesASealedRecord(): void
    {
        $counter = new PageViewCounter(new BufferDirectory($this->dir), null, new MockClock('2026-09-26 10:00:00', 'UTC'));
        $counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);

        self::assertStringContainsString(PageViewCounter::RATE_KEY, (string) file_get_contents($this->dir.'/pageviews-2026-09-26.json'));
        $counter->seal('2026-09-27');

        self::assertSame([['/a', 1]], array_map(static fn (array $record): array => [$record['path'], $record['count']], $counter->pending(10)));
    }

    public function testTheSyncedLimitsBoundTheCounter(): void
    {
        $clock = new MockClock('2026-09-26 10:00:00', 'UTC');
        $directory = new BufferDirectory($this->dir);
        $inputs = new ProducerInputs($directory, $clock);
        self::assertTrue($inputs->store('v1', null, ['pageViewsPerPathPerMinute' => 3, 'pageViewPathsPerDay' => 2, 'pageViewCount' => 4]));
        $counter = new PageViewCounter($directory, $inputs, $clock);

        $counted = 0;
        for ($i = 0; $i < 5; ++$i) {
            $counted += (int) $counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        }
        self::assertSame(3, $counted, 'the synced rate limit');

        $counter->increment('2026-09-26', '/b', PageViewRules::BUCKET_BROWSER);
        $counter->increment('2026-09-26', '/c', PageViewRules::BUCKET_BROWSER);
        self::assertSame(["browser\t/a" => 3, "browser\t/b" => 1, "browser\t(other)" => 1], $counter->counts('2026-09-26'), 'the synced paths-per-day cap');

        for ($minute = 1; $minute <= 3; ++$minute) {
            $clock->modify('+60 seconds');
            $counter->increment('2026-09-26', '/a', PageViewRules::BUCKET_BROWSER);
        }
        self::assertSame(4, $counter->counts('2026-09-26')["browser\t/a"], 'clipped at the synced pageViewCount');
    }

    public function testSealingClipsACountPastTheClip(): void
    {
        file_put_contents($this->dir.'/pageviews-2026-09-26.json', '{"#gen":7,"browser\t/a":20000000,"browser\t/b":5}');

        $this->counter->seal('2026-09-27');

        self::assertSame(
            [['/a', 10000000], ['/b', 5]],
            array_map(static fn (array $record): array => [$record['path'], $record['count']], $this->counter->pending(10)),
        );
    }

    public function testTheSyncedAgeWindowPrunes(): void
    {
        $clock = new MockClock('2026-09-26 10:00:00', 'UTC');
        $directory = new BufferDirectory($this->dir);
        $inputs = new ProducerInputs($directory, $clock);
        $inputs->store('v1', null, ['pageViewAgeDays' => 2]);
        file_put_contents($this->dir.'/pageviews-2026-09-23.json', '{"browser\t/a":1}');
        file_put_contents($this->dir.'/pageviews-2026-09-24.json', '{"browser\t/a":1}');

        self::assertSame(1, (new PageViewCounter($directory, $inputs, $clock))->prune('2026-09-26'));
        self::assertFileDoesNotExist($this->dir.'/pageviews-2026-09-23.json');
        self::assertFileExists($this->dir.'/pageviews-2026-09-24.json');
    }
}
