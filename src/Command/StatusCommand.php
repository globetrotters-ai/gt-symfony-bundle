<?php

declare(strict_types=1);

namespace Globetrotters\AiPresenceBundle\Command;

use Globetrotters\AiPresenceBundle\Analytics\AiReferrers;
use Globetrotters\AiPresenceBundle\Analytics\AiUserAgents;
use Globetrotters\AiPresenceBundle\Analytics\AnalyticsOptions;
use Globetrotters\AiPresenceBundle\Analytics\AnalyticsState;
use Globetrotters\AiPresenceBundle\Analytics\BufferDirectory;
use Globetrotters\AiPresenceBundle\Analytics\EventBuffer;
use Globetrotters\AiPresenceBundle\Analytics\FlushGate;
use Globetrotters\AiPresenceBundle\Analytics\PageViewCounter;
use Globetrotters\AiPresenceBundle\Analytics\PageViewOptions;
use Globetrotters\AiPresenceBundle\Analytics\ProducerInputs;
use Globetrotters\AiPresenceBundle\Analytics\ServedVersion;
use Globetrotters\AiPresenceBundle\Analytics\VendorRanges;
use Globetrotters\AiPresenceBundle\Cache\ArtefactCache;
use Globetrotters\AiPresenceBundle\Cache\CachePoolGuardPass;
use Globetrotters\AiPresenceBundle\Settings\Options;
use Globetrotters\AiPresenceBundle\Sync\ArtefactSync;
use Globetrotters\AiPresenceBundle\Sync\Provenance;
use Globetrotters\AiPresenceBundle\Sync\RefreshFailure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reports connection, installed vs latest version, last refresh and last
 * error, plus the state of the agent-traffic reporting lane. Passive by
 * default; --remote also queries the upstream drift marker.
 *
 * The reporting section replaces what a plugin would put on a settings screen.
 * It matters more than a status readout usually does: the ingest endpoint
 * answers 202 to a bad token, an unknown install and a malformed body alike, so
 * an integrator who pasted the wrong token gets no error anywhere and this
 * command is the only place the silence is visible.
 */
#[AsCommand(name: 'gt:status', description: 'Show the Globetrotters AI presence sync and reporting status')]
final class StatusCommand extends Command
{
    public function __construct(
        private readonly Options $options,
        private readonly ArtefactCache $cache,
        private readonly ArtefactSync $sync,
        private readonly AnalyticsOptions $analytics,
        private readonly AnalyticsState $analyticsState,
        private readonly EventBuffer $buffer,
        private readonly FlushGate $gate,
        private readonly BufferDirectory $bufferDir,
        private readonly ?PageViewOptions $pageViewOptions = null,
        private readonly ?PageViewCounter $pageViews = null,
        private readonly ?VendorRanges $ranges = null,
        private readonly ?AiReferrers $aiReferrers = null,
        private readonly ?ServedVersion $servedVersion = null,
        private readonly ?RefreshFailure $refreshFailure = null,
        private readonly ?AiUserAgents $aiUserAgents = null,
        private readonly ?ProducerInputs $producerInputs = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('remote', null, InputOption::VALUE_NONE, 'Also query the upstream version marker for drift');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $state = $this->options->state();

        $latest = (string) $state['latest_version'];
        if ($input->getOption('remote') && $this->options->isConnected()) {
            $upstream = $this->sync->checkLatest();
            if ('' !== $upstream) {
                $latest = $upstream;
                $this->options->updateState(['latest_version' => $upstream]);
            }
        }

        $lastRefresh = (int) $state['last_refresh'];
        $pulledBy = $this->options->pulledBy();
        $served = $this->servedVersion?->read();
        $failure = $this->refreshFailure?->read();
        // Read from outside the pool, so it shows even when the pool refused
        // the write. One older than the last successful pull is history.
        if (null !== $failure && null !== $pulledBy && $failure['at'] < $pulledBy['at']) {
            $failure = null;
        }

        $io->section('Artefacts');
        $io->table([], [
            ['Connected', match (true) {
                !$this->options->isConnected() => 'no',
                !ArtefactSync::isFetchable($this->options->baseUrl()) => 'refused — website_url '.$this->options->baseUrl().' must be an https:// URL, so nothing is pulled',
                default => 'yes ('.$this->options->baseUrl().')',
            }],
            ['Bundle cached', match (true) {
                $this->cache->servesLegacy() => 'yes — read-only from cache.app, the pre-0.9.4 pool, until the next refresh fills the bundle pool',
                $this->cache->hasAny() => 'yes',
                $this->cache->holdsForeignBundle() => 'no — the cached one is from another website_url and is not served',
                default => 'no',
            }],
            ['Installed version', '' !== (string) $state['installed_version'] ? (string) $state['installed_version'] : '—'],
            ['Latest version', '' !== $latest ? $latest : '—'],
            ['Content hash', '' !== (string) $state['content_hash'] ? (string) $state['content_hash'] : '—'],
            ['Last refresh', $lastRefresh > 0 ? gmdate('Y-m-d H:i:s', $lastRefresh).' UTC' : 'never'],
            ['Last error', match (true) {
                null !== $failure => $failure['message'],
                '' !== (string) $state['last_error'] => (string) $state['last_error'],
                default => '—',
            }],
            ['Pulled by', null !== $pulledBy
                ? \sprintf('%s at %s UTC by %s', $pulledBy['version'], gmdate('Y-m-d H:i:s', $pulledBy['at']), Provenance::label($pulledBy))
                : '—'],
            ['Web serving', $this->webServing($served)],
        ]);

        if (null !== $failure) {
            $io->error(\sprintf(
                'The last refresh failed at %s UTC%s, run as %s: %s',
                gmdate('Y-m-d H:i:s', $failure['at']),
                '' !== $failure['version'] ? ' (it pulled v'.$failure['version'].' but could not install it)' : '',
                Provenance::label($failure),
                $failure['message'],
            ));
        }

        $this->reportUnsharedPool($io, $pulledBy, $served);

        $installed = (string) $state['installed_version'];
        if ('' !== $latest && '' !== $installed && $latest !== $installed) {
            $io->warning(\sprintf('A newer version (%s) is available — you are serving %s. Run gt:refresh --force.', $latest, $installed));
        }

        $this->reportAgentTraffic($io);

        return Command::SUCCESS;
    }

    /**
     * @param array{version: string, seen_at: int, hostname: string, project_dir: string, user: string, env: string}|null $served
     */
    private function webServing(?array $served): string
    {
        if (null === $this->servedVersion) {
            return '—';
        }
        if (null === $served) {
            return 'not recorded yet (the next homepage or artefact request records it)';
        }

        return \sprintf(
            '%s, seen %s UTC by %s',
            '' !== $served['version'] ? $served['version'] : 'no bundle',
            gmdate('Y-m-d H:i:s', $served['seen_at']),
            Provenance::label($served),
        );
    }

    /**
     * The refresh and the web server disagree about the bundle, and the web
     * read its pool *after* the pull: the pull went somewhere the web never
     * reads. A web observation from before the pull is only lag, the next
     * request picks the new bundle up, so it is not reported.
     *
     * @param array{version: string, at: int, hostname: string, project_dir: string, user: string, env: string}|null      $pulledBy
     * @param array{version: string, seen_at: int, hostname: string, project_dir: string, user: string, env: string}|null $served
     */
    private function reportUnsharedPool(SymfonyStyle $io, ?array $pulledBy, ?array $served): void
    {
        if (null === $pulledBy || null === $served
            || $served['version'] === $pulledBy['version']
            || $served['seen_at'] <= $pulledBy['at']) {
            return;
        }

        $io->error(\sprintf(
            "pulled v%s but the web serves %s: the CLI and the web server don't share the cache pool. The pull ran as %s, the web read its pool as %s. Use the bundle's default pool, or a filesystem or Redis pool both read, run the cron in the same project directory and APP_ENV as the web, and make the pool readable by the web user. See %s",
            $pulledBy['version'],
            '' !== $served['version'] ? 'v'.$served['version'] : 'no bundle',
            Provenance::label($pulledBy),
            Provenance::label($served),
            CachePoolGuardPass::README_ANCHOR,
        ));
    }

    /**
     * Names the variables still unset, by the names the bundle reads by
     * default. An install that binds reporting.* to other variables in its
     * config is told so too, since the message cannot see that binding.
     */
    private function unsetWarning(): string
    {
        $unset = array_keys(array_filter([
            'GLOBETROTTERS_INGEST_ENDPOINT' => '' === $this->analytics->endpoint(),
            'GLOBETROTTERS_INGEST_TOKEN' => '' === $this->analytics->ingestToken(),
        ]));

        return \sprintf(
            'Not reporting: %s %s not set in this process. Studio issues the endpoint and token together on the apex install screen; set %s for this environment and user (or the variables your reporting config binds instead), then run this again. If .env.local.php exists (composer dump-env), .env.local is ignored until you run it again. Nothing is being captured, so agent traffic to this apex is invisible.',
            implode(' and ', $unset),
            1 === \count($unset) ? 'is' : 'are',
            1 === \count($unset) ? 'it' : 'both',
        );
    }

    private function reportAgentTraffic(SymfonyStyle $io): void
    {
        $io->section('Agent-traffic reporting');

        if (!$this->analytics->isEnabled()) {
            $io->writeln('Disabled (globetrotters_ai_presence.reporting.enabled: false). Artefact hits are not reported.');

            return;
        }

        if (!$this->analytics->isConfigured()) {
            $refused = $this->analytics->hasRefusedEndpoint();
            $io->table([], [
                ['Endpoint', match (true) {
                    $refused => 'refused (not an https:// URL)',
                    '' !== $this->analytics->endpoint() => $this->analytics->endpoint(),
                    default => 'not set',
                }],
                ['Ingest token', '' !== $this->analytics->tokenHint() ? 'set ('.$this->analytics->tokenHint().')' : 'not set'],
            ]);
            $io->warning($refused
                ? 'Not reporting: the endpoint must be an https:// URL, since it receives the ingest token and every captured client IP. Nothing is being captured, so agent traffic to this apex is invisible.'
                : $this->unsetWarning());

            return;
        }

        $state = $this->analyticsState->state();
        $lastOk = (int) $state['last_flush_ok'];
        $lastAttempt = (int) $state['last_flush_attempt'];
        $usable = $this->buffer->isUsable();

        $io->table([], [
            ['Endpoint', $this->analytics->endpoint()],
            ['Ingest token', 'set ('.$this->analytics->tokenHint().')'],
            ['Buffer directory', $this->bufferDir->dir().($usable ? '' : ' — NOT WRITABLE')],
            ['Buffered events', $usable ? \sprintf('%d (%d bytes)', $this->buffer->count(), $this->buffer->sizeBytes()) : '—'],
            ['Dropped (pending / total)', $usable ? \sprintf('%d / %d', $this->buffer->droppedPending(), $this->buffer->droppedTotal()) : '—'],
            ['Last flush attempt', $lastAttempt > 0 ? gmdate('Y-m-d H:i:s', $lastAttempt).' UTC' : 'never'],
            ['Last accepted flush', $lastOk > 0 ? gmdate('Y-m-d H:i:s', $lastOk).' UTC' : 'never'],
            ['Accepted batches / events', \sprintf('%d / %d', (int) $state['flush_count'], (int) $state['events_sent'])],
            ['Site bot capture', $this->analytics->siteCapture()
                ? 'on (pages fetched by bots: user agent, path, status, verified vendor flag; never an IP)'
                : 'off (reporting.site_capture.enabled: false)'],
            ['Site events sent', (string) (int) $state['site_events_sent']],
            ['AI vendor ranges', $this->rangesStatus()],
            ['Page views', $this->pageViewMode()],
            ['AI referrer list', $this->aiReferrersStatus()],
            ['AI crawler registry', $this->aiUserAgentsStatus()],
            ['Capture lists and limits', $this->producerInputsStatus()],
            ['Page views pending', $usable && null !== $this->pageViews
                ? \sprintf('%d record(s) sealed; %d view(s) counted on open days', $this->pageViews->pendingRecords(), $this->pageViews->openViews())
                : '—'],
            ['Page-view records sent', (string) (int) $state['page_views_sent']],
            ['Scheduling lane in use', $this->lane($state)],
            ['Client IP resolution', $this->ipTrust($state)],
            ['Last flush error', '' !== (string) $state['last_flush_error'] ? (string) $state['last_flush_error'] : '—'],
        ]);

        if (!$usable) {
            $io->error(\sprintf('The buffer directory is not writable, so nothing is being captured: %s', $this->bufferDir->dir()));

            return;
        }

        $unwritable = $this->bufferDir->unwritableFiles();
        if ([] !== $unwritable) {
            $io->error(\sprintf(
                'This user cannot write %s in the buffer directory, so the lane running as this user cannot flush what another user captured. Put the web user and the flush user in one group and run: chmod 2770 %s && chmod 660 %s/*',
                implode(', ', $unwritable),
                $this->bufferDir->dir(),
                $this->bufferDir->dir(),
            ));

            return;
        }

        if (0 === $lastOk) {
            $io->warning('Configured, but no flush has ever been accepted. Run gt:presence:flush --force to try one now; if that stays silent, check that a cron entry, a Messenger worker, or opportunistic_flush is actually running.');

            return;
        }

        if (false === $state['ip_trustworthy']) {
            $io->warning('This application is behind a proxy that is not in framework.trusted_proxies, so every event reports the proxy\'s IP. The backend cannot forward-confirm those against published vendor ranges, and every row will be recorded unverified. Configure trusted_proxies (and reporting.trust_cloudflare_header behind Cloudflare).');
        }

        $io->writeln('Reporting normally. Note that the endpoint answers 202 to a bad token as well as a good one, so an accepted flush proves hand-off, not that this install is recognised — confirm the numbers in Studio.');
    }

    private function rangesStatus(): string
    {
        if (null === $this->ranges) {
            return '-';
        }
        $error = $this->ranges->lastError();
        $suffix = '' === $error ? '' : '; last fetch failed: '.$error;
        $fetched = $this->ranges->fetchedAt();
        if (null === $fetched) {
            return 'not fetched yet, so bot visits are reported unverified (gt:refresh or the Scheduler fetches them daily)'.$suffix;
        }

        $days = intdiv(max(0, time() - $fetched), 86400);

        return \sprintf(
            '%s, version %s, %d ranges, fetched %s UTC (%d day%s ago)%s',
            $this->ranges->isStale() ? 'STALE, so bot visits are reported unverified' : 'fresh',
            $this->ranges->version() ?? '-',
            $this->ranges->count(),
            gmdate('Y-m-d H:i:s', $fetched),
            $days,
            1 === $days ? '' : 's',
            $suffix,
        );
    }

    /**
     * The list the page-view counter attributes AI referrals with. Fetched
     * with the vendor ranges, so a fetch error shows on that row.
     */
    private function aiReferrersStatus(): string
    {
        if (null === $this->aiReferrers) {
            return '-';
        }
        $fetched = $this->aiReferrers->fetchedAt();
        if (null === $fetched) {
            return 'not fetched yet, so no page view is attributed to an AI answer (fetched with the AI vendor ranges)';
        }

        $days = intdiv(max(0, time() - $fetched), 86400);
        $hosts = $this->aiReferrers->hostCount();
        $sources = $this->aiReferrers->utmSourceCount();

        return \sprintf(
            '%s, version %s, %d host%s, %d utm_source value%s, fetched %s UTC (%d day%s ago)',
            $this->aiReferrers->isStale() ? 'STALE, so no page view is attributed to an AI answer' : 'fresh',
            $this->aiReferrers->version() ?? '-',
            $hosts,
            1 === $hosts ? '' : 's',
            $sources,
            1 === $sources ? '' : 's',
            gmdate('Y-m-d H:i:s', $fetched),
            $days,
            1 === $days ? '' : 's',
        );
    }

    /**
     * The registry robots.txt names. Fetched with the vendor ranges, so a
     * fetch error shows on that row; without a fresh one, the compiled list.
     */
    private function aiUserAgentsStatus(): string
    {
        if (null === $this->aiUserAgents) {
            return '-';
        }
        $fetched = $this->aiUserAgents->fetchedAt();
        if (null === $fetched) {
            return 'not fetched yet, so robots.txt names the compiled list (fetched with the AI vendor ranges)';
        }

        $days = intdiv(max(0, time() - $fetched), 86400);
        $count = $this->aiUserAgents->count();

        return \sprintf(
            '%s, version %s, %d agent%s, fetched %s UTC (%d day%s ago)',
            0 === $count ? 'empty (no registry in the ranges document), so robots.txt names the compiled list'
                : ($this->aiUserAgents->isStale() ? 'STALE, so robots.txt names the compiled list' : 'fresh'),
            $this->aiUserAgents->version() ?? '-',
            $count,
            1 === $count ? '' : 's',
            gmdate('Y-m-d H:i:s', $fetched),
            $days,
            1 === $days ? '' : 's',
        );
    }

    /**
     * The synced capture lists and reporting limits. Fetched with the vendor
     * ranges, so a fetch error shows on that row; without a fresh copy, the
     * compiled values.
     */
    private function producerInputsStatus(): string
    {
        if (null === $this->producerInputs) {
            return '-';
        }
        $fetched = $this->producerInputs->fetchedAt();
        if (null === $fetched) {
            return 'not fetched yet, so the compiled values apply (fetched with the AI vendor ranges)';
        }

        $days = intdiv(max(0, time() - $fetched), 86400);

        return \sprintf(
            '%s, version %s, fetched %s UTC (%d day%s ago), flush every %ds',
            $this->producerInputs->isStale() ? 'STALE, so the compiled values apply' : 'fresh',
            $this->producerInputs->version() ?? '-',
            gmdate('Y-m-d H:i:s', $fetched),
            $days,
            1 === $days ? '' : 's',
            $this->gate->interval(),
        );
    }

    private function pageViewMode(): string
    {
        if (null === $this->pageViewOptions || !$this->pageViewOptions->isEnabled()) {
            return 'off (reporting.page_views.enabled: false)';
        }

        return $this->pageViewOptions->autoInject()
            ? 'on, auto-injected before </body>'
            : 'on — place {{ gt_ai_presence_beacon() }} in your layout';
    }

    /**
     * @param array<string, mixed> $state
     */
    private function lane(array $state): string
    {
        $lane = (string) $state['last_flush_lane'];
        if ('' === $lane) {
            return 'none has run yet';
        }

        $due = $this->gate->isDue() ? 'due now' : 'next in '.max(0, $this->gate->interval() - $this->sinceLastAttempt()).'s';

        return \sprintf('%s (%s)', $lane, $due);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function ipTrust(array $state): string
    {
        $proxies = Request::getTrustedProxies();

        if (false === $state['ip_observed']) {
            return [] === $proxies
                ? 'no captured request yet; no trusted proxies configured'
                : \sprintf('no captured request yet; %d trusted proxy entr%s configured', \count($proxies), 1 === \count($proxies) ? 'y' : 'ies');
        }

        return false === $state['ip_trustworthy']
            ? 'UNTRUSTWORTHY — forwarded requests arrive from an untrusted proxy'
            : 'looks trustworthy';
    }

    private function sinceLastAttempt(): int
    {
        $last = $this->gate->lastAttemptAt();

        return null === $last ? 0 : max(0, time() - $last);
    }
}
