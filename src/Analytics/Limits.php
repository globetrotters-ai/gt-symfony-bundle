<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Analytics;

/**
 * The numbers the reporting lane works to: the ingest endpoint's caps, the
 * buffer bound, the flush cadence and the page-view counter's own bounds.
 *
 * Served in the ranges document's ``limits`` member (producer contract v8)
 * and compiled here as the floor ({@see COMPILED}, the values the contract
 * states). A served value replaces its compiled one only when it is a
 * positive integer; a missing or bad one keeps the compiled value, and an
 * unknown key is ignored. Kept in step with ``gt-wordpress-plugin``.
 *
 * ``batchesPerMinute`` and ``batchesPerMinutePerIp`` are the backend's own
 * rate limits, kept for completeness: one flush every 15 minutes is far under
 * them, and a ``429`` is already retried with the same payload.
 */
final class Limits
{
    public const COMPILED = [
        'eventsPerBatch' => 1000,
        'siteEventsPerBatch' => 1000,
        'pageViewsPerBatch' => 2000,
        'bodyBytes' => 262144,
        'compressedBodyBytes' => 65536,
        'fieldChars' => 512,
        'signatureChars' => 1024,
        'batchesPerMinute' => 60,
        'batchesPerMinutePerIp' => 120,
        'pageViewCount' => 10000000,
        'pageViewAgeDays' => 7,
        'pageViewPathsPerDay' => 2000,
        'pageViewBodyBytes' => 1024,
        'pageViewsPerPathPerMinute' => 120,
        'bufferEvents' => 5000,
        'bufferBytes' => 524288,
        'flushIntervalSeconds' => 900,
    ];

    /**
     * @param array<string, int> $values every key of {@see COMPILED}
     */
    private function __construct(private readonly array $values)
    {
    }

    public static function compiled(): self
    {
        static $compiled = null;

        return $compiled ??= new self(self::COMPILED);
    }

    public static function fromSynced(mixed $limits): self
    {
        return new self(self::sanitize($limits) + self::COMPILED);
    }

    /**
     * The usable values of a ``limits`` member, as they are stored: known keys
     * holding a positive integer.
     *
     * @return array<string, int>
     */
    public static function sanitize(mixed $limits): array
    {
        if (!\is_array($limits)) {
            return [];
        }

        $sanitized = [];
        foreach (array_keys(self::COMPILED) as $key) {
            $value = $limits[$key] ?? null;
            if (\is_int($value) && $value > 0) {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    public function eventsPerBatch(): int
    {
        return $this->values['eventsPerBatch'];
    }

    public function siteEventsPerBatch(): int
    {
        return $this->values['siteEventsPerBatch'];
    }

    public function pageViewsPerBatch(): int
    {
        return $this->values['pageViewsPerBatch'];
    }

    public function bodyBytes(): int
    {
        return $this->values['bodyBytes'];
    }

    public function compressedBodyBytes(): int
    {
        return $this->values['compressedBodyBytes'];
    }

    public function fieldChars(): int
    {
        return $this->values['fieldChars'];
    }

    public function signatureChars(): int
    {
        return $this->values['signatureChars'];
    }

    public function pageViewCount(): int
    {
        return $this->values['pageViewCount'];
    }

    public function pageViewAgeDays(): int
    {
        return $this->values['pageViewAgeDays'];
    }

    public function pageViewPathsPerDay(): int
    {
        return $this->values['pageViewPathsPerDay'];
    }

    public function pageViewBodyBytes(): int
    {
        return $this->values['pageViewBodyBytes'];
    }

    public function pageViewsPerPathPerMinute(): int
    {
        return $this->values['pageViewsPerPathPerMinute'];
    }

    public function bufferEvents(): int
    {
        return $this->values['bufferEvents'];
    }

    public function bufferBytes(): int
    {
        return $this->values['bufferBytes'];
    }

    public function flushIntervalSeconds(): int
    {
        return $this->values['flushIntervalSeconds'];
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return $this->values;
    }
}
