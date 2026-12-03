<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Analytics;

/**
 * The lists the capture gates read: which User-Agents are bots, which browse
 * for an AI assistant, which paths are never site pages.
 *
 * Served in the ranges document's ``capture`` member (producer contract v8),
 * so a new marker needs no bundle release, and kept here compiled as the
 * floor: an install without reporting, a stale or missing member, or a bad
 * entry reads these. The gates themselves stay in {@see SiteCapture} and
 * {@see PageViewRules}; only their inputs move. Kept in step with
 * ``gt-wordpress-plugin``.
 *
 * A synced pattern arrives without delimiters and is used only when it fully
 * matches {@see PATTERN_GRAMMAR} — alternation of lower-case literals, each
 * optionally behind a fixed-width negative lookbehind — and compiles. That
 * grammar has no ``~``, so wrapping a pattern in ``~…~i`` cannot be broken out
 * of, and it has no quantifier, so a synced pattern cannot backtrack.
 */
final class CaptureRules
{
    /** The subset of PCRE a synced pattern may use, exactly the contract's. */
    public const PATTERN_GRAMMAR = '/^(?:\(\?<![a-z]+\))?[a-z0-9;-]+(?:\|(?:\(\?<![a-z]+\))?[a-z0-9;-]+)*$/D';

    /** Not in {@see PATTERN_GRAMMAR}, so a valid pattern never contains it. */
    public const DELIMITER = '~';

    public const EXTENSION_PATTERN = '/^[a-z0-9]{1,10}$/D';

    /** Entries kept of each synced list; the rest are ignored. */
    public const MAX_ENTRIES = 128;

    /**
     * Site capture's broad bot marker (contract v3). Matching it, or lacking
     * ``Mozilla/`` altogether, passes the gate.
     */
    public const SITE_BOT_PATTERN = 'bot|crawl|spider|slurp|fetch|compatible;|gpt|claude|perplexity|python|curl|wget|go-http|headlesschrome|phantomjs';

    /**
     * The page-view counter's obvious automated client: never counted.
     * ``bot`` not preceded by ``cu``: CUBOT is a phone maker, and its handsets
     * name themselves in the User-Agent.
     */
    public const PAGE_VIEW_BOT_PATTERN = '(?<!cu)bot|crawl|spider|slurp|fetch|python|curl|wget|go-http|headlesschrome|phantomjs|lighthouse|preview';

    /**
     * A browser that says it is driven by an AI assistant (ChatGPT agent,
     * Comet and similar): counted, in the ``ai_browser`` bucket.
     */
    public const AI_BROWSER_PATTERN = 'chatgpt|oai-|comet|perplexity|claude';

    /**
     * Static asset extensions, never site pages whatever they are served as:
     * the union of what this bundle and the WordPress plugin skipped.
     */
    public const ASSET_EXTENSIONS = [
        'css', 'js', 'mjs', 'map', 'json', 'xml', 'txt', 'csv', 'rss', 'atom',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'mp3', 'mp4', 'webm', 'mov', 'ogg', 'wav', 'm4a',
        'pdf', 'zip', 'gz', 'tgz', 'rar', '7z', 'wasm',
    ];

    /**
     * Path prefixes that are never site pages, exact or followed by ``/``.
     * Symfony's own internals (the profiler, the toolbar) are not synced: see
     * {@see SiteCapture::FRAMEWORK_PREFIXES}.
     */
    public const SKIPPED_PREFIXES = ['/.well-known'];

    private const PATTERN_KEYS = ['siteBotPattern', 'pageViewBotPattern', 'aiBrowserPattern'];

    /**
     * @param array<string, true> $assetExtensions
     * @param list<string>        $skippedPrefixes
     */
    private function __construct(
        private readonly string $siteBotRegex,
        private readonly string $pageViewBotRegex,
        private readonly string $aiBrowserRegex,
        private readonly array $assetExtensions,
        private readonly array $skippedPrefixes,
    ) {
    }

    public static function compiled(): self
    {
        static $compiled = null;

        return $compiled ??= self::fromSynced([]);
    }

    /**
     * The rules a ``capture`` member yields: each valid member replaces its
     * compiled value, anything else keeps it.
     */
    public static function fromSynced(mixed $capture): self
    {
        $synced = self::sanitize($capture);

        return new self(
            self::regex($synced['siteBotPattern'] ?? self::SITE_BOT_PATTERN),
            self::regex($synced['pageViewBotPattern'] ?? self::PAGE_VIEW_BOT_PATTERN),
            self::regex($synced['aiBrowserPattern'] ?? self::AI_BROWSER_PATTERN),
            array_fill_keys($synced['assetExtensions'] ?? self::ASSET_EXTENSIONS, true),
            $synced['skippedPrefixes'] ?? self::SKIPPED_PREFIXES,
        );
    }

    /**
     * The valid members of a ``capture`` member, as they are stored: a
     * pattern that does not fully match {@see PATTERN_GRAMMAR} or does not
     * compile is left out, a list keeps its first {@see MAX_ENTRIES} valid
     * entries, and an unknown key is ignored. A member that is not a list is
     * left out; a list with no valid entry is kept, empty.
     *
     * @return array{siteBotPattern?: string, pageViewBotPattern?: string, aiBrowserPattern?: string, assetExtensions?: list<string>, skippedPrefixes?: list<string>}
     */
    public static function sanitize(mixed $capture): array
    {
        if (!\is_array($capture)) {
            return [];
        }

        $sanitized = [];
        foreach (self::PATTERN_KEYS as $key) {
            if (self::isValidPattern($capture[$key] ?? null)) {
                $sanitized[$key] = $capture[$key];
            }
        }

        $extensions = self::entries($capture['assetExtensions'] ?? null, static fn (string $entry): bool => 1 === preg_match(self::EXTENSION_PATTERN, $entry));
        if (null !== $extensions) {
            $sanitized['assetExtensions'] = $extensions;
        }
        $prefixes = self::entries($capture['skippedPrefixes'] ?? null, static fn (string $entry): bool => str_starts_with($entry, '/'));
        if (null !== $prefixes) {
            $sanitized['skippedPrefixes'] = $prefixes;
        }

        return $sanitized;
    }

    /**
     * Whether a synced pattern may be used: the contract's grammar, exactly,
     * and compiling under the delimiter this class wraps it in.
     *
     * @phpstan-assert-if-true string $pattern
     */
    public static function isValidPattern(mixed $pattern): bool
    {
        return \is_string($pattern)
            && 1 === preg_match(self::PATTERN_GRAMMAR, $pattern)
            && false !== @preg_match(self::regex($pattern), '');
    }

    public function isSiteBot(string $userAgent): bool
    {
        return 1 === preg_match($this->siteBotRegex, $userAgent);
    }

    public function isPageViewBot(string $userAgent): bool
    {
        return 1 === preg_match($this->pageViewBotRegex, $userAgent);
    }

    public function isAiBrowser(string $userAgent): bool
    {
        return 1 === preg_match($this->aiBrowserRegex, $userAgent);
    }

    /**
     * Whether a last path segment's extension (any case) is a static asset's.
     */
    public function isAssetExtension(string $extension): bool
    {
        return isset($this->assetExtensions[strtolower($extension)]);
    }

    /**
     * @return list<string>
     */
    public function skippedPrefixes(): array
    {
        return $this->skippedPrefixes;
    }

    private static function regex(string $pattern): string
    {
        return self::DELIMITER.$pattern.self::DELIMITER.'i';
    }

    /**
     * The first {@see MAX_ENTRIES} entries of a list that pass $valid, or
     * null when it is not a list at all.
     *
     * @param \Closure(string): bool $valid
     *
     * @return list<string>|null
     */
    private static function entries(mixed $list, \Closure $valid): ?array
    {
        if (!\is_array($list) || !array_is_list($list)) {
            return null;
        }

        $kept = [];
        foreach ($list as $entry) {
            if (\is_string($entry) && $valid($entry) && !\in_array($entry, $kept, true)) {
                $kept[] = $entry;
                if (\count($kept) >= self::MAX_ENTRIES) {
                    break;
                }
            }
        }

        return $kept;
    }
}
