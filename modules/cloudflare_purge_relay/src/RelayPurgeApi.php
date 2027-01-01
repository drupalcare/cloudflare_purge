<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge_relay;

use Drupal\cloudflare_purge\CloudflarePurgeApiInterface;
use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use Drupal\cloudflare_purge\CredentialResolverInterface;
use Drupal\cloudflare_purge\ItemBatcher;
use Drupal\Core\Site\Settings;
use Psr\Log\LoggerInterface;

/**
 * Sends purges to the hosting relay instead of Cloudflare, in relay mode.
 *
 * Decorates cloudflare_purge.api. When relay mode is off every call goes to
 * the inner client unchanged. When it is on the inner client is never called,
 * the zone ID, token, key and email arguments are ignored, and the relay gets
 * exactly one JSON object: {"v":1,"kind":...,"items":[...]}.
 *
 * Results, read by CloudflarePurgeQueueWorker:
 * - "accepted": success (200).
 * - "refused <word>", an oversize request, or any other answer: 403, which
 *   the worker does not retry.
 * - "busy", a socket error or a timeout: 503, which the worker retries.
 *
 * Nothing is thrown out of a page request. Log lines carry a reason word only,
 * never a URL, tag, prefix, hostname or socket path.
 */
final class RelayPurgeApi implements CloudflarePurgeApiInterface {

  /**
   * The status code for a failure the queue worker must not retry.
   */
  public const STATUS_REFUSED = 403;

  /**
   * The status code for a failure the queue worker retries.
   */
  public const STATUS_RETRY = 503;

  /**
   * Constructs a RelayPurgeApi.
   *
   * @param \Drupal\cloudflare_purge\CloudflarePurgeApiInterface $inner
   *   The decorated base API client.
   * @param \Drupal\cloudflare_purge\CredentialResolverInterface $credentialResolver
   *   The credential resolver; relay mode is getAuthMethod() === AUTH_RELAY.
   * @param \Drupal\cloudflare_purge_relay\RelayTransportInterface $transport
   *   The socket transport.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   */
  public function __construct(
    private readonly CloudflarePurgeApiInterface $inner,
    private readonly CredentialResolverInterface $credentialResolver,
    private readonly RelayTransportInterface $transport,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function purgeEverything(
    bool $useBearerToken,
    string $zoneId,
    #[\SensitiveParameter] string $bearerToken,
    #[\SensitiveParameter] ?string $authorization,
    #[\SensitiveParameter] ?string $email,
  ): CloudflarePurgeResult {
    [$token, $key, $mail] = self::takeCredentials($bearerToken, $authorization, $email);
    $address = $this->relayAddress();
    if ($address === NULL) {
      return $this->inner->purgeEverything($useBearerToken, $zoneId, $token, $key, $mail);
    }
    return $this->send($address, RelayProtocol::KIND_EVERYTHING, []);
  }

  /**
   * {@inheritdoc}
   */
  public function purgeByUrls(
    bool $useBearerToken,
    string $zoneId,
    #[\SensitiveParameter] string $bearerToken,
    #[\SensitiveParameter] ?string $authorization,
    #[\SensitiveParameter] ?string $email,
    array $urls,
  ): CloudflarePurgeResult {
    [$token, $key, $mail] = self::takeCredentials($bearerToken, $authorization, $email);
    $address = $this->relayAddress();
    if ($address === NULL) {
      return $this->inner->purgeByUrls($useBearerToken, $zoneId, $token, $key, $mail, $urls);
    }
    return $this->send($address, RelayProtocol::KIND_URLS, $urls);
  }

  /**
   * {@inheritdoc}
   */
  public function purgeByTags(
    bool $useBearerToken,
    string $zoneId,
    #[\SensitiveParameter] string $bearerToken,
    #[\SensitiveParameter] ?string $authorization,
    #[\SensitiveParameter] ?string $email,
    array $tags,
  ): CloudflarePurgeResult {
    [$token, $key, $mail] = self::takeCredentials($bearerToken, $authorization, $email);
    $address = $this->relayAddress();
    if ($address === NULL) {
      return $this->inner->purgeByTags($useBearerToken, $zoneId, $token, $key, $mail, $tags);
    }
    return $this->send($address, RelayProtocol::KIND_TAGS, $tags);
  }

  /**
   * {@inheritdoc}
   */
  public function purgeByPrefixes(
    bool $useBearerToken,
    string $zoneId,
    #[\SensitiveParameter] string $bearerToken,
    #[\SensitiveParameter] ?string $authorization,
    #[\SensitiveParameter] ?string $email,
    array $prefixes,
  ): CloudflarePurgeResult {
    [$token, $key, $mail] = self::takeCredentials($bearerToken, $authorization, $email);
    $address = $this->relayAddress();
    if ($address === NULL) {
      return $this->inner->purgeByPrefixes($useBearerToken, $zoneId, $token, $key, $mail, $prefixes);
    }
    return $this->send($address, RelayProtocol::KIND_PREFIXES, $prefixes);
  }

  /**
   * {@inheritdoc}
   */
  public function purgeByHostnames(
    bool $useBearerToken,
    string $zoneId,
    #[\SensitiveParameter] string $bearerToken,
    #[\SensitiveParameter] ?string $authorization,
    #[\SensitiveParameter] ?string $email,
    array $hostnames,
  ): CloudflarePurgeResult {
    [$token, $key, $mail] = self::takeCredentials($bearerToken, $authorization, $email);
    $address = $this->relayAddress();
    if ($address === NULL) {
      return $this->inner->purgeByHostnames($useBearerToken, $zoneId, $token, $key, $mail, $hostnames);
    }
    return $this->send($address, RelayProtocol::KIND_HOSTNAMES, $hostnames);
  }

  /**
   * Returns the credentials and empties the arguments they came in.
   *
   * An error trace shows the current arguments of every active method, and PHP
   * 8.1 does not know the SensitiveParameter attribute. The references matter:
   * OPcache removes a plain assignment that nothing reads.
   *
   * @param string $bearerToken
   *   The bearer token.
   * @param string|null $authorization
   *   The API key.
   * @param string|null $email
   *   The email.
   *
   * @param-out string $bearerToken
   * @param-out null $authorization
   * @param-out null $email
   *
   * @return array{string, string|null, string|null}
   *   The bearer token, the API key and the email.
   */
  private static function takeCredentials(
    #[\SensitiveParameter] string &$bearerToken,
    #[\SensitiveParameter] ?string &$authorization,
    #[\SensitiveParameter] ?string &$email,
  ): array {
    $credentials = [$bearerToken, $authorization, $email];
    $bearerToken = '';
    $authorization = $email = NULL;
    return $credentials;
  }

  /**
   * Returns the relay address when relay mode is on, NULL otherwise.
   *
   * Relay mode is the resolver's decision (submodule enabled AND a valid
   * socket setting). The setting is checked again here with the same rule,
   * so the address is only ever "unix://" followed by an absolute path.
   *
   * @return string|null
   *   The "unix://" address, or NULL to delegate to the inner client.
   */
  private function relayAddress(): ?string {
    if ($this->credentialResolver->getAuthMethod() !== CloudflarePurgeSettings::AUTH_RELAY) {
      return NULL;
    }
    $socket = Settings::get(CloudflarePurgeSettings::RELAY_SOCKET_SETTING);
    if (!CloudflarePurgeSettings::isValidRelaySocket($socket)) {
      return NULL;
    }
    return 'unix://' . $socket;
  }

  /**
   * Encodes one request, sends it and maps the answer to a result.
   *
   * @param string $address
   *   The "unix://" relay address.
   * @param string $kind
   *   One of RelayProtocol::KINDS.
   * @param array<int|string, mixed> $items
   *   The raw items; ignored for "everything".
   *
   * @return \Drupal\cloudflare_purge\CloudflarePurgeResult
   *   The mapped result. Never throws.
   */
  private function send(string $address, string $kind, array $items): CloudflarePurgeResult {
    try {
      $list = $kind === RelayProtocol::KIND_EVERYTHING ? [] : ItemBatcher::sanitize($items);

      if ($kind !== RelayProtocol::KIND_EVERYTHING && $list === []) {
        // Same answer as the base client for an empty payload.
        return new CloudflarePurgeResult(success: FALSE, statusCode: 0, message: 'Empty payload provided.', retryItems: []);
      }
      if (count($list) > RelayProtocol::MAX_ITEMS) {
        return $this->refused('too_many_items');
      }

      try {
        $request = json_encode(
          ['v' => RelayProtocol::VERSION, 'kind' => $kind, 'items' => $list],
          JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
      }
      catch (\JsonException) {
        return $this->refused('encode_error');
      }
      if (strlen($request) > RelayProtocol::MAX_REQUEST_BYTES) {
        return $this->refused('too_big');
      }

      try {
        $answer = $this->transport->exchange($address, $request, RelayProtocol::TIMEOUT_SECONDS, RelayProtocol::MAX_ANSWER_BYTES);
      }
      catch (RelayTransportException $e) {
        $word = preg_match(RelayProtocol::REASON_PATTERN, $e->getMessage()) === 1 ? $e->getMessage() : 'socket_error';
        return $this->retry($word);
      }

      return $this->mapAnswer($answer);
    }
    catch (\Throwable) {
      // Never let a purge break the page that triggered it.
      return $this->retry('internal_error');
    }
  }

  /**
   * Maps the relay's one-line answer to a result.
   *
   * @param string $answer
   *   The raw answer bytes.
   *
   * @return \Drupal\cloudflare_purge\CloudflarePurgeResult
   *   The result.
   */
  private function mapAnswer(string $answer): CloudflarePurgeResult {
    if ($answer === RelayProtocol::ANSWER_ACCEPTED) {
      return new CloudflarePurgeResult(success: TRUE, statusCode: 200, message: 'Purge request accepted by the relay.');
    }
    if ($answer === RelayProtocol::ANSWER_BUSY) {
      return $this->retry('busy');
    }
    if (str_starts_with($answer, RelayProtocol::ANSWER_REFUSED_PREFIX) && str_ends_with($answer, "\n")) {
      $word = substr($answer, strlen(RelayProtocol::ANSWER_REFUSED_PREFIX), -1);
      if (preg_match(RelayProtocol::REASON_PATTERN, $word) === 1) {
        return $this->refused($word);
      }
    }

    $this->logger->error('Cloudflare purge relay sent an unexpected answer: @reason', ['@reason' => 'unexpected_answer']);
    return new CloudflarePurgeResult(success: FALSE, statusCode: self::STATUS_REFUSED, message: 'Purge relay sent an unexpected answer.');
  }

  /**
   * Builds a failed result the queue worker does not retry.
   *
   * @param string $word
   *   The reason word (lowercase letters, digits and underscores).
   *
   * @return \Drupal\cloudflare_purge\CloudflarePurgeResult
   *   The result.
   */
  private function refused(string $word): CloudflarePurgeResult {
    $this->logger->warning('Cloudflare purge relay refused the request: @reason', ['@reason' => $word]);
    return new CloudflarePurgeResult(success: FALSE, statusCode: self::STATUS_REFUSED, message: CloudflarePurgeSettings::relayRefusalMessage($word));
  }

  /**
   * Builds a failed result the queue worker retries.
   *
   * @param string $word
   *   The reason word (lowercase letters, digits and underscores).
   *
   * @return \Drupal\cloudflare_purge\CloudflarePurgeResult
   *   The result.
   */
  private function retry(string $word): CloudflarePurgeResult {
    $this->logger->warning('Cloudflare purge relay could not take the request: @reason', ['@reason' => $word]);
    return new CloudflarePurgeResult(success: FALSE, statusCode: self::STATUS_RETRY, message: 'Purge relay could not take the request: ' . $word);
  }

}
