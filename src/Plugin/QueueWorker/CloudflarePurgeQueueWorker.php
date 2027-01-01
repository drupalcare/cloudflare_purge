<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge\Plugin\QueueWorker;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\RequeueException;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\cloudflare_purge\Cache\CloudflareCacheTagInvalidator;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolverInterface;
use Drupal\cloudflare_purge\PurgeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued Cloudflare cache purge operations.
 *
 * This queue worker handles deferred purge requests, which is useful for:
 * - High-traffic sites where immediate purging could slow down page saves
 * - Batching multiple purge requests to stay within rate limits
 * - Ensuring purge operations don't block user interactions.
 *
 * @QueueWorker(
 *   id = "cloudflare_purge_tags",
 *   title = @Translation("Cloudflare Cache Tag Purge"),
 *   cron = {"time" = 30}
 * )
 *
 * @package Drupal\cloudflare_purge\Plugin\QueueWorker
 */
#[QueueWorker(
  id: 'cloudflare_purge_tags',
  title: new TranslatableMarkup('Cloudflare Cache Tag Purge'),
  cron: ['time' => 30],
)]
final class CloudflarePurgeQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Maximum age of a queue item before logging a warning (1 hour).
   */
  private const MAX_AGE_WARNING = 3600;

  /**
   * Maximum retries before giving up on an item.
   */
  private const MAX_RETRIES = 3;

  /**
   * Whether the rest of this run must wait, mostly because of an outage.
   */
  protected bool $outage = FALSE;

  /**
   * The items that this run put back in the queue, keyed by hash.
   *
   * @var array<string, true>
   */
  protected array $requeued = [];

  /**
   * Constructs a CloudflarePurgeQueueWorker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\cloudflare_purge\PurgeInterface $purgeService
   *   The Cloudflare purge service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service, used to skip items already covered by a full purge.
   * @param \Drupal\cloudflare_purge\CredentialResolverInterface|null $credentialResolver
   *   The credential resolver, used to word a refusal for the active auth
   *   method. Optional so existing direct callers keep working; when omitted
   *   a refusal is logged as a credentials error.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected PurgeInterface $purgeService,
    protected LoggerChannelInterface $logger,
    protected QueueFactory $queueFactory,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected ?CredentialResolverInterface $credentialResolver = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('cloudflare_purge.purge'),
      $container->get('logger.channel.cloudflare_purge'),
      $container->get('queue'),
      $container->get('config.factory'),
      $container->get('state'),
      $container->get('cloudflare_purge.credential_resolver'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    // Core and Drush use one worker object for a whole run. Every other item
    // would fail too, so keep this one and stop the run after one request.
    if ($this->outage) {
      $this->outage = FALSE;
      $this->requeued = [];
      throw new SuspendQueueException('Cloudflare is not available');
    }

    // Validate data structure.
    if (!is_array($data)) {
      $this->logger->warning('Invalid queue item: expected array, got @type.', [
        '@type' => gettype($data),
      ]);
      return;
    }

    if (!isset($data['tags']) || !is_array($data['tags'])) {
      $this->logger->warning('Invalid queue item: missing or invalid tags.');
      return;
    }

    $tags = $data['tags'];
    // Accept any positive numeric timestamp; some queue backends serialize
    // ints as strings, and a strict is_int() check would silently reset the
    // age to zero, defeating the TTL discard for those items.
    $timestamp = (isset($data['timestamp']) && is_numeric($data['timestamp']) && (int) $data['timestamp'] > 0)
      ? (int) $data['timestamp']
      : time();
    $retries = (isset($data['retries']) && is_numeric($data['retries']) && (int) $data['retries'] >= 0)
      ? (int) $data['retries']
      : 0;

    $age = time() - $timestamp;

    // Discard items older than the configured TTL. The Cloudflare edge cache
    // would have expired the content anyway, so the API call is unnecessary.
    $config = $this->configFactory->get(CloudflarePurgeSettings::NAME);
    if ($config->get('queue_max_age_enabled') === TRUE) {
      $maxAge = (int) ($config->get('queue_max_age') ?? 0);
      if ($maxAge > 0 && $age > $maxAge) {
        // Use debug to avoid flooding watchdog on busy/backlogged sites,
        // which is exactly when this branch fires most often.
        $this->logger->debug('Discarded @count cache tag(s) from queue (age @age s exceeded TTL @ttl s).', [
          '@count' => count($tags),
          '@age' => $age,
          '@ttl' => $maxAge,
        ]);
        return;
      }
    }

    // Skip items already covered by a full zone purge. If every tag in this
    // item was last invalidated before the most recent purge-everything, the
    // content is already gone from Cloudflare and the API call would be
    // redundant. The item 'timestamp' is the freshest invalidation in the
    // batch, so this only fires when the whole batch predates the purge. This
    // replaces deleting the queue outright on purge-everything, which could
    // race with tags being drained into it while the purge was in flight.
    $lastFullPurge = (int) $this->state->get(CloudflareCacheTagInvalidator::LAST_FULL_PURGE_STATE_KEY, 0);
    if ($lastFullPurge > 0 && $timestamp < $lastFullPurge) {
      $this->logger->debug('Discarded @count cache tag(s) already covered by a full Cloudflare purge.', [
        '@count' => count($tags),
      ]);
      return;
    }

    // The queue is read in order, so every other item had its turn when a
    // requeued item comes back. Its next attempt is in the next run.
    if (isset($this->requeued[$this->itemHash($tags, $timestamp, $retries)])) {
      $this->requeued = [];
      throw new SuspendQueueException('The remaining Cloudflare purges are tried again in the next run');
    }

    // Log if item has been in queue for too long.
    if ($age > self::MAX_AGE_WARNING) {
      $this->logger->notice('Processing Cloudflare purge item that was queued @age seconds ago.', [
        '@age' => $age,
      ]);
    }

    // The retriable-failure message, set below when a retry is warranted. The
    // actual retry (handleFailure) runs after the try/catch so a
    // RequeueException raised while re-queueing propagates to core — which
    // releases the original, unchanged item — instead of being swallowed by
    // the generic catch here.
    $failureMessage = '';
    try {
      $result = $this->purgeService->purgeByTags($tags, FALSE);

      // Any answer ends an outage. A 429 can come from this module's own rate
      // limit, without a request, so it changes nothing.
      $status = $result->getStatusCode();
      if ($status > 0 && $status < 500 && !$result->isRateLimited()) {
        $this->storeOutage(FALSE);
      }

      if ($result->isSuccess()) {
        // Only record successful purges when detailed logging is enabled,
        // matching the API service and the Purge service. Auto-purge runs this
        // worker for every content save, so an ungated info() here floods
        // dblog even when the operator has left detailed logging off.
        if ($config->get('logging_enabled') === TRUE) {
          $this->logger->info('Queue worker purged @count cache tag(s) from Cloudflare.', [
            '@count' => count($tags),
          ]);
        }
        return;
      }

      // Handle rate limiting - suspend queue processing. Throwing
      // SuspendQueueException (rather than requeueing manually) makes core's
      // cron queue runner release this same claimed item back, unclaimed and
      // unchanged, instead of leaving a duplicate copy behind: requeueing
      // here as well would leave two copies of these tags in the queue once
      // core's catch block also releases the original.
      if ($result->isRateLimited()) {
        $this->logger->warning('Rate limited while purging cache tags. Suspending queue.');
        $left = $result->getRetryItems() ?: $tags;
        if (count($left) < count($tags)) {
          // Some tags were purged, so only the others are sent again.
          $this->moveToEnd(['tags' => $left] + $data);
          $this->outage = TRUE;
          return;
        }
        throw new SuspendQueueException('Cloudflare rate limit reached');
      }

      // Don't retry authentication errors. In relay mode the site holds no
      // Cloudflare credentials: a 403 is the relay refusing the request, so
      // log its reason word instead of pointing at credentials.
      if ($result->isAuthenticationError()) {
        if ($this->credentialResolver?->getAuthMethod() === CloudflarePurgeSettings::AUTH_RELAY) {
          $this->logger->error('Relay refused the purge request: @reason', [
            '@reason' => CloudflarePurgeSettings::relayRefusalReason($result->getMessage()),
          ]);
          return;
        }
        $this->logger->error('Authentication error while purging cache tags. Check credentials.');
        return;
      }

      // Cloudflare cannot be reached or has a server error. This does not use
      // up a retry, because it says nothing about the item.
      if ($result->isTemporaryFailure()) {
        $this->logger->warning('Cloudflare is not available: @message. Suspending queue.', [
          '@message' => rtrim($result->getMessage(), '.'),
        ]);
        $this->storeOutage(TRUE);
        $this->moveToEnd(['tags' => $result->getRetryItems() ?: $tags] + $data);
        $this->outage = TRUE;
        return;
      }

      // Retriable failure: fall through to handleFailure() below.
      $failureMessage = $result->getMessage();
    }
    catch (SuspendQueueException $e) {
      throw $e;
    }
    catch (\Throwable $e) {
      $this->logger->error('Cache tags could not be purged because of an unexpected error (@type). Check the Cloudflare credentials and the modules that provide them.', [
        '@type' => get_debug_type($e),
      ]);
      $failureMessage = 'Unexpected error (' . get_debug_type($e) . ')';
    }

    // Every path that reaches here assigned $failureMessage a string (success,
    // auth error, rate limiting and outages all returned or threw above).
    $this->handleFailure($tags, $timestamp, $retries, $failureMessage);
  }

  /**
   * Stores for hook_cron() whether Cloudflare is available.
   *
   * @param bool $outage
   *   TRUE when Cloudflare is not available.
   */
  private function storeOutage(bool $outage): void {
    $key = CloudflareCacheTagInvalidator::OUTAGE_STATE_KEY;
    if (($this->state->get($key) === TRUE) === $outage) {
      return;
    }
    $outage ? $this->state->set($key, TRUE) : $this->state->delete($key);
  }

  /**
   * Puts a copy of an item at the end of the queue.
   *
   * Core deletes the original when processItem() returns. A released item
   * would be the first one again in the next run, so an item that fails in
   * every run would hold back all the others.
   *
   * @param array<string, mixed> $data
   *   The item.
   *
   * @throws \Drupal\Core\Queue\SuspendQueueException
   *   When the queue does not take the copy, so core keeps the original.
   */
  private function moveToEnd(array $data): void {
    try {
      $itemId = $this->queueFactory->get(CloudflareCacheTagInvalidator::QUEUE_NAME)->createItem($data);
    }
    catch (\Throwable) {
      $itemId = FALSE;
    }
    if ($itemId === FALSE) {
      throw new SuspendQueueException('Cloudflare is not available');
    }
  }

  /**
   * Handles a failed purge attempt by requeueing with incremented retry count.
   *
   * @param array<int, string> $tags
   *   The cache tags that failed to purge.
   * @param int $timestamp
   *   The original queue timestamp.
   * @param int $retries
   *   The current retry count.
   * @param string $message
   *   The error message.
   */
  private function handleFailure(array $tags, int $timestamp, int $retries, string $message): void {
    if ($retries < self::MAX_RETRIES) {
      $this->logger->warning('Failed to purge cache tags (attempt @attempt/@max): @message. Requeueing.', [
        '@attempt' => $retries + 1,
        '@max' => self::MAX_RETRIES + 1,
        '@message' => $message,
      ]);
      // The original comes back when the queue does not take the new item.
      $this->requeued[$this->itemHash($tags, $timestamp, $retries)] = TRUE;
      $this->requeued[$this->itemHash($tags, $timestamp, $retries + 1)] = TRUE;
      $this->requeueWithRetry($tags, $timestamp, $retries + 1);
    }
    else {
      $this->logger->error('Queue worker failed to purge cache tags after @max attempts: @message', [
        '@max' => self::MAX_RETRIES + 1,
        '@message' => $message,
      ]);
    }
  }

  /**
   * Returns a hash that identifies a queue item.
   *
   * @param array<int, string> $tags
   *   The cache tags.
   * @param int $timestamp
   *   The queue timestamp.
   * @param int $retries
   *   The retry count.
   *
   * @return string
   *   The hash.
   */
  private function itemHash(array $tags, int $timestamp, int $retries): string {
    return hash('sha256', serialize([$tags, $timestamp, $retries]));
  }

  /**
   * Re-queues tags with updated retry count.
   *
   * On a retriable failure the worker creates a fresh queue item carrying an
   * incremented retry count and then returns normally, letting core delete the
   * original claimed item. If creating that fresh item fails, returning
   * normally would drop the retry entirely (core deletes the original), so
   * instead a RequeueException is thrown: core then releases the original item
   * unchanged, preserving the purge for a later attempt.
   *
   * @param array<int, string> $tags
   *   The cache tags to requeue.
   * @param int $timestamp
   *   The original queue timestamp.
   * @param int $retries
   *   The new retry count.
   *
   * @throws \Drupal\Core\Queue\RequeueException
   *   When the queue backend rejects the retry item, so core keeps the
   *   original claimed item instead of dropping the purge.
   */
  private function requeueWithRetry(array $tags, int $timestamp, int $retries): void {
    try {
      $queue = $this->queueFactory->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
      // QueueInterface::createItem() can return FALSE on a backend failure
      // without throwing.
      $itemId = $queue->createItem([
        'tags' => $tags,
        'timestamp' => $timestamp,
        'retries' => $retries,
      ]);
      if ($itemId === FALSE) {
        throw new RequeueException('The queue backend rejected the Cloudflare purge retry item.');
      }
    }
    catch (RequeueException $e) {
      $this->logger->error('Failed to requeue @count cache tag(s) for a Cloudflare purge retry; keeping the original queue item for a later attempt.', [
        '@count' => count($tags),
      ]);
      throw $e;
    }
    catch (\Exception $e) {
      // The backend threw while creating the retry item. Ask core to keep the
      // original claimed item rather than dropping the purge.
      $this->logger->error('Failed to requeue cache tags: @message', [
        '@message' => $e->getMessage(),
      ]);
      throw new RequeueException('Failed to enqueue the Cloudflare purge retry item.');
    }
  }

}
