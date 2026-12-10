<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\Cache\CacheTagFormatterInterface;
use Drupal\cloudflare_purge\Cache\CloudflareCacheTagInvalidator;
use Drupal\cloudflare_purge\PendingTagsStoreInterface;
use Drupal\cloudflare_purge\PurgeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelInterface;
use PHPUnit\Framework\Attributes\CoversClass;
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
  private function buildInvalidator(PurgeInterface $purgeService, LoggerChannelInterface $logger, bool $flushOptIn = FALSE): CloudflareCacheTagInvalidator {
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
      $this->createStub(PendingTagsStoreInterface::class),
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
    $logger->expects($this->once())->method('error');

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
    $logger->expects($this->once())->method('error');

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
    $logger->expects($this->once())->method('error');

    $this->buildInvalidator($purgeService, $logger, TRUE)->purgeEverythingOnFlush();
  }

}
