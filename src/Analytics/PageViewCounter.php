<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Analytics;

use Symfony\Component\Clock\ClockInterface;

/**
 * First-party page-view counts per UTC day, path, bucket and referring AI
 * platform, on the local filesystem next to the event buffer.
 *
 * Two kinds of file, one per day:
 *
 * - ``pageviews-<day>.json`` — the **open** day, a map of
 *   ``"bucket\tpath"`` (a view no AI answer referred) or
 *   ``"bucket@platform\tpath"`` (one that {@see AiReferrers} matched) to a
 *   count. The unattributed key is the 0.8.x key, byte for byte, so a day
 *   opened before the upgrade keeps counting into the same rows after it.
 *   Read-modify-written under ``flock(LOCK_EX)`` on every
 *   increment, the same discipline as {@see DroppedCounter}. Concurrent
 *   PHP-FPM workers are the normal case, and an exclusive lock over the file
 *   is what keeps an increment from being lost.
 * - ``pageviews-sealed-<day>.json`` — a **closed** day, a list of records each
 *   carrying a UUID assigned once, when the day is sealed. The backend dedupes
 *   on that id, so a retried flush re-sends the same ids and cannot double
 *   count. Only the flusher touches sealed files, under the flush lock; they
 *   are replaced by atomic rename, so a reader never sees half of one. Each
 *   record also carries ``src``, a fingerprint of the open file it was sealed
 *   from, which makes sealing idempotent across a crash (see sealDay()). It
 *   stays on disk and is never sent.
 *
 * Nothing that identifies a visitor ever reaches this class: no IP, no
 * User-Agent string, no cookie, no referrer. A day, a path, a bucket, a
 * platform slug and a count.
 *
 * Two bounds keep one path from running away with a day (producer contract
 * v8): at most ``pageViewsPerPathPerMinute`` increments per path per minute —
 * the rest are dropped — and no record's count past ``pageViewCount``. Both,
 * like the paths-per-day cap and the retention window, are the synced
 * ``limits`` while fresh ({@see ProducerInputs}), the compiled {@see Limits}
 * otherwise. The rate window lives in the open day's own file (under
 * {@see RATE_KEY}), so it is counted under the lock every increment already
 * takes, shared by every worker, and costs no extra write.
 *
 * Every method degrades instead of throwing. The increment is reached from a
 * request listener, and an unusable directory must cost the page view, never
 * the response.
 */
final class PageViewCounter
{
    /**
     * Distinct paths a day may count; a new path past this goes to
     * {@see PageViewRules::OTHER_PATH}. Bounds the file an increment rewrites,
     * and matches the backend's per-batch record cap. The compiled
     * ``pageViewPathsPerDay``.
     */
    public const MAX_PATHS_PER_DAY = 2000;

    /** The contract's cap on ``pageViews`` records per envelope: the compiled ``pageViewsPerBatch``. */
    public const MAX_RECORDS_PER_BATCH = 2000;

    /**
     * The backend accepts yesterday back to seven days ago (UTC, at arrival)
     * and drops anything older, so an older day is deleted, not sent. The
     * compiled ``pageViewAgeDays``.
     */
    public const RETENTION_DAYS = 7;

    /**
     * Reserved key in an open file holding the per-path rate window:
     * ``{"m": <unix minute>, "p": {"<path>": <views this minute>}}``. No tab,
     * so it never reaches the counts, like {@see GENERATION_KEY}.
     */
    public const RATE_KEY = '#rate';

    private const OPEN_FILE = '/^pageviews-(\d{4}-\d{2}-\d{2})\.json$/';
    private const SEALED_FILE = '/^pageviews-sealed-(\d{4}-\d{2}-\d{2})\.json$/';

    /**
     * Reserved key in an open file holding its generation: a random number
     * written when the file is created and kept for its life. It is what
     * identifies an open file when sealing (see {@see self::fingerprint()}) —
     * Linux reuses a freed inode at once and mtime is to the second, so a
     * late-view file recreated just after sealing can otherwise match the
     * sealed one on inode, mtime and bytes. No count key can collide with
     * it: it has no tab. (Not a NUL-prefixed key: the file is
     * written through an object cast, where PHP reads one as a private property
     * name and json_encode() drops it.).
     */
    public const GENERATION_KEY = '#gen';

    /**
     * How long an increment waits for the day's file: at most ten
     * non-blocking tries 5 ms apart, then the view is dropped.
     */
    private const LOCK_ATTEMPTS = 10;
    private const LOCK_RETRY_MICROSECONDS = 5000;

    /** A temporary file older than this is an orphan of a killed write. */
    private const TEMPORARY_FILE_TTL_SECONDS = 86400;

    private const JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly BufferDirectory $directory,
        private readonly ?ProducerInputs $inputs = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Count one view. False when it could not be stored — including when the
     * day's file stays locked for more than a few milliseconds: dropping one
     * view is better than queueing every PHP-FPM worker behind a slow writer.
     *
     * A platform that is not a slug ({@see PageViewRules::PLATFORM_PATTERN})
     * is counted as ``none``: it would otherwise corrupt the key.
     *
     * Also false, with nothing written, when the path the view lands on (its
     * own, or ``(other)``) already took ``pageViewsPerPathPerMinute`` views
     * this minute.
     */
    public function increment(string $day, string $path, string $bucket, string $platform = PageViewRules::PLATFORM_NONE): bool
    {
        if (!self::isDay($day) || !$this->directory->ensure()) {
            return false;
        }

        $limits = $this->limits();
        $file = $this->directory->path('pageviews-'.$day.'.json');
        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; ++$attempt) {
            // Only read through: the new contents are renamed over the file,
            // so a read-only handle on another user's file still counts.
            $handle = $this->directory->openForLock($file, 'c+');
            if (false === $handle) {
                return false;
            }

            try {
                if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
                    usleep(self::LOCK_RETRY_MICROSECONDS);

                    continue;
                }

                try {
                    // The file this handle holds was replaced (by another
                    // increment's rename) or sealed and unlinked while this
                    // worker waited: go again, on whatever the path names now.
                    $stat = fstat($handle);
                    if (false === $stat || 0 === $stat['nlink']) {
                        continue;
                    }

                    [$counts, $generation, $rate] = self::decodeOpen(self::readAll($handle));
                    $generation ??= random_int(1, \PHP_INT_MAX);
                    $key = self::keyFor($counts, $path, self::prefix($bucket, $platform), $limits->pageViewPathsPerDay());

                    // The rate window is per path landed on, so the (other)
                    // row shares one allowance and the window stays bounded
                    // by the paths-per-day cap.
                    $landed = substr($key, (int) strpos($key, "\t") + 1);
                    $minute = intdiv($this->now(), 60);
                    if ($rate['m'] !== $minute) {
                        $rate = ['m' => $minute, 'p' => []];
                    }
                    $seen = $rate['p'][$landed] ?? 0;
                    if ($seen >= $limits->pageViewsPerPathPerMinute()) {
                        return false;
                    }
                    $rate['p'][$landed] = $seen + 1;
                    $counts[$key] = min(($counts[$key] ?? 0) + 1, $limits->pageViewCount());

                    // Renamed over the file while its lock is still held, so a
                    // write that dies halfway (a full disk, a killed worker)
                    // leaves yesterday's bytes, never a truncated day.
                    return $this->replaceJson($file, (object) ([self::GENERATION_KEY => $generation, self::RATE_KEY => $rate] + $counts));
                } finally {
                    flock($handle, \LOCK_UN);
                }
            } finally {
                fclose($handle);
            }
        }

        return false;
    }

    /**
     * Identify one open file for sealing: its generation
     * ({@see self::GENERATION_KEY}), which a file recreated for the same day (a
     * late view after sealing) never shares with the one sealed before it,
     * whatever the filesystem does with inodes. The same file surviving a crash
     * keeps its generation, so it is recognised as already sealed.
     *
     * @param array<int|string, int> $stat as returned by stat()/fstat()
     */
    public static function fingerprint(array $stat, string $contents): string
    {
        $generation = self::generation($contents);
        if (null !== $generation) {
            return sha1('gen|'.$generation);
        }

        // A file written before generations existed: identified by inode,
        // mtime and bytes, which holds wherever inodes are not reused at once.
        return sha1(($stat['ino'] ?? 0).'|'.($stat['mtime'] ?? 0).'|'.$contents);
    }

    /**
     * The open counts for one day, keyed ``"bucket\tpath"`` or
     * ``"bucket@platform\tpath"``.
     *
     * @return array<string, int>
     */
    public function counts(string $day): array
    {
        if (!self::isDay($day)) {
            return [];
        }

        return self::decodeCounts($this->readShared($this->directory->path('pageviews-'.$day.'.json')));
    }

    /**
     * Turn every open day before $today into sealed records. Returns how many
     * records were sealed.
     *
     * A day is final once it has ended, so each record is identified exactly
     * once, here. Views that arrive for a day after it was sealed (a request
     * that read the clock just before midnight) are sealed on the next run as
     * extra records; the ones already sealed keep their ids.
     */
    public function seal(string $today): int
    {
        if (!self::isDay($today)) {
            return 0;
        }

        $sealed = 0;
        foreach ($this->days(self::OPEN_FILE) as $day) {
            if ($day < $today) {
                $sealed += $this->sealDay($day);
            }
        }

        return $sealed;
    }

    /**
     * Delete open and sealed days the backend would drop on arrival. Returns
     * how many files were removed.
     */
    public function prune(string $today): int
    {
        if (!self::isDay($today)) {
            return 0;
        }

        $cutoff = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))
            ->modify('-'.$this->limits()->pageViewAgeDays().' days')
            ->format('Y-m-d');

        $removed = 0;
        foreach ([self::OPEN_FILE => 'pageviews-', self::SEALED_FILE => 'pageviews-sealed-'] as $pattern => $prefix) {
            foreach ($this->days($pattern) as $day) {
                if ($day < $cutoff && @unlink($this->directory->path($prefix.$day.'.json'))) {
                    ++$removed;
                }
            }
        }

        // A write killed between creating its temporary file and renaming it
        // leaves the file behind. A day is far longer than any write takes.
        foreach (glob($this->directory->path('pageviews-*.tmp')) ?: [] as $temporary) {
            $modified = @filemtime($temporary);
            if (\is_int($modified) && $modified < time() - self::TEMPORARY_FILE_TTL_SECONDS && @unlink($temporary)) {
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Sealed records, oldest day first.
     *
     * @return list<array{id: string, day: string, path: string, bucket: string, platform: string, count: int}>
     */
    public function pending(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $pending = [];
        foreach ($this->days(self::SEALED_FILE) as $day) {
            foreach ($this->sealedRecords($day) as $record) {
                $pending[] = $record;
                if (\count($pending) >= $limit) {
                    return $pending;
                }
            }
        }

        return $pending;
    }

    /**
     * Remove records the ingest endpoint accepted. Returns how many went.
     *
     * @param list<string> $ids
     */
    public function remove(array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        $set = array_flip($ids);
        $removed = 0;
        foreach ($this->days(self::SEALED_FILE) as $day) {
            // The stored form, so the records kept keep their fingerprint.
            $records = $this->storedRecords($day);
            $kept = array_values(array_filter($records, static fn (array $record): bool => !isset($set[$record['id']])));
            $gone = \count($records) - \count($kept);
            if (0 === $gone) {
                continue;
            }

            $path = $this->directory->path('pageviews-sealed-'.$day.'.json');
            if ([] === $kept ? @unlink($path) : $this->replace($path, $kept)) {
                $removed += $gone;
            }
        }

        return $removed;
    }

    /**
     * Whether a flush would have page views to send: a sealed record waiting,
     * or an open day that has ended.
     */
    public function hasReportable(string $today): bool
    {
        if ([] !== $this->days(self::SEALED_FILE)) {
            return true;
        }
        foreach ($this->days(self::OPEN_FILE) as $day) {
            if ($day < $today) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sealed records waiting to be sent, for the status command.
     */
    public function pendingRecords(): int
    {
        $total = 0;
        foreach ($this->days(self::SEALED_FILE) as $day) {
            $total += \count($this->sealedRecords($day));
        }

        return $total;
    }

    /**
     * Views counted on days not yet sealed, for the status command.
     */
    public function openViews(): int
    {
        $total = 0;
        foreach ($this->days(self::OPEN_FILE) as $day) {
            $total += array_sum($this->counts($day));
        }

        return $total;
    }

    private function sealDay(string $day): int
    {
        $openPath = $this->directory->path('pageviews-'.$day.'.json');

        return $this->withExclusiveLock($openPath, function ($handle) use ($day, $openPath): int {
            $contents = self::readAll($handle);
            $stat = fstat($handle);
            $source = self::fingerprint(false === $stat ? [] : $stat, $contents);

            $clip = $this->limits()->pageViewCount();
            $records = [];
            foreach (self::decodeCounts($contents) as $key => $count) {
                [$prefix, $path] = explode("\t", $key, 2);
                [$bucket, $platform] = explode('@', $prefix, 2) + [1 => PageViewRules::PLATFORM_NONE];
                $platform = self::platform($platform);
                $records[] = ['id' => Uuid::v4(), 'day' => $day, 'path' => $path, 'bucket' => $bucket, 'platform' => $platform, 'count' => min($count, $clip), 'src' => $source];
            }

            if ([] !== $records) {
                $existing = $this->storedRecords($day);
                // Idempotence across a crash. If the process died after the
                // rename below but before the unlink, this very file (same
                // inode, mtime and bytes) is back here with its records already
                // sealed — re-sealing it under fresh UUIDs would make the
                // backend, which dedupes on id, count the day twice. So the
                // merge is skipped and only the unlink is finished.
                $alreadySealed = [] !== array_filter($existing, static fn (array $record): bool => ($record['src'] ?? null) === $source);
                if ($alreadySealed) {
                    $records = [];
                } elseif (!$this->replace($this->directory->path('pageviews-sealed-'.$day.'.json'), array_merge($existing, $records))) {
                    // Nothing sealed, nothing lost: the open file stays for the
                    // next run.
                    return 0;
                }
            }

            // Unlinked while the lock is still held, so an increment waiting on
            // it finds the file gone (see increment()) rather than writing into
            // a day that has already been read. A crash before this line is
            // caught by the fingerprint check above on the next run.
            @unlink($openPath);

            return \count($records);
        }) ?? 0;
    }

    /**
     * Sealed records in their wire form: ``src`` is local bookkeeping and is
     * never sent.
     *
     * @return list<array{id: string, day: string, path: string, bucket: string, platform: string, count: int}>
     */
    private function sealedRecords(string $day): array
    {
        return array_map(
            static fn (array $record): array => [
                'id' => $record['id'],
                'day' => $record['day'],
                'path' => $record['path'],
                'bucket' => $record['bucket'],
                'platform' => $record['platform'],
                'count' => $record['count'],
            ],
            $this->storedRecords($day),
        );
    }

    /**
     * Sealed records as stored, with the ``src`` fingerprint when present. A
     * record sealed by 0.8.x has no ``platform`` and reads as ``none``, so a
     * day sealed but not yet sent before the upgrade goes out unchanged.
     *
     * @return list<array{id: string, day: string, path: string, bucket: string, platform: string, count: int, src?: string}>
     */
    private function storedRecords(string $day): array
    {
        $decoded = json_decode($this->readShared($this->directory->path('pageviews-sealed-'.$day.'.json')), true);
        if (!\is_array($decoded)) {
            return [];
        }

        $records = [];
        foreach ($decoded as $record) {
            if (\is_array($record)
                && \is_string($record['id'] ?? null)
                && \is_string($record['path'] ?? null)
                && \is_string($record['bucket'] ?? null)
                && \is_int($record['count'] ?? null)
                && $record['count'] > 0
            ) {
                $stored = [
                    'id' => $record['id'],
                    'day' => $day,
                    'path' => $record['path'],
                    'bucket' => $record['bucket'],
                    'platform' => self::platform($record['platform'] ?? null),
                    'count' => $record['count'],
                ];
                if (\is_string($record['src'] ?? null)) {
                    $stored['src'] = $record['src'];
                }
                $records[] = $stored;
            }
        }

        return $records;
    }

    /**
     * Write a whole file by atomic rename, so a reader sees the old contents
     * or the new, never a truncated one.
     *
     * @param list<array{id: string, day: string, path: string, bucket: string, platform: string, count: int, src?: string}> $records
     */
    private function replace(string $path, array $records): bool
    {
        return $this->replaceJson($path, $records);
    }

    /**
     * Write a whole file by writing a temporary one beside it and renaming it
     * over the original, so a reader sees the old contents or the new, never
     * a truncated one.
     */
    private function replaceJson(string $path, mixed $data): bool
    {
        $json = json_encode($data, self::JSON_FLAGS);

        return \is_string($json) && $this->directory->replace($path, $json);
    }

    /**
     * What goes before the tab: the bucket alone for an unattributed view, as
     * in 0.8.x, or ``bucket@platform``.
     */
    private static function prefix(string $bucket, string $platform): string
    {
        $platform = self::platform($platform);

        return PageViewRules::PLATFORM_NONE === $platform ? $bucket : $bucket.'@'.$platform;
    }

    /**
     * A platform slug ({@see PageViewRules::PLATFORM_PATTERN}), or ``none``.
     * Applied where a platform enters the counter and again where one is read
     * back from disk, so a key or record edited by hand (or left by another
     * build) can never put anything else on the wire.
     */
    private static function platform(mixed $platform): string
    {
        return \is_string($platform) && 1 === preg_match(PageViewRules::PLATFORM_PATTERN, $platform)
            ? $platform
            : PageViewRules::PLATFORM_NONE;
    }

    /**
     * The key an increment lands on: the path's own, or ``(other)`` once the
     * day counts $maxPaths distinct paths and this is a new one. The cap is on paths, not keys, so a counted path keeps its
     * name in a bucket or platform row it had not been seen in, and a path's
     * rows are kept or folded together. A folded row keeps its prefix, so the
     * views under ``(other)`` still say where they came from.
     *
     * @param array<string, int> $counts
     */
    private static function keyFor(array $counts, string $path, string $prefix, int $maxPaths): string
    {
        $key = $prefix."\t".$path;
        if (isset($counts[$key]) || PageViewRules::OTHER_PATH === $path) {
            return $key;
        }

        $paths = [];
        foreach (array_keys($counts) as $existing) {
            $paths[substr($existing, (int) strpos($existing, "\t") + 1)] = true;
        }
        if (isset($paths[$path])) {
            return $key;
        }
        unset($paths[PageViewRules::OTHER_PATH]);

        return \count($paths) >= $maxPaths
            ? $prefix."\t".PageViewRules::OTHER_PATH
            : $key;
    }

    /**
     * Run $work on a file opened read-only and held under an exclusive lock, or
     * return null when it cannot be opened or locked, or was unlinked while
     * this process waited for the lock.
     *
     * @template T
     *
     * @param \Closure(resource): T $work
     *
     * @return T|null
     */
    private function withExclusiveLock(string $path, \Closure $work): mixed
    {
        // Read-only: the work only reads through the handle and replaces or
        // unlinks by path, which needs write access on the directory, not on
        // a file another lane's user may own.
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }

        try {
            if (!flock($handle, \LOCK_EX)) {
                return null;
            }

            try {
                $stat = fstat($handle);
                if (false === $stat || 0 === $stat['nlink']) {
                    return null;
                }

                return $work($handle);
            } finally {
                flock($handle, \LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function readShared(string $path): string
    {
        if (!is_file($path)) {
            return '';
        }
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return '';
        }

        try {
            if (!flock($handle, \LOCK_SH)) {
                return '';
            }

            try {
                return self::readAll($handle);
            } finally {
                flock($handle, \LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Days present on disk for one kind of file, oldest first.
     *
     * @return list<string>
     */
    private function days(string $pattern): array
    {
        $entries = is_dir($this->directory->dir()) ? @scandir($this->directory->dir()) : false;
        if (false === $entries) {
            return [];
        }

        $days = [];
        foreach ($entries as $entry) {
            if (1 === preg_match($pattern, $entry, $match)) {
                $days[] = $match[1];
            }
        }
        sort($days);

        return $days;
    }

    /**
     * @param resource $handle
     */
    private static function readAll($handle): string
    {
        rewind($handle);
        $contents = stream_get_contents($handle);

        return \is_string($contents) ? $contents : '';
    }

    /**
     * The counts only, every key holding a tab. The generation entry has none, so
     * it never reaches counts(), openViews(), the path cap or a sealed record;
     * {@see self::generation()} reads it.
     *
     * @return array<string, int>
     */
    private static function decodeCounts(string $contents): array
    {
        return self::decodeOpen($contents)[0];
    }

    /**
     * The open file's generation, or null when it has none.
     */
    private static function generation(string $contents): ?int
    {
        return self::decodeOpen($contents)[1];
    }

    /**
     * An open file's counts, generation and rate window, from one decode.
     *
     * @return array{0: array<string, int>, 1: int|null, 2: array{m: int|null, p: array<string, int>}}
     */
    private static function decodeOpen(string $contents): array
    {
        $decoded = json_decode($contents, true);
        if (!\is_array($decoded)) {
            return [[], null, ['m' => null, 'p' => []]];
        }

        $counts = [];
        foreach ($decoded as $key => $count) {
            if (\is_string($key) && str_contains($key, "\t") && \is_int($count) && $count > 0) {
                $counts[$key] = $count;
            }
        }
        $generation = $decoded[self::GENERATION_KEY] ?? null;

        $rate = ['m' => null, 'p' => []];
        $stored = $decoded[self::RATE_KEY] ?? null;
        if (\is_array($stored) && \is_int($stored['m'] ?? null) && \is_array($stored['p'] ?? null)) {
            $rate['m'] = $stored['m'];
            foreach ($stored['p'] as $path => $seen) {
                if (\is_string($path) && \is_int($seen)) {
                    $rate['p'][$path] = $seen;
                }
            }
        }

        return [$counts, \is_int($generation) ? $generation : null, $rate];
    }

    private function limits(): Limits
    {
        return $this->inputs?->limits() ?? Limits::compiled();
    }

    private function now(): int
    {
        return null !== $this->clock ? $this->clock->now()->getTimestamp() : time();
    }

    private static function isDay(string $day): bool
    {
        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $day);
    }
}
