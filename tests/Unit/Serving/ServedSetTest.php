<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Unit\Serving;

use Globetrotters\AiPresenceBundle\Serving\ApiCatalog;
use Globetrotters\AiPresenceBundle\Serving\ContentTypes;
use Globetrotters\AiPresenceBundle\Serving\LinkHeader;
use Globetrotters\AiPresenceBundle\Serving\ServedSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServedSetTest extends TestCase
{
    /**
     * The origin marker's ``served`` member, as the contract documents it.
     *
     * @return array<string, mixed>
     */
    public static function served(): array
    {
        return [
            'schemaVersion' => 1,
            'files' => [
                'llms.txt' => 'text/plain; charset=utf-8',
                'ai.json' => 'application/json; charset=utf-8',
                'AGENTS.md' => 'text/markdown; charset=utf-8',
                '.well-known/agent-skills/index.json' => 'application/json; charset=utf-8',
                'feeds/events.json' => 'application/json; charset=utf-8',
            ],
            'aliases' => [
                'agents.md' => 'AGENTS.md',
                '.well-known/agent-skills' => '.well-known/agent-skills/index.json',
                '.well-known/agent-skills/' => '.well-known/agent-skills/index.json',
            ],
            'linkRels' => [
                ['path' => '.well-known/api-catalog', 'rel' => 'api-catalog'],
                ['path' => 'llms.txt', 'rel' => 'service-doc'],
            ],
            'catalogRels' => [
                ['path' => 'llms.txt', 'rel' => 'service-doc', 'type' => 'text/plain'],
                ['path' => 'feeds/events.json', 'rel' => 'service-desc', 'type' => 'application/json'],
            ],
        ];
    }

    public function testAWellFormedMemberIsReadInOrder(): void
    {
        $set = ServedSet::fromMarker(self::served());

        self::assertNotNull($set);
        self::assertSame(self::served()['files'], $set->files());
        self::assertSame(self::served()['aliases'], $set->aliases());
        self::assertSame([['.well-known/api-catalog', 'api-catalog'], ['llms.txt', 'service-doc']], $set->linkRels());
        self::assertSame([
            ['llms.txt', 'service-doc', 'text/plain'],
            ['feeds/events.json', 'service-desc', 'application/json'],
        ], $set->catalogRels());
        self::assertSame('AGENTS.md', $set->resolve('agents.md'));
        self::assertSame('application/json; charset=utf-8', $set->contentType('feeds/events.json'));
        self::assertSame(ContentTypes::forPath(ContentTypes::VERSION_MARKER), $set->contentType(ContentTypes::VERSION_MARKER));
        self::assertNull($set->contentType('schema.json'));
    }

    public function testItRoundTripsThroughTheManifestShape(): void
    {
        $set = ServedSet::fromMarker(self::served());
        self::assertNotNull($set);

        self::assertEquals($set, ServedSet::fromMarker($set->toArray()));
    }

    public function testTheCompiledFloorIsTheShippedTables(): void
    {
        $compiled = ServedSet::compiled();

        $expected = array_values(array_filter(ContentTypes::paths(), static fn (string $p): bool => ContentTypes::VERSION_MARKER !== $p));
        self::assertSame($expected, $compiled->paths());
        self::assertSame(ContentTypes::aliases(), $compiled->aliases());
        self::assertSame(array_keys(LinkHeader::RELS), array_column($compiled->linkRels(), 0));
        self::assertSame(array_keys(ApiCatalog::RELS), array_column($compiled->catalogRels(), 0));
        self::assertEquals($compiled, ServedSet::fromMarker($compiled->toArray()));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableMembers(): iterable
    {
        $served = self::served();

        yield 'absent' => [null];
        yield 'not an object' => ['served'];
        yield 'unknown schema version' => [['schemaVersion' => 2] + $served];
        yield 'schema version as a string' => [['schemaVersion' => '1'] + $served];
        yield 'files missing' => [array_diff_key($served, ['files' => true])];
        yield 'files a list' => [['files' => ['llms.txt']] + $served];
        yield 'aliases not an object' => [['aliases' => 'agents.md'] + $served];
        yield 'linkRels an object' => [['linkRels' => ['llms.txt' => 'service-doc']] + $served];
        yield 'linkRels entry without rel' => [['linkRels' => [['path' => 'llms.txt']]] + $served];
        yield 'catalogRels entry without type' => [['catalogRels' => [['path' => 'llms.txt', 'rel' => 'service-doc']]] + $served];
        yield 'catalogRels entry with a numeric type' => [['catalogRels' => [['path' => 'llms.txt', 'rel' => 'service-doc', 'type' => 1]]] + $served];
        yield 'no file left once bad entries are dropped' => [['files' => ['../etc/passwd' => 'text/plain']] + $served];
    }

    #[DataProvider('unusableMembers')]
    public function testAnUnusableMemberIsIgnoredWhole(mixed $served): void
    {
        self::assertNull(ServedSet::fromMarker($served));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedPaths(): iterable
    {
        yield 'leading slash' => ['/llms.txt'];
        yield 'parent segment' => ['../llms.txt'];
        yield 'dot segment' => ['a/./llms.txt'];
        yield 'empty segment' => ['a//llms.txt'];
        yield 'trailing slash on a file' => ['docs/'];
        yield 'query string' => ['llms.txt?x=1'];
        yield 'percent encoding' => ['llms%2Etxt'];
        yield 'space' => ['my file.txt'];
        yield 'trailing newline' => ["llms.txt\n"];
        yield 'the version marker' => [ContentTypes::VERSION_MARKER];
        yield 'the generated API catalog' => [ApiCatalog::PATH];
        yield 'the generated sitemap' => ['ai-sitemap.xml'];
        yield 'robots.txt' => ['robots.txt'];
        yield 'the page-view endpoint' => ['.well-known/globetrotters/pv'];
        yield 'the Symfony profiler' => ['_profiler/latest'];
        yield 'the web debug toolbar' => ['_wdt/abc'];
        yield 'app links' => ['.well-known/assetlinks.json'];
        yield 'iOS app association' => ['.well-known/apple-app-site-association'];
        yield 'OpenID configuration' => ['.well-known/openid-configuration'];
        yield 'OAuth server metadata' => ['.well-known/oauth-authorization-server'];
        yield 'WebFinger' => ['.well-known/webfinger'];
        yield 'MTA-STS policy' => ['.well-known/mta-sts.txt'];
        yield 'security.txt' => ['.well-known/security.txt'];
        yield 'security.txt, other case' => ['.well-known/Security.TXT'];
        yield 'root security.txt' => ['security.txt'];
        yield 'ads.txt' => ['ads.txt'];
        yield 'app-ads.txt' => ['app-ads.txt'];
        yield 'the site sitemap' => ['sitemap.xml'];
        yield 'favicon' => ['favicon.ico'];
        yield '.htaccess' => ['.htaccess'];
        yield 'an ACME challenge' => ['.well-known/acme-challenge/token'];
        yield 'a PKI validation file' => ['.well-known/pki-validation/fileauth.txt'];
        yield 'Matrix delegation' => ['.well-known/matrix/server'];
        yield 'an OpenPGP key' => ['.well-known/openpgpkey/hu/abc'];
    }

    #[DataProvider('rejectedPaths')]
    public function testARejectedPathIsDroppedAndTheRestKept(string $path): void
    {
        $served = self::served();
        $served['files'][$path] = 'text/plain';

        $set = ServedSet::fromMarker($served);

        self::assertNotNull($set);
        self::assertSame(self::served()['files'], $set->files());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedContentTypes(): iterable
    {
        yield 'no subtype' => ['text'];
        yield 'empty' => [''];
        yield 'header injection' => ["text/plain\r\nSet-Cookie: a=b"];
        yield 'parameter without value' => ['text/plain; charset'];
        yield 'two slashes' => ['text/plain/x'];
        yield 'HTML' => ['text/html; charset=utf-8'];
        yield 'SVG' => ['image/svg+xml'];
        yield 'XML' => ['application/xml'];
        yield 'XHTML' => ['application/xhtml+xml'];
        yield 'JavaScript' => ['text/javascript'];
        yield 'JSON as a text subtype' => ['text/json'];
        yield 'a +json lookalike' => ['application/json+xml'];
        yield 'trailing newline' => ["text/plain\n"];
        yield 'CRLF before a parameter' => ["text/plain\r\n; charset=utf-8"];
        yield 'LF before a parameter' => ["text/plain\n; charset=utf-8"];
        yield 'CRLF inside a quoted value' => ["text/plain; a=\"x\r\nSet-Cookie: s=1\""];
        yield 'NUL inside a quoted value' => ["text/plain; a=\"x\0\""];
    }

    #[DataProvider('rejectedContentTypes')]
    public function testAMalformedContentTypeDropsItsFile(string $type): void
    {
        $served = self::served();
        $served['files']['extra.txt'] = $type;

        self::assertSame(self::served()['files'], ServedSet::fromMarker($served)?->files());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inertContentTypes(): iterable
    {
        yield 'plain text' => ['text/plain; charset=utf-8'];
        yield 'Markdown' => ['text/markdown; charset=utf-8'];
        yield 'JSON' => ['application/json'];
        yield 'JSON-LD' => ['application/ld+json; charset=utf-8'];
        yield 'a vendor +json' => ['application/vnd.acme+json'];
        yield 'upper case' => ['Application/JSON'];
    }

    #[DataProvider('inertContentTypes')]
    public function testAnInertContentTypeIsAccepted(string $type): void
    {
        $served = self::served();
        $served['files']['extra.json'] = $type;

        self::assertSame($type, ServedSet::fromMarker($served)?->contentType('extra.json'));
    }

    public function testAnHtmlOrSvgFileIsDroppedAndTheRestKept(): void
    {
        $served = self::served();
        $served['files']['index.html'] = 'text/html; charset=utf-8';
        $served['files']['logo.svg'] = 'image/svg+xml';
        $served['files']['schema.json'] = 'application/ld+json; charset=utf-8';
        $served['aliases']['home'] = 'index.html';

        $set = ServedSet::fromMarker($served);

        self::assertNotNull($set);
        self::assertSame(self::served()['files'] + ['schema.json' => 'application/ld+json; charset=utf-8'], $set->files());
        self::assertSame(self::served()['aliases'], $set->aliases());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function members(): iterable
    {
        yield 'files' => ['files'];
        yield 'aliases' => ['aliases'];
        yield 'linkRels' => ['linkRels'];
        yield 'catalogRels' => ['catalogRels'];
    }

    #[DataProvider('members')]
    public function testAMemberOverSixtyFourEntriesIsIgnoredWhole(string $member): void
    {
        $atCap = self::withEntries($member, ServedSet::MAX_ENTRIES);
        self::assertNotNull(ServedSet::fromMarker($atCap), '64 entries are fine');

        self::assertNull(ServedSet::fromMarker(self::withEntries($member, ServedSet::MAX_ENTRIES + 1)));
    }

    /**
     * The fixture with ``$member`` holding exactly ``$count`` well-formed entries.
     *
     * @return array<string, mixed>
     */
    private static function withEntries(string $member, int $count): array
    {
        $served = self::served();
        $entries = [];
        for ($i = 0; $i < $count; ++$i) {
            $entries += match ($member) {
                'files' => ['f'.$i.'.txt' => 'text/plain'],
                'aliases' => ['a'.$i => 'llms.txt'],
                'linkRels' => [$i => ['path' => 'llms.txt', 'rel' => 'r'.$i]],
                default => [$i => ['path' => 'llms.txt', 'rel' => 'r'.$i, 'type' => 'text/plain']],
            };
        }
        $served[$member] = $entries;

        return $served;
    }

    public function testEveryJsonMediaTypeIsJsonWhateverItsCase(): void
    {
        self::assertTrue(ServedSet::isJson('application/json'));
        self::assertTrue(ServedSet::isJson('Application/JSON; charset=utf-8'));
        self::assertTrue(ServedSet::isJson('application/ld+json'));
        self::assertTrue(ServedSet::isJson('application/vnd.acme+JSON'));
        self::assertFalse(ServedSet::isJson('text/plain'));
        self::assertFalse(ServedSet::isJson('text/json'));
        self::assertFalse(ServedSet::isJson('application/json+xml'));
    }

    public function testParametersAndQuotedValuesAreAccepted(): void
    {
        self::assertTrue(ServedSet::isContentType("text/plain;\tcharset=utf-8"));
        self::assertTrue(ServedSet::isContentType('application/json'));
        self::assertTrue(ServedSet::isContentType('text/plain; charset=utf-8'));
        self::assertTrue(ServedSet::isContentType('text/plain;charset="utf-8"; format=flowed'));
    }

    public function testALinkRelNeverNamesAReservedPathButTheApiCatalog(): void
    {
        $served = self::served();
        $served['linkRels'][] = ['path' => ContentTypes::VERSION_MARKER, 'rel' => 'version'];
        $served['linkRels'][] = ['path' => 'robots.txt', 'rel' => 'robots'];
        $served['linkRels'][] = ['path' => '_profiler/latest', 'rel' => 'debug'];

        self::assertSame(
            [['.well-known/api-catalog', 'api-catalog'], ['llms.txt', 'service-doc']],
            ServedSet::fromMarker($served)?->linkRels(),
        );
    }

    /**
     * The stored set is the marker's plus the files kept until a 404, which can
     * run past the cap a marker is held to; reading it back must not drop to
     * the compiled tables.
     */
    public function testAStoredSetMayExceedTheMarkerCap(): void
    {
        $marker = self::withEntries('files', ServedSet::MAX_ENTRIES);
        $set = ServedSet::fromMarker($marker)?->withKept(['kept.txt' => 'text/plain'], []);
        self::assertNotNull($set);
        self::assertCount(ServedSet::MAX_ENTRIES + 1, $set->files());

        self::assertNull(ServedSet::fromMarker($set->toArray()), 'a marker this size is still refused');
        self::assertEquals($set, ServedSet::fromStored($set->toArray()));
        self::assertNull(ServedSet::fromStored(['schemaVersion' => 2] + $set->toArray()), 'every other rule still holds');
    }

    public function testADomainTrustAliasIsDroppedToo(): void
    {
        $served = self::served();
        $served['aliases']['.well-known/security.txt'] = 'llms.txt';
        $served['aliases']['.well-known/acme-challenge/x'] = 'llms.txt';

        self::assertSame(self::served()['aliases'], ServedSet::fromMarker($served)?->aliases());
    }

    public function testACatalogRelNamedAfterALinksetKeyIsDropped(): void
    {
        $served = self::served();
        $served['catalogRels'][] = ['path' => 'llms.txt', 'rel' => 'anchor', 'type' => 'text/plain'];
        $served['catalogRels'][] = ['path' => 'llms.txt', 'rel' => 'item', 'type' => 'text/plain'];

        self::assertSame(array_column(self::served()['catalogRels'], 'rel'), array_column(ServedSet::fromMarker($served)?->catalogRels() ?? [], 1));
    }

    public function testAnAliasIsKeptOnlyForAServedTarget(): void
    {
        $served = self::served();
        $served['aliases']['schema.jsonld'] = 'schema.json';
        $served['aliases']['../x'] = 'llms.txt';
        $served['aliases']['llms//'] = 'llms.txt';

        self::assertSame(self::served()['aliases'], ServedSet::fromMarker($served)?->aliases());
    }

    public function testFilterDropsAPathAndTheAliasesNamingIt(): void
    {
        $set = ServedSet::fromMarker(self::served())?->filter(static fn (string $path): bool => 'AGENTS.md' !== $path);

        self::assertNotNull($set);
        self::assertArrayNotHasKey('AGENTS.md', $set->files());
        self::assertArrayNotHasKey('agents.md', $set->aliases());
        self::assertArrayHasKey('.well-known/agent-skills', $set->aliases());
    }

    public function testWithKeptAppendsAfterTheListedFiles(): void
    {
        $set = ServedSet::fromMarker(self::served())?->withKept(
            ['schema.json' => 'application/ld+json; charset=utf-8'],
            ['schema.jsonld' => 'schema.json', 'unrelated' => 'agent.json'],
        );

        self::assertNotNull($set);
        self::assertSame('schema.json', array_key_last($set->files()));
        self::assertSame('schema.json', $set->resolve('schema.jsonld'));
        self::assertSame('unrelated', $set->resolve('unrelated'));
    }
}
