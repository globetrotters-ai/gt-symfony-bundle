<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Analytics;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The ``capture`` and ``limits`` members of the ranges document (producer
 * contract v8), synced so the lists and numbers the gates read cannot drift
 * from the backend's, or from the WordPress plugin's.
 *
 * Written by the daily ranges fetch ({@see VendorRanges::refresh()}): a
 * ``200`` replaces it, a ``304`` re-stamps it, anything else keeps it. Stored
 * in its own small file, ``producer-inputs.json`` in ``reporting.buffer_dir``,
 * because the page-view beacon and site capture read it on the request path
 * and must never decode the range list. It depends on the directory and the
 * clock alone.
 *
 * A member is used only while the file was fetched at most
 * {@see STALE_AFTER_SECONDS} ago (the boundary the other synced lists use); otherwise, and on an install that does not
 * report, {@see CaptureRules::compiled()} and {@see Limits::compiled()} apply.
 * Both are validated when stored and again when read, so a hand-edited file
 * cannot put a bad pattern in front of preg_match().
 */
final class ProducerInputs implements ResetInterface
{
    public const FILE = 'producer-inputs.json';

    /** The vendor ranges' rule: two weeks without a confirmed fetch. */
    public const STALE_AFTER_SECONDS = 14 * 86400;

    /**
     * Read once per process, or per request in a long-running one
     * (kernel.reset). False: read, and nothing usable was there.
     *
     * @var array{version: string, fetched_at: int, capture: array<string, mixed>, limits: array<string, int>}|false|null
     */
    private array|false|null $loaded = null;

    private ?CaptureRules $capture = null;

    private ?Limits $limits = null;

    public function __construct(
        private readonly BufferDirectory $directory,
        private readonly ClockInterface $clock,
    ) {
    }

    public function reset(): void
    {
        $this->loaded = null;
        $this->capture = null;
        $this->limits = null;
    }

    /**
     * The capture rules in force: the synced member while fresh, else the
     * compiled ones.
     */
    public function capture(): CaptureRules
    {
        $stored = $this->fresh();
        if (null === $stored) {
            return CaptureRules::compiled();
        }

        return $this->capture ??= CaptureRules::fromSynced($stored['capture']);
    }

    /**
     * The limits in force: the synced member while fresh, else the compiled
     * ones.
     */
    public function limits(): Limits
    {
        $stored = $this->fresh();
        if (null === $stored) {
            return Limits::compiled();
        }

        return $this->limits ??= Limits::fromSynced($stored['limits']);
    }

    /**
     * Replace the stored members with a freshly fetched document's, stamped
     * now. A document without them stores none, so the compiled values apply.
     * False when it could not be written; the previous file is then left as
     * it was.
     */
    public function store(string $version, mixed $capture, mixed $limits): bool
    {
        return $this->write([
            'version' => $version,
            'fetched_at' => $this->now(),
            'capture' => CaptureRules::sanitize($capture),
            'limits' => Limits::sanitize($limits),
        ]);
    }

    /**
     * Confirm the stored members as fresh (the ranges document answered
     * ``304``). False when none are stored or they could not be written.
     */
    public function restamp(): bool
    {
        $stored = $this->stored();
        if (null === $stored) {
            return false;
        }
        $stored['fetched_at'] = $this->now();

        return $this->write($stored);
    }

    /**
     * The ranges document version the stored members came from.
     */
    public function version(): ?string
    {
        return $this->stored()['version'] ?? null;
    }

    public function fetchedAt(): ?int
    {
        return $this->stored()['fetched_at'] ?? null;
    }

    public function isStale(): bool
    {
        return null === $this->fresh();
    }

    /**
     * @return array{version: string, fetched_at: int, capture: array<string, mixed>, limits: array<string, int>}|null
     */
    private function fresh(): ?array
    {
        $stored = $this->stored();
        // Past 14 days, as the other synced lists read it, so all four agree.
        if (null === $stored || $this->now() - $stored['fetched_at'] > self::STALE_AFTER_SECONDS) {
            return null;
        }

        return $stored;
    }

    /**
     * @return array{version: string, fetched_at: int, capture: array<string, mixed>, limits: array<string, int>}|null
     */
    private function stored(): ?array
    {
        if (null !== $this->loaded) {
            return false === $this->loaded ? null : $this->loaded;
        }

        $raw = @file_get_contents($this->directory->path(self::FILE));
        $decoded = \is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        if (!\is_array($decoded)
            || !\is_string($decoded['version'] ?? null) || '' === $decoded['version']
            || !\is_int($decoded['fetched_at'] ?? null)
        ) {
            $this->loaded = false;

            return null;
        }

        return $this->loaded = [
            'version' => $decoded['version'],
            'fetched_at' => $decoded['fetched_at'],
            'capture' => CaptureRules::sanitize($decoded['capture'] ?? null),
            'limits' => Limits::sanitize($decoded['limits'] ?? null),
        ];
    }

    /**
     * Written beside a temporary file and renamed over the old one, so a
     * request reading it never sees half of it.
     *
     * @param array{version: string, fetched_at: int, capture: array<string, mixed>, limits: array<string, int>} $stored
     */
    private function write(array $stored): bool
    {
        if (!$this->directory->ensure()) {
            return false;
        }
        $json = json_encode($stored, \JSON_UNESCAPED_SLASHES);
        if (!\is_string($json) || !$this->directory->replace($this->directory->path(self::FILE), $json)) {
            return false;
        }
        $this->loaded = $stored;
        $this->capture = null;
        $this->limits = null;

        return true;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
