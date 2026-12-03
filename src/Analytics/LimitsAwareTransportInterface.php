<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Analytics;

/**
 * A transport that can apply the synced ``limits`` (producer contract v8) to
 * its wire cap. Separate from {@see IngestTransportInterface}, so a transport
 * written against that interface keeps loading unchanged; {@see Flusher}
 * falls back to its compiled ``wireCap()``.
 *
 * A service that decorates or replaces ``IngestTransportInterface`` should
 * implement this too (delegating to the inner transport), or the synced
 * ``bodyBytes`` / ``compressedBodyBytes`` never reach the wire cap.
 */
interface LimitsAwareTransportInterface
{
    /**
     * The backend cap for the wire form this transport produces, under
     * $limits: ``compressedBodyBytes`` when it compresses, ``bodyBytes``
     * otherwise.
     */
    public function wireCapFor(Limits $limits): int;
}
