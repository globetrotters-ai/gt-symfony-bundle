<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Unit\Sync;

use Globetrotters\AiPresenceBundle\Cache\ArtefactCache;
use Globetrotters\AiPresenceBundle\Client\FetchResult;
use Globetrotters\AiPresenceBundle\Serving\ApiCatalog;
use Globetrotters\AiPresenceBundle\Serving\ContentTypes;
use Globetrotters\AiPresenceBundle\Serving\HostRoutes;
use Globetrotters\AiPresenceBundle\Serving\LinkHeader;
use Globetrotters\AiPresenceBundle\Serving\Router;
use Globetrotters\AiPresenceBundle\Serving\ServedSet;
use Globetrotters\AiPresenceBundle\Serving\Sitemap;
use Globetrotters\AiPresenceBundle\Settings\BreadcrumbOptions;
use Globetrotters\AiPresenceBundle\Settings\Options;
use Globetrotters\AiPresenceBundle\Sync\ArtefactSync;
use Globetrotters\AiPresenceBundle\Tests\Support\FakeFetcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The origin marker's ``presenceOrigin`` and ``served`` members, read by the
 * refresh: the served set decides what is pulled and served, the compiled
 * tables stay the floor, and a file the set leaves out is dropped only on a
 * 404.
 */
final class ArtefactSyncServedSetTest extends TestCase
{
    private const BASE_URL = 'https://acme.globetrotters.ai';

    private const BODIES = [
        'llms.txt' => 'hello',
        'ai.json' => '{"a":1}',
        'schema.json' => '{"@context":"https://schema.org"}',
        '.well-known/mcp.json' => '{"m":1}',
        '.well-known/agent-card.json' => '{"c":2}',
        '.well-known/ai-catalog.json' => '{"specVersion":"1.0"}',
        '.well-known/agent-skills/index.json' => '{"skills":[]}',
        'agent.json' => '{"name":"Acme"}',
        'AGENTS.md' => "# Acme\n",
    ];

    private ArrayAdapter $pool;
    private Options $options;
    private ArtefactCache $cache;
    private FakeFetcher $fetcher;
    private MockClock $clock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->options = new Options($this->pool, self::BASE_URL, 'daily', '/');
        $this->cache = new ArtefactCache($this->pool, self::BASE_URL);
        $this->fetcher = new FakeFetcher();
        $this->clock = new MockClock('2026-12-03 10:00:00', 'UTC');
        $this->logger = new RecordingLogger();
    }

    private function sync(string $profile = 'full_apex', ?HostRoutes $routes = null): ArtefactSync
    {
        return new ArtefactSync(
            $this->fetcher,
            $this->cache,
            $this->options,
            $this->clock,
            logger: $this->logger,
            breadcrumb: new BreadcrumbOptions($profile, ''),
            routes: $routes,
        );
    }

    private function serveBodies(): void
    {
        foreach (self::BODIES as $path => $body) {
            $this->fetcher->on('/'.$path, FetchResult::http(200, $body));
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function serveMarker(array $fields): void
    {
        $this->fetcher->on('/'.ContentTypes::VERSION_MARKER, FetchResult::http(200, (string) json_encode(
            ['generator' => 'globetrotters-apex-origin', 'version' => '2026-12-03-090000'] + $fields,
        )));
    }

    /**
     * The compiled set, re-spelled as the marker's member, with ``$files``
     * replacing its files.
     *
     * @param array<string, string>|null $files
     *
     * @return array<string, mixed>
     */
    private static function served(?array $files = null): array
    {
        $served = ServedSet::compiled()->toArray();
        if (null !== $files) {
            $served['files'] = $files;
            $served['aliases'] = array_filter($served['aliases'], static fn (string $target): bool => isset($files[$target]));
        }

        return $served;
    }

    private function serve(string $path, ?HostRoutes $routes = null, string $host = 'acme.example'): ?string
    {
        $router = new Router($this->cache, $this->options, new Sitemap($this->options, $this->cache), new ApiCatalog($this->cache), $routes);
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('https://'.$host.$path),
            HttpKernelInterface::MAIN_REQUEST,
        );
        $router->onKernelRequest($event);
        $response = $event->getResponse();

        return null === $response ? null : $response->headers->get('Content-Type').' '.$response->getContent();
    }

    /**
     * @return list<string> the requested paths, without the origin and without
     *                      the closing second read of the marker
     *                      ({@see self::testTheMarkerIsReadAgainAfterTheFiles()})
     */
    private function requested(): array
    {
        $paths = array_map(static fn (string $url): string => substr($url, \strlen(self::BASE_URL) + 1), $this->fetcher->requested);
        if (\count($paths) > 1 && ContentTypes::VERSION_MARKER === end($paths)) {
            array_pop($paths);
        }

        return $paths;
    }

    public function testTheMarkerIsReadAgainAfterTheFiles(): void
    {
        $this->serveBodies();
        $this->serveMarker([]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(ContentTypes::VERSION_MARKER, substr((string) end($this->fetcher->requested), \strlen(self::BASE_URL) + 1));
        self::assertCount(\count(self::BODIES) + 2, $this->fetcher->requested);
    }

    /**
     * A publish that lands between the two reads may have mixed its files with
     * the previous one's: the pull fails and the last good bundle stays.
     */
    public function testAPublishDuringThePullFailsItAndKeepsTheLastGoodBundle(): void
    {
        $this->serveBodies();
        $this->serveMarker([]);
        self::assertTrue($this->sync()->run()->isSuccess());
        $before = $this->options->state()['installed_version'];

        $this->fetcher->on('/llms.txt', FetchResult::http(200, 'republished'));
        $this->fetcher->after('/llms.txt', fn () => $this->serveMarker(['contentHash' => 'next']));
        $result = $this->sync()->run();

        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('republished during this refresh', implode(' ', $result->errors()));
        self::assertSame(self::BODIES['llms.txt'], $this->cache->get('llms.txt'));
        self::assertSame($before, $this->options->state()['installed_version']);
    }

    /**
     * No marker when the pull started, one by its end: the bodies may span the
     * publish that created it.
     */
    public function testAMarkerAppearingDuringThePullFailsIt(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/'.ContentTypes::VERSION_MARKER, FetchResult::http(404, ''));
        $this->fetcher->on('/llms.txt', FetchResult::http(200, 'hello'));
        $this->fetcher->after('/llms.txt', fn () => $this->serveMarker([]));

        self::assertFalse($this->sync()->run()->isSuccess());
        self::assertFalse($this->cache->hasAny());
    }

    /**
     * A second read that fails says nothing about the publish: the pull goes on.
     */
    public function testAFailedSecondReadOfTheMarkerDoesNotFailThePull(): void
    {
        $this->serveBodies();
        $this->serveMarker([]);
        $this->fetcher->on('/llms.txt', FetchResult::http(200, 'hello'));
        $this->fetcher->after('/llms.txt', fn () => $this->fetcher->on('/'.ContentTypes::VERSION_MARKER, FetchResult::http(503, '')));

        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertSame('2026-12-03-090000', $this->options->state()['installed_version']);
    }

    /**
     * Kept files are not part of the backend's publish, so they stay out of
     * content_hash, but a refreshed or dropped one is still a change.
     */
    public function testAKeptFileMovesTheChangeDateButNotTheContentHash(): void
    {
        $this->serveBodies();
        self::assertTrue($this->sync()->run()->isSuccess());

        $files = ServedSet::compiled()->files();
        unset($files['AGENTS.md']);
        $this->serveMarker(['served' => self::served($files)]);
        self::assertTrue($this->sync()->run()->isSuccess());
        $listedHash = $this->options->state()['content_hash'];
        $keptHash = $this->options->state()['kept_hash'];
        self::assertNotSame('', $keptHash);

        // Nothing moved: unchanged.
        $this->clock->modify('+1 day');
        self::assertFalse($this->sync()->run()->hasChanged());

        // Only the kept file moved: a change, same content hash.
        $this->clock->modify('+1 day');
        $this->fetcher->on('/AGENTS.md', FetchResult::http(200, "# Acme v2\n"));
        $result = $this->sync()->run();
        self::assertTrue($result->hasChanged());
        self::assertSame($listedHash, $this->options->state()['content_hash']);
        self::assertNotSame($keptHash, $this->options->state()['kept_hash']);
        self::assertSame($this->clock->now()->getTimestamp(), $this->options->state()['content_changed_at']);

        // Dropped on a 404: a change, kept hash cleared.
        $this->fetcher->on('/AGENTS.md', FetchResult::http(404, ''));
        self::assertTrue($this->sync()->run()->hasChanged());
        self::assertSame('', $this->options->state()['kept_hash']);
        self::assertSame($listedHash, $this->options->state()['content_hash']);
    }

    public function testAMarkerWithoutServedPullsExactlyTheCompiledSet(): void
    {
        $this->serveBodies();
        $this->serveMarker([]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(array_merge([ContentTypes::VERSION_MARKER], ServedSet::compiled()->paths()), $this->requested());
        self::assertEquals(ServedSet::compiled(), $this->cache->served());
        self::assertSame('text/markdown; charset=utf-8 '.self::BODIES['AGENTS.md'], $this->serve('/agents.md'));
    }

    public function testAMarkerWithServedPullsAndServesItsFiles(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/feeds/events.json', FetchResult::http(200, '{"events":[]}'));
        $files = [
            'llms.txt' => 'text/plain; charset=utf-8',
            'ai.json' => 'application/json; charset=utf-8',
            'feeds/events.json' => 'application/vnd.acme+json',
        ];
        $served = self::served($files);
        $served['linkRels'][] = ['path' => 'feeds/events.json', 'rel' => 'events'];
        $served['catalogRels'][] = ['path' => 'feeds/events.json', 'rel' => 'service-desc', 'type' => 'application/json'];
        $this->serveMarker(['presenceOrigin' => 'https://ai.acme.example', 'served' => $served]);

        self::assertTrue($this->sync()->run()->isSuccess());

        // The marker first, then its files in order, and nothing else: no
        // compiled path the set leaves out was ever cached, so none is kept.
        self::assertSame([ContentTypes::VERSION_MARKER, 'llms.txt', 'ai.json', 'feeds/events.json'], $this->requested());
        self::assertSame(array_keys($files), $this->cache->served()->paths());
        self::assertSame('application/vnd.acme+json {"events":[]}', $this->serve('/feeds/events.json'));
        self::assertNull($this->serve('/schema.json'), 'a file outside the set is not answered');

        $value = (new LinkHeader($this->cache, $this->options))->value();
        self::assertSame('</.well-known/api-catalog>; rel="api-catalog", </llms.txt>; rel="service-doc", </feeds/events.json>; rel="events"', $value);
        self::assertStringContainsString('https://acme.example/feeds/events.json', (new ApiCatalog($this->cache))->render('https://acme.example'));
        self::assertStringContainsString('<loc>https://acme.example/feeds/events.json</loc>', (new Sitemap($this->options, $this->cache))->render('https://acme.example'));
    }

    public function testAMalformedServedKeepsTheCompiledTables(): void
    {
        $this->serveBodies();
        $this->serveMarker(['served' => ['schemaVersion' => 1, 'files' => ['llms.txt' => 'text/plain'], 'aliases' => [], 'linkRels' => 'nope', 'catalogRels' => []]]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(array_merge([ContentTypes::VERSION_MARKER], ServedSet::compiled()->paths()), $this->requested());
        self::assertEquals(ServedSet::compiled(), $this->cache->served());
    }

    public function testAnUnknownSchemaVersionKeepsTheCompiledTables(): void
    {
        $this->serveBodies();
        $this->serveMarker(['served' => ['schemaVersion' => 2] + self::served(['llms.txt' => 'text/plain'])]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertEquals(ServedSet::compiled(), $this->cache->served());
    }

    public function testARejectedPathIsNeitherPulledNorServed(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/feeds/events.json', FetchResult::http(200, '{"events":[]}'));
        $this->serveMarker(['served' => self::served([
            'llms.txt' => 'text/plain; charset=utf-8',
            '../secrets.txt' => 'text/plain',
            '_profiler/latest' => 'text/html',
            'feeds/events.json' => 'application/json',
        ])]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame([ContentTypes::VERSION_MARKER, 'llms.txt', 'feeds/events.json'], $this->requested());
        self::assertNull($this->serve('/_profiler/latest'));
    }

    public function testAnActiveContentTypeIsNeitherPulledNorServed(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/index.html', FetchResult::http(200, '<script>alert(1)</script>'));
        $this->fetcher->on('/logo.svg', FetchResult::http(200, '<svg onload="alert(1)"/>'));
        $this->serveMarker(['served' => self::served([
            'llms.txt' => 'text/plain; charset=utf-8',
            'index.html' => 'text/html; charset=utf-8',
            'logo.svg' => 'image/svg+xml',
            'schema.json' => 'application/ld+json; charset=utf-8',
        ])]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame([ContentTypes::VERSION_MARKER, 'llms.txt', 'schema.json'], $this->requested());
        self::assertNull($this->serve('/index.html'));
        self::assertNull($this->serve('/logo.svg'));
        self::assertStringStartsWith('application/ld+json; charset=utf-8 ', (string) $this->serve('/schema.json'));
    }

    public function testAnOversizeMemberKeepsTheCompiledTables(): void
    {
        $this->serveBodies();
        $files = ServedSet::compiled()->files();
        for ($i = \count($files); $i <= ServedSet::MAX_ENTRIES; ++$i) {
            $files['extra-'.$i.'.txt'] = 'text/plain';
        }
        self::assertCount(ServedSet::MAX_ENTRIES + 1, $files);
        $this->serveMarker(['served' => self::served($files)]);

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(array_merge([ContentTypes::VERSION_MARKER], ServedSet::compiled()->paths()), $this->requested());
        self::assertEquals(ServedSet::compiled(), $this->cache->served());
    }

    public function testAPathTheHostAppRoutesIsRefusedUnlessItIsCompiled(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', new Route('/about'));
        $routes->add('catch_all', new Route('/{slug}', requirements: ['slug' => 'llms\.txt']));
        $this->serveBodies();
        $this->fetcher->on('/about', FetchResult::http(200, 'about us'));
        $this->serveMarker(['served' => self::served([
            'llms.txt' => 'text/plain; charset=utf-8',
            'about' => 'text/plain',
        ])]);

        self::assertTrue($this->sync('full_apex', new HostRoutes(new UrlMatcher($routes, new RequestContext())))->run()->isSuccess());

        // /about is a page of the site; /llms.txt is the bundle's whatever a
        // catch-all claims, as it always has been.
        self::assertSame([ContentTypes::VERSION_MARKER, 'llms.txt'], $this->requested());
        self::assertSame(['llms.txt'], $this->cache->served()->paths());

        // Said once, naming the path, so a catch-all app learns why.
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0][0]);
        self::assertStringContainsString('not serving /about, which the application routes itself', $this->logger->records[0][1]);
    }

    /**
     * The refresh has no request, so a route bound to the site's host is
     * invisible to it; the router asks again with the request it answers.
     */
    public function testAHostBoundRouteIsHonouredWhenServing(): void
    {
        $routes = new RouteCollection();
        $routes->add('about', new Route('/about', host: 'www.acme.example'));
        $context = new RequestContext();
        $hostRoutes = new HostRoutes(new UrlMatcher($routes, $context));
        $this->serveBodies();
        $this->fetcher->on('/about', FetchResult::http(200, 'about us'));
        $this->serveMarker(['served' => self::served([
            'llms.txt' => 'text/plain; charset=utf-8',
            'about' => 'text/plain',
        ])]);

        self::assertTrue($this->sync('full_apex', $hostRoutes)->run()->isSuccess());
        self::assertSame(['llms.txt', 'about'], $this->cache->served()->paths(), 'missed without a request');

        self::assertNull($this->serve('/about', $hostRoutes, 'www.acme.example'), 'the site answers its own page');
        self::assertSame('text/plain about us', $this->serve('/about', $hostRoutes, 'other.example'));
        self::assertSame('text/plain; charset=utf-8 hello', $this->serve('/llms.txt', $hostRoutes, 'www.acme.example'));
        self::assertSame('localhost', $context->getHost(), 'the shared context is put back');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonTypesTheCompiledTablesNeverNamed(): iterable
    {
        yield 'a vendor +json' => ['application/vnd.acme+json'];
        yield 'upper case' => ['Application/JSON'];
        yield 'JSON-LD, upper case' => ['APPLICATION/LD+JSON'];
    }

    /**
     * A 200 maintenance page in place of a JSON document fails the pull,
     * whatever spelling of a JSON media type the marker uses.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jsonTypesTheCompiledTablesNeverNamed')]
    public function testAJsonFileOfAnyJsonTypeMustParse(string $type): void
    {
        $this->serveBodies();
        self::assertTrue($this->sync()->run()->isSuccess());

        $this->fetcher->on('/feeds/events.json', FetchResult::http(200, '<html>Down for maintenance</html>'));
        $this->serveMarker(['served' => self::served([
            'llms.txt' => 'text/plain; charset=utf-8',
            'feeds/events.json' => $type,
        ])]);

        $result = $this->sync()->run();

        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('Rejected /feeds/events.json (not valid JSON', implode(' ', $result->errors()));
        self::assertEquals(ServedSet::compiled(), $this->cache->served());
        self::assertNull($this->cache->get('feeds/events.json'));
    }

    /**
     * A marker at the 64-file cap, then one that rotates a file out: the kept
     * file makes 65 in the stored set, which must still read back as stored.
     */
    public function testAKeptFileOverTheCapStillReadsBackAsStored(): void
    {
        $this->serveBodies();
        $files = ['llms.txt' => 'text/plain; charset=utf-8'];
        for ($i = 1; \count($files) < ServedSet::MAX_ENTRIES; ++$i) {
            $files['custom/f'.$i.'.txt'] = 'text/plain';
            $this->fetcher->on('/custom/f'.$i.'.txt', FetchResult::http(200, 'f'.$i));
        }
        $this->serveMarker(['served' => self::served($files)]);
        self::assertTrue($this->sync()->run()->isSuccess());

        unset($files['custom/f1.txt']);
        $files['custom/new.txt'] = 'text/plain';
        $this->fetcher->on('/custom/new.txt', FetchResult::http(200, 'new'));
        $this->serveMarker(['served' => self::served($files)]);
        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertCount(ServedSet::MAX_ENTRIES + 1, $this->cache->served()->files());
        $this->cache->reset();
        self::assertCount(ServedSet::MAX_ENTRIES + 1, $this->cache->served()->files(), 'read back from the manifest');
        self::assertSame('text/plain new', $this->serve('/custom/new.txt'));
        self::assertSame('text/plain f1', $this->serve('/custom/f1.txt'));
    }

    /**
     * A file kept until a 404 yields to a route the app has gained since, as a
     * listed one does.
     */
    public function testAKeptFileYieldsToANewAppRoute(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/about', FetchResult::http(200, 'about us'));
        $this->serveMarker(['served' => self::served(['llms.txt' => 'text/plain; charset=utf-8', 'about' => 'text/plain'])]);
        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertNotNull($this->cache->get('about'));

        $routes = new RouteCollection();
        $routes->add('about', new Route('/about'));
        $this->serveMarker(['served' => self::served(['llms.txt' => 'text/plain; charset=utf-8'])]);
        $this->fetcher->requested = [];

        self::assertTrue($this->sync('full_apex', new HostRoutes(new UrlMatcher($routes, new RequestContext())))->run()->isSuccess());

        self::assertNotContains('about', $this->requested(), 'not even re-fetched');
        self::assertNull($this->cache->get('about'));
        self::assertSame(['llms.txt'], $this->cache->served()->paths());
    }

    public function testAMarkerLinkRelToTheVersionMarkerIsNeverEmitted(): void
    {
        $this->serveBodies();
        $served = self::served(['llms.txt' => 'text/plain; charset=utf-8']);
        $served['linkRels'][] = ['path' => ContentTypes::VERSION_MARKER, 'rel' => 'version'];
        $this->serveMarker(['served' => $served]);

        self::assertTrue($this->sync()->run()->isSuccess());

        $value = (new LinkHeader($this->cache, $this->options))->value();
        self::assertStringNotContainsString('globetrotters-apex-version', $value);
        self::assertStringContainsString('</llms.txt>; rel="service-doc"', $value);
    }

    /**
     * An unreadable marker says nothing about the set, so the pull follows the
     * one it followed last time rather than the compiled tables, which would
     * require files a smaller published set no longer has.
     */
    public function testAnUnreadableMarkerFollowsTheLastStoredSet(): void
    {
        $this->serveBodies();
        $this->serveMarker(['served' => self::served(['llms.txt' => 'text/plain; charset=utf-8', 'ai.json' => 'application/json; charset=utf-8'])]);
        self::assertTrue($this->sync()->run()->isSuccess());

        $this->fetcher->on('/'.ContentTypes::VERSION_MARKER, FetchResult::http(503, ''));
        $this->fetcher->on('/.well-known/mcp.json', FetchResult::http(404, ''));
        $this->fetcher->on('/llms.txt', FetchResult::http(200, 'republished'));
        $this->fetcher->requested = [];

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame([ContentTypes::VERSION_MARKER, 'llms.txt', 'ai.json'], $this->requested());
        self::assertSame('republished', $this->cache->get('llms.txt'));
        self::assertSame(['llms.txt', 'ai.json'], $this->cache->served()->paths());
    }

    /**
     * Without a set ever stored, an unreadable marker means the compiled
     * tables, exactly as before.
     */
    public function testAnUnreadableMarkerWithNoStoredSetFollowsTheCompiledTables(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/'.ContentTypes::VERSION_MARKER, FetchResult::http(503, ''));

        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(array_merge([ContentTypes::VERSION_MARKER], ServedSet::compiled()->paths()), $this->requested());
    }

    /**
     * A readable marker without ``served`` (an older origin, or a rollback)
     * still means the compiled tables, whatever was stored before.
     */
    public function testAReadableMarkerWithoutServedFollowsTheCompiledTables(): void
    {
        $this->serveBodies();
        $this->serveMarker(['served' => self::served(['llms.txt' => 'text/plain; charset=utf-8'])]);
        self::assertTrue($this->sync()->run()->isSuccess());

        $this->serveMarker([]);
        $this->fetcher->requested = [];
        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame(array_merge([ContentTypes::VERSION_MARKER], ServedSet::compiled()->paths()), $this->requested());
    }

    public function testAFileTheSetLeavesOutKeepsServingUntilTheOriginAnswers404(): void
    {
        // A first pull under the compiled tables caches AGENTS.md.
        $this->serveBodies();
        self::assertTrue($this->sync()->run()->isSuccess());

        $files = ServedSet::compiled()->files();
        unset($files['AGENTS.md']);
        $this->serveMarker(['served' => self::served($files)]);

        // Left out, still on the origin: refreshed, kept, alias and all.
        $this->fetcher->on('/AGENTS.md', FetchResult::http(200, "# Acme v2\n"));
        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertSame('text/markdown; charset=utf-8 '."# Acme v2\n", $this->serve('/AGENTS.md'));
        self::assertSame('text/markdown; charset=utf-8 '."# Acme v2\n", $this->serve('/agents.md'));
        self::assertSame('AGENTS.md', array_key_last($this->cache->served()->files()));

        // A failure other than 404 is not a removal: the cached copy stays.
        $this->fetcher->on('/AGENTS.md', FetchResult::http(503, ''));
        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertSame('text/markdown; charset=utf-8 '."# Acme v2\n", $this->serve('/AGENTS.md'));

        // Neither is a transport error.
        $this->fetcher->on('/AGENTS.md', FetchResult::error('Connection reset'));
        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertNotNull($this->cache->get('AGENTS.md'));

        // A 404 is.
        $this->fetcher->on('/AGENTS.md', FetchResult::http(404, ''));
        self::assertTrue($this->sync()->run()->isSuccess());
        self::assertNull($this->cache->get('AGENTS.md'));
        self::assertNull($this->serve('/AGENTS.md'));
        self::assertNull($this->serve('/agents.md'));
        self::assertArrayNotHasKey('AGENTS.md', $this->cache->served()->files());
    }

    public function testAKeptFileFromAnEarlierServedSetSurvivesAMarkerWithoutOne(): void
    {
        $this->serveBodies();
        $this->fetcher->on('/feeds/events.json', FetchResult::http(200, '{"events":[]}'));
        $this->serveMarker(['served' => self::served(ServedSet::compiled()->files() + ['feeds/events.json' => 'application/json'])]);
        self::assertTrue($this->sync()->run()->isSuccess());

        // The backend rolls back to a marker without served.
        $this->serveMarker([]);
        self::assertTrue($this->sync()->run()->isSuccess());

        self::assertSame('application/json {"events":[]}', $this->serve('/feeds/events.json'));
    }

    public function testAFailedRequiredFileStillKeepsTheWholeLastGoodGeneration(): void
    {
        $this->serveBodies();
        self::assertTrue($this->sync()->run()->isSuccess());

        $this->serveMarker(['served' => self::served(['llms.txt' => 'text/plain; charset=utf-8'])]);
        $this->fetcher->on('/llms.txt', FetchResult::http(500, ''));

        self::assertFalse($this->sync()->run()->isSuccess());
        foreach (self::BODIES as $path => $body) {
            self::assertSame($body, $this->cache->get($path));
        }
        self::assertEquals(ServedSet::compiled(), $this->cache->served());
    }

    public function testTheBreadcrumbTurningOffIsLoggedWithItsReason(): void
    {
        $this->serveBodies();
        $this->serveMarker([]);

        self::assertTrue($this->sync('subdomain_breadcrumb')->run()->isSuccess());

        self::assertCount(1, $this->logger->records);
        [$level, $message] = $this->logger->records[0];
        self::assertSame('warning', $level);
        self::assertStringContainsString('subdomain breadcrumb is off', $message);
        self::assertStringContainsString('the origin marker carries no presenceOrigin', $message);
        self::assertStringContainsString('ai.json names no absolute llms.txt or schema.json URL', $message);
    }

    public function testAMalformedPresenceOriginIsNamedInTheLog(): void
    {
        $this->serveBodies();
        $this->serveMarker(['presenceOrigin' => 'javascript:alert(1)']);

        $this->sync('subdomain_breadcrumb')->run();

        self::assertStringContainsString('presenceOrigin is malformed', $this->logger->records[0][1] ?? '');
    }

    public function testNothingIsLoggedWhenAnOriginIsKnownOrNoBreadcrumbIsConfigured(): void
    {
        $this->serveBodies();
        $this->serveMarker(['presenceOrigin' => 'https://ai.acme.example']);
        $this->sync('subdomain_breadcrumb')->run();

        $this->serveMarker([]);
        $this->sync('full_apex')->run();

        self::assertSame([], $this->logger->records);
    }
}

/**
 * @internal
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string}> */
    public array $records = [];

    /**
     * @param array<string, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            $replace['{'.$key.'}'] = \is_scalar($value) ? (string) $value : '';
        }
        $this->records[] = [(string) $level, strtr((string) $message, $replace)];
    }
}
