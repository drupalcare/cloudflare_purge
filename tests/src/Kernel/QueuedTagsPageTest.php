<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Kernel;

use Drupal\cloudflare_purge\Cache\CloudflareCacheTagInvalidator;
use Drupal\cloudflare_purge\Form\CloudflarePurgeQueuedTags;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests what the queued-tags page says while the queue is turned off.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeQueuedTags::class)]
#[Group('cloudflare_purge')]
#[RunTestsInSeparateProcesses]
final class QueuedTagsPageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'cloudflare_purge'];

  /**
   * Waiting tags are explained, and a large number of them is a warning.
   */
  public function testWaitingTagsWithQueueTurnedOff(): void {
    $this->installConfig(['cloudflare_purge']);
    $this->installSchema('cloudflare_purge', ['cloudflare_purge_pending_tags']);
    $this->container->set('current_route_match', new RouteMatch('cloudflare_purge.queued_tags', new Route('/')));

    $this->assertSame([], $this->pageWarnings(), 'Nothing is waiting.');

    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $queue->createItem(['tags' => ['node:1'], 'timestamp' => time(), 'retries' => 0]);
    $explanation = 'Automatic purging does not use the queue, but some cache tags are waiting. They were queued before the queue was turned off, or Cloudflare could not purge them at once. Cron purges them.';
    $this->assertSame([$explanation], $this->pageWarnings());

    foreach (range(2, 11) as $id) {
      $queue->createItem(['tags' => ["node:$id"], 'timestamp' => time(), 'retries' => 0]);
    }
    $warnings = $this->pageWarnings();
    $this->assertCount(2, $warnings);
    $this->assertContains($explanation, $warnings);
    $this->assertStringContainsString('approximately 1100', implode("\n", $warnings));
  }

  /**
   * The page explains why tags wait during an outage, and still drains them.
   */
  public function testTagsWaitingDuringOutage(): void {
    $this->installConfig(['system', 'cloudflare_purge']);
    $this->installSchema('cloudflare_purge', ['cloudflare_purge_pending_tags']);
    $this->config('cloudflare_purge.settings')->set('auto_purge_use_queue', TRUE)->save();
    $this->container->set('current_route_match', new RouteMatch('cloudflare_purge.queued_tags', new Route('/')));
    $queue = $this->container->get('queue')->get(CloudflareCacheTagInvalidator::QUEUE_NAME);
    $pending = $this->container->get('cloudflare_purge.pending_tags_store');
    $pending->add(['node:1']);
    $this->container->get('state')->set('cloudflare_purge.outage', TRUE);

    $this->assertSame([], $this->pageWarnings(), 'The next cron run drains, because the queue is empty.');

    $queue->createItem(['tags' => ['node:2'], 'timestamp' => time(), 'retries' => 0]);
    $this->assertSame(['Cloudflare was not available when cron last tried to purge. New cache tags wait here, and cron adds them to the queue after Cloudflare answers again, or after six hours.'], $this->pageWarnings());

    $form = [];
    CloudflarePurgeQueuedTags::create($this->container)->submitForm($form, new FormState());
    $this->assertSame([2, 0], [$queue->numberOfItems(), $pending->count()]);
    $this->assertSame([], $this->pageWarnings(), 'No tag waits here.');
  }

  /**
   * Builds the page and returns its warnings.
   *
   * @return string[]
   *   The warnings.
   */
  private function pageWarnings(): array {
    CloudflarePurgeQueuedTags::create($this->container)->buildForm([], new FormState());
    $warnings = $this->container->get('messenger')->deleteByType(MessengerInterface::TYPE_WARNING);
    return array_map(strval(...), $warnings);
  }

}
