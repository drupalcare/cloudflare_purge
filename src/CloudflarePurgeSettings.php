<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge;

/**
 * Central definition of the module's configuration name and value constants.
 *
 * This is the single source of truth for the settings object name and the
 * authentication/storage method values, so runtime services do not have to
 * depend on a Form class merely to read them.
 *
 * @package Drupal\cloudflare_purge
 */
final class CloudflarePurgeSettings {

  /**
   * The configuration object name.
   */
  public const NAME = 'cloudflare_purge.settings';

  /**
   * Authentication method: API bearer token.
   */
  public const AUTH_BEARER = 'bearer';

  /**
   * Authentication method: legacy API key + email.
   */
  public const AUTH_LEGACY = 'legacy';

  /**
   * Authentication method: purges are handed to a host relay over a socket.
   *
   * In relay mode the site holds no zone ID or token; the relay owns them.
   * Active only when the relay submodule is enabled AND settings.php sets the
   * relay socket path (see CredentialResolver::isRelayMode()).
   */
  public const AUTH_RELAY = 'relay';

  /**
   * The settings.php key holding the relay's absolute Unix socket path.
   *
   * Read from settings.php only, never from config, state or a form.
   */
  public const RELAY_SOCKET_SETTING = 'cloudflare_purge_relay_socket';

  /**
   * The machine name of the relay submodule.
   */
  public const RELAY_MODULE = 'cloudflare_purge_relay';

  /**
   * Credential storage: plain text in configuration.
   */
  public const STORAGE_PLAIN = 'plain';

  /**
   * Credential storage: Key module.
   */
  public const STORAGE_KEY = 'key';

  /**
   * Checks a relay socket setting value: an absolute path with no scheme.
   *
   * The one home of this rule: CredentialResolver::isRelayMode() and the relay
   * submodule's client both call it. The value must be a string that starts
   * with "/" and contains no "://", so the relay client can never be pointed
   * at a network address (tcp://, udp://) or carry its own scheme.
   *
   * @param mixed $value
   *   The value read from settings.php.
   *
   * @return bool
   *   TRUE if the value is a usable socket path, FALSE otherwise.
   */
  public static function isValidRelaySocket(mixed $value): bool {
    return is_string($value)
      && str_starts_with($value, '/')
      && !str_contains($value, '://');
  }

  /**
   * The text that starts every relay refusal result message.
   *
   * The one home of this text: the relay submodule's RelayPurgeApi builds the
   * message with relayRefusalMessage() and the queue worker reads the word
   * back with relayRefusalReason(). The base module holds it so the worker
   * never depends on the submodule.
   */
  public const RELAY_REFUSAL_PREFIX = 'Purge relay refused the request: ';

  /**
   * Builds the result message for a relay refusal.
   *
   * @param string $word
   *   The reason word (lowercase letters and underscores).
   *
   * @return string
   *   The prefix followed by the word.
   */
  public static function relayRefusalMessage(string $word): string {
    return self::RELAY_REFUSAL_PREFIX . $word;
  }

  /**
   * Reads the reason word back from a relay refusal result message.
   *
   * @param string $message
   *   A result message, as built by relayRefusalMessage() or any other.
   *
   * @return string
   *   The reason word when the message is exactly the prefix followed by
   *   lowercase letters, digits and underscores; "unknown" otherwise. Nothing
   *   else from the message is returned, so no URL or cache tag can reach a
   *   log.
   */
  public static function relayRefusalReason(string $message): string {
    $pattern = '/^' . preg_quote(self::RELAY_REFUSAL_PREFIX, '/') . '([a-z0-9_]+)$/D';
    return preg_match($pattern, $message, $matches) === 1 ? $matches[1] : 'unknown';
  }

}
