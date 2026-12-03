<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Globetrotters\AiPresenceBundle\Analytics\AiReferrers;
use Globetrotters\AiPresenceBundle\Analytics\AiUserAgents;
use Globetrotters\AiPresenceBundle\Analytics\AnalyticsOptions;
use Globetrotters\AiPresenceBundle\Analytics\AnalyticsState;
use Globetrotters\AiPresenceBundle\Analytics\BufferDirectory;
use Globetrotters\AiPresenceBundle\Analytics\CaptureContext;
use Globetrotters\AiPresenceBundle\Analytics\ClientIpResolver;
use Globetrotters\AiPresenceBundle\Analytics\DroppedCounter;
use Globetrotters\AiPresenceBundle\Analytics\EventBuffer;
use Globetrotters\AiPresenceBundle\Analytics\EventRecorder;
use Globetrotters\AiPresenceBundle\Analytics\EventStoreInterface;
use Globetrotters\AiPresenceBundle\Analytics\Flusher;
use Globetrotters\AiPresenceBundle\Analytics\FlushGate;
use Globetrotters\AiPresenceBundle\Analytics\IngestClient;
use Globetrotters\AiPresenceBundle\Analytics\IngestTransportInterface;
use Globetrotters\AiPresenceBundle\Analytics\NdjsonEventStore;
use Globetrotters\AiPresenceBundle\Analytics\PageViewCounter;
use Globetrotters\AiPresenceBundle\Analytics\PageViewOptions;
use Globetrotters\AiPresenceBundle\Analytics\ProducerInputs;
use Globetrotters\AiPresenceBundle\Analytics\ServedVersion;
use Globetrotters\AiPresenceBundle\Analytics\SiteCapture;
use Globetrotters\AiPresenceBundle\Analytics\VendorRanges;
use Globetrotters\AiPresenceBundle\Cache\ArtefactCache;
use Globetrotters\AiPresenceBundle\Command\PresenceFlushCommand;
use Globetrotters\AiPresenceBundle\Serving\ArtefactCaptureSubscriber;
use Globetrotters\AiPresenceBundle\Serving\ArtefactHeaderSubscriber;
use Globetrotters\AiPresenceBundle\Serving\OpportunisticFlushSubscriber;
use Globetrotters\AiPresenceBundle\Serving\PageViewBeacon;
use Globetrotters\AiPresenceBundle\Serving\PageViewBeaconInjector;
use Globetrotters\AiPresenceBundle\Serving\PageViewEndpoint;
use Globetrotters\AiPresenceBundle\Serving\ResponseFinalization;
use Globetrotters\AiPresenceBundle\Serving\ServedVersionSubscriber;
use Globetrotters\AiPresenceBundle\Serving\SiteCaptureSubscriber;
use Globetrotters\AiPresenceBundle\Settings\Options;

/*
 * Server-log reporting lane, and the first-party page-view counter that
 * reports through it. AnalyticsOptions and PageViewOptions are deliberately
 * absent: the first carries the ingest token and is wired in the bundle's
 * loadExtension() so the credential never becomes a container parameter, and
 * the second is wired beside it.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(BufferDirectory::class)
        ->args([param('globetrotters_ai_presence.reporting.buffer_dir')]);

    // The capture lists and limits (producer contract v8), written by the
    // ranges fetch into their own small file: the request-path readers (site
    // capture, the beacon) never load the vendor ranges.
    $services->set(ProducerInputs::class)
        ->args([service(BufferDirectory::class), service('globetrotters_ai_presence.clock')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(NdjsonEventStore::class)
        ->args([service(BufferDirectory::class), service(ProducerInputs::class)]);

    $services->alias(EventStoreInterface::class, NdjsonEventStore::class);

    $services->set(DroppedCounter::class)
        ->args([service(BufferDirectory::class)]);

    $services->set(EventBuffer::class)
        ->args([service(EventStoreInterface::class), service(DroppedCounter::class), service(ProducerInputs::class)]);

    $services->set(PageViewCounter::class)
        ->args([service(BufferDirectory::class), service(ProducerInputs::class), service('globetrotters_ai_presence.clock')]);

    $services->set(AnalyticsState::class)
        ->args([service('globetrotters_ai_presence.cache_pool')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(ClientIpResolver::class)
        ->args([service(AnalyticsOptions::class)]);

    $services->set(EventRecorder::class)
        ->args([
            service(EventBuffer::class),
            service(AnalyticsOptions::class),
            service(ClientIpResolver::class),
            service(AnalyticsState::class),
            service('globetrotters_ai_presence.clock'),
            service(ProducerInputs::class),
        ]);

    // Same SSRF-guarded client the pull side uses: the endpoint is a
    // Globetrotters host, but the configured value is pasted by hand.
    $services->set(IngestClient::class)
        ->args([service('globetrotters_ai_presence.http_client')]);

    $services->alias(IngestTransportInterface::class, IngestClient::class);

    // The AI referrer list the page-view counter matches against. Written by
    // VendorRanges' fetch, but its own service and file: the beacon endpoint
    // depends on this one only, so it can never load the vendor ranges.
    $services->set(AiReferrers::class)
        ->args([service(BufferDirectory::class), service('globetrotters_ai_presence.clock')])
        ->tag('kernel.reset', ['method' => 'reset']);

    // The AI crawler registry robots.txt names, from the same fetch, in its
    // own file: a robots.txt request never loads the vendor ranges.
    $services->set(AiUserAgents::class)
        ->args([service(BufferDirectory::class), service('globetrotters_ai_presence.clock')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(VendorRanges::class)
        ->args([
            service(BufferDirectory::class),
            service(IngestTransportInterface::class),
            service(AnalyticsOptions::class),
            service(AnalyticsState::class),
            service('globetrotters_ai_presence.clock'),
            service(AiReferrers::class),
            service(AiUserAgents::class),
            service(ProducerInputs::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    // The web lane's heartbeat of the bundle version it serves. In the
    // buffer directory rather than the pool it exists to cross-check, and
    // written whether or not reporting is configured.
    $services->set(ServedVersion::class)
        ->args([
            service(BufferDirectory::class),
            service('globetrotters_ai_presence.clock'),
            param('kernel.project_dir'),
            param('kernel.environment'),
        ]);

    $services->set(ServedVersionSubscriber::class)
        ->args([service(ArtefactCache::class), service(Options::class), service(ServedVersion::class)])
        ->tag('kernel.event_subscriber');

    $services->set(CaptureContext::class)
        ->args([
            service(AnalyticsOptions::class),
            service(AnalyticsState::class),
            service(VendorRanges::class),
            service(PageViewOptions::class),
            service(ServedVersion::class),
        ]);

    $services->set(SiteCapture::class)
        ->args([
            service(EventBuffer::class),
            service(AnalyticsOptions::class),
            service(ClientIpResolver::class),
            service(VendorRanges::class),
            service('globetrotters_ai_presence.clock'),
            service(ProducerInputs::class),
        ]);

    // Site bot capture (design B). Registered unconditionally and gated at
    // runtime on AnalyticsOptions, like the rest of the lane.
    $services->set(SiteCaptureSubscriber::class)
        ->args([service(SiteCapture::class), service(CaptureContext::class)])
        ->tag('kernel.event_subscriber');

    $services->set(FlushGate::class)
        ->args([service(BufferDirectory::class), service('globetrotters_ai_presence.clock'), service(ProducerInputs::class)]);

    $services->set(Flusher::class)
        ->args([
            service(EventBuffer::class),
            service(IngestTransportInterface::class),
            service(AnalyticsOptions::class),
            service(AnalyticsState::class),
            service(FlushGate::class),
            service('globetrotters_ai_presence.clock'),
            service(PageViewCounter::class),
            service(PageViewOptions::class),
            service(CaptureContext::class),
            service(ProducerInputs::class),
        ]);

    $services->set(ArtefactHeaderSubscriber::class)
        ->tag('kernel.event_subscriber');

    $services->set(ArtefactCaptureSubscriber::class)
        ->args([service(EventRecorder::class)])
        ->tag('kernel.event_subscriber');

    // Probes the runtime per request; an app can pin the answer by redefining
    // this service with a boolean argument.
    $services->set(ResponseFinalization::class);

    $services->set(OpportunisticFlushSubscriber::class)
        ->args([
            service(Flusher::class),
            service(EventBuffer::class),
            service(AnalyticsOptions::class),
            service(FlushGate::class),
            service(ResponseFinalization::class),
            service(PageViewCounter::class),
            service('globetrotters_ai_presence.clock'),
            service(PageViewOptions::class),
        ])
        ->tag('kernel.event_subscriber');

    // The page-view counter. Registered unconditionally and gated at runtime
    // on PageViewOptions, like the rest of the lane, so an env-bound token
    // switches it on without a container rebuild.
    $services->set(PageViewBeacon::class)
        ->args([service(PageViewOptions::class)]);

    $services->set(PageViewEndpoint::class)
        ->args([
            service(PageViewOptions::class),
            service(PageViewCounter::class),
            service('globetrotters_ai_presence.clock'),
            service(AiReferrers::class),
            service(ProducerInputs::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(PageViewBeaconInjector::class)
        ->args([service(PageViewBeacon::class), service(PageViewOptions::class)])
        ->tag('kernel.event_subscriber');

    $services->set(PresenceFlushCommand::class)
        ->args([
            service(Flusher::class),
            service(EventBuffer::class),
            service(AnalyticsOptions::class),
            service(AnalyticsState::class),
            service(FlushGate::class),
            service(PageViewCounter::class),
        ])
        ->tag('console.command');
};
