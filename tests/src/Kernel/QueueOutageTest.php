<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Kernel;

use Drupal\cloudflare_purge\Cache\CloudflareCacheTagInvalidator;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\Hook\CloudflarePurgeHooks;
use Drupal\cloudflare_purge\PurgeInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what one run of core's cron leaves in the queue during an outage.
 *
 * @group cloudflare_purge
 */
#[Group('cloudflare_purge')]
#[RunTestsInSeparateProcesses]
class QueueOutageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'cloudflare_purge'];

  /**
   * Whether the made-up Cloudflare answers in testNewTagsWaitDuringOutage().
   */
  private bool $available = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['cloudflare_purge']);
    $this->installSchema('cloudflare_purge', ['cloudflare_purge_pending_tags']);
  }

  /**
   * Tags that were not purged are still queued after cron.
   *
   * @param int $statusCode
   *   The status of every purge result. 0 means there was no answer.
   * @param int $expectedItems
   *   The number of queue items that must remain.
   * @param int $expectedCalls
   *   The number of purge requests that one cron run may send.
   *
   * @dataProvider purgeResults
   */
  #[DataProvider('purgeResults')]
  public function testOneCronRun(int $statusCode, int $expectedItems, int $expectedCalls): void {
    $calls = 0;
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $purge->method('purgeByTags')->willReturnCallback(static function () use (&$calls, $statusCode): CloudflarePurgeResult {
      $calls++;
      return new CloudflarePurgeResult($statusCode === 200, $statusCode, 'Result');
    });
    $this->container->set('cloudflare_purge.purge', $purge);

    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $queue->createItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);

    $this->container->get('cron')->run();

    $this->assertSame(
      ['items' => $expectedItems, 'calls' => $expectedCalls],
      ['items' => $queue->numberOfItems(), 'calls' => $calls],
    );
  }

  /**
   * An item that fails in every run does not hold back the others.
   */
  public function testFailingItemDoesNotBlockTheQueue(): void {
    $calls = [];
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $purge->method('purgeByTags')->willReturnCallback(static function (array $tags) use (&$calls): CloudflarePurgeResult {
      $calls[] = $tags[0];
      return $tags[0] === 'node:1' ? new CloudflarePurgeResult(FALSE, 503, 'Result') : new CloudflarePurgeResult(TRUE, 200, 'Result');
    });
    $this->container->set('cloudflare_purge.purge', $purge);

    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $items = [];
    foreach (['node:1', 'node:2', 'node:3'] as $tag) {
      $items[$tag] = ['tags' => [$tag], 'timestamp' => time() - 60, 'retries' => 1];
      $queue->createItem($items[$tag]);
    }

    $this->container->get('cron')->run();
    $firstRun = $calls;
    $this->assertSame(['node:1'], $firstRun, 'The first run stops after one request.');
    $this->assertSame(3, $queue->numberOfItems(), 'Nothing is lost.');

    $this->container->get('cron')->run();
    $this->assertSame(['node:1', 'node:2', 'node:3', 'node:1'], $calls);
    $this->assertSame(1, $queue->numberOfItems());
    $item = $queue->claimItem();
    $this->assertIsObject($item);
    $this->assertSame($items['node:1'], $item->data, 'The failing item is kept as it was.');
  }

  /**
   * One item that always fails does not hold back the other tags for good.
   */
  public function testTagsWaitForLimitedTime(): void {
    $purged = [];
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $purge->method('purgeByTags')->willReturnCallback(static function (array $tags) use (&$purged): CloudflarePurgeResult {
      if (in_array('node:1', $tags, TRUE)) {
        return new CloudflarePurgeResult(FALSE, 503, 'Result');
      }
      $purged = array_merge($purged, $tags);
      return new CloudflarePurgeResult(TRUE, 200, 'Result');
    });
    $this->container->set('cloudflare_purge.purge', $purge);
    $pending = $this->container->get('cloudflare_purge.pending_tags_store');
    $cron = $this->container->get('cron');

    $pending->add(['node:1']);
    $cron->run();
    $pending->add(['node:2']);
    $cron->run();
    $this->assertSame(1, $pending->count(), 'The new tag waits.');

    $this->container->get('database')->update('cloudflare_purge_pending_tags')
      ->expression('created', '[created] - 21600')
      ->execute();
    $cron->run();
    $this->assertSame(0, $pending->count());
    $cron->run();
    $this->assertContains('node:2', $purged);
  }

  /**
   * When new tags wait during an outage, and when they do not.
   */
  public function testWhenTagsWait(): void {
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $purge->method('purgeByTags')->willReturn(new CloudflarePurgeResult(FALSE, 503, 'Result'));
    $this->container->set('cloudflare_purge.purge', $purge);
    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $pending = $this->container->get('cloudflare_purge.pending_tags_store');
    $config = $this->config('cloudflare_purge.settings');
    $hooks = new CloudflarePurgeHooks();
    $waiting = function (int $age, int $items, bool $ageLimit) use ($queue, $pending, $config, $hooks): int {
      $queue->deleteQueue();
      for ($i = 0; $i < $items; $i++) {
        $queue->createItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
      }
      $config->set('queue_max_age_enabled', $ageLimit)->save();
      $this->container->get('state')->set('cloudflare_purge.outage', TRUE);
      $pending->add(['node:2']);
      $this->container->get('database')->update('cloudflare_purge_pending_tags')
        ->fields(['created' => time() - $age])
        ->execute();
      $hooks->cron();
      $count = $pending->count();
      $this->container->get('database')->truncate('cloudflare_purge_pending_tags')->execute();
      return $count;
    };

    $this->assertSame(1, $waiting(60, 1, FALSE), 'A new tag waits.');
    $this->assertSame(0, $waiting(60, 1, TRUE), 'With the age limit on, waiting would drop the tag.');
    $this->assertSame(0, $waiting(-2592000, 1, FALSE), 'A server clock that was set back does not hold a tag.');
    $this->assertSame(0, $waiting(21600, 99, FALSE), 'An old tag is added to the queue.');
    $this->assertSame(1, $waiting(21600, 100, FALSE), 'A long queue gets no more items during an outage.');
  }

  /**
   * New tags wait in the pending table until Cloudflare answers again.
   */
  public function testNewTagsWaitDuringOutage(): void {
    $purged = [];
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $purge->method('purgeByTags')->willReturnCallback(function (array $tags) use (&$purged): CloudflarePurgeResult {
      if (!$this->available) {
        return new CloudflarePurgeResult(FALSE, 0, 'Result');
      }
      $purged = array_merge($purged, $tags);
      return new CloudflarePurgeResult(TRUE, 200, 'Result');
    });
    $this->container->set('cloudflare_purge.purge', $purge);
    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $pending = $this->container->get('cloudflare_purge.pending_tags_store');
    $state = $this->container->get('state');
    $cron = $this->container->get('cron');

    $counts = [];
    foreach (['node:1', 'node:2', 'node:3'] as $tag) {
      $pending->add([$tag, 'node_list']);
      $cron->run();
      $counts[] = [$queue->numberOfItems(), $pending->count()];
    }
    $this->assertSame([[1, 0], [1, 2], [1, 3]], $counts, 'The queue does not grow, and a tag waits only once.');

    $this->available = TRUE;
    $cron->run();
    $cron->run();
    $this->assertSame([0, 0], [$queue->numberOfItems(), $pending->count()]);
    sort($purged);
    $this->assertSame(['node:1', 'node:2', 'node:3', 'node_list', 'node_list'], $purged);
    $this->assertNull($state->get('cloudflare_purge.outage'));

    // Without a queue item nothing would ask Cloudflare again.
    $state->set('cloudflare_purge.outage', TRUE);
    $pending->add(['node:4']);
    $cron->run();
    $this->assertSame([0, 0], [$queue->numberOfItems(), $pending->count()]);
    $this->assertContains('node:4', $purged);

    $state->set('cloudflare_purge.outage', TRUE);
    $this->container->get('module_handler')->loadInclude('cloudflare_purge', 'install');
    cloudflare_purge_uninstall();
    $this->assertNull($state->get('cloudflare_purge.outage'));
  }

  /**
   * Provides purge results.
   *
   * @return array<string, array{int, int, int}>
   *   The status code, the remaining items and the purge requests.
   */
  public static function purgeResults(): array {
    return [
      'purged' => [200, 0, 1],
      'rate limit' => [429, 1, 1],
      'server error' => [503, 1, 1],
      'no answer' => [0, 1, 1],
      'refused request' => [400, 1, 1],
    ];
  }

}
