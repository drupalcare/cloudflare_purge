<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolver;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the CredentialResolver service.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CredentialResolver::class)]
#[Group('cloudflare_purge')]
class CredentialResolverTest extends UnitTestCase {

  /**
   * Builds a resolver with the given config values, settings.php and key state.
   *
   * @param array<string, mixed> $config
   *   Config values for cloudflare_purge.settings.
   * @param array<string, mixed>|null $settingsOverride
   *   The value returned by Settings::get('cloudflare_purge_credentials').
   * @param bool $keyModule
   *   Whether the Key module is "installed".
   * @param bool $relayModule
   *   Whether the relay submodule is "enabled".
   * @param array<string, mixed> $extraSettings
   *   Further settings.php values, e.g. the relay socket path.
   */
  private function createResolver(array $config = [], ?array $settingsOverride = NULL, bool $keyModule = FALSE, bool $relayModule = FALSE, array $extraSettings = []): CredentialResolver {
    // Control the static Settings singleton.
    $settings = $settingsOverride === NULL ? [] : ['cloudflare_purge_credentials' => $settingsOverride];
    new Settings($settings + $extraSettings);

    $immutable = $this->createStub(ImmutableConfig::class);
    $immutable->method('get')->willReturnCallback(
      static fn(string $key): mixed => $config[$key] ?? NULL,
    );

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with(CloudflarePurgeSettings::NAME)->willReturn($immutable);

    $moduleHandler = $this->createStub(ModuleHandlerInterface::class);
    $moduleHandler->method('moduleExists')->willReturnCallback(
      static fn(string $module): bool => ($module === 'key' && $keyModule)
        || ($module === CloudflarePurgeSettings::RELAY_MODULE && $relayModule),
    );

    return new CredentialResolver($configFactory, $moduleHandler, NULL);
  }

  /**
   * Tests getAuthMethod() priority: settings.php wins first.
   */
  public function testGetAuthMethodSettingsOverrideWins(): void {
    $resolver = $this->createResolver(
      ['auth_method' => CloudflarePurgeSettings::AUTH_LEGACY],
      ['bearer_token' => 'abc'],
    );
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $resolver->getAuthMethod());

    $resolver = $this->createResolver(
      ['auth_method' => CloudflarePurgeSettings::AUTH_BEARER],
      ['email' => 'a@b.c', 'authorization' => 'k'],
    );
    $this->assertSame(CloudflarePurgeSettings::AUTH_LEGACY, $resolver->getAuthMethod());
  }

  /**
   * Tests getAuthMethod() falls back to the saved config preference.
   */
  public function testGetAuthMethodConfigPreference(): void {
    $resolver = $this->createResolver(['auth_method' => CloudflarePurgeSettings::AUTH_LEGACY]);
    $this->assertSame(CloudflarePurgeSettings::AUTH_LEGACY, $resolver->getAuthMethod());
  }

  /**
   * Tests getAuthMethod() detection from stored credentials and default.
   */
  public function testGetAuthMethodDetectionAndDefault(): void {
    // Plain legacy credentials.
    $resolver = $this->createResolver(['email' => 'a@b.c', 'authorization' => 'k']);
    $this->assertSame(CloudflarePurgeSettings::AUTH_LEGACY, $resolver->getAuthMethod());

    // Plain bearer token.
    $resolver = $this->createResolver(['bearer_token' => 'abc']);
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $resolver->getAuthMethod());

    // Key-stored legacy credentials.
    $resolver = $this->createResolver(['email_key' => 'k1', 'authorization_key' => 'k2']);
    $this->assertSame(CloudflarePurgeSettings::AUTH_LEGACY, $resolver->getAuthMethod());

    // Nothing configured: default bearer.
    $resolver = $this->createResolver();
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $resolver->getAuthMethod());
  }

  /**
   * Tests getCredential() priority: settings.php overrides config.
   */
  public function testGetCredentialSettingsOverride(): void {
    $resolver = $this->createResolver(
      ['zone_id' => 'config-zone'],
      ['zone_id' => 'settings-zone'],
    );
    $this->assertSame('settings-zone', $resolver->getCredential('zone_id'));
  }

  /**
   * Tests getCredential() falls back to plain config.
   */
  public function testGetCredentialPlainConfig(): void {
    $resolver = $this->createResolver(['zone_id' => 'config-zone']);
    $this->assertSame('config-zone', $resolver->getCredential('zone_id'));
    $this->assertNull($resolver->getCredential('bearer_token'));
  }

  /**
   * White space around the stored values is ignored.
   */
  public function testCredentialsAreTrimmed(): void {
    $values = [
      'zone_id' => " made-up-zone\n",
      'bearer_token' => "made-up-token\r\n",
      'email' => "\tmade-up@example.com ",
      'authorization' => "made-up-key\n",
    ];
    foreach (['settings.php' => [[], $values], 'configuration' => [$values, NULL]] as $source => $arguments) {
      $resolver = $this->createResolver(...$arguments);
      foreach ($values as $name => $value) {
        $this->assertSame(trim($value), $resolver->getCredential($name), "$name from $source");
      }
    }
    $credentials = $this->createResolver(['bearer_token' => "made-up-token\n"])->getCredentials();
    $this->assertSame('made-up-token', $credentials['bearer_token']);
    $this->assertFalse($this->createResolver([], ['zone_id' => 'made-up-zone', 'bearer_token' => "\n"])->hasCredentials());
  }

  /**
   * Tests getCredentials() assembles a bearer credential set.
   */
  public function testGetCredentialsBearer(): void {
    $resolver = $this->createResolver([
      'auth_method' => CloudflarePurgeSettings::AUTH_BEARER,
      'zone_id' => 'z',
      'bearer_token' => 'tok',
      'email' => 'a@b.c',
    ]);
    $creds = $resolver->getCredentials();
    $this->assertTrue($creds['use_bearer']);
    $this->assertSame('z', $creds['zone_id']);
    $this->assertSame('tok', $creds['bearer_token']);
    $this->assertNull($creds['email']);
    $this->assertNull($creds['authorization']);
  }

  /**
   * Tests getCredentials() assembles a legacy credential set.
   */
  public function testGetCredentialsLegacy(): void {
    $resolver = $this->createResolver([
      'auth_method' => CloudflarePurgeSettings::AUTH_LEGACY,
      'zone_id' => 'z',
      'email' => 'a@b.c',
      'authorization' => 'key',
      'bearer_token' => 'ignored',
    ]);
    $creds = $resolver->getCredentials();
    $this->assertFalse($creds['use_bearer']);
    $this->assertSame('a@b.c', $creds['email']);
    $this->assertSame('key', $creds['authorization']);
    $this->assertSame('', $creds['bearer_token']);
  }

  /**
   * Tests hasCredentials() for complete and incomplete sets.
   */
  public function testHasCredentials(): void {
    $this->assertTrue($this->createResolver([
      'auth_method' => CloudflarePurgeSettings::AUTH_BEARER,
      'zone_id' => 'z',
      'bearer_token' => 'tok',
    ])->hasCredentials());

    // Missing zone id.
    $this->assertFalse($this->createResolver([
      'auth_method' => CloudflarePurgeSettings::AUTH_BEARER,
      'bearer_token' => 'tok',
    ])->hasCredentials());

    // Legacy missing authorization.
    $this->assertFalse($this->createResolver([
      'auth_method' => CloudflarePurgeSettings::AUTH_LEGACY,
      'zone_id' => 'z',
      'email' => 'a@b.c',
    ])->hasCredentials());
  }

  /**
   * Tests settings.php override completeness detection.
   */
  public function testSettingsOverrideDetection(): void {
    // Complete bearer override.
    $r = $this->createResolver([], ['zone_id' => 'z', 'bearer_token' => 't']);
    $this->assertTrue($r->hasSettingsOverride());
    $this->assertFalse($r->hasIncompleteSettingsOverride());
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $r->getSettingsOverrideAuthType());

    // Complete legacy override.
    $r = $this->createResolver([], ['zone_id' => 'z', 'email' => 'a@b.c', 'authorization' => 'k']);
    $this->assertTrue($r->hasSettingsOverride());
    $this->assertSame(CloudflarePurgeSettings::AUTH_LEGACY, $r->getSettingsOverrideAuthType());

    // Incomplete override.
    $r = $this->createResolver([], ['bearer_token' => 't']);
    $this->assertFalse($r->hasSettingsOverride());
    $this->assertTrue($r->hasIncompleteSettingsOverride());

    // No override at all.
    $r = $this->createResolver();
    $this->assertFalse($r->hasSettingsOverride());
    $this->assertFalse($r->hasIncompleteSettingsOverride());
    $this->assertNull($r->getSettingsOverrideAuthType());
  }

  /**
   * Tests detectAuthMethod() ignores settings.php (config-only UI default).
   */
  public function testDetectAuthMethod(): void {
    // Saved preference wins.
    $this->assertSame(
      CloudflarePurgeSettings::AUTH_LEGACY,
      $this->createResolver(['auth_method' => CloudflarePurgeSettings::AUTH_LEGACY])->detectAuthMethod(),
    );
    // Detected from bearer key, settings.php ignored.
    $this->assertSame(
      CloudflarePurgeSettings::AUTH_BEARER,
      $this->createResolver(['bearer_token_key' => 'k'], ['email' => 'x', 'authorization' => 'y'])->detectAuthMethod(),
    );
    // New user default.
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $this->createResolver()->detectAuthMethod());
  }

  /**
   * Tests detectStorageMethod() detection and defaults.
   */
  public function testDetectStorageMethod(): void {
    // Saved preference wins.
    $this->assertSame(
      CloudflarePurgeSettings::STORAGE_KEY,
      $this->createResolver(['storage_method' => CloudflarePurgeSettings::STORAGE_KEY])->detectStorageMethod(),
    );
    // Detected from a _key field.
    $this->assertSame(
      CloudflarePurgeSettings::STORAGE_KEY,
      $this->createResolver(['zone_id_key' => 'k'])->detectStorageMethod(),
    );
    // Detected from plain field.
    $this->assertSame(
      CloudflarePurgeSettings::STORAGE_PLAIN,
      $this->createResolver(['zone_id' => 'z'])->detectStorageMethod(),
    );
    // New user, Key module installed: key.
    $this->assertSame(
      CloudflarePurgeSettings::STORAGE_KEY,
      $this->createResolver([], NULL, TRUE)->detectStorageMethod(),
    );
    // New user, no Key module: plain.
    $this->assertSame(
      CloudflarePurgeSettings::STORAGE_PLAIN,
      $this->createResolver()->detectStorageMethod(),
    );
  }

  /**
   * Builds a resolver with the relay submodule and socket setting controlled.
   *
   * @param bool $relayModule
   *   Whether the relay submodule is "enabled".
   * @param mixed $socket
   *   The settings.php relay socket value; NULL leaves the key unset.
   * @param array<string, mixed>|null $settingsOverride
   *   The settings.php credential override, if any.
   * @param array<string, mixed> $config
   *   Config values for cloudflare_purge.settings.
   */
  private function createRelayResolver(bool $relayModule, mixed $socket, ?array $settingsOverride = NULL, array $config = []): CredentialResolver {
    $extra = $socket === NULL ? [] : [CloudflarePurgeSettings::RELAY_SOCKET_SETTING => $socket];
    return $this->createResolver($config, $settingsOverride, FALSE, $relayModule, $extra);
  }

  /**
   * Relay on: relay method, no secrets handed out, credentials count as set.
   */
  public function testRelayModeOn(): void {
    $resolver = $this->createRelayResolver(TRUE, '/run/drupalcare/edge.sock');

    $this->assertTrue($resolver->isRelayMode());
    $this->assertSame(CloudflarePurgeSettings::AUTH_RELAY, $resolver->getAuthMethod());
    $this->assertSame([
      'use_bearer' => FALSE,
      'zone_id' => '',
      'bearer_token' => '',
      'email' => NULL,
      'authorization' => NULL,
    ], $resolver->getCredentials());
    $this->assertTrue($resolver->hasCredentials());
  }

  /**
   * Relay on while settings.php and config also hold credentials: relay wins.
   *
   * No zone ID or token may leave the resolver in relay mode.
   */
  public function testRelayModeWinsOverStoredCredentials(): void {
    $resolver = $this->createRelayResolver(
      TRUE,
      '/run/drupalcare/edge.sock',
      ['zone_id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4', 'bearer_token' => 'settings-token'],
      [
        'zone_id' => 'config-zone',
        'bearer_token' => 'config-token',
        'auth_method' => CloudflarePurgeSettings::AUTH_BEARER,
      ],
    );

    $this->assertSame(CloudflarePurgeSettings::AUTH_RELAY, $resolver->getAuthMethod());
    $credentials = $resolver->getCredentials();
    $this->assertSame('', $credentials['zone_id']);
    $this->assertSame('', $credentials['bearer_token']);
    $this->assertNull($credentials['email']);
    $this->assertNull($credentials['authorization']);
    $this->assertFalse($credentials['use_bearer']);
    $this->assertSame(['use_bearer', 'zone_id', 'bearer_token', 'email', 'authorization'], array_keys($credentials));
  }

  /**
   * Module enabled but no socket setting: today's resolution, nothing set.
   */
  public function testRelayModuleWithoutSocketFallsBack(): void {
    $resolver = $this->createRelayResolver(TRUE, NULL);

    $this->assertFalse($resolver->isRelayMode());
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $resolver->getAuthMethod());
    $this->assertSame('', $resolver->getCredentials()['zone_id']);
    $this->assertFalse($resolver->hasCredentials());
  }

  /**
   * Socket setting present but module not enabled: today's resolution.
   */
  public function testRelaySocketWithoutModuleFallsBack(): void {
    $resolver = $this->createRelayResolver(FALSE, '/run/drupalcare/edge.sock');

    $this->assertFalse($resolver->isRelayMode());
    $this->assertSame(CloudflarePurgeSettings::AUTH_BEARER, $resolver->getAuthMethod());
    $this->assertFalse($resolver->hasCredentials());

    // Existing credentials still resolve exactly as before.
    $resolver = $this->createRelayResolver(
      FALSE,
      '/run/drupalcare/edge.sock',
      ['zone_id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4', 'bearer_token' => 'settings-token'],
    );
    $this->assertTrue($resolver->hasCredentials());
    $this->assertSame('a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4', $resolver->getCredentials()['zone_id']);
  }

  /**
   * Data provider: socket values that must leave relay mode off.
   *
   * @return array<string, array{mixed}>
   *   Invalid socket setting values.
   */
  public static function providerInvalidRelaySocket(): array {
    return [
      'unix scheme' => ['unix:///run/x.sock'],
      'tcp address' => ['tcp://1.2.3.4:9'],
      'absolute path with scheme inside' => ['/run/tcp://1.2.3.4:9'],
      'relative path' => ['run/x.sock'],
      'empty string' => [''],
      'array' => [['/run/x.sock']],
      'integer' => [9],
      'boolean' => [TRUE],
    ];
  }

  /**
   * Invalid socket values leave relay mode off, even with the module enabled.
   *
   * @dataProvider providerInvalidRelaySocket
   */
  #[DataProvider('providerInvalidRelaySocket')]
  public function testInvalidRelaySocketKeepsRelayOff(mixed $socket): void {
    $resolver = $this->createRelayResolver(TRUE, $socket);

    $this->assertFalse($resolver->isRelayMode());
    $this->assertNotSame(CloudflarePurgeSettings::AUTH_RELAY, $resolver->getAuthMethod());
    $this->assertFalse($resolver->hasCredentials());
  }

}
