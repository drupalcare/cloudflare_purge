<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge_relay\Kernel;

use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge_relay\RelayPurgeApi;
use Drupal\cloudflare_purge_relay\RelayTransportInterface;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Relay mode wired through the container: no outbound HTTP, status row.
 *
 * @group cloudflare_purge
 */
#[CoversClass(RelayPurgeApi::class)]
#[RunTestsInSeparateProcesses]
#[Group('cloudflare_purge')]
class RelayModeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'cloudflare_purge', 'cloudflare_purge_relay'];

  /**
   * Requests the stub transport received.
   *
   * @var array<int, string>
   */
  private array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['cloudflare_purge']);

    // Any outbound HTTP call fails the test.
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->never())->method($this->anything());
    $this->container->set('http_client', $http);

    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->method('exchange')->willReturnCallback(function (string $address, string $request): string {
      $this->sent[] = $request;
      return "accepted\n";
    });
    $this->container->set('cloudflare_purge_relay.transport', $transport);
  }

  /**
   * In relay mode every purge kind reaches the relay and none reaches HTTP.
   */
  public function testRelayModeMakesNoHttpCall(): void {
    $this->setSetting(CloudflarePurgeSettings::RELAY_SOCKET_SETTING, '/run/dc-edge/edge.sock');
    $purge = $this->container->get('cloudflare_purge.purge');

    $this->assertInstanceOf(RelayPurgeApi::class, $this->container->get('cloudflare_purge.api'));
    $this->assertTrue($purge->purgeByUrls(['https://example.com/a'], FALSE)->isSuccess());
    $this->assertTrue($purge->purgeByTags(['node:1'], FALSE)->isSuccess());
    $this->assertTrue($purge->purgeByHostnames(['example.com'], FALSE)->isSuccess());
    $this->assertTrue($purge->purgeByPrefixes(['example.com/blog'], FALSE)->isSuccess());
    $this->assertTrue($purge->purgeEverything(FALSE)->isSuccess());
    $this->assertCount(5, $this->sent);
  }

  /**
   * A bad socket setting keeps relay mode off: the relay is never used.
   *
   * @dataProvider badSocketProvider
   */
  #[DataProvider('badSocketProvider')]
  public function testBadSocketKeepsRelayOff(mixed $socket): void {
    $this->setSetting(CloudflarePurgeSettings::RELAY_SOCKET_SETTING, $socket);
    $resolver = $this->container->get('cloudflare_purge.credential_resolver');
    $this->assertNotSame(CloudflarePurgeSettings::AUTH_RELAY, $resolver->getAuthMethod());

    // No credentials are set, so the inner client refuses the empty zone
    // before any HTTP call; the relay transport is never reached.
    $result = $this->container->get('cloudflare_purge.api')->purgeEverything(TRUE, '', '', NULL, NULL);
    $this->assertFalse($result->isSuccess());
    $this->assertSame([], $this->sent);
  }

  /**
   * Data provider for testBadSocketKeepsRelayOff().
   *
   * @return array<string, array{mixed}>
   *   The socket setting values.
   */
  public static function badSocketProvider(): array {
    return [
      'unset' => [NULL],
      'relative' => ['run/edge.sock'],
      'tcp scheme' => ['tcp://127.0.0.1:9000'],
      'unix scheme' => ['unix:///run/edge.sock'],
      'scheme inside' => ['/x/tcp://y'],
      'not a string' => [['/run/edge.sock']],
      'empty' => [''],
    ];
  }

  /**
   * The status report shows relay mode, not missing credentials.
   */
  public function testStatusReportShowsRelayMode(): void {
    $this->setSetting(CloudflarePurgeSettings::RELAY_SOCKET_SETTING, '/run/dc-edge/edge.sock');
    $this->container->get('module_handler')->loadInclude('cloudflare_purge', 'install');
    $rows = cloudflare_purge_requirements('runtime');
    $this->assertSame('Relay mode', (string) $rows['cloudflare_purge']['value']);
  }

  /**
   * The credentials form shows the relay notice and no credential fields.
   */
  public function testCredentialsFormShowsRelayMode(): void {
    $this->setSetting(CloudflarePurgeSettings::RELAY_SOCKET_SETTING, '/run/dc-edge/edge.sock');
    $form = $this->container->get('form_builder')->getForm('Drupal\cloudflare_purge\Form\CloudflarePurgeForm');
    $this->assertArrayHasKey('relay_message', $form);
    $this->assertArrayNotHasKey('layout', $form);
  }

}
