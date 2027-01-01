<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\Cache\CacheTagFormatterInterface;
use Drupal\cloudflare_purge\Cache\CloudflareCacheTagInvalidator;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\PendingTagsStoreInterface;
use Drupal\cloudflare_purge\PurgeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a broken purge service never breaks cache tag invalidation.
 *
 * Every entity and config save invalidates cache tags. With auto-purge on,
 * the invalidator asks the purge service for credentials, which builds the
 * credential resolver and, with the Key module, key.repository. On 2026-12-09
 * a failure there (an \Error, not an \Exception) escaped invalidateTags() and
 * broke the save. The failure must be logged and contained.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflareCacheTagInvalidator::class)]
#[Group('cloudflare_purge')]
final class CacheTagInvalidatorFailureTest extends TestCase {

  /**
   * Builds the invalidator with auto-purge on and the given purge service.
   */
  private function buildInvalidator(PurgeInterface $purgeService, LoggerChannelInterface $logger, bool $flushOptIn = FALSE, ?PendingTagsStoreInterface $pendingTags = NULL): CloudflareCacheTagInvalidator {
    $configMap = [
      'auto_purge_enabled' => TRUE,
      'auto_purge_use_queue' => FALSE,
      'purge_everything_on_flush' => $flushOptIn,
    ];
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key) => $configMap[$key] ?? NULL);

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);

    $formatter = $this->createStub(CacheTagFormatterInterface::class);
    $formatter->method('selectForPurge')->willReturnArgument(0);

    return new CloudflareCacheTagInvalidator(
      $purgeService,
      $configFactory,
      $logger,
      $pendingTags ?? $this->createStub(PendingTagsStoreInterface::class),
      $formatter,
    );
  }

  /**
   * An \Error from the credential check is logged, not thrown.
   */
  public function testErrorInCredentialCheckIsContained(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->method('hasCredentials')->willThrowException(new \Error('key.repository could not be built'));
    $purgeService->expects($this->never())->method('purgeByTags');

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('error')->with($this->stringContains('@type'), ['@type' => 'Error']);

    $this->buildInvalidator($purgeService, $logger)->invalidateTags(['node:1']);
  }

  /**
   * An \Error from the purge call itself is logged, not thrown.
   */
  public function testErrorInPurgeIsContained(): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('hasCredentials')->willReturn(TRUE);
    $purgeService->method('purgeByTags')->willThrowException(new \Error('unexpected'));

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('error')->with($this->stringContains('@type'), ['@type' => 'Error']);

    $this->buildInvalidator($purgeService, $logger)->invalidateTags(['node:1']);
  }

  /**
   * The flush path contains an \Error from the credential check as well.
   */
  public function testErrorOnFlushIsContained(): void {
    $purgeService = $this->createMock(PurgeInterface::class);
    $purgeService->method('hasCredentials')->willThrowException(new \Error('key.repository could not be built'));
    $purgeService->expects($this->never())->method('purgeEverything');

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('error')->with($this->stringContains('@type'), ['@type' => 'Error']);

    $this->buildInvalidator($purgeService, $logger, TRUE)->purgeEverythingOnFlush();
  }

  /**
   * Tags stay pending when Cloudflare could not purge them right now.
   *
   * @param int $statusCode
   *   The status of the purge result. 0 means there was no answer.
   * @param string[] $expected
   *   The tags that must be pending after the invalidation.
   * @param string[]|null $retryItems
   *   The tags that the result names for a retry.
   *
   * @dataProvider purgeResults
   */
  #[DataProvider('purgeResults')]
  public function testTagsStayPendingAfterTemporaryFailure(int $statusCode, array $expected, ?array $retryItems = NULL): void {
    $purgeService = $this->createStub(PurgeInterface::class);
    $purgeService->method('hasCredentials')->willReturn(TRUE);
    $purgeService->method('purgeByTags')
      ->willReturn(new CloudflarePurgeResult($statusCode === 200, $statusCode, 'Result', retryItems: $retryItems));

    $pending = [];
    $store = $this->createStub(PendingTagsStoreInterface::class);
    $store->method('add')->willReturnCallback(static function (array $tags) use (&$pending): int {
      $pending = array_merge($pending, $tags);
      return count($tags);
    });

    $this->buildInvalidator($purgeService, $this->createStub(LoggerChannelInterface::class), FALSE, $store)
      ->invalidateTags(['node:1', 'node_list']);

    $this->assertSame($expected, $pending);
  }

  /**
   * Provides purge results, and the tags that must be kept.
   *
   * @return array<string, array{0: int, 1: string[], 2?: string[]}>
   *   The status code, the pending tags and the tags named for a retry.
   */
  public static function purgeResults(): array {
    return [
      'purged' => [200, []],
      'rate limit' => [429, ['node:1', 'node_list']],
      'server error' => [503, ['node:1', 'node_list']],
      'no answer' => [0, ['node:1', 'node_list']],
      'partly purged' => [0, ['node_list'], ['node_list']],
      'refused token' => [403, []],
      'bad request' => [400, []],
      'nothing was sent' => [0, [], []],
    ];
  }

}
