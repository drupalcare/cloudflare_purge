<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\Cache\CacheTagFormatterInterface;
use Drupal\cloudflare_purge\CloudflarePurgeApiInterface;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolver;
use Drupal\cloudflare_purge\CredentialResolverInterface;
use Drupal\cloudflare_purge\Purge;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Purge credential validation in relay mode and the normal modes.
 *
 * Relay mode skips the zone/token checks only when the relay submodule is
 * enabled AND settings.php sets a valid socket path. Each half alone must fall
 * back to today's checks, which refuse a purge without a zone ID.
 *
 * @group cloudflare_purge
 */
#[CoversClass(Purge::class)]
#[CoversClass(CredentialResolver::class)]
#[Group('cloudflare_purge')]
final class PurgeRelayCredentialsTest extends UnitTestCase {

  /**
   * A syntactically valid Zone ID.
   */
  private const ZONE = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

  /**
   * Builds a Purge service backed by a real CredentialResolver.
   *
   * @param \Drupal\cloudflare_purge\CloudflarePurgeApiInterface $api
   *   The API double.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger double.
   * @param bool $relayModule
   *   Whether the relay submodule is "enabled".
   * @param array<string, mixed> $settings
   *   The settings.php values.
   * @param array<string, mixed> $config
   *   Config values for cloudflare_purge.settings.
   *
   * @return \Drupal\cloudflare_purge\Purge
   *   The service under test.
   */
  private function buildPurge(CloudflarePurgeApiInterface $api, MessengerInterface $messenger, bool $relayModule, array $settings, array $config = []): Purge {
    new Settings($settings);

    $immutable = $this->createStub(ImmutableConfig::class);
    $immutable->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
      'rate_limit_enabled' => FALSE,
      'logging_enabled' => FALSE,
      default => $config[$key] ?? NULL,
    });

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($immutable);

    $moduleHandler = $this->createStub(ModuleHandlerInterface::class);
    $moduleHandler->method('moduleExists')->willReturnCallback(
      static fn(string $module): bool => $module === CloudflarePurgeSettings::RELAY_MODULE && $relayModule,
    );

    $purge = new Purge(
      $configFactory,
      $this->createStub(LoggerChannelInterface::class),
      $messenger,
      $api,
      $this->createStub(StateInterface::class),
      $this->createStub(CacheTagFormatterInterface::class),
      new CredentialResolver($configFactory, $moduleHandler, NULL),
    );
    $purge->setStringTranslation($this->getStringTranslationStub());

    return $purge;
  }

  /**
   * Builds an API mock that must never be called.
   */
  private function apiNeverCalled(): CloudflarePurgeApiInterface {
    $api = $this->createMock(CloudflarePurgeApiInterface::class);
    $api->expects($this->never())->method('purgeEverything');
    return $api;
  }

  /**
   * Builds a messenger mock expecting exactly one error starting with $text.
   */
  private function messengerExpectingError(string $text): MessengerInterface {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())
      ->method('addError')
      ->with($this->callback(static fn($message): bool => str_starts_with((string) $message, $text)));
    return $messenger;
  }

  /**
   * Only complete values are used for a request.
   *
   * @param array<string, string> $values
   *   The credentials.
   *
   * @dataProvider unusableCredentials
   */
  #[DataProvider('unusableCredentials')]
  public function testUnusableCredentialsStopThePurge(array $values): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('The Cloudflare credentials have white space or a control character inside a value.'),
      FALSE,
      ['cloudflare_purge_credentials' => ['zone_id' => self::ZONE] + $values],
    );
    $result = $purge->purgeEverything();
    $this->assertFalse($result->isSuccess());
    $this->assertSame([], $result->getRetryItems());
  }

  /**
   * Provides credentials that cannot be used.
   *
   * @return array<string, array{array<string, string>}>
   *   The credentials.
   */
  public static function unusableCredentials(): array {
    return [
      'token, space' => [['bearer_token' => 'made up']],
      'token, tab' => [['bearer_token' => "made\tup"]],
      'token, wide space' => [['bearer_token' => "made\u{A0}up"]],
      'token, control character' => [['bearer_token' => "made\x01up"]],
      'key' => [['email' => 'made-up@example.com', 'authorization' => "made\nup"]],
      'email' => [['email' => 'made up@example.com', 'authorization' => 'made-up']],
    ];
  }

  /**
   * Relay on: the purge reaches the API with an empty zone and no secrets.
   */
  public function testRelayModePassesValidationWithEmptyZone(): void {
    $api = $this->createMock(CloudflarePurgeApiInterface::class);
    $api->expects($this->once())
      ->method('purgeEverything')
      ->with(FALSE, '', '', NULL, NULL)
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->never())->method('addError');

    $purge = $this->buildPurge($api, $messenger, TRUE, [
      CloudflarePurgeSettings::RELAY_SOCKET_SETTING => '/run/drupalcare/edge.sock',
      // Credentials in settings.php must not leak through in relay mode.
      'cloudflare_purge_credentials' => ['zone_id' => self::ZONE, 'bearer_token' => 'settings-token'],
    ]);

    $this->assertTrue($purge->purgeEverything(FALSE)->isSuccess());
    $this->assertTrue($purge->hasCredentials());
  }

  /**
   * Module enabled, socket unset: today's check refuses the missing zone.
   */
  public function testRelayModuleWithoutSocketRefusesMissingZone(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Zone ID is required.'),
      TRUE,
      [],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
    $this->assertFalse($purge->hasCredentials());
  }

  /**
   * Socket set, module disabled: today's check refuses the missing zone.
   */
  public function testRelaySocketWithoutModuleRefusesMissingZone(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Zone ID is required.'),
      FALSE,
      [CloudflarePurgeSettings::RELAY_SOCKET_SETTING => '/run/drupalcare/edge.sock'],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
    $this->assertFalse($purge->hasCredentials());
  }

  /**
   * Module enabled with a scheme socket value: relay off, zone refused.
   */
  public function testRelayModuleWithSchemeSocketRefusesMissingZone(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Zone ID is required.'),
      TRUE,
      [CloudflarePurgeSettings::RELAY_SOCKET_SETTING => 'tcp://1.2.3.4:9'],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Bearer mode: a malformed Zone ID is still refused.
   */
  public function testBearerModeRefusesBadZoneFormat(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Zone ID format is invalid.'),
      FALSE,
      ['cloudflare_purge_credentials' => ['zone_id' => 'not-a-zone', 'bearer_token' => 'settings-token']],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Bearer mode: a missing token is still refused.
   */
  public function testBearerModeRefusesMissingToken(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Bearer Token is required.'),
      FALSE,
      [],
      ['zone_id' => self::ZONE, 'auth_method' => CloudflarePurgeSettings::AUTH_BEARER],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Legacy mode: a missing email or API key is still refused.
   */
  public function testLegacyModeRefusesMissingEmailOrKey(): void {
    $purge = $this->buildPurge(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Email and API Key are required.'),
      FALSE,
      [],
      ['zone_id' => self::ZONE, 'auth_method' => CloudflarePurgeSettings::AUTH_LEGACY, 'email' => 'a@b.c'],
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Builds a Purge service backed by a stubbed CredentialResolverInterface.
   *
   * Proves Purge reads relay mode through the interface's getAuthMethod()
   * alone, with no relay-specific method on the interface.
   *
   * @param \Drupal\cloudflare_purge\CloudflarePurgeApiInterface $api
   *   The API double.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger double.
   * @param string $authMethod
   *   The value the stubbed getAuthMethod() returns.
   *
   * @return \Drupal\cloudflare_purge\Purge
   *   The service under test.
   */
  private function buildPurgeWithStubResolver(CloudflarePurgeApiInterface $api, MessengerInterface $messenger, string $authMethod): Purge {
    $immutable = $this->createStub(ImmutableConfig::class);
    $immutable->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
      'rate_limit_enabled' => FALSE,
      'logging_enabled' => FALSE,
      default => NULL,
    });

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($immutable);

    $resolver = $this->createStub(CredentialResolverInterface::class);
    $resolver->method('getAuthMethod')->willReturn($authMethod);
    $resolver->method('getCredentials')->willReturn([
      'use_bearer' => $authMethod === CloudflarePurgeSettings::AUTH_BEARER,
      'zone_id' => '',
      'bearer_token' => '',
      'email' => NULL,
      'authorization' => NULL,
    ]);

    $purge = new Purge(
      $configFactory,
      $this->createStub(LoggerChannelInterface::class),
      $messenger,
      $api,
      $this->createStub(StateInterface::class),
      $this->createStub(CacheTagFormatterInterface::class),
      $resolver,
    );
    $purge->setStringTranslation($this->getStringTranslationStub());

    return $purge;
  }

  /**
   * Interface reports relay: an empty zone passes validation.
   */
  public function testStubResolverRelayPassesValidation(): void {
    $api = $this->createMock(CloudflarePurgeApiInterface::class);
    $api->expects($this->once())
      ->method('purgeEverything')
      ->with(FALSE, '', '', NULL, NULL)
      ->willReturn(new CloudflarePurgeResult(TRUE, 200, 'ok'));

    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->never())->method('addError');

    $purge = $this->buildPurgeWithStubResolver($api, $messenger, CloudflarePurgeSettings::AUTH_RELAY);

    $this->assertTrue($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Interface reports bearer or legacy: an empty zone is refused.
   *
   * @dataProvider nonRelayMethods
   */
  #[DataProvider('nonRelayMethods')]
  public function testStubResolverNonRelayRefusesMissingZone(string $authMethod): void {
    $purge = $this->buildPurgeWithStubResolver(
      $this->apiNeverCalled(),
      $this->messengerExpectingError('Zone ID is required.'),
      $authMethod,
    );

    $this->assertFalse($purge->purgeEverything(FALSE)->isSuccess());
  }

  /**
   * Provides the non-relay authentication methods.
   *
   * @return array<string, array{string}>
   *   Data sets keyed by method.
   */
  public static function nonRelayMethods(): array {
    return [
      'bearer' => [CloudflarePurgeSettings::AUTH_BEARER],
      'legacy' => [CloudflarePurgeSettings::AUTH_LEGACY],
    ];
  }

}
