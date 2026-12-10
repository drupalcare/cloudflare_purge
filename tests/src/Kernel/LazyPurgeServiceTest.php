<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Kernel;

use Drupal\cloudflare_purge\ProxyClass\Purge as PurgeProxy;
use Drupal\cloudflare_purge\Purge;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the purge service stays out of the early cache-tag chain.
 *
 * The cache tag invalidator is built through cache_tags.invalidator on almost
 * every request, before routing. Built eagerly, the purge service pulled the
 * credential resolver, key.repository and entity_type.manager into that chain;
 * on 2026-12-09 an unrelated early error then surfaced as a
 * ServiceCircularReferenceException on string_translation and every page of a
 * multisite returned 500. The purge service is lazy now: the invalidator gets
 * the proxy, and the real service is built only when a purge or a credential
 * check runs.
 *
 * @group cloudflare_purge
 */
#[Group('cloudflare_purge')]
#[RunTestsInSeparateProcesses]
class LazyPurgeServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['cloudflare_purge'];

  /**
   * The id under which core keeps the real service behind the proxy.
   */
  private const ORIGINAL_ID = 'drupal.proxy_original_service.cloudflare_purge.purge';

  /**
   * Building the invalidator chain does not build the real purge service.
   */
  public function testInvalidatorDoesNotBuildRealPurge(): void {
    $this->container->get('cache_tags.invalidator');
    $this->container->get('cloudflare_purge.cache_tag_invalidator');

    $this->assertInstanceOf(PurgeProxy::class, $this->container->get('cloudflare_purge.purge'));
    $this->assertFalse($this->container->initialized(self::ORIGINAL_ID));
    $this->assertFalse($this->container->initialized('cloudflare_purge.credential_resolver'));
  }

  /**
   * Invalidating tags with auto-purge off still builds nothing.
   */
  public function testAutoPurgeOffBuildsNothing(): void {
    $this->installConfig(['cloudflare_purge']);
    $this->container->get('cache_tags.invalidator')->invalidateTags(['node:1']);

    $this->assertFalse($this->container->initialized(self::ORIGINAL_ID));
  }

  /**
   * The first real call builds the real service behind the proxy.
   */
  public function testFirstCallBuildsRealService(): void {
    $this->installConfig(['cloudflare_purge']);
    $this->container->get('cloudflare_purge.purge')->hasCredentials();

    $this->assertTrue($this->container->initialized(self::ORIGINAL_ID));
    $this->assertInstanceOf(Purge::class, $this->container->get(self::ORIGINAL_ID));
  }

}
