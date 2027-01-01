# Changelog

All notable changes to the Cloudflare Purge module will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.1.9] — 2027-01-01

### Changed
- **The five Drush purge commands now exit with code 1 when the purge failed.** This includes missing credentials, invalid input and a partial purge. They always exited with 0 before, so a deploy script that runs one of them and stops on errors can now stop where it used to continue.

### Fixed
- With automatic purging on and the queue off, tags that Cloudflare could not purge because of a connection error, a timeout, a server error or a rate limit are no longer lost. They are added to the pending tags, and cron purges them. When only some of the tags were purged, only the others are kept. A refused token is logged and not retried, as before.
- During a Cloudflare or network outage, the queue worker no longer uses all retries of an item in one cron run and then drops its tags. A connection error, a timeout or a server error now stops the run after one request and keeps the item. The item moves to the end of the queue, so an item that fails in every run does not hold back the others.
- The warning about a large number of waiting tags also appears when the queue is turned off and tags are waiting, and the Queued Tags page explains why they are waiting.
- A purge from the queue that fails for another reason is tried once in each cron run. Before, all its attempts could happen in one cron run.
- While Cloudflare is not available, new cache tags wait in the pending tags, without duplicates, so frequent cron runs no longer add an item each time. Cron adds them to the queue after Cloudflare answers again, or after six hours while the queue has fewer than 100 items. Tags do not wait when the age limit for queue items is on. The Queued Tags page explains this while it happens.
- When only some tags of a queue item were purged because of an outage or a rate limit, only the other tags are sent again.
- The log entry of a failed purge from the queue shows the correct number of attempts, which is four.
- The purge forms show an error message and write a log entry after every kind of unexpected error. Before, a PHP error stopped the page.
- Credentials with white space around them are accepted.
- Error log entries are shorter: one entry for each failed request, with the type of the error or the answer's status and message.

## [3.1.8] — 2026-12-31

Covers everything since 3.1.7, the last published release.

### Added
- **Relay mode for hosting providers**, and the new **Cloudflare Purge Relay** submodule (`cloudflare_purge_relay`) that provides it. A hosting provider can keep the Cloudflare zone ID and token itself and run a small relay next to each site. When the submodule is enabled and `settings.php` sets `$settings['cloudflare_purge_relay_socket']` to an absolute socket path, every purge is handed to that relay over a local Unix socket and the site holds no Cloudflare credentials. The relay receives one JSON request (`v`, `kind`, `items`) per purge: at most 100 items and 16384 bytes, a 2 second deadline, and never an authentication header. A relative path, an empty value or any value containing `://` keeps relay mode off.
- The settings form, the status report and the install requirements show "Relay mode" instead of a missing-credentials warning.
- `CredentialResolver::isRelayMode()` and the authentication method `relay`. `CredentialResolverInterface` gained no method, so existing implementations keep working.
- Unit and kernel tests for the relay client, the wire protocol, the credential resolver and the queue worker in relay mode.

### Changed
- In relay mode a refusal from the relay is logged with its reason word only, never a URL or cache tag, and the queue worker does not retry it. "busy", a socket error and a timeout are retried like any other transient failure.
- Without the submodule, or without the socket setting, behavior is unchanged: the normal credential checks apply.

### Fixed
- The purge service is now lazy (proxy class `Drupal\cloudflare_purge\ProxyClass\Purge`). The cache tag invalidator is built early on almost every request, and building the purge service with it pulled the credential resolver, `key.repository` and `entity_type.manager` into that early chain. An unrelated early error could then surface as a `ServiceCircularReferenceException` on `string_translation` and a 500 on every page. The real service is now built only when a purge or a credential check runs.
- With automatic purging on, a purge setup that cannot be built no longer makes a content or configuration save fail. The error is logged and the purge is skipped.

## [3.1.7] — 2026-11-27

Covers everything since 3.1.6, the last published release.

- New Cloudflare Purge logo: in the header band of every Cloudflare Purge admin page, and as `logo.png` (512 px square) for Project Browser and the drupal.org project page.
- Extend and Appearance pages: every module and theme description is a short, professional statement that begins with a verb; credits, links and version notes moved out of the info files.

### Security
- **The settings form no longer shows the saved API token or Global API key.**
  Both fields are password fields now, so the stored value is never written into
  the page. Leaving a field blank keeps the saved value, which also means a
  secret can no longer be cleared by emptying its field. On first setup the
  active credential is still required, checked on the server as well as in the
  browser. Entered values are trimmed before saving.

### Changed
- **Settings and purge forms redesigned.** Clearer sections with icons and
  card-style choices that follow the admin theme's colors. The Cloudflare logo
  and the old icons are removed; the module ships Material icons (Apache-2.0)
  instead. No setting was added, removed or renamed.

## [3.1.5] - 2026-10-11

### Fixed
- HTTP 500 on every page after an update, until caches were rebuilt (#3628961).
  CI runs the Drupal 12 job again.

## [3.1.4] - 2026-10-05

### Fixed
- Fatal error on Drupal 12 whenever the Cloudflare API returned an error. `CloudflarePurgeApi::makeRequest()` called `$e->hasResponse()` and `$e->getResponse()` inside `catch (RequestException $e)`. Guzzle 7 (Drupal 10 and 11) declares both on `RequestException`; Guzzle 8, which Drupal 12 ships, declares neither. A response is carried only by the new `ResponseException` and its subclasses (`BadResponseException`, `ClientException`, `ServerException`, ...), which still extend `RequestException` and so still reach the same catch. Every Cloudflare API *failure* on Drupal 12 therefore died with `Error: Call to undefined method GuzzleHttp\Exception\ClientException::hasResponse()` instead of returning a failed `CloudflarePurgeResult`. The module worked while the API succeeded and fataled when it errored: an invalid token, a rate limit or a 5xx. Verified against both vendor trees: Guzzle 7.9.2 declares `hasResponse()` at `RequestException.php:133`, Guzzle 8.1.0 declares it nowhere. The response is now resolved by feature detection, so one code path is correct on both majors.
- Verified by running the new tests against the unfixed code on Drupal 12.0-dev: 3 errors, one per exception shape. PHPStan at the project's level 5 drops from 20 errors to 18; the two that disappear are exactly these two calls.

- The three deprecations the test suite reported on Drupal 12 originated here, not in a dependency: `CloudflarePurgeEverything` implements `ConfirmFormInterface` and left `getQuestion()`, `getDescription()` and `getConfirmText()` untyped, so core warned that it "might add TranslatableMarkup as a native return type declaration in the future". Symfony's `DebugClassLoader` reports these, which makes them easy to misattribute to Symfony. All three now declare the native return type, matching `getCancelUrl(): Url` in the same class. Core declares no return type on any of them in Drupal 10, 11 or 12, so adding one in the implementation is valid on every supported version. Suite deprecations: 3 before, 0 after.

### Added
- Three unit tests covering the API error path, which had never been exercised: an error response is reported rather than fatal, an exception carrying no response is handled, and a response outside 4xx/5xx, where the two Guzzle majors disagree most, is still read. The 141-test suite passed throughout the defect because nothing had ever thrown a Guzzle exception at this client.

## [3.1.3] - 2026-08-20

### Fixed
- Fatal error on Drupal 10: `Interface "Drupal\Core\Cache\CacheTagsPurgeInterface" not found` (#3614126). 3.1.2 wired the flush-time zone purge through `CacheTagsPurgeInterface`, which core only added in 11.2, while the module still declares `^10` support. Because PHP resolves an `implements` clause when the class is compiled, `CloudflareCacheTagInvalidator`, a tagged `cache_tags_invalidator` service, so loaded on any cache-tag invalidation. It became fatal to autoload on Drupal 10, taking the site down. The flush purge is now triggered from `hook_cache_flush()` instead, which `drupal_flush_all_caches()` invokes at the same point in the flush on Drupal 10, 11 and 12 alike, so one code path serves every supported core version and the opt-in `purge_everything_on_flush` setting keeps working on all of them. Simply removing the interface (as an interim patch on the issue did) fixes Drupal 10 but silently disables the feature on 11.2+, because core dispatches the purge on an `instanceof` check.
- Verified by loading the class under a real Drupal 10.5.6 autoloader (fatal before, clean after) and by running the full suite on Drupal 11.4.5 and 12.0-dev.

### Changed
- `CloudflareCacheTagInvalidator::purge()` is renamed to `purgeEverythingOnFlush()`, since it is no longer a core interface method. Its behavior, guards and opt-in setting are unchanged. Internal to the module's own service; no configuration or API surface a site depends on changes.

### Added
- The test suite now runs on Drupal 10 as well as 11 and 12. Drupal 10 ships PHPUnit 9, which ignores PHP attributes, so `PrefixNormalizerTest`'s two `#[DataProvider]` methods received no arguments and errored with `ArgumentCountError`; they now carry the equivalent `@dataProvider` annotation as well, which PHPUnit 9 reads and 10+ ignores in favor of the attribute (verified: 18 tests, no duplicate rows, on PHPUnit 9.6, 11.5 and 12.5). `phpunit.xml` also dropped its `<source>` element, which is PHPUnit 10+ only and made PHPUnit 9 print "the configuration file did not pass validation" followed by "Test results may not be as expected" on every run.
- CI now runs the suite against every core version the module declares, not only the current one. The DA GitLab template tests current core by default (`OPT_IN_TEST_CURRENT`), with every other variant defaulting to off, which is how 3.1.2 shipped a class that was fatal on Drupal 10 with a fully green pipeline. `.gitlab-ci.yml` opts in to previous major (Drupal 10) and previous minor; neither job carries `allow_failure`, so a break on either now turns the pipeline red before a release rather than after it. Each variant needs two switches: `OPT_IN_TEST_*` decides whether the job exists and `_AUTORUN_*` decides whether it runs rather than waiting behind a manual prerequisite. Setting only the first produces a job that appears in the pipeline and is silently skipped.
- `CacheFlushPurgeWiringTest` kernel test asserting that a cache flush actually reaches the zone purge through the real container and hook dispatch, and that the invalidator does not implement a core-version-specific interface. The existing unit test calls the method directly, so it stayed green through both the Drupal 10 fatal and the "feature silently does nothing" regression; this test fails on either.

## [3.1.2] - 2026-07-18

### Added
- Deduplicated pending-tags merging for queued automatic purging (#3611366). Previously, every cache-tag invalidation created its own queue item immediately, so a client resaving the same item (or two separate items both invalidating a shared listing tag like `node_list`) piled up overlapping queue items. A real problem on hosting with infrequent cron (e.g. Upsun's 5-minute minimum). Invalidated tags are now merged into a deduplicated pending set (new `cloudflare_purge_pending_tags` table via `cloudflare_purge.pending_tags_store`) using a portable database `MERGE` (upsert); repeated invalidations of the same tag do not duplicate a row but do refresh its `last_invalidated` timestamp. `hook_cron()` drains all pending tags oldest-first (FIFO) into queue items batched at `CloudflarePurgeApi::MAX_BATCH_SIZE` via a new `cloudflare_purge.pending_tag_drainer` service, so however many overlapping invalidations occurred, the queue only ever gets the minimum number of items needed to cover the distinct pending tags. Draining runs on every cron regardless of the queue setting, so tags are never stranded, and the drain is guarded by a lock (renewed across large backlogs). The immediate (non-queue) purge path is unaffected.
- New "Queued Tags" review page (`/admin/config/cloudflare-purge/queued-tags`) showing the distinct pending tag count, the number of batched purge requests already in the Cloudflare purge queue, and the oldest pending tag's age, with a "Drain queued tags now" action that runs the same drain hook_cron() performs, without waiting for the next cron run. The page (and the drain action) also surface and clear tags left pending after queue mode is switched off, so nothing is stranded. Reachable by a purge operator or a Cloudflare Purge administrator, and linked from the admin menu.
- Unit and kernel test coverage for the new pending-tags store and drainer (`PendingTagsStoreTest`, `PendingTagDrainerTest`, `PendingTagDrainerFailureTest`), including regression tests pinning the "overlapping invalidations collapse into one purge" behavior, the re-invalidation TTL refresh, the freshest-in-batch queue timestamp, and the "queue backend rejects the item, pending rows survive" path.
- Queue-backlog advisory warnings (`cloudflare_purge.queue_backlog_advisor`), shown on both the Auto-Purge Settings and Queued Tags pages when automatic purging is queueing: if no rate limit is set and the estimated number of tags awaiting purge exceeds 1,000, or a rate limit is set but would take more than 10 minutes to clear the requests awaiting purge (queued items **plus** tags still pending a drain), a warning suggests checking the log for Cloudflare `429` responses and considering a full cache clear for one-off spikes. Either warning also recommends enabling "Discard queued items older than the configured TTL" when it's currently off. Deliberately advisory rather than enforced (no automatic cap was reintroduced). The module surfaces the signal, the site builder decides. Unit test coverage in `QueueBacklogAdvisorTest`.

### Fixed
- A Cloudflare rate-limit response (`429`) during queue processing duplicated the queue item: the worker manually requeued the tags with the same retry count and then threw `SuspendQueueException`, but core's cron queue runner also releases the original claimed item back on that exception, leaving two copies of the same tags in the queue. The worker no longer requeues manually; it relies on core's release of the original (unclaimed, unchanged) item, so rate limiting no longer amplifies queue growth. Added a regression test (`testRateLimitSuspendsWithoutRequeueing`).
- Drain-time data loss: the drainer deleted pending rows immediately after `QueueInterface::createItem()`, but that call can return `FALSE` on a backend failure without throwing, silently discarding the tags (gone from pending, never queued, never purged). The drainer now deletes rows only after a queue item is confirmed created, and stops (leaving the rest pending for the next run) otherwise (`PendingTagDrainerFailureTest`). The queue worker's retry path now throws `RequeueException` when its retry item cannot be created, so core keeps the original claimed item instead of dropping the purge (`testRequeueFailureThrowsRequeueException`).
- Drain-race data loss: a tag re-invalidated between the drainer reading it and deleting it could be lost. Drained rows are now deleted only when their `last_invalidated` has not advanced past the drained batch's timestamp, so a re-invalidation in that window keeps the row for the next drain (`testDeleteDrainedKeepsReInvalidatedRows`).
- TTL discard could drop freshly-changed content: a tag re-invalidated shortly before draining kept its original queued time, so the queue worker's optional "discard items older than the TTL" check treated it as stale and skipped the purge, leaving the edge serving the newly-changed content. Tags now carry a `last_invalidated` timestamp (refreshed forward-only on every re-invalidation, so a delayed out-of-order request can't move it backwards), and a drained queue item is aged from the freshest invalidation in its batch, so one older tag can no longer drag a batch of fresh tags below the TTL. Regression coverage in `QueueMaxAgeAfterDrainTest`.
- Merge-based inserts avoid a PostgreSQL hazard: the previous "insert, catch the unique-key violation" path raised a constraint exception inside the entity-save transaction, which on PostgreSQL aborts that whole transaction and could roll back the content save. The Merge API keeps the caller's path free of that exception.
- "Purge Everything" no longer deletes the purge queue and pending set outright, which raced with tags being drained in while the purge was in flight (they could be lost from both layers). Instead it records the time of the full purge in state; the queue worker then skips any queued tag purge whose invalidation predates it, already covered by the full purge, while anything invalidated at or after that instant is still purged. Same "no redundant API calls after a full purge" outcome, without the race (`PurgeEverythingCoverageTest`, `testItemCoveredByFullPurgeIsDiscarded`).
- The "Queued Tags" route is now reachable by administrators as well as purge operators, so the link to it from the (admin-only) Auto-Purge Settings form no longer resolves to a 403. The manual "Drain" button is shown only when tags are actually pending a drain; when only already-batched queue items remain, the page explains the queue worker will process them on cron.

### Changed
- `cloudflare_purge_update_9007()` now inlines its table definition instead of reading the live `hook_schema()`, per Drupal's update-hook guidance, so a future schema change upgrades cleanly. The table carries a `last_invalidated` column; `cloudflare_purge_update_9008()` adds it defensively for any site that installed an earlier build of the table without it.

## [3.1.1] - 2026-06-26

### Fixed
- Successful purges were logged at the `info` level regardless of the "Enable detailed logging" setting, so operators who left it off still saw watchdog entries on every content save (e.g. ~16 messages when saving a tag-rich homepage). The redundant success log in the low-level API client is removed (the Purge service already records successful operations, gated by the setting), and the queue worker now honors `logging_enabled` for its success log. Errors and warnings are still always logged, and no service signatures change. (#3606632)
- Users with only the "Perform manual Cloudflare purge operations" permission could not reach the purge forms through the admin menu, because the top-level menu link resolved access via the credentials route (which requires "Administer Cloudflare Purge"). The section now uses a neutral landing route (`cloudflare_purge.admin_config`) gated by the union of the module's permissions, so the menu is reachable by anyone holding at least one Cloudflare Purge permission; each child link still enforces its own permission. (#3606643)

## [3.1.0] - 2026-06-14

### Added
- In-page tab-style navigation linking every Cloudflare Purge admin page (Credentials, Auto-Purge, the four purge forms, Purge Everything, Purge History, Plans & Limits), built from a single `CloudflarePurgeLinks` source of truth. Links the current user cannot access are hidden, the current page is the active tab, and the styling inherits the admin theme palette (light/dark) with an orange active underline.
- "Plans & Limits" reference page (`/admin/config/cloudflare-purge/limits`) listing Cloudflare purge limits and rate limits by plan, each with its authoritative source URL and last-verified date.
- Configurable purge-history display limit (`history_limit`, default 100, on the Auto-Purge Settings page) controlling how many recent entries the Purge History page shows.
- "Clear history" action on the Purge History page: a confirmation form that deletes only the module's own log entries (watchdog type `cloudflare_purge`), behind the `administer cloudflare purge` permission. The history page is now marked uncacheable and shows context-aware empty states (Database Logging disabled vs. detailed logging off vs. genuinely empty).
- Automatic batching of large purge requests across all entry points. The Purge service now owns splitting a list into Cloudflare-sized batches (`CloudflarePurgeApi::MAX_BATCH_SIZE`, 100): it sanitizes the whole list once (so de-duplication spans the entire input), splits it, runs each batch with a per-request rate-limit check, and returns an aggregate result. A new shared `ItemBatcher` helper is the single source of truth for the sanitize + chunk policy, used by the API, the Purge service, the cache-tag invalidator (queue mode), and the Drush command. **Behavior change:** the four purge forms (URL, Cache Tag, Prefix, Hostname) no longer reject submissions of more than 100 items. They accept any number and the service batches them, reporting "Purged X of Y" (and a partial-success warning if the rate limit is reached part-way, so the remainder can be resubmitted shortly). Help text updated accordingly. Drush and the auto-purge invalidator now hand the full list to the purge service instead of pre-chunking, so the batching/short-circuit logic applies across the whole command input (auto-purge queue items remain one batch each so they drain within the rate limit). A multi-batch run continues past a single failed batch (purging as much as possible) but short-circuits on operation-wide failures: a reached rate limit (the module's own limiter *or* a Cloudflare `429`) or an authentication error (`401/403`), instead of firing every remaining batch; the aggregate result preserves that status code so callers can still classify it via `isRateLimited()` / `isAuthenticationError()`. A malformed Zone ID is now caught up front (reusing `CloudflarePurgeApi::ZONE_ID_PATTERN`) so it fails fast with one clear message rather than being re-rejected per batch.
- Unit test coverage for batching: `ItemBatcherTest` (sanitize/chunk), `PurgeBatchingTest` (single-batch verbatim result, multi-batch aggregation, cross-batch de-duplication, rate-limit partial), plus golden-master characterization tests (`BatchingCharacterizationTest`, `CacheTagInvalidatorBatchingTest`) that pinned the pre-refactor behavior.
- Cache-Tag header size management to prevent oversized headers (issue #3598876). On tag-rich pages (Layout Builder, Site Studio, large listings) the auto-purge `Cache-Tag` header could grow very large; while Cloudflare itself allows up to 16 KB, intermediate web servers and proxies often enforce lower (~8 KB) header limits, causing a 5xx with no PHP error logged. A new shared `CacheTagFormatter` service (single source of truth used by the response subscriber, the cache tag invalidator, and the purge service) now: (1) emits only purgeable entity-type tags in the header by default (`auto_purge_filter_header_tags`); and this setting governs the purge path too, so the header and the tag-purge call always act on the same tag set (even when filtering is disabled), (2) optionally hashes tags identically on the header and purge sides so tag purges still match at Cloudflare (`auto_purge_hash_tags` + `auto_purge_hash_length`), and (3) caps the header at a configurable byte limit, dropping excess tags and logging a warning instead of emitting an over-limit header (`auto_purge_header_max_bytes`, default 7168). New config is added by `cloudflare_purge_update_9005()` with safe defaults (filtering on, hashing off).
- Unit test coverage for the cache tag formatter (`CacheTagFormatterTest`): filtering, prefix/hash wire transform, the header↔purge consistency invariant, and the size guard.
- Optional TTL-based discard for queued purge items (`queue_max_age_enabled` + `queue_max_age`). When enabled, the queue worker drops items older than the configured age (default 900s) so a rate-limited queue cannot grow without bound. Disabled by default; intended to match the site's Cloudflare "Cache Everything" TTL since the edge would have expired the content anyway. Discard events are logged at the `debug` level to avoid flooding watchdog on backlogged sites. Requires a cache rebuild after upgrade because the queue worker now depends on `config.factory`.
- Unit test coverage for the queue worker's TTL discard branch (`CloudflarePurgeQueueWorkerTest`).
- Rate limiting implementation that actually uses the `rate_limit_enabled` and `rate_limit_per_minute` configuration settings
- Proper retry tracking in queue worker with incremented retry counter
- Retries field initialization when queueing cache tags
- Credential validation check before auto-purge to prevent unnecessary errors

### Changed
- Updated documentation to reflect Cloudflare's April 2025 policy change: all purge methods (tag, prefix, hostname) now available on all plans including Free tier
- Updated UI warnings and help text to show accurate rate limits for Free tier (5 requests/minute)
- Queue worker now properly tracks retry attempts by creating new queue items with incremented retry count
- Forms now use `Url::fromRoute()` instead of hard-coded paths for credential links
- Made `CloudflarePurgeForm` class final for consistency with other form classes
- Controller and module file now use `Url::fromRoute()` instead of hard-coded paths
- Replaced error-suppressed `@unserialize()` with proper try-catch block
- Internal refactor for single source of truth (no behavior change): default config now ships from `config/install`; the config name and auth/storage constants moved to a dedicated `CloudflarePurgeSettings` class (the `CloudflarePurgeForm::SETTINGS`/`AUTH_*`/`STORAGE_*` constants remain as deprecated aliases); credential, auth-method and storage-method resolution extracted into a shared `CredentialResolver` service used by both the purge service and the settings form; textarea parsing across the four purge forms extracted into a `LineInputParser` helper; the Zone ID validation pattern is now a single `CloudflarePurgeApi::ZONE_ID_PATTERN` constant; the purge-history watchdog query moved out of `CloudflarePurgeController` into a dedicated `cloudflare_purge.history` service (`PurgeHistory`) so data access lives in one place (page output unchanged).

### Deprecated
- `CloudflarePurgeForm::SETTINGS`, `::AUTH_BEARER`, `::AUTH_LEGACY`, `::STORAGE_PLAIN`, `::STORAGE_KEY` are deprecated in favor of the equivalent constants on `\Drupal\cloudflare_purge\CloudflarePurgeSettings`. The old constants still work (they alias the new ones).

### Security
- Fixed information disclosure: exception messages no longer shown to users (logged instead)
- Added Zone ID format validation in credentials form to prevent invalid input
- Added explicit permission check in controller for defense-in-depth
- Added security warning when using plain text credential storage
- Documented rate limiting limitations for multi-server/load-balanced environments

### Fixed
- Purge requests larger than 100 items no longer silently drop the excess. The API layer previously capped a request at 100 items with `array_slice()` and discarded the rest with no log, turning an oversized request into a partial purge with no trace, and the four UI forms blocked the case entirely by rejecting more than 100 items. Large lists are now batched automatically (see Added) and the API's per-request cap is retained only as a defensive backstop that logs a warning if a caller ever over-feeds it.
- Oversized `Cache-Tag` header no longer causes 5xx errors on tag-rich pages (issue #3598876). Previously the response subscriber emitted every Drupal cache tag, raw and unbounded; a page with a few hundred tags produced a multi-KB header that the web server/CDN rejected. The header is now filtered, optionally hashed, and size-capped (see Added). This also resolves the header/purge asymmetry: the tags emitted in the header now match exactly the tags sent to the purge API.
- Purge by prefix no longer fails with Cloudflare error 1119 ("URI scheme provided in prefix … URI schemes must not be provided"). The UI form and Drush command previously *required* a full URL with a scheme, while Cloudflare *rejects* schemes, making prefix purging impossible. Prefixes are now accepted with or without a scheme and normalized to `host/path` (scheme stripped) before the API call, via a new shared `PrefixNormalizer` helper used by the form, the Drush command, and the purge service. Path-only values without a host are rejected with a clear message.
- Queue worker now accepts numeric-string `timestamp` and `retries` payload fields. Previously the strict `is_int()` check silently reset the age to zero on queue backends that serialize integers as strings (e.g. some Redis-backed queues), which would have defeated the new TTL discard for those items.
- Unit tests updated to match current API methods (`purgeEverything`, `purgeByUrls`, etc.)
- Unit tests updated to test multi-URL form validation correctly
- Queue worker retry counter now properly increments on failed attempts
- Auto-purge now checks for configured credentials before attempting to purge
- Controller history page now handles malformed serialized data gracefully

### Removed
- Unused `purgeAll()` controller method and related code
- Unused service dependencies from controller (RequestStack, Purge)

## [1.0.0] - Initial Release

### Added
- Support for all Cloudflare purge methods:
  - Purge Everything
  - Purge by URL (automatically batched)
  - Purge by Cache Tags (all plans)
  - Purge by URL Prefix (all plans)
  - Purge by Hostname (all plans)
- Two authentication methods:
  - Bearer Token (recommended)
  - Legacy API Key + Email
- Three-tier credential storage:
  - settings.php override (highest priority, recommended for production)
  - Key module integration (secure storage)
  - Plain text configuration (backward compatibility)
- Automatic cache tag invalidation via CacheTagsInvalidatorInterface
- Queue support for deferred/batched purge operations
- Drush 13 commands with PHP attributes:
  - `drush cf-purge-all` - Purge entire cache
  - `drush cf-purge-url` - Purge specific URLs
  - `drush cf-purge-tags` - Purge by cache tags
  - `drush cf-purge-prefixes` - Purge by URL prefix
  - `drush cf-purge-hosts` - Purge by hostname
- Cache-Tag response header integration
- Purge history page with watchdog integration
- Configuration forms with validation
- Comprehensive logging
- Status page requirements check
- Support for Drupal 10 and 11
- PHP 8.1+ with strict typing
