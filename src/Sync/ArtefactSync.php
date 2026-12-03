<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Sync;

use Globetrotters\AiPresenceBundle\Analytics\AnalyticsOptions;
use Globetrotters\AiPresenceBundle\Cache\ArtefactCache;
use Globetrotters\AiPresenceBundle\Cache\PoolFailureLog;
use Globetrotters\AiPresenceBundle\Client\FetcherInterface;
use Globetrotters\AiPresenceBundle\Client\FetchResult;
use Globetrotters\AiPresenceBundle\Serving\Breadcrumb;
use Globetrotters\AiPresenceBundle\Serving\ContentTypes;
use Globetrotters\AiPresenceBundle\Serving\HostRoutes;
use Globetrotters\AiPresenceBundle\Serving\IndexNowKey;
use Globetrotters\AiPresenceBundle\Serving\ServedSet;
use Globetrotters\AiPresenceBundle\Settings\BreadcrumbOptions;
use Globetrotters\AiPresenceBundle\Settings\Options;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * One refresh: fetch the full required artefact set and only overwrite the
 * cache when every required file fetched successfully, so a partial upstream
 * never replaces a good bundle.
 *
 * The required set is the origin marker's ``served.files`` when the marker
 * carries a usable one (since 0.14.0), the compiled tables otherwise
 * ({@see ServedSet}). A file cached by an earlier pull that the new set does
 * not list keeps serving until the origin answers 404 for it.
 */
final class ArtefactSync
{
    /**
     * Tolerance applied to the due-check so a lane polling on the same cadence
     * as the configured interval doesn't drift into refreshing every *other*
     * cycle: each run's last_refresh lands a few seconds after the poll fired,
     * leaving the next same-time poll just under a full interval elapsed.
     */
    private const DUE_SLACK_SECONDS = 900;

    /**
     * Paths this run left out because the host application routes them,
     * reported once the pull succeeds.
     *
     * @var list<string>
     */
    private array $routed = [];

    public function __construct(
        private readonly FetcherInterface $client,
        private readonly ArtefactCache $cache,
        private readonly Options $options,
        private readonly ClockInterface $clock,
        private readonly string $projectDir = '',
        private readonly string $environment = '',
        private readonly ?RefreshFailure $failure = null,
        private readonly ?PoolFailureLog $poolLog = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?BreadcrumbOptions $breadcrumb = null,
        private readonly ?HostRoutes $routes = null,
    ) {
    }

    public function run(): SyncResult
    {
        // First, so a pull that then fails leaves nothing from the previous
        // source behind: stale-serve is for the source this install points at.
        $this->forgetForeignBundle();

        $baseUrl = $this->options->baseUrl();
        if ('' === $baseUrl) {
            return $this->fail(['No destination is connected yet.']);
        }
        if (!self::isFetchable($baseUrl)) {
            return $this->fail([\sprintf('website_url must be an https:// URL, got "%s"; nothing was fetched and the last good bundle keeps serving.', $baseUrl)]);
        }

        $this->routed = [];

        // First, since its served set decides what else to pull.
        $markerResult = $this->client->fetch($baseUrl.'/'.ContentTypes::VERSION_MARKER);
        $served = $this->servedSet($this->decodeMarker($markerResult));

        $files = [];
        $errors = [];
        foreach ($served->files() as $path => $type) {
            $result = $this->client->fetch($baseUrl.'/'.$path);
            if (!$result->isOk()) {
                $reason = $result->isTransportError() ? $result->errorMessage() : (string) $result->status();
                $errors[] = $this->describeFailure($path, $reason);
                continue;
            }
            if (\strlen($result->body()) > FetcherInterface::MAX_BODY_BYTES) {
                $errors[] = $this->describeFailure($path, 'response body exceeds the size limit');
                continue;
            }
            $problem = self::unpublishableJson($type, $result->body());
            if (null !== $problem) {
                $errors[] = \sprintf('Rejected /%s (%s).', $path, $problem);
                continue;
            }
            $files[$path] = $result->body();
        }

        // All-or-nothing: any single failure — a fetch or a rejected document —
        // aborts before anything is stored or stamped, and leaves the stale
        // bundle, its change date and its IndexNow key exactly as they were.
        if ([] !== $errors) {
            return $this->fail($errors);
        }

        // An individual artefact may legitimately be empty, but a well-behaved
        // origin never serves *every* required file empty at once. An all-empty
        // pull means a broken origin/proxy answering 200 with no body, so refuse
        // it rather than replace the last good bundle with blanks.
        if ([] !== $files && '' === implode('', $files)) {
            return $this->fail(['Every artefact came back empty; keeping the last good bundle.']);
        }

        // Over the listed files only, as the backend hashes its publish: a
        // file kept below is not part of it, and has a hash of its own.
        $contentHash = $this->contentHash($files);

        // Only once the required set is complete: a failed pull keeps the
        // whole last good generation, kept files included.
        [$kept, $served] = $this->keepUnlisted($baseUrl, $served);
        $keptHash = [] === $kept ? '' : $this->contentHash($kept);
        $files += $kept;

        // The marker is read again now the files are in. If the publish moved
        // meanwhile, the bodies may belong to either one and the set followed
        // is the older one: storing that would pair a marker with files and
        // routes it does not describe. A failed pull, so the last good bundle
        // keeps serving and the next poll pulls again. A second read that
        // fails says nothing, and the pull goes on.
        $latest = $this->client->fetch($baseUrl.'/'.ContentTypes::VERSION_MARKER);
        if (null !== $this->decodeMarker($latest)
            && (null === $this->decodeMarker($markerResult) || $latest->body() !== $markerResult->body())) {
            return $this->fail(['The presence was republished during this refresh; keeping the last good bundle until the next one.']);
        }

        $marker = $this->resolveVersionMarker($markerResult, $contentHash);

        $files[ContentTypes::VERSION_MARKER] = $marker['body'];

        // Change detection keys off the stable content hash, not the version
        // string: when Globetrotters serves no marker the version is
        // synthesized from a timestamp (see resolveVersionMarker) and would
        // differ on every run, reporting a spurious "changed" even for
        // byte-identical content.
        $previousHash = (string) $this->options->state()['content_hash'];
        $previousKeptHash = (string) $this->options->state()['kept_hash'];
        $reason = '';
        $this->poolLog?->clear();
        try {
            $stored = $this->cache->store($files, $marker['version'], $this->clock->now()->getTimestamp(), $served);
        } catch (\Throwable $error) {
            // Keep the backend's own message: a misconfigured or unreachable
            // cache pool is otherwise indistinguishable from one that simply
            // refused the write, and both surface as the same bare failure.
            $stored = false;
            $reason = $error->getMessage();
        }
        if (!$stored) {
            // A pool reports a refused write by logging it and returning
            // false; the bundle pool's logger kept what it said (the path and
            // "Permission denied"), which is the part an operator can act on.
            if ('' === $reason) {
                $reason = (string) $this->poolLog?->last();
            }
            $detail = '' !== $reason ? \sprintf(' (%s)', $reason) : '';

            return $this->fail([\sprintf('Failed to persist refreshed artefacts%s; keeping the last good bundle.', $detail)], $marker['version']);
        }

        $state = [
            'installed_version' => $marker['version'],
            // Written on every successful pull, including when the marker
            // carries no key: a key that has been rotated away upstream must
            // stop being served here rather than linger from an earlier sync.
            // A *failed* pull writes nothing, so the last known key keeps
            // serving alongside the last known good bundle.
            'indexnow_key' => $marker['indexnow_key'],
            // After a successful pull the installed bundle *is* the latest we
            // know of, so keep them in lockstep; they only diverge when a
            // later checkLatest() finds a newer upstream marker.
            'latest_version' => $marker['version'],
            'content_hash' => $contentHash,
            'kept_hash' => $keptHash,
            'last_refresh' => $this->clock->now()->getTimestamp(),
            'last_error' => '',
            // Who pulled, so gt:status can tell a pool the web does not read
            // (another host, another checkout, another user) from a lagging one.
            'pulled_by' => [
                'version' => $marker['version'],
                'at' => $this->clock->now()->getTimestamp(),
            ] + Provenance::describe($this->projectDir, $this->environment),
        ];

        // Only stamped when the content genuinely moved. The generated sitemap
        // reports it as <lastmod>, and a daily refresh that changed nothing
        // must not restamp every URL as fresh. A first pull counts as a change,
        // so an install that has never seen one still gets a date.
        // A kept file refreshed, or dropped on a 404, is a change too.
        $changed = $previousHash !== $contentHash || $previousKeptHash !== $keptHash;
        if ($changed) {
            $state['content_changed_at'] = $this->clock->now()->getTimestamp();
        }

        $this->options->updateState($state);
        $this->failure?->clear();
        $this->reportBreadcrumbOrigin($marker['body'], $files['ai.json'] ?? null);
        $this->reportRouted();

        return new SyncResult(true, $changed, $marker['version'], []);
    }

    /**
     * Forget a cached bundle pulled from another website_url, as
     * gt-wordpress-plugin does for a new destination. Returns whether there
     * was one.
     *
     * Serving already refuses such a bundle ({@see ArtefactCache::holdsForeignBundle()}).
     * This reclaims it and resets the state that described it — installed
     * version, content hash, change date, IndexNow key — so the status command
     * stops reporting it and the next refresh is due at once.
     *
     * Only in a process that is itself connected. A CLI or worker with no
     * website_url is as likely a missing env var as a withdrawn presence, and
     * the web tier already refuses the bundle by its own configuration, so
     * forgetting there saves only cache space while letting a divergent
     * environment take a correctly configured site dark.
     */
    public function forgetForeignBundle(): bool
    {
        if (!$this->options->isConnected() || !$this->cache->holdsForeignBundle()) {
            return false;
        }

        $this->cache->clear();
        $this->options->resetState();

        return true;
    }

    /**
     * Whether refresh_interval has elapsed since the last successful pull.
     *
     * Both scheduled lanes poll more often than the interval and ask this, so
     * a pool emptied by a deploy or cache:clear (which resets last_refresh
     * with the bundle) is refilled on the next poll rather than a full
     * interval later; so is one that lost the bundle but kept its state. Call
     * it after forgetForeignBundle(), which resets last_refresh too.
     */
    public function isDue(): bool
    {
        // Nothing servable (an evicted item, a pool emptied while the state
        // item survived): waiting out the interval would leave the apex dark.
        // Serving the 0.9.3 pool's bundle read-only is a stopgap, not a fill.
        if (!$this->cache->hasAny() || $this->cache->servesLegacy()) {
            return true;
        }

        $lastRefresh = (int) $this->options->state()['last_refresh'];
        if (0 === $lastRefresh) {
            return true;
        }

        return $this->clock->now()->getTimestamp() - $lastRefresh >= $this->options->refreshIntervalSeconds() - self::DUE_SLACK_SECONDS;
    }

    /**
     * Look up the latest version Globetrotters advertises, without pulling.
     *
     * Reads the upstream drift marker when one is served; returns an empty
     * string when it isn't (in which case drift can't be detected ahead of a
     * pull, but every refresh still self-heals it).
     */
    public function checkLatest(): string
    {
        $baseUrl = $this->options->baseUrl();
        if ('' === $baseUrl || !self::isFetchable($baseUrl)) {
            return '';
        }

        return $this->markerVersion($this->client->fetch($baseUrl.'/'.ContentTypes::VERSION_MARKER)) ?? '';
    }

    /**
     * The runtime half of the config tree's https rule, which only sees a
     * placeholder for the documented %env()% binding. The artefacts are
     * published verbatim at the apex (JSON-LD lands in the homepage HTML), so
     * a cleartext pull would let anyone on the path rewrite them. The same
     * rule as the ingest endpoint's.
     */
    public static function isFetchable(string $baseUrl): bool
    {
        return AnalyticsOptions::isHttpsUrl($baseUrl);
    }

    /**
     * The set this pull follows, minus any path the host application routes
     * itself.
     *
     * A readable marker decides: its ``served`` member when usable, the
     * compiled tables when it has none (an older origin, or a rollback). A
     * marker that cannot be read (unreachable, 5xx, oversize, not JSON) says
     * nothing either way, so the pull follows the set it followed last time,
     * which is the compiled tables until a marker has ever carried one.
     * Falling to the compiled tables there would require files a smaller
     * published set no longer has, and abort the whole pull.
     *
     * @param array<string, mixed>|null $marker
     */
    private function servedSet(?array $marker): ServedSet
    {
        $served = null === $marker
            ? $this->cache->served()
            : ServedSet::fromMarker($marker['served'] ?? null) ?? ServedSet::compiled();

        // A compiled path is served whatever the app routes, as it always has
        // been (Router pre-empts a catch-all on purpose). A path only the
        // marker names must not shadow a page of the site. Best effort with no
        // request; Router asks again with the real one.
        return $served->filter(fn (string $path): bool => !$this->isRouted($path));
    }

    /**
     * Whether a path only the marker names is one the host application
     * routes, noting it for {@see self::reportRouted()}.
     */
    private function isRouted(string $path): bool
    {
        if (ServedSet::isCompiledPath($path) || !($this->routes?->claims($path) ?? false)) {
            return false;
        }
        $this->routed[] = $path;

        return true;
    }

    /**
     * Say which files the marker names that this install does not serve
     * because the application routes those paths itself. An app with a
     * catch-all route claims every one, and would otherwise never learn why a
     * file Globetrotters added is missing from its apex.
     */
    private function reportRouted(): void
    {
        if ([] === $this->routed) {
            return;
        }

        $this->logger?->warning('Globetrotters AI presence: not serving {paths}, which the application routes itself (a catch-all route claims every path).', [
            'paths' => implode(', ', array_map(static fn (string $path): string => '/'.$path, array_unique($this->routed))),
        ]);
    }

    /**
     * The files the previous pull cached that ``$served`` does not list,
     * re-fetched, and the set extended with them.
     *
     * Absence from the set is never a removal on its own: a publish can leave
     * a file out while the origin still serves it. Only a 404 drops one. Any
     * other failure keeps the cached copy, as stale-serve does for the whole
     * bundle.
     *
     * @return array{array<string, string>, ServedSet}
     */
    private function keepUnlisted(string $baseUrl, ServedSet $served): array
    {
        $previous = $this->cache->served();
        $listed = $served->files();
        $kept = [];
        $types = [];
        foreach ($previous->files() as $path => $type) {
            if (isset($listed[$path]) || !ServedSet::isServablePath($path)) {
                continue;
            }
            // A route the app has gained since wins over keep-until-404, as it
            // does over a path the marker lists (see servedSet()).
            if ($this->isRouted($path)) {
                continue;
            }
            $cached = $this->cache->get($path);
            if (null === $cached) {
                continue;
            }
            $result = $this->client->fetch($baseUrl.'/'.$path);
            if (404 === $result->status()) {
                continue;
            }
            $fresh = $result->isOk() && \strlen($result->body()) <= FetcherInterface::MAX_BODY_BYTES
                && null === self::unpublishableJson($type, $result->body());
            $kept[$path] = $fresh ? $result->body() : $cached;
            $types[$path] = $type;
        }

        return [$kept, [] === $kept ? $served : $served->withKept($types, $previous->aliases())];
    }

    /**
     * Say why the breadcrumb is off, once per successful pull, when this
     * install is configured for one and no presence origin can be determined
     * from what was just cached. Without it the profile silently degrades to
     * {@see \Globetrotters\AiPresenceBundle\Settings\Profile::FullApex}.
     */
    private function reportBreadcrumbOrigin(string $marker, ?string $aiJson): void
    {
        if (null === $this->logger || !($this->breadcrumb?->isBreadcrumb() ?? false)
            || '' !== Breadcrumb::origin($marker, $aiJson)) {
            return;
        }

        $decoded = json_decode($marker, true);
        $stated = \is_array($decoded) && \array_key_exists('presenceOrigin', $decoded);
        $this->logger->warning('Globetrotters AI presence: the subdomain breadcrumb is off, no presence origin could be determined ({marker}; {aiJson}).', [
            'marker' => $stated ? 'the origin marker\'s presenceOrigin is malformed' : 'the origin marker carries no presenceOrigin',
            'aiJson' => null === $aiJson
                ? 'ai.json is not cached'
                : 'ai.json names no absolute llms.txt or schema.json URL in metadata.relatedFiles',
        ]);
    }

    /**
     * Prefer the marker Globetrotters serves (verbatim body + its version);
     * synthesize one when absent or invalid.
     *
     * ``indexnow_key`` is this environment's IndexNow key when the marker
     * carries one. It rides on the marker rather than being a fetched artefact
     * of its own: a required path that 404s in every keyless environment would
     * fail the whole sync there (see ``run()``), and a bundle *file* would have
     * to be excluded from ``contentHash`` in three byte-matched
     * implementations. The marker is already both synced and outside the hash.
     *
     * @return array{body: string, version: string, indexnow_key: string}
     */
    private function resolveVersionMarker(FetchResult $result, string $contentHash): array
    {
        // Prefer the marker Globetrotters serves verbatim; an unreachable,
        // oversize (transport-truncated), non-JSON or version-less marker
        // yields null and we synthesize instead.
        $decoded = $this->decodeMarker($result);
        if (null !== $decoded) {
            return [
                'body' => $result->body(),
                'version' => (string) $decoded['version'],
                // Untrusted like every other byte from this origin, and the
                // value decides which path the router answers: anything outside
                // IndexNow's own key grammar reads as no key at all.
                'indexnow_key' => IndexNowKey::sanitize($decoded['indexnowKey'] ?? ''),
            ];
        }

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $version = $now->format('Y-m-d-His');
        $body = (string) json_encode([
            'generator' => 'globetrotters-apex-symfony-bundle',
            'destinationSlug' => $this->options->slug(),
            'version' => $version,
            'contentHash' => $contentHash,
            'builtAt' => $now->format('c'),
            'source' => 'synthesized',
        ]);

        return [
            'body' => $body,
            'version' => $version,
            // A synthesized marker is what an origin serving no marker
            // produces, so there is nothing to learn a key from.
            'indexnow_key' => '',
        ];
    }

    /**
     * Extract the version from a fetched version marker.
     */
    private function markerVersion(FetchResult $result): ?string
    {
        $decoded = $this->decodeMarker($result);

        return null === $decoded ? null : (string) $decoded['version'];
    }

    /**
     * Decode a fetched version marker, honouring the same size cap as the
     * required files. Returns null when the marker is unreachable, oversize,
     * not JSON, or carries no version — the single place the marker-parsing
     * contract lives.
     *
     * @return array<string, mixed>|null
     */
    private function decodeMarker(FetchResult $result): ?array
    {
        if (!$result->isOk() || \strlen($result->body()) > FetcherInterface::MAX_BODY_BYTES) {
            return null;
        }

        $decoded = json_decode($result->body(), true);

        return \is_array($decoded) && isset($decoded['version']) ? $decoded : null;
    }

    /**
     * Why a fetched JSON artefact cannot be published, or null when it can.
     *
     * Status and size only prove that *something* answered. A maintenance
     * page, a login wall or a proxy error served with a 200 passes both, and
     * publishing it would replace a working discovery document with HTML. So
     * every JSON artefact has to parse, and to parse as the kind of document it
     * is: an object, or for JSON-LD also a list of node objects.
     *
     * Deliberately no deeper than that. The document schemas are Globetrotters'
     * to evolve, and a field-level check here would start rejecting legitimate
     * publications the day a field moved. Text artefacts (``llms.txt``) are
     * Markdown with no grammar to hold them to, and pass through untouched.
     */
    private static function unpublishableJson(string $type, string $body): ?string
    {
        // Every JSON media type, whatever its case or ``+json`` suffix: a
        // marker can name one the compiled tables never did.
        if (!ServedSet::isJson($type)) {
            return null;
        }
        $isJsonLd = 1 === preg_match('#^application/ld\+json\s*(?:;|$)#i', $type);

        if ('' === trim($body)) {
            return 'empty body where a JSON document was expected';
        }
        try {
            $decoded = json_decode($body, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return 'not valid JSON: '.$error->getMessage();
        }

        if ($decoded instanceof \stdClass) {
            return null;
        }
        if ($isJsonLd && \is_array($decoded) && [] !== $decoded
            && [] === array_filter($decoded, static fn (mixed $node): bool => !$node instanceof \stdClass)) {
            return null;
        }

        return $isJsonLd ? 'not a JSON-LD object or list of node objects' : 'not a JSON object';
    }

    /**
     * Canonical content hash over the required files.
     *
     * Matches the backend ``canonical_hash`` byte-for-byte: sha256 over
     * lexicographically sorted ``path \0 raw-sha256(body) \0`` triples (raw
     * 32-byte inner digests, not hex), excluding the version marker.
     *
     * @param array<string, string> $files Apex-relative path → body
     */
    private function contentHash(array $files): string
    {
        ksort($files, \SORT_STRING);
        $parts = '';
        foreach ($files as $path => $body) {
            $parts .= $path."\0".hash('sha256', $body, true)."\0";
        }

        return hash('sha256', $parts);
    }

    /**
     * @param list<string> $errors
     * @param string       $version the version the pull tried to install, when it got that far
     */
    private function fail(array $errors, string $version = ''): SyncResult
    {
        // In the pool, as before, and outside it: a pool that refused the
        // bundle has most likely refused this write too.
        $this->options->updateState(['last_error' => implode('; ', $errors)]);
        $this->failure?->record(implode('; ', $errors), $version, $this->clock->now()->getTimestamp());

        return new SyncResult(false, false, $this->cache->version(), $errors);
    }

    private function describeFailure(string $path, string $reason): string
    {
        return \sprintf('Failed to fetch /%s (%s).', $path, $reason);
    }
}
