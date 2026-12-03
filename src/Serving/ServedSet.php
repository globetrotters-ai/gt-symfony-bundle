<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Serving;

/**
 * What this install serves: the files and their Content-Types, the aliases, the
 * homepage ``Link`` relations and the API catalog relations.
 *
 * Since 0.14.0 the origin version marker carries these tables as ``served``
 * (schema version 1), so a file the Globetrotters backend adds needs no bundle
 * release. {@see self::compiled()} is the floor: the tables this bundle ships
 * with, used whenever the marker carries no usable ``served`` member (an older
 * or synthesized marker, an unknown schema version, a malformed member).
 *
 * The refresh stores the set it pulled against in the cache manifest, in the
 * marker's own shape, and every reader takes it from there
 * ({@see \Globetrotters\AiPresenceBundle\Cache\ArtefactCache::served()}), so the
 * router, the sitemap, the ``Link`` header and the API catalog always describe
 * the bundle actually cached.
 *
 * Paths are apex-relative, without a leading slash. The version marker is never
 * one of the files: it is fetched, synthesized and served on its own terms.
 */
final class ServedSet
{
    public const SCHEMA_VERSION = 1;

    /**
     * One or more ``/``-separated segments of ``[A-Za-z0-9._-]``. ``.`` and
     * ``..`` segments are refused separately.
     */
    private const PATH_PATTERN = '#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D';

    /**
     * ``type/subtype`` with optional ``; param=value`` parameters (RFC 9110
     * tokens, a quoted value without quotes, backslashes or control
     * characters inside). Only spaces and tabs around ``;``: the value becomes
     * a response header, so a CR or LF must never pass.
     */
    private const CONTENT_TYPE_PATTERN = '#^[A-Za-z0-9!\#$&^_.+-]+/[A-Za-z0-9!\#$&^_.+-]+(?:[ \t]*;[ \t]*[A-Za-z0-9!\#$&^_.+-]+=(?:[A-Za-z0-9!\#$&^_.+-]+|"[^"\\\\\x00-\x1F\x7F]*"))*$#D';

    /**
     * Paths this bundle answers itself, or a Symfony application owns, which no
     * marker may claim: the generated documents, the page-view endpoint and
     * robots.txt (decorated, never replaced), and Symfony's underscore routes
     * (``_profiler``, ``_wdt``, ``_fragment``, ``_error``), refused below by
     * their leading underscore.
     */
    private const RESERVED = [
        ContentTypes::VERSION_MARKER,
        ApiCatalog::PATH,
        Sitemap::PATH,
        'robots.txt',
        // The site's own files at the root, some of which vouch for the
        // domain (ads.txt names who may sell its inventory). Served by the
        // web server when the site has them, so the bundle only ever sees the
        // request when it has not: a marker must not supply one then.
        'sitemap.xml',
        'sitemap_index.xml',
        'favicon.ico',
        '.htaccess',
        'ads.txt',
        'app-ads.txt',
        'security.txt',
        'keybase.txt',
        'bingsiteauth.xml',
        // Files that vouch for the domain to a third party: app links, sign-in,
        // identity, mail policy, federation. Serving one from a marker would
        // let whoever controls website_url speak for the customer's domain.
        '.well-known/apple-app-site-association',
        '.well-known/apple-developer-merchantid-domain-association',
        '.well-known/assetlinks.json',
        '.well-known/change-password',
        '.well-known/did.json',
        '.well-known/did-configuration.json',
        '.well-known/gpc.json',
        '.well-known/host-meta',
        '.well-known/host-meta.json',
        '.well-known/keybase.txt',
        '.well-known/microsoft-identity-association.json',
        '.well-known/mta-sts.txt',
        '.well-known/nodeinfo',
        '.well-known/oauth-authorization-server',
        '.well-known/oauth-protected-resource',
        '.well-known/openid-configuration',
        '.well-known/openid-federation',
        '.well-known/passkey-endpoints',
        '.well-known/security.txt',
        '.well-known/webauthn',
        '.well-known/webfinger',
    ];

    /**
     * Directories of the same kind: certificate validation (ACME, PKI),
     * Matrix delegation, OpenPGP keys, and the bundle's own endpoints.
     */
    private const RESERVED_PREFIXES = [
        '.well-known/acme-challenge/',
        '.well-known/pki-validation/',
        '.well-known/matrix/',
        '.well-known/openpgpkey/',
        '.well-known/globetrotters/',
    ];

    /**
     * The only media types a marker may name, besides ``application/*+json``.
     * ``website_url`` is untrusted input and these files are served from the
     * customer's own origin, where HTML, XML, SVG or script would run.
     */
    private const INERT_TYPES = ['text/plain', 'text/markdown', 'application/json'];

    /**
     * A member with more entries than this makes the whole ``served`` member
     * ignored.
     */
    public const MAX_ENTRIES = 64;

    /**
     * @param array<string, string>               $files       path → Content-Type, served order
     * @param array<string, string>               $aliases     alias → served path
     * @param list<array{string, string}>         $linkRels    [path, rel], header order
     * @param list<array{string, string, string}> $catalogRels [path, rel, type], catalog order
     */
    private function __construct(
        private readonly array $files,
        private readonly array $aliases,
        private readonly array $linkRels,
        private readonly array $catalogRels,
    ) {
    }

    /**
     * The tables compiled into this bundle.
     */
    public static function compiled(): self
    {
        static $compiled = null;
        if (null === $compiled) {
            $files = [];
            foreach (ContentTypes::paths() as $path) {
                if (ContentTypes::VERSION_MARKER !== $path) {
                    $files[$path] = (string) ContentTypes::forPath($path);
                }
            }
            $linkRels = [];
            foreach (LinkHeader::RELS as $path => $rel) {
                $linkRels[] = [$path, $rel];
            }
            $catalogRels = [];
            foreach (ApiCatalog::RELS as $path => [$rel, $type]) {
                $catalogRels[] = [$path, $rel, $type];
            }
            $compiled = new self($files, ContentTypes::aliases(), $linkRels, $catalogRels);
        }

        return $compiled;
    }

    /**
     * Parse a marker's ``served`` member, or null when it is unusable as a whole
     * and the caller keeps {@see self::compiled()}.
     *
     * Unusable: not an object, a ``schemaVersion`` other than 1, a member
     * missing or of the wrong kind, a member over {@see self::MAX_ENTRIES}
     * entries, or no file left to serve. An entry whose path or Content-Type
     * is malformed, whose media type is not inert, or whose path is reserved,
     * is dropped
     * and the rest kept; so is an alias whose target is not a served file.
     */
    public static function fromMarker(mixed $served): ?self
    {
        return self::parse($served, true);
    }

    /**
     * Read back a set the refresh stored in the cache manifest.
     *
     * The same rules as {@see self::fromMarker()} except the entry cap: the
     * stored set is the marker's plus the files kept until a 404
     * ({@see self::withKept()}), which can legitimately run past it. Every
     * entry was validated on the way in and is validated again here.
     */
    public static function fromStored(mixed $served): ?self
    {
        return self::parse($served, false);
    }

    private static function parse(mixed $served, bool $capped): ?self
    {
        if (!\is_array($served) || self::SCHEMA_VERSION !== ($served['schemaVersion'] ?? null)) {
            return null;
        }
        $files = $served['files'] ?? null;
        $aliases = $served['aliases'] ?? null;
        $linkRels = $served['linkRels'] ?? null;
        $catalogRels = $served['catalogRels'] ?? null;
        if (!\is_array($files) || !\is_array($aliases) || !self::isListOf($linkRels, ['path', 'rel'])
            || !self::isListOf($catalogRels, ['path', 'rel', 'type'])) {
            return null;
        }
        foreach ($capped ? [$files, $aliases, $linkRels, $catalogRels] : [] as $member) {
            if (\count($member) > self::MAX_ENTRIES) {
                return null;
            }
        }
        // json_decode() reads an empty object as []: a list is fine only empty.
        if ((array_is_list($files) && [] !== $files) || (array_is_list($aliases) && [] !== $aliases)) {
            return null;
        }

        $keptFiles = [];
        foreach ($files as $path => $type) {
            if (\is_string($path) && \is_string($type) && self::isServablePath($path) && self::isContentType($type)) {
                $keptFiles[$path] = $type;
            }
        }
        if ([] === $keptFiles) {
            return null;
        }

        $keptAliases = [];
        foreach ($aliases as $alias => $target) {
            if (\is_string($alias) && \is_string($target) && isset($keptFiles[$target])
                && self::isServablePath(str_ends_with($alias, '/') ? substr($alias, 0, -1) : $alias)
                && !isset($keptFiles[$alias])) {
                $keptAliases[$alias] = $target;
            }
        }

        $keptLinkRels = [];
        foreach ($linkRels as $entry) {
            \assert(\is_array($entry));
            [$path, $rel] = [$entry['path'], $entry['rel']];
            \assert(\is_string($path) && \is_string($rel));
            // A file this install could serve, or the API catalog it renders:
            // never the marker or another reserved path.
            if ((ApiCatalog::PATH === $path || self::isServablePath($path)) && self::isToken($rel)) {
                $keptLinkRels[] = [$path, $rel];
            }
        }

        $keptCatalogRels = [];
        foreach ($catalogRels as $entry) {
            \assert(\is_array($entry));
            [$path, $rel, $type] = [$entry['path'], $entry['rel'], $entry['type']];
            \assert(\is_string($path) && \is_string($rel) && \is_string($type));
            // ``anchor`` and ``item`` are the linkset entry's own keys
            // (ApiCatalog): a relation of that name would clobber them.
            if (self::isServablePath($path) && self::isToken($rel) && 'anchor' !== $rel && 'item' !== $rel
                && self::isContentType($type)) {
                $keptCatalogRels[] = [$path, $rel, $type];
            }
        }

        return new self($keptFiles, $keptAliases, $keptLinkRels, $keptCatalogRels);
    }

    /**
     * The same set with every file and alias ``$keep`` accepts.
     *
     * @param \Closure(string): bool $keep
     */
    public function filter(\Closure $keep): self
    {
        $files = array_filter($this->files, $keep, \ARRAY_FILTER_USE_KEY);
        $aliases = array_filter(
            $this->aliases,
            static fn (string $target, string $alias): bool => isset($files[$target]) && $keep($alias),
            \ARRAY_FILTER_USE_BOTH,
        );

        return new self($files, $aliases, $this->linkRels, $this->catalogRels);
    }

    /**
     * This set plus files (and the aliases that name them) it does not list,
     * appended after its own in their order: a cached file the new set left out
     * keeps serving until the origin answers 404 for it.
     *
     * @param array<string, string> $files   path → Content-Type
     * @param array<string, string> $aliases alias → served path
     */
    public function withKept(array $files, array $aliases): self
    {
        $merged = $this->files + $files;
        $mergedAliases = $this->aliases;
        foreach ($aliases as $alias => $target) {
            if (isset($files[$target]) && !isset($mergedAliases[$alias]) && !isset($merged[$alias])) {
                $mergedAliases[$alias] = $target;
            }
        }

        return new self($merged, $mergedAliases, $this->linkRels, $this->catalogRels);
    }

    /**
     * The served files, path → Content-Type, in served order. Never the marker.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->files);
    }

    /**
     * @return array<string, string> alias → served path
     */
    public function aliases(): array
    {
        return $this->aliases;
    }

    /**
     * @return list<array{string, string}> [path, rel], in header order
     */
    public function linkRels(): array
    {
        return $this->linkRels;
    }

    /**
     * @return list<array{string, string, string}> [path, rel, type], in catalog order
     */
    public function catalogRels(): array
    {
        return $this->catalogRels;
    }

    /**
     * The Content-Type a path is served with, the marker included, or null when
     * it is not served.
     */
    public function contentType(string $path): ?string
    {
        if (ContentTypes::VERSION_MARKER === $path) {
            return ContentTypes::forPath($path);
        }

        return $this->files[$path] ?? null;
    }

    /**
     * Whether a path is a file or alias of the compiled tables, or the version
     * marker, which is
     * served whatever the host application routes, as it always has been.
     */
    public static function isCompiledPath(string $path): bool
    {
        $compiled = self::compiled();

        return ContentTypes::VERSION_MARKER === $path || isset($compiled->files[$path]) || isset($compiled->aliases[$path]);
    }

    /**
     * The served path an alias answers with, or the path itself.
     */
    public function resolve(string $path): string
    {
        return $this->aliases[$path] ?? $path;
    }

    /**
     * The set in the marker's own shape, for the cache manifest.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'files' => $this->files,
            'aliases' => $this->aliases,
            'linkRels' => array_map(static fn (array $r): array => ['path' => $r[0], 'rel' => $r[1]], $this->linkRels),
            'catalogRels' => array_map(static fn (array $r): array => ['path' => $r[0], 'rel' => $r[1], 'type' => $r[2]], $this->catalogRels),
        ];
    }

    /**
     * A path a marker may name as a served file: well-formed, and not one this
     * bundle or a Symfony application answers itself.
     */
    public static function isServablePath(string $path): bool
    {
        // Case-insensitively: a web server on a case-insensitive filesystem,
        // or a client, may not tell Security.txt from security.txt.
        $lower = strtolower($path);
        if (!self::isPath($path) || \in_array($lower, self::RESERVED, true) || str_starts_with($path, '_')) {
            return false;
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A well-formed Content-Type of an inert media type: ``text/plain``,
     * ``text/markdown``, ``application/json`` or ``application/*+json``, with
     * any parameters.
     */
    public static function isContentType(string $type): bool
    {
        if (1 !== preg_match(self::CONTENT_TYPE_PATTERN, $type)) {
            return false;
        }
        $essence = self::essence($type);

        return \in_array($essence, self::INERT_TYPES, true) || self::isJson($type);
    }

    /**
     * Whether a Content-Type names a JSON document: ``application/json`` or
     * ``application/*+json``, in any case. Such a body must parse before it
     * is cached.
     */
    public static function isJson(string $type): bool
    {
        $essence = self::essence($type);

        return 'application/json' === $essence || 1 === preg_match('#^application/[^/]+\+json$#D', $essence);
    }

    /**
     * The lower-cased ``type/subtype``: media types are case-insensitive
     * (RFC 9110 §8.3.1).
     */
    private static function essence(string $type): string
    {
        return strtolower(trim(explode(';', $type, 2)[0]));
    }

    private static function isPath(string $path): bool
    {
        if (1 !== preg_match(self::PATH_PATTERN, $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ('.' === $segment || '..' === $segment) {
                return false;
            }
        }

        return true;
    }

    private static function isToken(string $value): bool
    {
        return 1 === preg_match('#^[A-Za-z0-9!\#$&^_.+-]+$#D', $value);
    }

    /**
     * @param list<string> $keys
     */
    private static function isListOf(mixed $value, array $keys): bool
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $entry) {
            if (!\is_array($entry)) {
                return false;
            }
            foreach ($keys as $key) {
                if (!\is_string($entry[$key] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }
}
