# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `make sync-vectors` (`bin/sync-conformance-vectors.sh`) re-vendors the
  backend's apex conformance vectors byte for byte, and a test fails when the
  vendored copy differs from a backend checkout beside this repo (skipped
  without one, so in CI). Development only: nothing ships to installs.

## [0.14.0] - 2026-12-03

### Added

- **The origin marker can say what to serve.** The origin version marker
  (`/.well-known/globetrotters-apex-version.json`) may now carry `served`
  (schema version 1): the files and their Content-Types, the aliases, the
  homepage `Link` relations and the API catalog relations. When it does, the
  bundle pulls and serves exactly those files, in that order, so a discovery
  file Globetrotters adds needs no bundle release. A path must be one or more
  `[A-Za-z0-9._-]` segments, a Content-Type must be inert (`text/plain`,
  `text/markdown`, `application/json` or `application/*+json`: never HTML,
  XML, SVG or script on the customer's origin), and a path the bundle or a
  Symfony application answers itself (robots.txt, the generated sitemap and
  API catalog, `_profiler`, a route of the application) is refused. A file cached by an earlier pull that
  the set leaves out keeps serving until the origin answers 404 for it. A
  marker without `served`, with an unknown schema version or with a malformed
  member, or one over 64 entries, keeps the compiled tables, exactly as
  before.
- **The origin marker can name the breadcrumb's host.** Its `presenceOrigin`
  (`scheme://host[:port]`, lower case, valid DNS labels, port 1-65535) is used for the subdomain breadcrumb
  when present; without it the host is derived from `ai.json` as before.
- **A marker cannot vouch for the customer's domain.** The `served` set
  refuses the site's own root files (`ads.txt`, `security.txt`, `sitemap.xml`,
  `favicon.ico`, …), every `.well-known` file that speaks for the domain to a
  third party (app links, OpenID and OAuth metadata, WebFinger, MTA-STS,
  security.txt, …) and the ACME, PKI validation, Matrix and OpenPGP
  directories, whatever their case.
- **A publish during a refresh fails it.** The marker is read again once
  every file is in; if it changed, or appeared, the last good bundle keeps
  serving and the next poll pulls the new publish whole.
- **A file kept until a 404 counts as content.** Refreshing or dropping one
  moves the sitemap's change date. The content hash stays the publish's own,
  over the files the marker lists.
- **A file left out for an application route is logged.** A refresh names
  the files the marker lists that the bundle does not serve because the
  application routes those paths itself; with a catch-all route that is
  every file Globetrotters adds beyond the compiled set.
- **An unreadable marker keeps the last served set.** When the marker
  cannot be fetched or parsed, the refresh pulls the set it followed last
  time rather than the compiled tables, which could require files a smaller
  published set no longer has.
- **A breadcrumb that turns itself off says why.** Under the
  `subdomain_breadcrumb` profile, a refresh after which no presence origin can
  be determined logs one warning with the reason.

- **The capture lists and the reporting limits follow Globetrotters.** The
  daily ranges fetch now also stores the document's `capture` and `limits`
  members (producer contract v8) in `buffer_dir/producer-inputs.json`: the
  site capture bot marker, asset extensions and skipped prefixes, the
  page-view counter's bot and AI browser patterns, and every number the
  reporting lane works to (batch and body caps, field and signature lengths,
  buffer bound, flush interval, the counter's paths per day, body size and age
  window). A `200` replaces them, a `304` confirms them, a failed fetch keeps
  them; past 14 days without a confirmed fetch, or on an install that does not
  report, the compiled values apply, as before. Each value is validated before
  use: a pattern must be the contract's subset (alternation of lower-case
  literals, optionally behind a negative lookbehind) and compile, a list keeps
  its first 128 valid entries, a limit must be a positive integer no more than
  ten times its compiled value (a byte or character size at least a tenth of
  it, the flush interval 10 to 60 minutes); anything else keeps its compiled
  value. The profiler prefixes stay the bundle's own. `gt:status` shows the
  version, age and flush interval in force. A custom ingest transport can
  implement `LimitsAwareTransportInterface` to follow the synced body caps.
- **The page-view counter is rate limited and clipped.** A path takes at most
  120 views a minute (`pageViewsPerPathPerMinute`); the rest are dropped. A
  day's count for one row stops at 10,000,000 (`pageViewCount`). Both come
  from the synced limits when fresh. The rate window is kept in the day's own
  counter file, under the lock each increment already takes.

### Changed

- **Site capture skips more static assets.** The compiled list is now the
  union of this bundle's and the WordPress plugin's: `rss`, `atom`, `tif`,
  `tiff`, `mov`, `m4a`, `tgz`, `rar` and `7z` join it.
- **The breadcrumb's Globetrotters host must be unambiguous.** It was read
  from the first `llms.txt` or `schema.json` link in `ai.json`'s
  `relatedFiles`. Every absolute link outside the offloaded files
  (`llms-full.txt`, `content.md` and the other minimal-footprint files) must
  now name the same host; when they disagree, no breadcrumb is emitted rather
  than a guessed one. The backend's rule and the WordPress plugin's.

### Fixed

- **An artefact path is never captured as a site page.** A served artefact
  was already left out of site capture, but one the bundle had not cached,
  which the application then answered with HTML (`/AGENTS.md`, say), was
  sent as a site event that the backend drops. It is now skipped, as the
  WordPress plugin does. The match is exact: `/Llms.txt` is still a page.

## [0.13.0] - 2026-10-31

### Added

- **Signed agent requests are captured (server-log producer contract v7).**
  Some agents drive an ordinary browser and send a stock browser User-Agent,
  but sign their requests with Web Bot Auth (RFC 9421 HTTP Message
  Signatures): Meta Muse does since October 2026. The bundle verifies
  nothing; it forwards, and Globetrotters verifies at ingest.
  - A request with a non-empty `Signature-Agent` header passes the site
    capture gate whatever its User-Agent. Still a header check before
    anything is copied, so a human page load costs what it did.
  - When `Signature-Agent`, `Signature-Input` and `Signature` are all present,
    the site event and the artefact event carry a `signature` object:
    `agent`, `input` and `value` as received (whitespace trimmed, quotes
    kept) and `authority`, the host the request was served on, each clipped
    at 1024 characters. With any of the three missing the object is left
    out. Still no IP on a site event.
  - A page-view beacon carrying `Signature-Agent` counts in the `ai_browser`
    bucket, not `browser`. Unverified and coarse, like the User-Agent rule;
    an obvious bot is still not counted.

  Same change in the WordPress plugin.

## [0.12.0] - 2026-10-27

### Added

- **The robots.txt AI crawler registry is synced.** The ranges document now
  carries the registry (`aiUserAgents`: `{name, fallbackGroup?}` in emission
  order), and the daily ranges fetch stores it in its own file,
  `ai-user-agents.json` in `reporting.buffer_dir`, so a crawler added upstream
  is named in robots.txt with no bundle release. Names and fallback groups
  must be robots.txt product tokens (`[A-Za-z_-]+`); an invalid entry is
  skipped, a list over 64 entries is refused. With no list, a stale one (14
  days) or nothing valid in it, robots.txt names the compiled list, byte for
  byte as before; that list is now frozen at its 26 names. An upgraded install
  sends its next ranges fetch unconditionally, so a `304` cannot keep the
  registry from arriving. `gt:status` shows an "AI crawler registry" row.
  Same change in the WordPress plugin.

### Changed

- **Ready for a public repository.** `SECURITY.md`, `CONTRIBUTING.md` and issue
  templates; a gitleaks secrets scan in CI, which the release workflow runs
  too; `CLAUDE.md` rewritten as a contributor guide and left out of the
  Packagist dist, with `CLAUDE.local.md` ignored.

## [0.11.0] - 2026-10-22

### Changed

- **AI referrals: a suffixed `utm_source` is matched, a tag behind a search
  engine is not.** The page-view counter cuts the `utm_source` value at its
  first `?` before the lookup, so Copilot's `copilot.com?form=MG0AUO` counts as
  `copilot` (still an exact match afterwards, never a prefix). And the value is
  looked up only when the referrer is empty or not one of the search hosts the
  ranges document now lists under `aiReferrers.searchHosts` (`google.*`,
  `bing.com`, …; `<name>.*` stands for one or two TLD labels, so `google.*` is
  `google.fr` and `google.co.uk`, never `gemini.google.com`): a ChatGPT tag on
  a page a search engine indexed is a search referral. The list is synced, so
  it changes without a release; a ranges document without it behaves as
  before. An `ai-referrers.json` written by 0.10.x still matches, but reports
  no version, so the next sync sends no `If-None-Match` and its `200` brings
  the key: 0.10.x may already hold the list at the ranges version that
  introduced it, and `304`s would otherwise keep the old shape until the
  backend's version next moved. Mirrors the backend change; same change in the
  WordPress plugin.

## [0.10.0] - 2026-10-20

No code change: the number moves in step with the WordPress plugin, whose
0.10.0 adds the opt-in page-cache exclusion. The bundle's ranges sync already
ignores the new `cacheExclusionUserAgents` member.

### Added

- **Docs: keeping AI agents out of a page cache.** A README section with
  Symfony `HttpCache`, Varnish and nginx snippets that let the AI assistants'
  live-answer and AI-search agents through to the application uncached, so site
  capture counts them. The agent list is the `cacheExclusionUserAgents` member
  of the ranges document. Documentation only: the bundle changes no cache or
  proxy configuration.

## [0.9.4] - 2026-10-19

### Fixed

- **A refresh run from cron now reaches the web server.** The artefact bundle
  and its state lived in `cache.app` by default, and an application that maps
  `cache.app` to APCu gives every PHP process its own copy: `gt:refresh`
  pulled and stored a new version in the CLI's, and PHP-FPM kept serving the
  old one. The default `cache_pool` is now the bundle's own filesystem pool,
  `globetrotters_ai_presence.cache`, under
  `var/globetrotters-ai-presence/cache`: outside `var/cache`, so `cache:clear`
  and deploys keep it, with directories `2770` and files `0660` like
  `buffer_dir`, so a cron user and a web user in one group share it. An
  explicit `cache_pool` keeps working.

### Added

- **Pools the CLI and the web cannot share are refused at build.** A
  `cache_pool` backed by APCu or the array adapter, `cache.system`, or a chain
  or tag-aware pool with one of those in it, fails the container build with a
  message naming the pool and the fix.
- **`gt:status` compares what was pulled with what is served.** Every
  successful pull records its version, time, host, project directory,
  `APP_ENV` and user (`Pulled by`); the web server records the version it
  served on homepage and artefact requests in `buffer_dir/served-version.json`
  (`Web serving`), on every install, when it changes or every five minutes.
  When a web request made after the pull still served another version,
  `gt:status` prints in red "pulled vN but the web serves vM: the CLI and the
  web server don't share the cache pool".
- **A refresh the pool refuses is visible.** The failure is recorded in
  `buffer_dir/refresh-error.json`, outside the pool that refused it, and
  `gt:status` shows it in red (time, version it could not install, who ran
  it) until a pull succeeds. The message carries the pool's own reason again
  (`fopen(…): Permission denied` and the path).
- **`captureContext.servedVersion` in every reporting envelope**: the version
  marker id the web server last served (e.g. `"2026-10-18-050325"`), or `null`
  when unknown.
- **One refresh at a time.** `gt:refresh` and the Scheduler's refresh take a
  non-blocking lock (`buffer_dir/refresh.lock`) around the due-check and the
  pull, so a second runner (both lanes configured, two cron entries) exits
  with status 0 instead of pulling the whole set again. The README now says to
  pick one lane.
- **The page-view counter setting is reported.** `captureContext` carries
  `pageViewCounter` (the counter runs: `reporting.page_views.enabled` and
  reporting configured), so Studio can tell a counter that is off from one
  that counted nobody, and say how to turn it on.

### Upgrading

- No configuration change. An install that never set `cache_pool` starts on
  an empty pool; until the first refresh fills it, the bundle 0.9.3 left in
  `cache.app` keeps serving read-only, and that refresh is due at once. Still
  run `bin/console gt:refresh` as the deploy step that ships 0.9.4: a deploy
  that empties `cache.app` leaves nothing to fall back on. On a
  release-directory deploy, list `var/globetrotters-ai-presence` as a shared
  directory. `symfony/cache` is now a direct requirement (FrameworkBundle
  already installs it).

## [0.9.3] - 2026-10-18

### Added

- **Exa's crawler named in robots.txt.** `ExaSearchBot`, which indexes for
  Exa, the search API AI agents query, joins `RobotsFilter::AI_BOTS`, following
  the Globetrotters AI user-agent registry. As for every other agent, a site that
  already names it keeps its own rules.

## [0.9.2] - 2026-10-17

### Added

- **Five more AI agents named in robots.txt.** Meta's on-demand fetcher and
  AI search indexer (`meta-externalfetcher`, `meta-webindexer`) and xAI's
  Grok agents (`GrokBot`, `xAI-Grok`, `Grok-DeepSearch`) join
  `RobotsFilter::AI_BOTS`, following the Globetrotters AI user-agent registry. As
  for every other agent, a site that already names one keeps its own rules.

## [0.9.1] - 2026-10-17

### Added

- **`item` in `/.well-known/api-catalog`.** The linkset entry now lists the
  APIs your site exposes under RFC 9727's `item` relation: today the MCP
  server, named by the first remote in the cached MCP card
  (`{"href": "<remotes[0].url>", "type": "application/json"}`). The key is
  left out when the card is not cached or names no remote. `service-doc` and
  `service-desc` are unchanged.

### Fixed

- **Discovery-file aliases.** Scanners checking for an agent discovery file
  probe `/agents.md` and `/.well-known/agent-skills`, which answered `404`.
  `/agents.md` now serves the cached `AGENTS.md`, and
  `/.well-known/agent-skills` and `/.well-known/agent-skills/` the cached
  `/.well-known/agent-skills/index.json`: same bytes, same headers, no
  redirect. Hits are reported to Presence Analytics under the path
  requested. The aliases are not listed in `/ai-sitemap.xml`, the `Link`
  header or the API catalog, which keep the canonical paths. With no bundle
  cached the paths stay with your application.

## [0.9.0] - 2026-10-16

### Added

- **AI referrals on your own domain.** With the page-view counter on, a human
  view that arrives from an AI answer citing your site is now counted under
  the assistant that sent it (`chatgpt`, `claude`, `perplexity`, `gemini`,
  `copilot`), so Presence Analytics can show which pages AI answers send
  people to. The beacon script also sends the **host** of the referring page
  (only when it is another site, never the full URL) and the page's
  `utm_source` value. Your server looks them up in a list Globetrotters
  publishes — the host first, which wins, then the `utm_source` — and keeps
  only the platform, or `none`. The host and the `utm_source` value are never
  written to `buffer_dir`, logged or sent. `ai_browser` views always count as
  `none`.
- **`buffer_dir/ai-referrers.json`**, the AI referrer list (about 1 KB). It
  comes with the daily `<endpoint>/ranges` fetch that already brings the
  vendor ranges, but is kept in its own file: the beacon endpoint reads it
  only for a view that carries a referrer or a `utm_source`, and never loads
  `vendor-ranges.json`. While the list is missing or older than 14 days, every
  view counts as `none`.
- `gt:status` shows an **AI referrer list** row: fresh or stale, version,
  counts and age.

### Changed

- **The beacon script** posts `{p, r, u}` instead of `{p}` and is now 497
  bytes. It stays byte-identical to `gt-wordpress-plugin` 0.9.0's. A
  Content-Security-Policy nonce or hash you pinned to the old script must be
  updated. A `utm_source` over 100 characters is left out rather than cut, so
  a cut can never split an emoji; the endpoint likewise reads a value holding
  half an emoji as no value, and still counts the view.
- **Page-view records carry a `platform`** (`none` when unmatched), and a
  day's counts are kept per path, bucket and platform. The 2,000-paths-a-day
  cap still counts paths, so a path's platform rows are kept or folded into
  `(other)` together. Unattributed views keep their 0.8.x key, so a day
  opened before the upgrade keeps counting, and a day sealed before it is
  sent as `none`.

### Notes

- Upgrading is `composer update globetrotters-ai/symfony-bundle` with a
  `^0.9` constraint (a `^0.8` constraint does not pick up a new minor before
  1.0). No configuration change is needed. The first ranges check after the
  upgrade is made unconditionally, so the AI referrer list arrives with the
  next daily check even when the vendor ranges have not changed. Until then,
  views count as before, as `none`.

## [0.8.2] - 2026-10-15

### Added

- **`/.well-known/api-catalog`**, an RFC 9727 API catalog
  (`application/linkset+json`): one linkset entry anchored on your homepage,
  with `/llms.txt` as `service-doc` and the MCP card, the agent card and the AI
  catalog as `service-desc`. Generated from the cache on every request in the
  request's own URL space, never fetched, and listing only what this install
  serves; left to your application while no bundle is cached. It carries the
  artefacts' `nosniff`, `no-store` and `Access-Control-Allow-Origin: *`
  headers, is listed in `/ai-sitemap.xml`, and agent requests for it are
  reported to Presence Analytics.

### Changed

- **The homepage `Link` header leads with registered relations.** It now
  starts with `</.well-known/api-catalog>; rel="api-catalog"` and
  `</llms.txt>; rel="service-doc"`, which agent-readiness validators look for,
  followed by the `mcp`, `agent-card` and `ai-catalog` relations as before.

### Notes

- Upgrading is `composer update globetrotters-ai/symfony-bundle`: a `^0.8`
  constraint picks this release up, and no configuration change is needed.

## [0.8.1] - 2026-10-15

### Added

- **`subdomain_breadcrumb` names the presence host again.** Since 0.7.0 the
  `ai-catalog`, `mcp` and `agent-card` relations all resolve to the apex once
  cached, so the profile no longer pointed at the Globetrotters host from
  `<head>`. It now adds `<link rel="related" href="https://<presence host>/">`
  on every page.

## [0.8.0] - 2026-10-15

### Added

- **Site bot capture** (`reporting.site_capture.enabled`, on by default once
  reporting is configured). HTML pages of your application fetched by a
  probable bot are reported under a new `siteEvents` key of the flush
  envelope: user agent, page path (no query string), final status, size when
  known, and whether the visit came from a verified AI vendor address. Never an
  IP address, and nothing about human visitors: a request whose User-Agent
  looks like a browser is never written. Only `GET`/`HEAD` main requests with a
  `text/html` response are considered; the profiler, static assets, the
  page-view counter and the files this bundle serves itself are skipped. Site
  events share the event buffer and its bounds. They never trigger the
  opportunistic flush, so your own traffic does not pay for one.
- **AI vendor ranges**: the published crawler address ranges are fetched from
  `<reporting.endpoint>/ranges` with the ingest token at most once a day, from
  `gt:refresh` and the Scheduler's hourly refresh poll, whether or not a bundle
  is published, with `If-None-Match`. They are kept in
  `reporting.buffer_dir/vendor-ranges.json` (which survives `cache:clear`), and a
  failed fetch keeps the previous list. A list older than 14 days, or none,
  reports bot visits as unverified.
- **`captureContext` on every flush envelope**, heartbeat included: whether
  site capture is on, `symfony-http-cache` when the kernel runs behind
  `HttpCache`, the CDN or proxy markers seen on recent requests, and the vendor
  range list version and fetch date. Globetrotters derives the "complete" or
  "at least" confidence of the bot counts from it.
- `gt:status` shows the site capture state, site events sent, and the age of
  the vendor range list.

## [0.7.1] - 2026-10-15

### Changed

- **Reporting reads `GLOBETROTTERS_INGEST_ENDPOINT` and
  `GLOBETROTTERS_INGEST_TOKEN` by default.** Setting the two values Studio's
  install screen hands over is now enough: `reporting.endpoint` and
  `reporting.ingest_token` default to those variables (a missing one reads as
  unset, never as a container error). Until now they defaulted to `''`, so the
  variables did nothing unless `config/packages/globetrotters_ai_presence.yaml`
  also bound them, and the README's reporting section did not say so. A
  declared key still wins, so installs that bind them already are unchanged.
  An install that set the variables without the binding starts reporting.
- **`gt:status` names the variable it cannot see** instead of a bare "both
  are required".

## [0.7.0] - 2026-10-14

### Added

- **The apex now serves the four agent discovery files Globetrotters
  publishes:** `/agent.json`, `/AGENTS.md`, `/.well-known/ai-catalog.json` and
  `/.well-known/agent-skills/index.json`, on the same pull, validate, cache and
  serve path as `mcp.json`, byte for byte from the published copy. They are
  required artefacts of a refresh. The AI Readiness report counts them
  (`agent_spec_coverage`, `ai_catalog`, `agent_skills_index`) as handled by the
  agentic layer.
- **A homepage `Link` header** naming the MCP card, the agent card and the AI
  catalog (`link_headers`), on a `200` HTML response for `homepage_path` only,
  added next to any `Link` header the application sends.
- **`Agentmap: /.well-known/ai-catalog.json`** in the robots.txt block, while
  the catalog is cached.

### Changed

- `<link rel="ai-catalog">` now points at the apex copy instead of the
  Globetrotters host, since this install serves it.
- `/ai-sitemap.xml` lists the four new files.

## [0.6.1] - 2026-10-06

### Fixed

- **Reporting works when the web user and the flush's user differ.** Files
  in `buffer_dir` were left to the umask (`0644` under the usual `022`), so a
  cron job or worker running as another user could not take the flush lock,
  stamp the interval, count, seal or delete anything the web user had
  created: every run reported the lock as held, page views were pruned
  unsent and accepted events were re-sent forever. The directory is now
  created `2770` (setgid) and every file `0660`; the flush lock and the
  page-view files are opened read-only when they cannot be written (an
  `flock()` needs no write access, and they are replaced by rename), and the
  stamp is replaced rather than touched, which needed file ownership. Both
  users still have to share a group. **Upgrading:** where they differ, run
  `chmod 2770 <buffer_dir> && chmod 660 <buffer_dir>/*` once; `gt:status`
  names the event log or drop counter when the user running it cannot write
  them.
- **The Scheduler lane no longer leaves the artefacts unserved for a day or
  a week after a deploy.** The `gt` schedule fired the refresh every
  `refresh_interval`, first one full interval after the worker started, and a
  deploy or `cache:clear` empties the default pool's bundle and the
  schedule's checkpoint together. It now polls hourly and pulls when
  `refresh_interval` has elapsed, the due-check `gt:refresh` already applied
  under cron, so an emptied cache is refilled within the hour and a failed
  pull is retried hourly. A refresh is also due whenever no bundle is
  servable, so a pool that evicted the bundle but kept its state (Redis
  `allkeys-lru`) no longer waits out the interval, on either lane. A repointed `website_url` is also picked up on the
  next poll rather than at the next scheduled refresh.

### Security

- **`website_url` must be `https://`.** A cleartext value was fetched as is,
  letting anyone on the path rewrite what is published at the apex,
  homepage JSON-LD included. A literal non-https or scheme-less value now
  fails the container build; an env-bound one is refused at refresh, before
  anything is fetched, with the reason recorded for `gt:status` and the last
  good bundle kept serving.

## [0.6.0] - 2026-09-27

### Added

- **First-party human page-view counter, off by default.** Presence Analytics
  can now set agent traffic against how many people view each page of the
  site. Opt in with `reporting.page_views.enabled: true` (reporting must be
  configured) and place `{{ gt_ai_presence_beacon() }}` in your layout, or set
  `reporting.page_views.auto_inject: true` to have it inserted before
  `</body>` on every `200` HTML response. `gt_ai_presence_beacon()` takes an
  optional CSP nonce (`gt_ai_presence_beacon(csp_nonce('script'))`); the
  auto-injected copy has none. The script posts the page's path with
  `navigator.sendBeacon` to `/.well-known/globetrotters/pv` on your own site,
  once the page is shown (a Speculation Rules prerender waits for
  `prerenderingchange`); the bundle answers that path with an empty `204`
  before routing and the firewall whenever it is installed, and — with the
  counter on — counts it only when it is same-origin (a real `Origin` host;
  else `Sec-Fetch-Site: same-origin`, `Origin: null` counting as absent; else
  the `Referer` host) for a path Globetrotters accepts, sorts the visitor into `browser` or `ai_browser` and drops obvious
  bots, and answers `204` with the no-store headers. It never reads the client
  IP, never stores the User-Agent string and never sets a cookie — including
  one the host application adds to that response. Counts are kept per UTC day,
  path and bucket in `buffer_dir` (2000 distinct paths a day, the rest under
  `(other)`), and only a day that has ended is sent. Each increment replaces
  the day's file atomically, and gives up after a few milliseconds of lock
  contention rather than queueing PHP workers.
- **`pageViews` in the flush envelope.** Every flush first seals the closed
  days — assigning each record its id once, so a retry re-sends the same ids —
  and deletes days older than the backend's seven-day window, then sends up to
  2000 records beside the events. Records are deleted only after the endpoint
  accepts them. A page-view-only envelope (`events: []`) is valid, so the cron
  and Scheduler lanes carry page views with no agent traffic buffered, and on
  the `kernel.terminate` lane a beacon request, or a closed day waiting, can
  trigger the flush too. Sealing is idempotent across a crash (each sealed
  record remembers which open file it came from). With `page_views.enabled`
  off nothing is sealed or sent and nothing is deleted beyond the week-long
  window, so a process missing the setting cannot destroy the web tier's
  counts. Page-view records are halved before events when a batch is too
  big.
- `gt:status` shows whether the counter is on, the records waiting to be sent
  and the views counted on open days; `gt:presence:flush` reports page-view
  records alongside events.

## [0.5.0] - 2026-09-10

### Changed

- **The AI user-agent allow-list is now the canonical registry.** `/robots.txt`
  names 20 agents instead of 11, in the order and vendor casing of the
  Globetrotters AI user-agent registry, which every Globetrotters emitter now
  derives from. New names: `Claude-SearchBot`, `Perplexity-User`, `Googlebot`,
  `Bingbot`, `Applebot`, `Amazonbot`, `DuckAssistBot`, `Bytespider`,
  `cohere-ai`. `Anthropic-AI` is now spelled `anthropic-ai`, the vendor's own
  casing (robots matching is case-insensitive, so this changes nothing a
  crawler does).
- **Decorating `robots.txt` no longer changes what any crawler may fetch.**
  Naming an agent is not neutral: under RFC 9309 a crawler obeys only the
  group(s) naming it, so the `Allow: /` groups this block used to append
  released every named agent from the site's `User-agent: *` restrictions (a
  WordPress `Disallow: /wp-admin/`, a staging site's `Disallow: /`), and one
  appended for an agent the site already named merged with — and outranked —
  the site's own rules for it. Now agents the site names are never added
  (Applebot counts as named when Googlebot is, the fallback Apple documents),
  and every other agent inherits the site's wildcard rules, carried once in a
  single shared group. `Allow: /` over those rules is the explicit opt-in
  `robots.ai_agents: allow_all`, and it still never touches a group the site
  wrote. Groups are read the way Google reads them: only an `Allow` or
  `Disallow` line ends a user-agent section, so a `Content-Signal`,
  `Crawl-delay` or `Sitemap` line between two `User-agent` lines leaves them
  sharing the rules that follow, and a section the file leaves open is closed
  with a pathless `Disallow:` — which changes nothing — before the block is
  appended. `User-agent` values are matched on their product token
  (`GPTBot/1.1` and `GPTBot2` both name GPTBot), as Google's parser reads them.
- **Every named group carries its own `Content-Signal: search=yes,
  ai-input=yes`**, or the site's own wildcard `Content-Signal` when it has one.
  Per RFC 9309 §2.2.1 a crawler obeys only its own most-specific matching
  group, so a single copy at the top of the file would reach none of the named
  agents. `ai-train=yes` is a statement about the whole site and is now the
  explicit opt-in `robots.ai_train: true`; with both opt-ins the block is
  byte-for-byte the backend registry's.
- **The `kernel.terminate` flush fallback only runs on a served artefact
  request, and only where the response is already delivered.** It used to fire
  on any request once reporting was configured, and on runtimes that do not
  finish the response before `kernel.terminate` (mod_php, the CLI server) that
  put up to 20 seconds of ingest I/O into an ordinary visitor's response. It now
  needs a request for one of the six artefacts — never a page, `robots.txt`, the
  sitemap or the IndexNow key — and a runtime whose `Response::send()` finishes
  the request early: PHP-FPM, FrankenPHP or LiteSpeed. Elsewhere, cron or
  `symfony/scheduler` carry the flush.
- **The Scheduler asks for a flush every 5 minutes** instead of every 15; the
  shared 15-minute interval decides whether one is sent. Polling at exactly the
  interval raced the gate and could skip alternate flushes.

- **`robots.txt`'s `Sitemap:` line now names this site's own
  `/ai-sitemap.xml`**, not a `sitemap.xml` on the configured Globetrotters
  origin. A cross-host `Sitemap:` directive is ignored
  by Google and Bing without cross-domain verification, so the old line was
  inert rather than harmful — but in bundle mode the content is served from
  your apex, and that is where the sitemap belongs. The host comes from the
  request, so a site reachable on several hostnames gets the right line on
  each, with nothing to configure.

### Added

- A fixture test (`tests/Fixtures/robots-ai-user-agent-groups.txt`) that fails
  the build if the emitted block drifts from the backend registry's own output,
  byte for byte. The fixture is generated from that module, not typed.
- **A generated sitemap at `/ai-sitemap.xml`**, served once a bundle is cached:
  a `<urlset>` over your homepage plus every artefact this install is actually
  serving, in the URL space of the request it arrives on. It can never
  advertise a URL your site does not answer, and needs no configuration to know
  your domain. `robots.txt` declares it, which is how crawlers discover a
  sitemap anyway.
- **`/sitemap.xml` is never claimed.** That path is the site's — served by the
  application, a static file, or redirected onto an SEO bundle's index — and a
  six-URL artefact listing is no substitute for it. robots.txt takes a *list* of
  `Sitemap:` directives, so ours is additive to whatever the site declares. This
  matches `gt-wordpress-plugin`, which serves the same document at the same
  path for the same reason.
- Globetrotters publishes a per-tenant `sitemap.xml`, but every URL in it is in
  the *GT host* URL space and this bundle serves artefacts verbatim; building
  the listing locally is what keeps it and the serving in step by construction.
- The sitemap response carries `nosniff` and both `no-store` headers, and no
  `Access-Control-Allow-Origin` (a sitemap is fetched server-side by a crawler).
  Serving it is not recorded as agent traffic.
- `<lastmod>` on each artefact URL, dated from the new `content_changed_at`
  state value: it moves only when the pulled content actually changes, so a
  daily refresh that changed nothing does not restamp every URL as fresh. It is
  omitted until the install has seen a content change, and never set on the
  homepage — that is your page, edited independently of the bundle, so the
  bundle cannot vouch for its date.
- **`robots.ai_agents`** (`inherit` | `allow_all`, default `inherit`) and
  **`robots.ai_train`** (default `false`): the two explicit opt-ins described
  above.

### Fixed

- **Clearing or changing `website_url` stops serving the previous source.**
  The cache pool outlives a deploy, so an install that was cleared or
  repointed kept serving the last source's discovery files, homepage JSON-LD,
  sitemap and IndexNow key; only robots.txt stopped advertising them. The
  cached bundle now records the URL it was pulled from and is served only
  while that URL is configured. A refresh for the new URL drops it along with
  the state learned from it, and `gt:refresh` treats it as due at once, so the
  new source is published on the next cron run. A process with no
  `website_url` never deletes it, so a cron job missing the env var cannot
  take a correctly configured site dark. A bundle cached by 0.4.0 or
  earlier records no URL and keeps serving until its next refresh stamps it.
  Matches `gt-wordpress-plugin`.
- **The reporting endpoint must be `https://`.** Any URL was accepted, so an
  `http://` endpoint sent the bearer ingest token and every captured client IP
  in cleartext. A literal non-https `reporting.endpoint` now fails the
  container build; one bound to an env var reads as unconfigured at runtime,
  so nothing is captured and `gt:status` names the reason; and the ingest
  client refuses a non-https URL before sending anything. Matches
  `gt-wordpress-plugin`.
- **`HEAD /robots.txt` no longer returns a body, and describes the decorated
  `GET`.** Symfony empties a HEAD response's body before this bundle's
  `kernel.response` subscribers run, so the robots block was first appended to
  an already-emptied body, and then — once that was stopped — the HEAD kept the
  application's `ETag`, `Last-Modified` and `Content-Length` while the GET
  carried the decorated body's, which could needlessly invalidate a cached GET.
  The body is now captured before Symfony drops it, and a HEAD carries the
  decorated GET's entity-tag and length with no body, for app-served and
  generated robots alike. Decoration still runs after `CacheAttributeListener`,
  so a late-stamped `Last-Modified` is dropped on both methods, and conditional
  requests revalidate against the decorated tag on both.
- **A schema.json value can no longer hide the homepage.** The JSON-LD script
  escaped only `</`, so a value such as `<!--<script>` put the HTML parser into
  its double-escaped script state and the page after the injected tag was
  swallowed into the script. `<` and `>` are now written as JSON unicode
  escapes, which leaves the parser nothing to act on.
- **The Symfony 6.4 scheduler lane works.** The schedule called
  `processOnlyLastMissedRun()`, which only exists from Symfony 7.1, so the
  `gt` schedule failed to build on 6.4 LTS; nothing in the suite constructed it.
  It is now enabled only where available; on 6.4 missed runs replay one by one,
  which both handlers absorb.
- **A `200` that is not the artefact no longer replaces the last good
  bundle.** Required files were checked for status and size only, so a
  maintenance page answered with `200` was published as `schema.json` and the
  refresh reported success. Every JSON artefact must now parse to a JSON object
  (JSON-LD: an object or a list of node objects) before anything is stored; a
  failure keeps the whole previous generation, its `content_changed_at` and its
  IndexNow key. `llms.txt` is not held to any grammar.
- **Every flush lane honours the shared interval.** The flusher took the lock
  but never checked the interval, and the Scheduler lane called it directly, so
  a command flush followed a second later by a scheduled one sent two batches.
  The interval is now checked inside the lock for every lane; `--force` skips
  the interval but never the lock, and a "not due" or "already running" skip is
  reported as a skip rather than a failed flush.

### Notes

- Upgrading from 0.4.x is opt-in: on 0.x semver a minor bump is treated as
  breaking, so a `^0.4` constraint stays on 0.4.x until you move it to `^0.5`.
  That also holds back every fix above, including https-only reporting.
- A literal `http://` `reporting.endpoint` now fails the container build. One
  bound to an env var still builds but reads as unconfigured at runtime, so
  reporting stays off and `gt:status` says why. Use the `https://` endpoint
  Studio issues.
- `robots.txt` output changes on upgrade: more agents are named, and each now
  inherits your `User-agent: *` rules instead of getting `Allow: /`. Set
  `robots.ai_agents: allow_all` to grant them `Allow: /` again.
- `ArtefactCache` takes the configured `website_url` as a second constructor
  argument. Only code that builds it by hand is affected; the bundle wires it.

## [0.4.0] - 2026-09-09

### Added

- **IndexNow key serving.** When Globetrotters has issued your environment a
  key, the bundle serves it at `/<key>.txt` — the apex root, which is where
  IndexNow looks and the only location whose scope covers every artefact. This
  is what makes an apex install announceable at all: the apex is served by your
  own stack, so nothing Globetrotters hosts can supply the file there, and
  without it every publish announces only the weaker GT-hosted mirror.
- The key rides on the version marker your normal refresh already pulls, so
  there is nothing to configure. It is never a required fetched path and never
  enters the bundle content hash: a keyless environment syncs exactly as before,
  byte for byte, and a key appearing, rotating or being withdrawn cannot trip
  drift detection.
- A refresh whose marker carries no key **clears** any key previously stored, so
  a withdrawn key stops being served rather than lingering as a file that
  verifies nothing. A *failed* refresh changes nothing, matching stale-serve.
- The key response carries `nosniff` and both `no-store` headers — a cached copy
  of a rotated-away key fails verification for as long as it lives — but not
  `Access-Control-Allow-Origin`: it is fetched server-side by a search engine,
  so the cross-origin grant stays scoped to the discovery documents that need
  it. Serving it is not recorded as agent traffic.
- A value outside IndexNow's own key grammar (`[A-Za-z0-9-]{8,128}`) reads as no
  key at all, matching the backend's own check — the marker arrives over the
  network and the value decides both which path is answered and what its body
  is.

## [0.3.0] - 2026-09-09

### Added

- **Install profiles.** A `profile` option selects between `full_apex` (the
  previous and default behaviour — this site is the whole presence) and
  `subdomain_breadcrumb`, the both-lanes deployment the product recommends:
  keep serving the artefacts at the apex *and* link back to the presence
  published at the Globetrotters host, which is otherwise unreachable to a
  crawler that does not already know its name.
- **Breadcrumb injection, head markup only.** On `subdomain_breadcrumb` the
  bundle adds agent-discovery `<link>` relations to `<head>` and nothing else.
  Installing it stays transparent to your visitors: it never injects visible
  markup into a design it does not own. The visible anchor — the half that
  actually passes crawl authority — is available as
  `gt_ai_presence_breadcrumb_link()` for you to place inside your own layout.
- The three agent-discovery relations are emitted on **every HTML page**, since
  they name site-level surfaces and an agent may arrive anywhere.
  `rel="alternate"` stays on `homepage_path` alone, because it points at a
  document describing the destination rather than that page. Matches the
  WordPress plugin.
- Each discovery relation points at the canonical copy of its own file:
  root-relative for everything this install serves (so agents are sent to the
  apex copy that carries the index membership, not the mirror), absolute to the
  Globetrotters host only for `.well-known/ai-catalog.json`, which the apex
  bundle does not contain. Matches `Breadcrumbs::href()` in the WordPress
  plugin.
- `breadcrumb.anchor_text` (defaults to the destination name from `ai.json`) to
  set the wording of the anchor you place yourself.
- `gt_ai_presence_breadcrumb_head()` and `gt_ai_presence_breadcrumb_link()` Twig
  functions, for explicit placement of either half.

### Changed

- Rewriting a response body now **recomputes** its `ETag` from the injected bytes
  instead of dropping it, so an application that publishes an entity-tag keeps
  its conditional GETs through the JSON-LD, breadcrumb and `robots.txt`
  injections. The revalidation happens once, after every injection has run, so a
  client holding what was actually served gets a `304` while one holding a
  half-injected body correctly gets a fresh `200`. The weak/strong flavour is
  preserved, and a response that published no `ETag` is still left without one.
  `Last-Modified` and the digest headers are still dropped — a changed body says
  nothing about when the resource changed, and a subtly wrong digest is worse
  than none.

### Notes

- The canonical Globetrotters origin is **derived, never configured**: it is read
  from the cached `ai.json` on every refresh, so a custom-hostname activation or
  detach is picked up without a configuration change or a redeploy.
- The set of paths served locally is identical on both profiles. None of them is
  on the backend's offload list, so the profile changes the breadcrumb, not the
  footprint.
- Upgrading from 0.2.x is opt-in: on 0.x semver a minor bump is treated as
  breaking, so a `^0.2` constraint stays on 0.2.x until you move it to `^0.3`.
  Existing installs default to `full_apex` and behave exactly as before.

## [0.2.0] - 2026-08-25

First public release.

### Added

- Serves the apex artefact set — `/llms.txt`, `/ai.json`, `/schema.json`,
  `/.well-known/mcp.json`, `/.well-known/agent-card.json` and
  `/.well-known/globetrotters-apex-version.json` — from a `kernel.request`
  subscriber that runs before routing, so a catch-all controller, security
  bundle or reverse proxy cannot intercept them. Serving needs no filesystem
  write access.
- Scheduled refresh from the Globetrotters subdomain via `gt:refresh` (cron) or
  `symfony/scheduler`, with stale-serve: the cached bundle is only replaced by a
  fully successful pull, so an unreachable Globetrotters leaves the last known
  good version serving.
- Server-rendered, breakout-safe JSON-LD injection into the homepage, built from
  the cached `schema.json`, plus a `gt_ai_presence_head()` Twig function for
  explicit placement.
- `/robots.txt` decoration with the AI-crawler allow-list and a `Sitemap:`
  directive (or a generated `robots.txt` when the app has none).
- Agent-traffic reporting to the Globetrotters ingest endpoint, so an apex
  install shows up in Presence Analytics: a bounded NDJSON buffer, flush via
  `gt:presence:flush`, `kernel.terminate` and the scheduler, dropped-event
  accounting, and proxy/CDN-aware client IP resolution.
- `gt:status` for cache, refresh and reporting health.
- SSRF guard, 5-second timeout and 1 MiB per-file size cap on artefact fetches.
- `Access-Control-Allow-Origin: *` on every artefact response, so
  browser-context agent clients can read the public, unauthenticated discovery
  documents cross-origin.

### Security

- Artefact responses carry `X-Content-Type-Options: nosniff`,
  `Cache-Control: no-store, private` and `Surrogate-Control: no-store`, which
  survive Symfony's own `HttpCache`.
- Atomic cache publication: a failed pool write leaves no orphaned body items
  behind and never replaces the served bundle.
- Ingest acknowledgements must match exactly before a flush is treated as
  accepted.

[0.2.0]: https://github.com/globetrotters-ai/gt-symfony-bundle/releases/tag/v0.2.0
