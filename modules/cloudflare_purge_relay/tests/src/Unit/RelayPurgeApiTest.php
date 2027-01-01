<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge_relay\Unit;

use Drupal\cloudflare_purge\CloudflarePurgeApiInterface;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolverInterface;
use Drupal\cloudflare_purge_relay\RelayProtocol;
use Drupal\cloudflare_purge_relay\RelayPurgeApi;
use Drupal\cloudflare_purge_relay\RelayTransportException;
use Drupal\cloudflare_purge_relay\RelayTransportInterface;
use Drupal\cloudflare_purge_relay\UnixSocketRelayTransport;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the relay client: request shape, answer mapping, limits, delegation.
 *
 * @group cloudflare_purge
 */
#[CoversClass(RelayPurgeApi::class)]
#[CoversClass(UnixSocketRelayTransport::class)]
#[Group('cloudflare_purge')]
class RelayPurgeApiTest extends UnitTestCase {

  private const SOCKET = '/run/dc-edge/edge.sock';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([CloudflarePurgeSettings::RELAY_SOCKET_SETTING => self::SOCKET]);
  }

  /**
   * Builds the client with a resolver reporting the given auth method.
   */
  private function api(string $authMethod, RelayTransportInterface $transport, ?CloudflarePurgeApiInterface $inner = NULL): RelayPurgeApi {
    $resolver = $this->createMock(CredentialResolverInterface::class);
    $resolver->method('getAuthMethod')->willReturn($authMethod);
    if ($inner === NULL) {
      $inner = $this->createMock(CloudflarePurgeApiInterface::class);
      foreach (['purgeEverything', 'purgeByUrls', 'purgeByTags', 'purgeByPrefixes', 'purgeByHostnames'] as $method) {
        $inner->expects($this->never())->method($method);
      }
    }
    return new RelayPurgeApi($inner, $resolver, $transport, $this->createMock(LoggerInterface::class));
  }

  /**
   * A transport that returns one answer and records what it was sent.
   */
  private function answering(string $answer, array &$sent): RelayTransportInterface {
    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->method('exchange')->willReturnCallback(
      function (string $address, string $request, float $timeout, int $max) use ($answer, &$sent): string {
        $sent[] = [$address, $request, $timeout, $max];
        return $answer;
      }
    );
    return $transport;
  }

  /**
   * The request is exactly one object with v, kind, items, and no secret.
   */
  public function testRequestShapeCarriesNoCredentials(): void {
    $sent = [];
    $api = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $this->answering("accepted\n", $sent));
    $api->purgeByTags(TRUE, 'zone-0123', 'token-secret', 'key-secret', 'me@example.com', ['node:1', ' node:1 ', '']);
    $api->purgeEverything(TRUE, 'zone-0123', 'token-secret', NULL, NULL);

    $this->assertSame('unix://' . self::SOCKET, $sent[0][0]);
    $this->assertSame('{"v":1,"kind":"tags","items":["node:1"]}', $sent[0][1]);
    $this->assertSame('{"v":1,"kind":"everything","items":[]}', $sent[1][1]);
    $this->assertSame(RelayProtocol::TIMEOUT_SECONDS, $sent[0][2]);
    foreach ($sent as [, $request]) {
      $this->assertStringNotContainsString('zone-0123', $request);
      $this->assertStringNotContainsString('secret', $request);
      $this->assertStringNotContainsString('example.com', $request);
    }
  }

  /**
   * Each relay answer maps to the right result.
   *
   * @dataProvider answerProvider
   */
  #[DataProvider('answerProvider')]
  public function testAnswerMapping(string $answer, bool $success, int $status): void {
    $sent = [];
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $this->answering($answer, $sent))
      ->purgeByUrls(TRUE, '', '', NULL, NULL, ['https://example.com/a']);
    $this->assertSame($success, $result->isSuccess());
    $this->assertSame($status, $result->getStatusCode());
    // 403 is not retried by the queue worker; 503 is; 429 is never used.
    $this->assertFalse($result->isRateLimited());
  }

  /**
   * Data provider for testAnswerMapping().
   *
   * @return array<string, array{string, bool, int}>
   *   Answer, expected success, expected status code.
   */
  public static function answerProvider(): array {
    return [
      'accepted' => ["accepted\n", TRUE, 200],
      'refused word' => ["refused bad_item\n", FALSE, 403],
      'busy' => ["busy\n", FALSE, 503],
      'garbage' => ["hello\n", FALSE, 403],
      'refused with bad word' => ["refused Bad Word\n", FALSE, 403],
      'accepted without newline' => ['accepted', FALSE, 403],
      'empty' => ['', FALSE, 403],
    ];
  }

  /**
   * A refusal's message reads back as the relay's word through the one home.
   */
  public function testRefusalMessageCarriesTheWord(): void {
    $sent = [];
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $this->answering("refused bad_item\n", $sent))
      ->purgeByUrls(TRUE, '', '', NULL, NULL, ['https://example.com/a']);
    $this->assertSame(CloudflarePurgeSettings::relayRefusalMessage('bad_item'), $result->getMessage());
    $this->assertSame('bad_item', CloudflarePurgeSettings::relayRefusalReason($result->getMessage()));

    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->expects($this->never())->method('exchange');
    $many = [];
    for ($i = 0; $i <= RelayProtocol::MAX_ITEMS; $i++) {
      $many[] = 'https://example.com/' . $i;
    }
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $transport)->purgeByUrls(TRUE, '', '', NULL, NULL, $many);
    $this->assertSame('too_many_items', CloudflarePurgeSettings::relayRefusalReason($result->getMessage()));
  }

  /**
   * A socket error or timeout is a retriable failure, never an exception.
   */
  public function testTransportErrorIsRetriable(): void {
    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->method('exchange')->willThrowException(new RelayTransportException('timeout'));
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $transport)->purgeByHostnames(TRUE, '', '', NULL, NULL, ['example.com']);
    $this->assertFalse($result->isSuccess());
    $this->assertSame(503, $result->getStatusCode());

    $broken = $this->createMock(RelayTransportInterface::class);
    $broken->method('exchange')->willThrowException(new \Error('boom'));
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $broken)->purgeByHostnames(TRUE, '', '', NULL, NULL, ['example.com']);
    $this->assertSame(503, $result->getStatusCode());
  }

  /**
   * Too many items or an oversize request is refused before connecting.
   *
   * @dataProvider oversizeProvider
   */
  #[DataProvider('oversizeProvider')]
  public function testOversizeRefusedBeforeConnect(array $items): void {
    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->expects($this->never())->method('exchange');
    $result = $this->api(CloudflarePurgeSettings::AUTH_RELAY, $transport)->purgeByUrls(TRUE, '', '', NULL, NULL, $items);
    $this->assertFalse($result->isSuccess());
    $this->assertSame(403, $result->getStatusCode());
  }

  /**
   * Data provider for testOversizeRefusedBeforeConnect().
   *
   * @return array<string, array{array<int, string>}>
   *   The items.
   */
  public static function oversizeProvider(): array {
    $many = [];
    for ($i = 0; $i <= RelayProtocol::MAX_ITEMS; $i++) {
      $many[] = 'https://example.com/' . $i;
    }
    $long = [];
    for ($i = 0; $i < 10; $i++) {
      $long[] = 'https://example.com/' . $i . str_repeat('a', 2000);
    }
    return ['too many items' => [$many], 'too many bytes' => [$long]];
  }

  /**
   * Relay mode off: every call goes to the inner client, transport unused.
   */
  public function testRelayOffDelegates(): void {
    $transport = $this->createMock(RelayTransportInterface::class);
    $transport->expects($this->never())->method('exchange');
    $inner = $this->createMock(CloudflarePurgeApiInterface::class);
    $ok = new CloudflarePurgeResult(TRUE, 200, 'ok');
    $inner->expects($this->once())->method('purgeByTags')
      ->with(TRUE, 'zone', 'token', NULL, NULL, ['a'])->willReturn($ok);
    $inner->expects($this->once())->method('purgeEverything')->willReturn($ok);
    $api = $this->api(CloudflarePurgeSettings::AUTH_BEARER, $transport, $inner);
    $this->assertSame($ok, $api->purgeByTags(TRUE, 'zone', 'token', NULL, NULL, ['a']));
    $this->assertSame($ok, $api->purgeEverything(TRUE, 'zone', 'token', NULL, NULL));
  }

  /**
   * Relay mode off: the inner client gets the values, an error trace does not.
   */
  public function testRelayOffEmptiesTheCredentialArguments(): void {
    $calls = [];
    $record = static function (mixed ...$arguments) use (&$calls): CloudflarePurgeResult {
      foreach (debug_backtrace() as $frame) {
        if (($frame['class'] ?? '') === RelayPurgeApi::class && str_starts_with($frame['function'], 'purge')) {
          // The token, the API key and the email.
          $calls[$frame['function']] = [
            array_slice($arguments, 2, 3),
            array_map(
              static fn(mixed $value): mixed => $value instanceof \SensitiveParameterValue ? $value->getValue() : $value,
              array_slice($frame['args'] ?? [], 2, 3),
            ),
          ];
        }
      }
      return new CloudflarePurgeResult(TRUE, 200, 'ok');
    };
    $inner = $this->createMock(CloudflarePurgeApiInterface::class);
    $methods = ['purgeEverything', 'purgeByUrls', 'purgeByTags', 'purgeByPrefixes', 'purgeByHostnames'];
    foreach ($methods as $method) {
      $inner->expects($this->once())->method($method)->willReturnCallback($record);
    }
    $api = $this->api(CloudflarePurgeSettings::AUTH_BEARER, $this->createMock(RelayTransportInterface::class), $inner);
    $values = ['made-up-1', 'made-up-2', 'made-up-3'];
    foreach ($methods as $method) {
      $items = $method === 'purgeEverything' ? [] : [['a']];
      $api->$method(FALSE, 'zone', ...$values, ...$items);
    }

    $this->assertSame(array_fill_keys($methods, [$values, ['', NULL, NULL]]), $calls);
  }

  /**
   * The real transport: a missing socket fails as "unreachable".
   */
  public function testRealTransportMissingSocket(): void {
    $this->expectException(RelayTransportException::class);
    $this->expectExceptionMessage('unreachable');
    (new UnixSocketRelayTransport())->exchange('unix://' . sys_get_temp_dir() . '/cfp-relay-missing-' . getmypid() . '.sock', '{}', 0.5, 128);
  }

  /**
   * The real transport on a real socket that never answers: "timeout".
   *
   * A full accepted round trip needs a second process to accept and answer
   * while the client blocks reading; one PHP process cannot do both without
   * forking, so the accept path is covered by the mapping tests above.
   */
  public function testRealTransportSilentSocketTimesOut(): void {
    $path = sys_get_temp_dir() . '/cfp-relay-' . getmypid() . '.sock';
    @unlink($path);
    $server = stream_socket_server('unix://' . $path, $errno, $errstr);
    $this->assertIsResource($server);
    try {
      $this->expectException(RelayTransportException::class);
      $this->expectExceptionMessage('timeout');
      (new UnixSocketRelayTransport())->exchange('unix://' . $path, '{"v":1,"kind":"everything","items":[]}', 0.5, 128);
    }
    finally {
      fclose($server);
      @unlink($path);
    }
  }

}
