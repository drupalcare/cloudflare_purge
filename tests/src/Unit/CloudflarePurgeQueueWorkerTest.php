<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolverInterface;
use Drupal\cloudflare_purge\Plugin\QueueWorker\CloudflarePurgeQueueWorker;
use Drupal\cloudflare_purge\PurgeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Queue\RequeueException;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\State\StateInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Tests the queue TTL discard branch in CloudflarePurgeQueueWorker.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeQueueWorker::class)]
#[Group('cloudflare_purge')]
class CloudflarePurgeQueueWorkerTest extends TestCase {

  /**
   * The next purge result in testOutageState(). NULL means an exception.
   */
  private ?CloudflarePurgeResult $purgeResult = NULL;

  /**
   * The state values in testOutageState().
   *
   * @var array<string, mixed>
   */
  private array $storedState = [];

  /**
   * Builds a worker wired with the given config values.
   *
   * @param array<string, mixed> $configMap
   *   Map of config key to value, returned by ImmutableConfig::get().
   * @param \Drupal\cloudflare_purge\PurgeInterface $purgeService
   *   The purge service mock.
   * @param \Drupal\Core\Logger\LoggerChannelInterface|null $logger
   *   An optional logger mock so callers can assert on log calls; a bare mock
   *   is created when omitted.
   * @param \Drupal\Core\Queue\QueueFactory|null $queueFactory
   *   An optional queue factory mock so callers can assert on requeue calls;
   *   a bare mock is created when omitted.
   * @param int $lastFullPurge
   *   The timestamp the state service reports for the last full zone purge; 0
   *   (the default) means no full purge has run.
   * @param \Drupal\cloudflare_purge\CredentialResolverInterface|null $credentialResolver
   *   An optional credential resolver; omitted means the worker gets none.
   * @param \Drupal\Core\State\StateInterface|null $state
   *   An optional state service, used instead of $lastFullPurge.
   *
   * @return \Drupal\cloudflare_purge\Plugin\QueueWorker\CloudflarePurgeQueueWorker
   *   The worker under test.
   */
  private function buildWorker(array $configMap, PurgeInterface $purgeService, ?LoggerChannelInterface $logger = NULL, ?QueueFactory $queueFactory = NULL, int $lastFullPurge = 0, ?CredentialResolverInterface $credentialResolver = NULL, ?StateInterface $state = NULL): CloudflarePurgeQueueWorker {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key) => $configMap[$key] ?? NULL);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('cloudflare_purge.settings')->willReturn($config);

    $logger ??= $this->createStub(LoggerChannelInterface::class);
    $queueFactory ??= $this->createStub(QueueFactory::class);

    if ($state === NULL) {
      $state = $this->createStub(StateInterface::class);
      $state->method('get')->willReturnCallback(
        static fn(string $key, $default = NULL) => $key === 'cloudflare_purge.last_purge_everything' ? $lastFullPurge : $default,
      );
    }

    return new CloudflarePurgeQueueWorker(
      [],
      'cloudflare_purge_tags',
      [],
      $purgeService,
      $logger,
      $queueFactory,
      $configFactory,
      $state,
      $credentialResolver,
    );
  }

  /**
   * Builds a credential resolver stub reporting the given auth method.
   *
   * @param string $method
   *   One of the CloudflarePurgeSettings::AUTH_* constants.
   *
   * @return \Drupal\cloudflare_purge\CredentialResolverInterface
   *   The stub.
   */
  private function resolverFor(string $method): CredentialResolverInterface {
    $resolver = $this->createStub(CredentialResolverInterface::class);
    $resolver->method('getAuthMethod')->willReturn($method);
    return $resolver;
  }

  /**
   * Runs one item that the purge service answers with the given result.
   *
   * Asserts the item is never requeued and returns the logged error lines.
   *
   * @param \Drupal\cloudflare_purge\CloudflarePurgeResult $result
   *   The purge result.
   * @param \Drupal\cloudflare_purge\CredentialResolverInterface|null $resolver
   *   The resolver handed to the worker.
   *
   * @return array<int, array{0: string, 1: array<string, mixed>}>
   *   Each error() call as [message, context].
   */
  private function runRefusal(CloudflarePurgeResult $result, ?CredentialResolverInterface $resolver): array {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')->willReturn($result);

    $errors = [];
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->method('error')->willReturnCallback(
      static function (string|\Stringable $message, array $context = []) use (&$errors): void {
        $errors[] = [(string) $message, $context];
      },
    );
    $logger->expects($this->never())->method('warning');

    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->expects($this->never())->method('get');

    $worker = $this->buildWorker([], $purgeService, $logger, $queueFactory, 0, $resolver);
    $worker->processItem(['tags' => ['node:1', 'secret:tag'], 'timestamp' => time(), 'retries' => 0]);
    return $errors;
  }

  /**
   * Relay mode: a refusal logs only the reason word and is not retried.
   */
  public function testRelayRefusalLogsReasonWordWithoutRetry(): void {
    $errors = $this->runRefusal(
      new CloudflarePurgeResult(FALSE, 403, CloudflarePurgeSettings::relayRefusalMessage('too_many_items')),
      $this->resolverFor(CloudflarePurgeSettings::AUTH_RELAY),
    );

    $this->assertSame([['Relay refused the purge request: @reason', ['@reason' => 'too_many_items']]], $errors);
  }

  /**
   * Relay mode: a 403 with no reason word logs "unknown", never the message.
   */
  public function testRelayRefusalWithoutWordLogsUnknown(): void {
    $errors = $this->runRefusal(
      new CloudflarePurgeResult(FALSE, 403, 'Purge relay sent an unexpected answer.'),
      $this->resolverFor(CloudflarePurgeSettings::AUTH_RELAY),
    );

    $this->assertSame([['Relay refused the purge request: @reason', ['@reason' => 'unknown']]], $errors);
  }

  /**
   * Bearer, legacy and no resolver keep the credentials text, no retry.
   */
  public function testAuthErrorOutsideRelayKeepsCredentialsText(): void {
    $expected = [['Authentication error while purging cache tags. Check credentials.', []]];
    foreach ([CloudflarePurgeSettings::AUTH_BEARER, CloudflarePurgeSettings::AUTH_LEGACY] as $method) {
      $errors = $this->runRefusal(new CloudflarePurgeResult(FALSE, 403, 'Forbidden'), $this->resolverFor($method));
      $this->assertSame($expected, $errors, $method);
    }
    $this->assertSame($expected, $this->runRefusal(new CloudflarePurgeResult(FALSE, 401, 'Unauthorized'), NULL));
  }

  /**
   * Feature disabled: an old item is still purged.
   */
  public function testFeatureDisabledStillPurgesOldItem(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())
      ->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $worker = $this->buildWorker(['queue_max_age_enabled' => FALSE], $purgeService);

    $worker->processItem([
      'tags' => ['node:1'],
      // Two hours old.
      'timestamp' => time() - 7200,
      'retries' => 0,
    ]);
  }

  /**
   * Feature enabled and item exceeds TTL: dropped without API call.
   */
  public function testEnabledAndOverTtlDropsWithoutApiCall(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->never())->method('purgeByTags');

    $worker = $this->buildWorker(
      [
        'queue_max_age_enabled' => TRUE,
        'queue_max_age' => 900,
      ],
      $purgeService,
    );

    $worker->processItem([
      'tags' => ['node:1'],
      // 30 minutes old, well past 15-minute TTL.
      'timestamp' => time() - 1800,
      'retries' => 0,
    ]);
  }

  /**
   * Feature enabled but item under TTL: still purged.
   */
  public function testEnabledAndUnderTtlStillPurges(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())
      ->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $worker = $this->buildWorker(
      [
        'queue_max_age_enabled' => TRUE,
        'queue_max_age' => 900,
      ],
      $purgeService,
    );

    $worker->processItem([
      'tags' => ['node:1'],
      // 1 minute old.
      'timestamp' => time() - 60,
      'retries' => 0,
    ]);
  }

  /**
   * Numeric-string timestamp (Redis-style queue payload) is honored.
   *
   * Regression test: a strict is_int() check would reset age to zero and
   * silently bypass the TTL discard. The worker must accept numeric strings.
   */
  public function testNumericStringTimestampIsHonored(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->never())->method('purgeByTags');

    $worker = $this->buildWorker(
      [
        'queue_max_age_enabled' => TRUE,
        'queue_max_age' => 900,
      ],
      $purgeService,
    );

    $worker->processItem([
      'tags' => ['node:1'],
      // 30-minute-old timestamp passed as a numeric string.
      'timestamp' => (string) (time() - 1800),
      'retries' => 0,
    ]);
  }

  /**
   * Detailed logging off: a successful purge is not logged.
   *
   * Regression test for #3606632: the worker previously logged an ungated
   * info() on every success, flooding dblog on auto-purge.
   */
  public function testSuccessfulPurgeNotLoggedWhenLoggingDisabled(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->never())->method('info');

    $worker = $this->buildWorker(['logging_enabled' => FALSE], $purgeService, $logger);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * Detailed logging on: a successful purge is logged once.
   */
  public function testSuccessfulPurgeLoggedWhenLoggingEnabled(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('info')
      ->with($this->stringContains('Queue worker purged'), $this->anything());

    $worker = $this->buildWorker(['logging_enabled' => TRUE], $purgeService, $logger);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * Feature enabled but TTL is zero (broken config): never discards.
   */
  public function testEnabledWithZeroTtlNeverDiscards(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())
      ->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $worker = $this->buildWorker(
      [
        'queue_max_age_enabled' => TRUE,
        'queue_max_age' => 0,
      ],
      $purgeService,
    );

    $worker->processItem([
      'tags' => ['node:1'],
      'timestamp' => time() - 7200,
      'retries' => 0,
    ]);
  }

  /**
   * Rate limiting suspends the queue without creating a duplicate item.
   *
   * Regression test: requeueing here as well as suspending would leave two
   * copies of the same tags in the queue, because core's cron queue runner
   * also releases the original claimed item back on SuspendQueueException.
   */
  public function testRateLimitSuspendsWithoutRequeueing(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, 429, 'Rate limited'));

    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->never())->method('createItem');

    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $worker = $this->buildWorker([], $purgeService, NULL, $queueFactory);

    $this->expectException(SuspendQueueException::class);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * A request that cannot work keeps the limited number of retries.
   *
   * No connection is involved, so waiting does not help and suspending would
   * hold back every other item.
   */
  public function testUnusableRequestIsRequeuedNotSuspended(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, 0, 'Invalid Zone ID format.', retryItems: []));

    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())
      ->method('createItem')
      ->with($this->callback(static fn(array $item): bool => $item['retries'] === 1))
      ->willReturn(1);

    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $this->buildWorker([], $purgeService, NULL, $queueFactory)
      ->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * An item covered by a later full purge is discarded, no API call.
   *
   * The item's timestamp (its freshest invalidation) predates the recorded
   * purge-everything, so the content is already gone from the zone.
   */
  public function testItemCoveredByFullPurgeIsDiscarded(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->never())->method('purgeByTags');

    // Item last invalidated an hour ago; a full purge ran 30 minutes ago.
    $worker = $this->buildWorker([], $purgeService, NULL, NULL, time() - 1800);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time() - 3600, 'retries' => 0]);
  }

  /**
   * An item newer than the last full purge is still purged.
   *
   * Positive control: content invalidated after the full purge is not covered
   * by it and must still be purged.
   */
  public function testItemNewerThanFullPurgeIsStillPurged(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())
      ->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    // Full purge ran an hour ago; this invalidation is fresh.
    $worker = $this->buildWorker([], $purgeService, NULL, NULL, time() - 3600);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * A failed retry re-queue throws RequeueException instead of losing the item.
   *
   * Regression test: on a retriable failure the worker creates a fresh retry
   * item and returns normally so core deletes the original. If that createItem
   * fails (FALSE), returning normally would drop the purge, so the worker
   * throws RequeueException and core keeps the original claimed item.
   */
  public function testRequeueFailureThrowsRequeueException(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, 400, 'Bad Request'));

    $queue = $this->createStub(QueueInterface::class);
    $queue->method('createItem')->willReturn(FALSE);

    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $worker = $this->buildWorker([], $purgeService, NULL, $queueFactory);

    $this->expectException(RequeueException::class);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * A retry re-queue that throws is also surfaced as RequeueException.
   *
   * Covers the other failure mode: the queue backend throws (rather than
   * returning FALSE) while creating the retry item.
   */
  public function testRequeueBackendExceptionThrowsRequeueException(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, 400, 'Bad Request'));

    $queue = $this->createStub(QueueInterface::class);
    $queue->method('createItem')->willThrowException(new \RuntimeException('Queue backend down'));

    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $worker = $this->buildWorker([], $purgeService, NULL, $queueFactory);

    $this->expectException(RequeueException::class);

    $worker->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * During an outage an item moves to the end, and the next one stops the run.
   *
   * Only one request is sent, and the copy is the same as the item.
   */
  public function testOutageMovesItemToTheEnd(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())
      ->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, 503, 'Unavailable'));

    $item = ['tags' => ['node:1'], 'timestamp' => time() - 60, 'retries' => 2];
    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())->method('createItem')->with($item)->willReturn(2);
    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $worker = $this->buildWorker([], $purgeService, NULL, $queueFactory);
    $worker->processItem($item);

    $this->expectException(SuspendQueueException::class);
    $worker->processItem(['tags' => ['node:2'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * An item that cannot be copied stays where it is.
   *
   * @param bool $throws
   *   Whether the queue throws an exception instead of returning FALSE.
   *
   * @dataProvider failingQueues
   */
  #[DataProvider('failingQueues')]
  public function testOutageKeepsItemThatCannotBeCopied(bool $throws): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')->willReturn(new CloudflarePurgeResult(FALSE, 0, 'No answer'));

    $queue = $this->createMock(QueueInterface::class);
    $create = $queue->expects($this->once())->method('createItem');
    $throws ? $create->willThrowException(new \RuntimeException('Queue backend down')) : $create->willReturn(FALSE);
    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $this->expectException(SuspendQueueException::class);
    $this->buildWorker([], $purgeService, NULL, $queueFactory)
      ->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
  }

  /**
   * Provides the two ways a queue can refuse an item.
   *
   * @return array<string, array{bool}>
   *   Whether the queue throws.
   */
  public static function failingQueues(): array {
    return ['returns FALSE' => [FALSE], 'throws' => [TRUE]];
  }

  /**
   * A failed item gets one attempt per run, after the other items had theirs.
   *
   * @param \Throwable|null $error
   *   The error of the purge service, or NULL for a refused request.
   *
   * @dataProvider purgeErrors
   */
  #[DataProvider('purgeErrors')]
  public function testOneAttemptPerRun(?\Throwable $error): void {
    $calls = [];
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')->willReturnCallback(static function (array $tags) use (&$calls, $error): CloudflarePurgeResult {
      $calls[] = $tags[0];
      if ($tags[0] === 'node:2') {
        return new CloudflarePurgeResult(TRUE, 200, 'ok');
      }
      return $error === NULL ? new CloudflarePurgeResult(FALSE, 400, 'Bad Request') : throw $error;
    });
    $entries = [];
    $record = static function (string|\Stringable $message, array $context = []) use (&$entries): void {
      $entries[] = strtr((string) $message, $context);
    };
    $logger = $this->createStub(LoggerChannelInterface::class);
    $logger->method('error')->willReturnCallback($record);
    $logger->method('warning')->willReturnCallback($record);

    $items = [];
    foreach (['node:1', 'node:2', 'node:3'] as $tag) {
      $items[] = ['tags' => [$tag], 'timestamp' => time(), 'retries' => 0];
    }
    $queue = $this->createStub(QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(static function (array $item) use (&$items): int {
      $items[] = $item;
      return count($items);
    });
    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    // One worker for all runs, as a runner that stays active has.
    $worker = $this->buildWorker([], $purgeService, $logger, $queueFactory);
    $runs = [];
    for ($run = 0; $run < 5; $run++) {
      $calls = [];
      try {
        while ($items !== []) {
          $worker->processItem($items[0]);
          array_shift($items);
        }
      }
      catch (SuspendQueueException) {
        // The item stays in the queue.
      }
      $runs[] = $calls;
    }

    $this->assertSame([
      ['node:1', 'node:2', 'node:3'],
      ['node:1', 'node:3'],
      ['node:1', 'node:3'],
      ['node:1', 'node:3'],
      [],
    ], $runs);
    $this->assertStringNotContainsString('made-up', implode("\n", $entries));
    $numbers = [];
    preg_match_all('~attempt \d/\d|after \d attempts~', implode("\n", $entries), $numbers);
    $this->assertSame(['attempt 1/4', 'attempt 2/4', 'attempt 3/4', 'after 4 attempts'], array_values(array_unique($numbers[0])));
    if ($error !== NULL) {
      $this->assertStringContainsString($error::class, $entries[0]);
    }
  }

  /**
   * The state of an outage is written only when it changes.
   */
  public function testOutageState(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('purgeByTags')->willReturnCallback(function (): CloudflarePurgeResult {
      return $this->purgeResult ?? throw new \RuntimeException('made-up text');
    });
    $writes = [];
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnCallback(function (string $key, mixed $default = NULL): mixed {
      return $this->storedState[$key] ?? $default;
    });
    $state->method('set')->willReturnCallback(function (string $key, mixed $value) use (&$writes): void {
      $this->storedState[$key] = $value;
      $writes[] = 'set';
    });
    $state->method('delete')->willReturnCallback(function (string $key) use (&$writes): void {
      unset($this->storedState[$key]);
      $writes[] = 'delete';
    });
    $queue = $this->createStub(QueueInterface::class);
    $queue->method('createItem')->willReturn(1);
    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $steps = [
      [new CloudflarePurgeResult(TRUE, 200, 'ok'), []],
      [new CloudflarePurgeResult(FALSE, 0, 'No answer'), ['set']],
      [new CloudflarePurgeResult(FALSE, 503, 'Server error'), ['set']],
      // The module's own rate limit has this status too.
      [new CloudflarePurgeResult(FALSE, 429, 'Rate limit'), ['set']],
      [new CloudflarePurgeResult(FALSE, 0, 'No valid Zone ID', retryItems: []), ['set']],
      [NULL, ['set']],
      [new CloudflarePurgeResult(FALSE, 400, 'Bad request'), ['set', 'delete']],
      [new CloudflarePurgeResult(TRUE, 200, 'ok'), ['set', 'delete']],
      [new CloudflarePurgeResult(FALSE, 502, 'Server error'), ['set', 'delete', 'set']],
      [new CloudflarePurgeResult(TRUE, 200, 'ok'), ['set', 'delete', 'set', 'delete']],
    ];
    foreach ($steps as $step => [$this->purgeResult, $expected]) {
      try {
        $this->buildWorker([], $purgeService, NULL, $queueFactory, 0, NULL, $state)
          ->processItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
      }
      catch (SuspendQueueException) {
        // The rate limit.
      }
      $this->assertSame($expected, $writes, "Step $step");
    }
    $this->assertSame([], $this->storedState);
  }

  /**
   * After a partial purge only the other tags are sent again.
   *
   * @param int $statusCode
   *   The status of the result.
   *
   * @testWith [0]
   *           [429]
   */
  #[TestWith([0])]
  #[TestWith([429])]
  public function testPartialPurgeKeepsTheOtherTags(int $statusCode): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->expects($this->once())->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult(FALSE, $statusCode, 'Purged 2 of 3 tags.', purgedCount: 2, retryItems: ['node:3']));
    $item = ['tags' => ['node:1', 'node:2', 'node:3'], 'timestamp' => time() - 60, 'retries' => 1];
    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())->method('createItem')->with(['tags' => ['node:3']] + $item)->willReturn(1);
    $queueFactory = $this->createStub(QueueFactory::class);
    $queueFactory->method('get')->willReturn($queue);

    $worker = $this->buildWorker([], $purgeService, NULL, $queueFactory);
    $worker->processItem($item);
    $this->expectException(SuspendQueueException::class);
    $worker->processItem(['tags' => ['node:3']] + $item);
  }

  /**
   * Provides the ways a purge can fail.
   *
   * @return array<string, array{\Throwable|null}>
   *   The error.
   */
  public static function purgeErrors(): array {
    return [
      'refused request' => [NULL],
      'exception' => [new \RuntimeException('made-up text')],
      'PHP error' => [new \TypeError('made-up text')],
    ];
  }

}
