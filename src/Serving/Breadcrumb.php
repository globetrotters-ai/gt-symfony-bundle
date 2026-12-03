<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Serving;

/**
 * The breadcrumb markup for the ``subdomain_breadcrumb`` install profile, and
 * the derivation of the one value it needs: the canonical Globetrotters origin.
 *
 * ## Why the origin is derived rather than configured
 *
 * The offloaded artefacts are referenced by absolute URL, so the breadcrumb has
 * to name a host. That host is not stable: it is ``<slug>.globetrotters.ai``
 * until a custom hostname activates and ``ai.<their-domain>`` afterwards, and it
 * flips back on detach. A configured value would keep pointing at the old host
 * after either flip, silently, for as long as nobody noticed — the worst failure
 * mode available, because the stale link still resolves.
 *
 * So it is read from an artefact this bundle already pulls on every refresh, and
 * therefore re-derives itself on the normal refresh cycle with no extra request:
 * ``ai.json``'s ``metadata.relatedFiles[].url``. The backend builds those
 * absolute on ``canonical_origin``, which
 * ``website/services/publishing_service.py`` defines as "the active custom host
 * when one is set, else the slug host" — exactly the value needed here, kept
 * correct by the same code that decides it.
 *
 * The two candidates that do not work, so nobody re-litigates them:
 *
 * - The edge proxy's ``Link: <…>; rel="canonical"`` header is gated to HTML
 *   200s. Every artefact this
 *   bundle fetches is text or JSON, so the header is never present on any of
 *   them, and {@see \Globetrotters\AiPresenceBundle\Client\FetchResult} carries
 *   no headers anyway.
 * - ``ai.json``'s own top-level ``url`` is the *customer's* website, not the
 *   host we publish to. Reading it would point the breadcrumb back at the apex
 *   it is emitted from.
 *
 * Every absolute http(s) link outside the offloaded set votes, and they must
 * all name the same origin: a disagreement yields '' (no breadcrumb) rather
 * than a guess, since a wrong host would be published on the customer's pages.
 * The offloaded files ({@see self::OFFLOADED}) legitimately point at a
 * different host on a minimal-footprint bundle, so they never vote. The
 * backend's rule (conformance vectors, ``presenceOrigin``), and the WordPress
 * plugin's ``Sync\PresenceOrigin``.
 */
final class Breadcrumb
{
    /**
     * Opens the injected head block. Matches the Studio's copy-paste snippet
     * verbatim so a customer who pasted
     * the block by hand ends up with the same markup the bundle would inject.
     *
     * Not the double-injection guard — see {@see self::headGuards()}.
     */
    public const MARKER = '<!-- Globetrotters — AI presence -->';

    /**
     * Bundle files the minimal-footprint profiles hand to the Globetrotters
     * copy by absolute URL, so they may sit on another origin than their
     * siblings and never vote. Mirrors the backend's offload list. An offload
     * list rather than a keep-list: a file nobody classified counts as
     * evidence instead of being quietly ignored.
     */
    private const OFFLOADED = [
        'llms-full.txt',
        'content.md',
        'index.html',
        'ai/index.md',
        'ai/destination.md',
        'schema/url-map.json',
    ];

    private const DEFAULT_ANCHOR_TEXT = 'Our AI presence';

    /**
     * The canonical Globetrotters origin for this bundle: the origin marker's
     * ``presenceOrigin`` when it carries a well-formed one (since 0.14.0),
     * otherwise {@see self::originFrom()} over ai.json, unchanged. The backend
     * renders both from the same publish, so they agree; the marker's is simply
     * stated rather than inferred.
     */
    public static function origin(?string $marker, ?string $aiJson): string
    {
        $stated = self::presenceOriginFrom($marker);

        return '' !== $stated ? $stated : self::originFrom($aiJson);
    }

    /**
     * The marker's ``presenceOrigin``, or '' when it carries none or one that
     * is not exactly ``scheme://host[:port]`` in lower case with an http(s)
     * scheme. A malformed value reads as absent, so ai.json still decides.
     */
    public static function presenceOriginFrom(?string $marker): string
    {
        $decoded = json_decode((string) $marker, true);
        $value = \is_array($decoded) ? ($decoded['presenceOrigin'] ?? null) : null;
        // Dot-separated DNS labels (no empty label, none starting or ending
        // with a hyphen) and a port from 1 to 65535.
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (!\is_string($value)
            || 1 !== preg_match('#^https?://'.$label.'(?:\.'.$label.')*(?::([0-9]{1,5}))?$#D', $value, $match)
            || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))) {
            return '';
        }

        return self::originOf($value) === $value ? $value : '';
    }

    /**
     * The canonical Globetrotters origin (scheme, host and any non-default
     * port), or '' when the cached ai.json cannot supply one — an unparseable
     * body, or the relative links the disk backend emits outside production.
     * Callers treat '' as "emit no breadcrumb": a breadcrumb to nowhere is
     * worse than none.
     */
    public static function originFrom(?string $aiJson): string
    {
        $origin = '';
        foreach (self::relatedFiles($aiJson) as $url) {
            if (\in_array(ltrim(self::pathOf($url), '/'), self::OFFLOADED, true)) {
                continue;
            }
            $candidate = self::originOf($url);
            if ('' === $candidate) {
                continue;
            }
            if ('' === $origin) {
                $origin = $candidate;
            } elseif ($origin !== $candidate) {
                return '';
            }
        }

        return $origin;
    }

    /**
     * Anchor text used when none is configured, mirroring the Studio block:
     * the destination name when ai.json carries one, a generic phrase
     * otherwise. English, because the bundle has no locale to work from — an
     * integrator whose site is not in English sets ``breadcrumb.anchor_text``.
     */
    public static function defaultAnchorText(?string $aiJson): string
    {
        $decoded = json_decode((string) $aiJson, true);
        $name = \is_array($decoded) ? ($decoded['name'] ?? null) : null;
        if (!\is_string($name) || '' === trim($name)) {
            return self::DEFAULT_ANCHOR_TEXT;
        }

        return \sprintf('AI presence for %s', trim($name));
    }

    /**
     * The head half of the breadcrumb: the JSON-LD alternate plus the
     * non-standard agent-discovery relations the published pages already emit
     * server-side.
     *
     * **Two scopes, and only one of them is page-specific.** ``rel="alternate"``
     * points at a JSON-LD document describing *the destination*, so claiming it
     * as an interior page's alternate representation would assert something
     * untrue about that page — it is emitted on the homepage only, via
     * ``$withAlternate``. The three agent-discovery relations name where the
     * *site's* surfaces live, which is equally true from every page, so they are
     * emitted site-wide: an agent that arrives on a deep page is precisely the
     * case that needs a pointer. This mirrors ``Breadcrumbs::inject_head()`` in
     * gt-wordpress-plugin, which gates ``is_front_page()`` around the alternate
     * alone.
     *
     * **Each relation points at the canonical copy of its own file, which is not
     * the same host for all four.** The apex is canonical: where this install
     * serves the file itself — everything in {@see ContentTypes} — the href is
     * root-relative and resolves to the customer's own domain, the copy that
     * carries the index membership and authority. Sending an agent to the
     * subdomain's copy of a file *this very host answers at 200* would promote
     * the mirror over the original.
     *
     * Since 0.7.0 that is all four: ``.well-known/ai-catalog.json`` joined the
     * served set, and was until then the one relation naming the Globetrotters
     * host. A file this install does not serve would still name it, since the
     * Globetrotters copy would be the only one there is.
     *
     * The test is the cache (or {@see ContentTypes::has()} without one) rather
     * than a hardcoded split, so a file added to the served set starts
     * resolving locally on its own. The cache holds exactly the files of the
     * served set it was pulled against, so this is the served set *and* the
     * cache, which is what ``Breadcrumbs::href()`` in gt-wordpress-plugin
     * tests — the two must stay behaviourally aligned.
     *
     * Root-relative, not path-relative: {@see Router} matches the raw request
     * path, so the artefacts answer at the domain root, and a root-relative href
     * stays correct across http/https and www/non-www — and would survive the
     * block being emitted anywhere other than the homepage.
     *
     * **``rel="related"`` names the presence host itself**, root URL, on every
     * page. Since 0.7.0 the discovery relations all resolve to the apex once
     * cached, so without it the profile would no longer point at the subdomain
     * from ``<head>`` at all. Matches ``Breadcrumbs::inject_head()`` in
     * gt-wordpress-plugin.
     *
     * These are pointers, not the discovery signal. A crawler follows the
     * anchor; see {@see self::anchor()}.
     */
    public static function headBlock(string $origin, bool $withAlternate, ?\Closure $isCached = null): string
    {
        if ('' === $origin) {
            return '';
        }

        $links = [self::MARKER];

        // Document-scoped: the JSON-LD describes *the destination*, so
        // advertising it as an interior page's alternate representation would be
        // a claim about that page which is not true. Front page only.
        if ($withAlternate) {
            $links[] = \sprintf(
                '<link rel="alternate" type="application/ld+json" href="%s">',
                self::href('schema.json', $origin, $isCached),
            );
        }

        // Site-scoped: these name where the *site's* agent surfaces live, which
        // is equally true from any page, and an agent that lands on an interior
        // page is exactly the case worth serving.
        $links[] = \sprintf('<link rel="ai-catalog" href="%s">', self::href('.well-known/ai-catalog.json', $origin, $isCached));
        $links[] = \sprintf('<link rel="mcp" href="%s">', self::href('.well-known/mcp.json', $origin, $isCached));
        $links[] = \sprintf('<link rel="agent-card" href="%s">', self::href('.well-known/agent-card.json', $origin, $isCached));

        // The profile's pointer to the presence host itself. Once every file
        // above is cached here, none of them names that host any more, so it
        // gets a relation of its own, on every page (0.8.1).
        $links[] = \sprintf('<link rel="related" href="%s/">', self::escape($origin));

        return implode("\n", $links)."\n";
    }

    /**
     * Where one relation should point: this apex when we serve the file, the
     * Globetrotters host when only it has a copy.
     *
     * "We serve it" is the served set *and* the cache: a bundle cached by an
     * earlier version can lack a file the set has since gained (0.7.0's
     * ``ai-catalog.json``), and {@see Router} answers it only once a refresh
     * has cached it. ``$isCached`` answers that; ``null`` trusts the set alone.
     *
     * @param string                        $path     apex-relative path, no leading slash
     * @param string                        $origin   the derived Globetrotters origin
     * @param (\Closure(string): bool)|null $isCached whether the cache holds a path
     */
    private static function href(string $path, string $origin, ?\Closure $isCached): string
    {
        // A cached file is a served one: the cache holds exactly the files of
        // the set it was pulled against, which since 0.14.0 the origin marker
        // can extend beyond ContentTypes.
        $local = null === $isCached ? ContentTypes::has($path) : $isCached($path);

        return $local ? '/'.$path : self::escape($origin).'/'.$path;
    }

    /**
     * The visible footer anchor, for an integrator to place inside their own
     * layout via ``{{ gt_ai_presence_breadcrumb_link() }}``. **Never injected
     * automatically** — see {@see BreadcrumbInjector} for why.
     *
     * It is the load-bearing half where discovery is concerned: a real
     * ``<a href>`` is what a crawler follows, and the ``<link>`` relations above
     * do not pass authority on their own. But it is visible markup in a design
     * this bundle does not own, so placing it is the integrator's call.
     *
     * Both arguments are escaped: the text is integrator-supplied config and the
     * origin comes from a fetched artefact, and both land in someone's live
     * homepage.
     */
    public static function anchor(string $origin, string $text): string
    {
        $text = trim($text);
        if ('' === $origin || '' === $text) {
            return '';
        }

        return \sprintf('<a href="%s">%s</a>', self::escape($origin), self::escape($text))."\n";
    }

    /**
     * What "this page already carries the head block" looks like.
     *
     * Deliberately a ``<link>`` relation rather than {@see self::MARKER}: the
     * marker is an HTML comment, and stripping comments is what an HTML
     * minifier does by default — so keying the guard on it would fail in
     * exactly the case the guard exists for, and inject a second copy of every
     * relation. ``rel="ai-catalog"`` survives minification and appears nowhere
     * else in this bundle's output.
     *
     * Origin-independent on purpose: after a custom-hostname flip a hand-placed
     * block still names the old host, and a second block for the new one is
     * worse than one stale block, which the next refresh's own injection cannot
     * fix anyway.
     *
     * @return list<string>
     */
    public static function headGuards(): array
    {
        return ['rel="ai-catalog"'];
    }

    /**
     * @return list<string> every relatedFiles URL, in published order
     */
    private static function relatedFiles(?string $aiJson): array
    {
        $decoded = json_decode((string) $aiJson, true);
        if (!\is_array($decoded)) {
            return [];
        }
        $metadata = $decoded['metadata'] ?? null;
        $related = \is_array($metadata) ? ($metadata['relatedFiles'] ?? null) : null;
        if (!\is_array($related)) {
            return [];
        }

        $urls = [];
        foreach ($related as $entry) {
            $url = \is_array($entry) ? ($entry['url'] ?? null) : null;
            if (\is_string($url) && '' !== $url) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    private static function pathOf(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);

        return \is_string($path) ? $path : '';
    }

    /**
     * scheme://host[:port] for an absolute http(s) URL, '' for anything else.
     * The scheme allow-list matters: this value is interpolated into an href,
     * so a ``javascript:`` or ``data:`` URL smuggled through a compromised or
     * misconfigured origin must never reach the customer's markup.
     */
    private static function originOf(string $url): string
    {
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            return '';
        }
        // Scheme and host are case-insensitive (RFC 3986 §3.1, §3.2.2) and
        // parse_url preserves the case it was given, so normalise before
        // comparing. Without this an "HTTPS://" URL fails the allow-list and
        // silently disables the breadcrumb rather than being recognised.
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!\in_array($scheme, ['http', 'https'], true) || '' === $host) {
            return '';
        }
        $port = $parts['port'] ?? null;
        $suffix = \is_int($port) ? ':'.$port : '';

        return $scheme.'://'.$host.$suffix;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
