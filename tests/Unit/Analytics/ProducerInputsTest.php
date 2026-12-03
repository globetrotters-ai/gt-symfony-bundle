<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Unit\Analytics;

use Globetrotters\AiPresenceBundle\Analytics\BufferDirectory;
use Globetrotters\AiPresenceBundle\Analytics\CaptureRules;
use Globetrotters\AiPresenceBundle\Analytics\Limits;
use Globetrotters\AiPresenceBundle\Analytics\ProducerInputs;
use Globetrotters\AiPresenceBundle\Tests\Support\TempDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The ``capture`` and ``limits`` members (producer contract v8): validated
 * before use, used only while fresh, the compiled values otherwise.
 */
final class ProducerInputsTest extends TestCase
{
    private string $dir;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir = TempDirectory::make();
        $this->clock = new MockClock('2026-12-03 10:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->dir);
    }

    public function testNothingStoredMeansTheCompiledValues(): void
    {
        $inputs = $this->inputs();

        self::assertTrue($inputs->isStale());
        self::assertNull($inputs->version());
        self::assertSame(CaptureRules::compiled(), $inputs->capture());
        self::assertSame(Limits::COMPILED, $inputs->limits()->toArray());
    }

    public function testAFreshMemberReplacesTheCompiledValues(): void
    {
        self::assertTrue($this->inputs()->store('v1', [
            'siteBotPattern' => 'acmebot',
            'pageViewBotPattern' => 'acmebot',
            'aiBrowserPattern' => 'acmeai',
            'assetExtensions' => ['acme'],
            'skippedPrefixes' => ['/private'],
        ], ['pageViewsPerPathPerMinute' => 5, 'flushIntervalSeconds' => 1200]));

        $inputs = $this->inputs();
        $capture = $inputs->capture();
        self::assertSame('v1', $inputs->version());
        self::assertTrue($capture->isSiteBot('Mozilla/5.0 AcmeBot/1.0'), 'matched case-insensitively');
        self::assertFalse($capture->isSiteBot('GPTBot/1.2'), 'the synced pattern replaces the compiled one');
        self::assertTrue($capture->isAiBrowser('Mozilla/5.0 ACMEAI'));
        self::assertTrue($capture->isAssetExtension('ACME'));
        self::assertFalse($capture->isAssetExtension('css'));
        self::assertSame(['/private'], $capture->skippedPrefixes());
        self::assertSame(5, $inputs->limits()->pageViewsPerPathPerMinute());
        self::assertSame(1200, $inputs->limits()->flushIntervalSeconds());
        self::assertSame(Limits::COMPILED['bodyBytes'], $inputs->limits()->bodyBytes(), 'a missing limit keeps its compiled value');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badPatterns(): iterable
    {
        yield 'not a string' => [42];
        yield 'empty' => [''];
        yield 'a quantifier' => ['bo+t'];
        yield 'a wildcard' => ['.*'];
        yield 'upper case' => ['GPTBot'];
        yield 'the delimiter' => ['bot~i'];
        yield 'a slash' => ['bot/i'];
        yield 'a group' => ['(bot)'];
        yield 'an empty alternative' => ['bot||crawl'];
        yield 'a trailing bar' => ['bot|'];
        yield 'a positive lookbehind' => ['(?<=cu)bot'];
        yield 'a lookbehind alone' => ['(?<!cu)'];
        yield 'a newline' => ["bot\n"];
    }

    #[DataProvider('badPatterns')]
    public function testABadPatternKeepsTheCompiledOne(mixed $pattern): void
    {
        $this->inputs()->store('v1', [
            'siteBotPattern' => $pattern,
            'pageViewBotPattern' => $pattern,
            'aiBrowserPattern' => $pattern,
        ], null);

        self::assertFalse(CaptureRules::isValidPattern($pattern));
        self::assertSame([], CaptureRules::sanitize(['siteBotPattern' => $pattern]));
        $capture = $this->inputs()->capture();
        self::assertTrue($capture->isSiteBot('GPTBot/1.2'));
        self::assertTrue($capture->isPageViewBot('curl/8.7.1'));
        self::assertFalse($capture->isPageViewBot('CUBOT KINGKONG 9'));
        self::assertTrue($capture->isAiBrowser('Comet/1.0'));
    }

    public function testTheContractsSubsetIsAccepted(): void
    {
        self::assertTrue(CaptureRules::isValidPattern('(?<!cu)bot|compatible;|go-http|oai-|7z'));
        self::assertTrue(CaptureRules::isValidPattern(CaptureRules::SITE_BOT_PATTERN));
        self::assertTrue(CaptureRules::isValidPattern(CaptureRules::PAGE_VIEW_BOT_PATTERN));
        self::assertTrue(CaptureRules::isValidPattern(CaptureRules::AI_BROWSER_PATTERN));
    }

    public function testListsSkipBadEntriesAndKeepAtMost128(): void
    {
        $extensions = array_map(static fn (int $i): string => 'x'.$i, range(1, 200));
        $sanitized = CaptureRules::sanitize([
            'assetExtensions' => ['CSS', 'js', '', 'toolongextension', 'a.b', 7, null, 'js', ...$extensions],
            'skippedPrefixes' => ['/ok', 'relative', '', 3, '/ok/deeper'],
            'unknown' => ['ignored'],
        ]);

        self::assertSame(['js', ...\array_slice($extensions, 0, 127)], $sanitized['assetExtensions']);
        self::assertSame(['/ok', '/ok/deeper'], $sanitized['skippedPrefixes']);
        self::assertArrayNotHasKey('unknown', $sanitized);
    }

    public function testAListMemberThatIsNotAListKeepsTheCompiledOne(): void
    {
        $this->inputs()->store('v1', ['assetExtensions' => 'css', 'skippedPrefixes' => ['a' => '/x']], null);

        $capture = $this->inputs()->capture();
        self::assertTrue($capture->isAssetExtension('wasm'));
        self::assertSame(CaptureRules::SKIPPED_PREFIXES, $capture->skippedPrefixes());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badLimits(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
        yield 'a float' => [1.0];
        yield 'a numeric string' => ['120'];
        yield 'a bool' => [true];
        yield 'null' => [null];
        yield 'a list' => [[120]];
    }

    #[DataProvider('badLimits')]
    public function testALimitThatIsNotAPositiveIntegerKeepsItsCompiledValue(mixed $value): void
    {
        $this->inputs()->store('v1', null, ['pageViewsPerPathPerMinute' => $value, 'bodyBytes' => 100000]);

        $limits = $this->inputs()->limits();
        self::assertSame(120, $limits->pageViewsPerPathPerMinute());
        self::assertSame(100000, $limits->bodyBytes());
    }

    public function testAnUnknownLimitIsIgnored(): void
    {
        self::assertSame(['fieldChars' => 600], Limits::sanitize(['fieldChars' => 600, 'somethingNew' => 5]));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function outOfRangeLimits(): iterable
    {
        yield 'a body cap that would starve the lane' => ['bodyBytes', 1000];
        yield 'a buffer ten times too big' => ['bufferBytes', 524288 * 10 + 1];
        yield 'a count ten times too big' => ['pageViewsPerPathPerMinute', 1201];
        yield 'a flush shorter than two Scheduler polls' => ['flushIntervalSeconds', 599];
        yield 'a flush longer than an hour' => ['flushIntervalSeconds', 3601];
    }

    #[DataProvider('outOfRangeLimits')]
    public function testALimitOutsideItsRangeKeepsItsCompiledValue(string $key, int $value): void
    {
        self::assertSame([], Limits::sanitize([$key => $value]));
        [$min, $max] = Limits::range($key);
        self::assertSame([$key => $min], Limits::sanitize([$key => $min]));
        self::assertSame([$key => $max], Limits::sanitize([$key => $max]));
    }

    public function testACountMayGoDownToOne(): void
    {
        self::assertSame(['pageViewsPerPathPerMinute' => 1], Limits::sanitize(['pageViewsPerPathPerMinute' => 1]));
    }

    public function testAMemberFetchedMoreThan14DaysAgoIsStale(): void
    {
        $this->inputs()->store('v1', ['aiBrowserPattern' => 'acmeai'], ['fieldChars' => 600]);

        $this->clock->modify('+14 days');
        self::assertFalse($this->inputs()->isStale(), 'still fresh at exactly 14 days, as the other synced lists read it');
        self::assertSame(600, $this->inputs()->limits()->fieldChars());

        $this->clock->modify('+1 second');
        $inputs = $this->inputs();
        self::assertTrue($inputs->isStale());
        self::assertSame(Limits::COMPILED['fieldChars'], $inputs->limits()->fieldChars());
        self::assertTrue($inputs->capture()->isAiBrowser('Comet/1.0'), 'the compiled pattern again');
    }

    public function testARestampMakesAStaleMemberFreshAgain(): void
    {
        $this->inputs()->store('v1', null, ['fieldChars' => 600]);
        $this->clock->modify('+20 days');
        self::assertTrue($this->inputs()->isStale());

        self::assertTrue($this->inputs()->restamp());

        $inputs = $this->inputs();
        self::assertFalse($inputs->isStale());
        self::assertSame($this->clock->now()->getTimestamp(), $inputs->fetchedAt());
        self::assertSame(600, $inputs->limits()->fieldChars());
    }

    public function testNothingToRestampWithoutAStoredMember(): void
    {
        self::assertFalse($this->inputs()->restamp());
        self::assertFileDoesNotExist($this->dir.'/'.ProducerInputs::FILE);
    }

    public function testAHandEditedFileIsValidatedAgainOnRead(): void
    {
        file_put_contents($this->dir.'/'.ProducerInputs::FILE, json_encode([
            'version' => 'v1',
            'fetched_at' => $this->clock->now()->getTimestamp(),
            'capture' => ['siteBotPattern' => '.*', 'aiBrowserPattern' => 'acmeai'],
            'limits' => ['bufferBytes' => -1, 'bufferEvents' => 10],
        ]));

        $inputs = $this->inputs();
        self::assertFalse($inputs->capture()->isSiteBot('Mozilla/5.0 Safari'), 'the compiled pattern, not .*');
        self::assertTrue($inputs->capture()->isAiBrowser('AcmeAI'));
        self::assertSame(Limits::COMPILED['bufferBytes'], $inputs->limits()->bufferBytes());
        self::assertSame(10, $inputs->limits()->bufferEvents());
    }

    public function testAnUnreadableFileMeansTheCompiledValues(): void
    {
        file_put_contents($this->dir.'/'.ProducerInputs::FILE, '{"version": 3}');

        self::assertTrue($this->inputs()->isStale());
        self::assertSame(Limits::COMPILED, $this->inputs()->limits()->toArray());
    }

    public function testResetPicksUpAFileAnotherProcessReplaced(): void
    {
        $inputs = $this->inputs();
        self::assertSame(120, $inputs->limits()->pageViewsPerPathPerMinute());

        $this->inputs()->store('v2', null, ['pageViewsPerPathPerMinute' => 7]);
        self::assertSame(120, $inputs->limits()->pageViewsPerPathPerMinute(), 'read once per process');

        $inputs->reset();
        self::assertSame(7, $inputs->limits()->pageViewsPerPathPerMinute());
    }

    private function inputs(): ProducerInputs
    {
        return new ProducerInputs(new BufferDirectory($this->dir), $this->clock);
    }
}
