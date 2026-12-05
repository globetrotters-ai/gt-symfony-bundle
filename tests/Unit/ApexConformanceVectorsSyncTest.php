<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The vendored conformance vectors are the backend's file, byte for byte, when
 * a backend checkout sits beside this repo.
 *
 * The backend is found as `bin/sync-conformance-vectors.sh` finds it:
 * `$GT_BACKEND_DIR`, else the nearest sibling directory holding the contract,
 * walking up from this repo. Skipped when there is none (CI) or when its HEAD
 * lacks `origin/main`, as the sync script refuses one: an unpulled checkout is
 * not a drift.
 */
final class ApexConformanceVectorsSyncTest extends TestCase
{
    private const CONTRACT = 'docs/contracts/apex-conformance-vectors.json';

    public function testTheFixtureIsTheBackendsFile(): void
    {
        $backend = self::backend();
        if (null === $backend) {
            self::markTestSkipped('No backend checkout beside this repo (set GT_BACKEND_DIR to point at one).');
        }

        exec(\sprintf('git -C %s merge-base --is-ancestor origin/main HEAD 2>/dev/null', escapeshellarg($backend)), $output, $code);
        if (0 !== $code) {
            self::markTestSkipped(\sprintf('%s does not contain origin/main.', $backend));
        }

        self::assertSame(
            file_get_contents($backend.'/'.self::CONTRACT),
            file_get_contents(ApexConformanceVectorsTest::FIXTURE),
            \sprintf('tests/Fixtures/apex-conformance-vectors.json differs from %s: run make sync-vectors (or pull the backend).', $backend),
        );
    }

    private static function backend(): ?string
    {
        $configured = getenv('GT_BACKEND_DIR');
        if (\is_string($configured) && '' !== $configured) {
            return is_file($configured.'/'.self::CONTRACT) ? $configured : null;
        }

        for ($dir = \dirname(__DIR__, 2); $dir !== \dirname($dir); $dir = \dirname($dir)) {
            foreach (glob(\dirname($dir).'/*/'.self::CONTRACT) ?: [] as $contract) {
                $candidate = \dirname($contract, 3);
                if ($candidate !== $dir) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
