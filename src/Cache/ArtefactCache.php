<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Cache;

use Globetrotters\AiPresenceBundle\Serving\ServedSet;
use Globetrotters\AiPresenceBundle\Settings\Options;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The pulled artefact bundle, published through a small atomic manifest.
 *
 * Each body lives in its own content-addressed cache item. A refresh writes all
 * bodies first and only then switches the manifest, so readers see either the
 * complete old generation or the complete new one. Keeping bodies separate
 * avoids deserializing the whole (potentially multi-megabyte) bundle for every
 * artefact request and avoids exceeding a cache backend's per-item limit merely
 * because otherwise-independent bodies were combined.
 *
 * The manifest records the website_url its bundle was pulled from, and only an
 * install configured with that same URL reads it. The configuration changes
 * with a deploy while the cache pool may outlive it, so this is what stops a
 * cleared or repointed install from serving the previous source's presence.
 *
 * Legacy v1 single-item bundles remain readable and are migrated on the next
 * successful refresh.
 *
 * While this pool holds no manifest at all, a {@see LegacyPool} (the 0.9.3
 * default pool) is read instead, read-only, and only for a bundle this install
 * may serve. The first store here ends it.
 */
final class ArtefactCache implements ResetInterface
{
    public const ITEM = 'globetrotters_ai_presence.artefacts';

    private const FORMAT = 2;
    private const FILE_ITEM_PREFIX = 'globetrotters_ai_presence.file.';

    private readonly string $source;

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    /** @var array<string, string|null> */
    private array $fileMemo = [];

    /** Whether the memoized manifest was read from the legacy pool. */
    private bool $fromLegacy = false;

    private ?ServedSet $served = null;

    /**
     * @param string $source this install's configured website_url: the only
     *                       source whose bundle it serves, and the one it stamps
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        string $source,
        private readonly ?LegacyPool $legacy = null,
    ) {
        $this->source = Options::normalizeUrl($source);
    }

    public function get(string $path): ?string
    {
        if (\array_key_exists($path, $this->fileMemo)) {
            return $this->fileMemo[$path];
        }

        $manifest = $this->manifest();
        if ($this->isCurrentFormat($manifest)) {
            $fileItems = $manifest['file_items'];
            \assert(\is_array($fileItems));
            $key = $fileItems[$path] ?? null;
            if (!\is_string($key) || '' === $key) {
                return $this->fileMemo[$path] = null;
            }

            if ($this->fromLegacy) {
                $body = $this->legacy?->value($key);
            } else {
                $item = $this->pool->getItem($key);
                $body = $item->isHit() ? $item->get() : null;
            }

            return $this->fileMemo[$path] = \is_string($body) ? $body : null;
        }

        // v1 stored the bodies directly under `files` in the manifest item.
        $files = $manifest['files'] ?? null;
        if (!\is_array($files) || !\array_key_exists($path, $files)) {
            return $this->fileMemo[$path] = null;
        }

        return $this->fileMemo[$path] = (string) $files[$path];
    }

    /**
     * @return array<string, string>
     */
    public function files(): array
    {
        $manifest = $this->manifest();
        $paths = $this->isCurrentFormat($manifest)
            ? array_keys($manifest['file_items'])
            : array_keys(\is_array($manifest['files'] ?? null) ? $manifest['files'] : []);

        $files = [];
        foreach ($paths as $path) {
            if (!\is_string($path)) {
                continue;
            }
            $body = $this->get($path);
            if (null !== $body) {
                $files[$path] = $body;
            }
        }

        return $files;
    }

    /**
     * The served set the cached bundle was pulled against: the one the refresh
     * stored with it, or the compiled tables for a bundle stored without one
     * (before 0.14.0) and for no bundle at all.
     */
    public function served(): ServedSet
    {
        return $this->served ??= ServedSet::fromMarker($this->manifest()['served'] ?? null) ?? ServedSet::compiled();
    }

    public function version(): string
    {
        return (string) ($this->manifest()['version'] ?? '');
    }

    public function hasAny(): bool
    {
        $manifest = $this->manifest();
        $paths = $this->isCurrentFormat($manifest)
            ? array_keys($manifest['file_items'])
            : array_keys(\is_array($manifest['files'] ?? null) ? $manifest['files'] : []);

        foreach ($paths as $path) {
            if (\is_string($path) && null !== $this->get($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the bundle being served is the legacy pool's: this pool is still
     * empty, so a refresh is due whatever the interval says.
     */
    public function servesLegacy(): bool
    {
        $this->storedManifest();

        return $this->fromLegacy;
    }

    /**
     * Whether a bundle is cached that this install must not serve: one pulled
     * from another website_url, or any bundle once none is configured.
     *
     * Serving never reads it — every read goes through {@see manifest()} — so
     * this only tells the refresh there is something to forget.
     */
    public function holdsForeignBundle(): bool
    {
        $manifest = $this->storedManifest();

        return [] !== $manifest && !$this->isServable($manifest);
    }

    /**
     * Persist and atomically publish a complete bundle, stamped with this
     * install's source.
     *
     * Returns false without changing the published manifest or the process memo
     * when any cache write reports failure.
     *
     * @param array<string, string> $files
     * @param ServedSet|null        $served the set the files were pulled against; null stores none, which reads as the compiled tables
     */
    public function store(array $files, string $version, int $storedAt, ?ServedSet $served = null): bool
    {
        // A legacy manifest names items in the legacy pool, which this one
        // neither holds nor cleans up.
        $oldManifest = $this->servesLegacy() ? [] : $this->storedManifest();
        $oldCurrentItems = $this->fileItemKeys($oldManifest['file_items'] ?? null);
        $oldPreviousItems = $this->stringList($oldManifest['previous_file_items'] ?? null);

        // Every generation that stays published if this call aborts. A body
        // whose content did not change is addressed by the same key in both, so
        // rolling back must never delete one of these.
        $published = array_merge($oldCurrentItems, $oldPreviousItems);

        $fileItems = [];
        $written = [];
        foreach ($files as $path => $body) {
            $key = self::fileItemKey($path, $body);
            $item = $this->pool->getItem($key);
            $item->set($body);
            if (!$this->pool->save($item)) {
                $this->discardOrphans($written, $published);

                return false;
            }
            $written[] = $key;
            $fileItems[$path] = $key;
        }

        $manifest = [
            'format' => self::FORMAT,
            'file_items' => $fileItems,
            // Keep one previous generation so a reader that loaded the old
            // manifest just before publication can still resolve every body.
            'previous_file_items' => array_values(array_unique($oldCurrentItems)),
            'version' => $version,
            'stored_at' => $storedAt,
            'source' => $this->source,
        ];
        if (null !== $served) {
            $manifest['served'] = $served->toArray();
        }
        $item = $this->pool->getItem(self::ITEM);
        $item->set($manifest);
        if (!$this->pool->save($item)) {
            $this->discardOrphans($written, $published);

            return false;
        }

        $this->manifest = $manifest;
        $this->fromLegacy = false;
        $this->fileMemo = $this->isServable($manifest) ? $files : [];
        $this->served = null;

        // Items older than the retained previous generation are no longer
        // reachable. Cleanup is best-effort and cannot undo a published bundle.
        $keep = array_flip(array_merge(array_values($fileItems), $oldCurrentItems));
        $stale = array_values(array_filter(
            $oldPreviousItems,
            static fn (string $key): bool => !isset($keep[$key]),
        ));
        if ([] !== $stale) {
            try {
                $this->pool->deleteItems($stale);
            } catch (\Throwable) {
                // Publication already succeeded; eventual cache eviction can
                // reclaim an orphan if this backend cannot delete it now.
            }
        }

        return true;
    }

    /**
     * Remove the published bundle, whichever source it came from.
     */
    public function clear(): void
    {
        // Never written: the legacy pool is read-only from here.
        $manifest = $this->servesLegacy() ? [] : $this->storedManifest();
        $keys = array_values(array_unique(array_merge(
            $this->fileItemKeys($manifest['file_items'] ?? null),
            $this->stringList($manifest['previous_file_items'] ?? null),
        )));

        // Unconditional: a pool that reports a failed manifest delete must not
        // leave the bodies behind as unreachable garbage, nor leave this
        // process serving a bundle the caller asked to remove.
        try {
            $this->pool->deleteItem(self::ITEM);
            if ([] !== $keys) {
                $this->pool->deleteItems($keys);
            }
        } catch (\Throwable) {
            // Best-effort, as in store(): a backend that cannot delete right
            // now must still not leave this process serving the bundle.
        }
        $this->reset();
    }

    public function reset(): void
    {
        $this->manifest = null;
        $this->fileMemo = [];
        $this->fromLegacy = false;
        $this->served = null;
    }

    /**
     * The published manifest, or [] when it is not this install's to serve.
     *
     * The one gate every read passes through, so no reader can serve a bundle
     * from a source the site no longer points at. Stale-serve keeps the last
     * good bundle when the *same* source fails; one from another source is not
     * a fallback — it publishes a presence the customer withdrew, or another
     * destination's. Read-only, because serving needs no write access: dropping
     * it is the refresh's job
     * ({@see \Globetrotters\AiPresenceBundle\Sync\ArtefactSync::forgetForeignBundle()}).
     *
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $manifest = $this->storedManifest();

        return $this->isServable($manifest) ? $manifest : [];
    }

    /**
     * The manifest as stored, whichever source it belongs to — for the writes
     * that must clean up after it.
     *
     * @return array<string, mixed>
     */
    private function storedManifest(): array
    {
        if (null === $this->manifest) {
            $item = $this->pool->getItem(self::ITEM);
            $hit = $item->isHit();
            $stored = $hit ? $item->get() : [];
            $this->manifest = \is_array($stored) ? $stored : [];

            // Only a bundle this install would serve: one from another
            // source is not worth reading, and never worth forgetting.
            if (!$hit && null !== $this->legacy) {
                $legacy = $this->legacy->value(self::ITEM);
                if (\is_array($legacy) && [] !== $legacy && $this->isServable($legacy)) {
                    $this->manifest = $legacy;
                    $this->fromLegacy = true;
                }
            }
        }

        return $this->manifest;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function isServable(array $manifest): bool
    {
        if ('' === $this->source) {
            return false;
        }

        // A manifest written before the source was recorded (0.4.0 and
        // earlier) cannot say where it came from. Serving it keeps an upgrade
        // from taking every install dark until its next refresh stamps it.
        return !\array_key_exists('source', $manifest) || $this->source === $manifest['source'];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function isCurrentFormat(array $manifest): bool
    {
        return self::FORMAT === ($manifest['format'] ?? null)
            && \is_array($manifest['file_items'] ?? null);
    }

    /**
     * @return list<string>
     */
    private function fileItemKeys(mixed $value): array
    {
        return \is_array($value) ? $this->stringList(array_values($value)) : [];
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $key): bool => \is_string($key) && '' !== $key));
    }

    /**
     * Drop bodies written for a publication that never happened.
     *
     * @param list<string> $written   keys this aborted call created
     * @param list<string> $published keys the still-published generations need
     */
    private function discardOrphans(array $written, array $published): void
    {
        $keep = array_flip($published);
        $orphans = array_values(array_filter(
            $written,
            static fn (string $key): bool => !isset($keep[$key]),
        ));
        if ([] === $orphans) {
            return;
        }

        try {
            $this->pool->deleteItems($orphans);
        } catch (\Throwable) {
            // Best-effort: the published bundle is intact either way.
        }
    }

    private static function fileItemKey(string $path, string $body): string
    {
        // Truncated to keep the whole key inside the 64 characters every PSR-6
        // pool is required to support (31-character prefix + 32 hex digits).
        // 128 bits is ample for addressing a handful of artefact bodies.
        return self::FILE_ITEM_PREFIX.substr(hash('sha256', $path."\0".$body), 0, 32);
    }
}
