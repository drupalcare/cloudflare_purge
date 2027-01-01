<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\cloudflare_purge\CloudflarePurgeApi;
use Drupal\cloudflare_purge_relay\RelayPurgeApi;
use Drupal\Core\Logger\LoggerChannelInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Tests for CloudflarePurgeApi service.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeApi::class)]
#[Group('cloudflare_purge')]
class CloudflarePurgeApiTest extends TestCase {

  /**
   * Valid test zone ID (32-character hex).
   */
  private const TEST_ZONE_ID = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

  /**
   * A successful purge must not log here; the Purge service owns success logs.
   *
   * Regression test for #3606632: this low-level client previously logged an
   * ungated info() on every success, flooding dblog on auto-purge even with
   * detailed logging disabled.
   */
  public function testSuccessfulPurgeDoesNotLog(): void {
    $httpClient = $this->createStub(ClientInterface::class);
    $logger = $this->createMock(LoggerChannelInterface::class);

    $response = new Response(200, [], (string) json_encode(['success' => TRUE, 'result' => ['id' => 'test']]));
    $httpClient->method('request')->willReturn($response);

    // The client must stay silent on success at every level.
    $logger->expects($this->never())->method('info');
    $logger->expects($this->never())->method('notice');
    $logger->expects($this->never())->method('warning');
    $logger->expects($this->never())->method('error');

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeByTags(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL, ['node-1']);

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Test purge everything with Bearer Token.
   */
  public function testPurgeEverythingWithBearerToken(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $responseBody = json_encode(['success' => TRUE, 'result' => ['id' => 'test']]);
    $response = new Response(200, [], $responseBody);

    $httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache',
        $this->callback(function ($options) {
          return isset($options['headers']['Authorization'])
            && $options['headers']['Authorization'] === 'Bearer test-token'
            && $options['json']['purge_everything'] === TRUE;
        })
      )
      ->willReturn($response);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL);

    $this->assertTrue($result->isSuccess());
    $this->assertSame(200, $result->getStatusCode());
  }

  /**
   * Test purge everything with legacy API Key.
   */
  public function testPurgeEverythingWithApiKey(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $responseBody = json_encode(['success' => TRUE, 'result' => ['id' => 'test']]);
    $response = new Response(200, [], $responseBody);

    $httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache',
        $this->callback(function ($options) {
          return isset($options['headers']['X-Auth-Email'])
            && $options['headers']['X-Auth-Email'] === 'test@example.com'
            && isset($options['headers']['X-Auth-Key'])
            && $options['headers']['X-Auth-Key'] === 'test-api-key';
        })
      )
      ->willReturn($response);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(FALSE, self::TEST_ZONE_ID, '', 'test-api-key', 'test@example.com');

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Test purge by URLs.
   */
  public function testPurgeByUrls(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $responseBody = json_encode(['success' => TRUE, 'result' => ['id' => 'test']]);
    $response = new Response(200, [], $responseBody);

    $httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache',
        $this->callback(function ($options) {
          return isset($options['json']['files'])
            && $options['json']['files'] === ['https://example.com/page1', 'https://example.com/page2'];
        })
      )
      ->willReturn($response);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeByUrls(
      TRUE,
      self::TEST_ZONE_ID,
      'test-token',
      NULL,
      NULL,
      ['https://example.com/page1', 'https://example.com/page2']
    );

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Test purge by tags.
   */
  public function testPurgeByTags(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $responseBody = json_encode(['success' => TRUE, 'result' => ['id' => 'test']]);
    $response = new Response(200, [], $responseBody);

    $httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache',
        $this->callback(function ($options) {
          return isset($options['json']['tags'])
            && $options['json']['tags'] === ['node-123', 'taxonomy-term-45'];
        })
      )
      ->willReturn($response);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeByTags(
      TRUE,
      self::TEST_ZONE_ID,
      'test-token',
      NULL,
      NULL,
      ['node-123', 'taxonomy-term-45']
    );

    $this->assertTrue($result->isSuccess());
  }

  /**
   * Test invalid zone ID format.
   */
  public function testInvalidZoneIdFormat(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    // Should not make HTTP request with invalid zone ID.
    $httpClient->expects($this->never())->method('request');

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(TRUE, 'invalid-zone-id', 'test-token', NULL, NULL);

    $this->assertFalse($result->isSuccess());
    $this->assertStringContainsString('Invalid Zone ID', $result->getMessage());
  }

  /**
   * Test empty URLs returns error.
   */
  public function testEmptyUrlsReturnsError(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $httpClient->expects($this->never())->method('request');

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeByUrls(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL, []);

    $this->assertFalse($result->isSuccess());
    $this->assertStringContainsString('No valid URLs', $result->getMessage());
  }

  /**
   * A Cloudflare API error must be reported as a result, never fatal.
   *
   * Regression test for the Guzzle 8 / Drupal 12 fatal: Guzzle 7 declares
   * hasResponse() and getResponse() on RequestException, Guzzle 8 declares
   * neither — a response lives only on ResponseException and its subclasses,
   * which still extend RequestException and so still reach the same catch.
   * Before the fix, every Cloudflare API *failure* on Drupal 12 died with
   * "Call to undefined method GuzzleHttp\Exception\ClientException::
   * hasResponse()" instead of returning a failed CloudflarePurgeResult. The
   * whole 141-test suite passed throughout, because nothing here had ever
   * thrown a Guzzle exception at this client.
   *
   * RequestException::create() is the factory Guzzle itself uses, and exists
   * in both majors, so this test asserts on what Guzzle really throws rather
   * than on a hand-built stand-in.
   */
  public function testApiErrorWithResponseIsReportedNotFatal(): void {
    $httpClient = $this->createStub(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $body = (string) json_encode([
      'success' => FALSE,
      'errors' => [['code' => 10000, 'message' => 'Authentication error']],
    ]);
    // A 403 makes Guzzle's factory return ClientException on both majors.
    $exception = RequestException::create(
      new Request('POST', 'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache'),
      new Response(403, [], $body)
    );
    $httpClient->method('request')->willThrowException($exception);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL);

    $this->assertFalse($result->isSuccess());
    $this->assertSame(403, $result->getStatusCode());
    $this->assertStringContainsString('Authentication error', $result->getMessage());
    $this->assertStringContainsString('code: 10000', $result->getMessage());
    $this->assertFalse($result->getData()['success'] ?? NULL);
  }

  /**
   * A request exception carrying no response must not be treated as one.
   *
   * Guzzle 8 throws a bare RequestException ("Error completing request") when
   * a transfer fails before any response headers arrive. There is no response
   * to read, and the feature detection must fall through to NULL rather than
   * calling a method the class does not declare.
   */
  public function testRequestExceptionWithoutResponseIsHandled(): void {
    $httpClient = $this->createStub(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $exception = RequestException::create(
      new Request('POST', 'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache')
    );
    $httpClient->method('request')->willThrowException($exception);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL);

    $this->assertFalse($result->isSuccess());
    $this->assertSame(0, $result->getStatusCode());
    $this->assertNull($result->getData());
    $this->assertSame('The request to the Cloudflare API failed.', $result->getMessage());
    $this->assertTrue($result->isTemporaryFailure());
  }

  /**
   * A response outside 4xx/5xx is where the two Guzzle majors diverge most.
   *
   * Guzzle 7 returns a plain RequestException that carries the response and
   * answers TRUE to hasResponse(); Guzzle 8 returns a ResponseException, whose
   * parent has no hasResponse() at all. Both must yield the same result here,
   * which is the whole point of detecting the feature rather than the version.
   */
  public function testNonClientOrServerErrorResponseIsStillRead(): void {
    $httpClient = $this->createStub(ClientInterface::class);
    $logger = $this->createStub(LoggerChannelInterface::class);

    $body = (string) json_encode([
      'success' => FALSE,
      'errors' => [['code' => 1234, 'message' => 'Unexpected redirect']],
    ]);
    $exception = RequestException::create(
      new Request('POST', 'https://api.cloudflare.com/client/v4/zones/' . self::TEST_ZONE_ID . '/purge_cache'),
      new Response(302, [], $body)
    );
    $httpClient->method('request')->willThrowException($exception);

    $api = new CloudflarePurgeApi($httpClient, $logger);
    $result = $api->purgeEverything(TRUE, self::TEST_ZONE_ID, 'test-token', NULL, NULL);

    $this->assertFalse($result->isSuccess());
    $this->assertSame(302, $result->getStatusCode());
    $this->assertStringContainsString('Unexpected redirect', $result->getMessage());
  }

  /**
   * A made-up value.
   */
  private const MADE_UP_VALUE = 'made-up-value-0123456789';

  /**
   * Sends one tag through Guzzle's real client with a made-up answer.
   *
   * @param callable|\GuzzleHttp\Psr7\Response $answer
   *   The response, or a callable that gets the request.
   * @param string $value
   *   The value used as the token, or as the API key and the email.
   * @param bool $useBearerToken
   *   Whether to use the value as a bearer token.
   * @param string $tag
   *   The tag.
   *
   * @return array{\Drupal\cloudflare_purge\CloudflarePurgeResult, string[]}
   *   The result, and the text of each log entry with its context.
   */
  private function send(callable|Response $answer, string $value = self::MADE_UP_VALUE, bool $useBearerToken = TRUE, string $tag = 'node-1'): array {
    $entries = [];
    $record = static function (string|\Stringable $message, array $context = []) use (&$entries): void {
      $text = (string) $message;
      foreach ($context as $key => $item) {
        $text .= "\n" . $key . ': ' . ($item instanceof \Throwable ? $item->getMessage() . $item->getTraceAsString() : (is_scalar($item) ? $item : ''));
      }
      $entries[] = $text;
    };
    $logger = $this->createStub(LoggerChannelInterface::class);
    foreach (['error', 'warning', 'notice', 'info', 'debug'] as $level) {
      $logger->method($level)->willReturnCallback($record);
    }
    $logger->method('log')->willReturnCallback(static fn(mixed $level, string|\Stringable $message, array $context = []) => $record($message, $context));

    $client = new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]);
    // Use PHP's built-in default, whatever php.ini says.
    $setting = ini_set('zend.exception_ignore_args', '0');
    try {
      $result = $useBearerToken
        ? (new CloudflarePurgeApi($client, $logger))->purgeByTags(TRUE, self::TEST_ZONE_ID, $value, NULL, NULL, [$tag])
        : (new CloudflarePurgeApi($client, $logger))->purgeByTags(FALSE, self::TEST_ZONE_ID, '', $value, $value, [$tag]);
    }
    finally {
      ini_set('zend.exception_ignore_args', (string) $setting);
    }
    return [$result, $entries];
  }

  /**
   * A value that cannot be sent gives a fixed sentence and is not an outage.
   *
   * @param string $value
   *   The value used in the headers.
   * @param bool $useBearerToken
   *   Whether to use the value as a bearer token.
   * @param string $tag
   *   The tag.
   *
   * @dataProvider unusableRequests
   */
  #[DataProvider('unusableRequests')]
  public function testUnusableRequestGivesFixedSentence(string $value, bool $useBearerToken, string $tag): void {
    [$result, $entries] = $this->send(new Response(200, [], '{"success":true}'), $value, $useBearerToken, $tag);

    $this->assertFalse($result->isSuccess());
    $this->assertFalse($result->isTemporaryFailure());
    $this->assertSame('The request to Cloudflare could not be built. Check the credentials and the items for characters that are not allowed.', $result->getMessage());
    $this->assertCount(1, $entries);
    $this->assertStringNotContainsString('made-up', $entries[0]);
  }

  /**
   * Provides values that cannot be sent.
   *
   * @return array<string, array{string, bool, string}>
   *   The header value, whether it is a bearer token, and the tag.
   */
  public static function unusableRequests(): array {
    return [
      'token' => [self::MADE_UP_VALUE . "\n", TRUE, 'node-1'],
      'API key' => [self::MADE_UP_VALUE . "\n", FALSE, 'node-1'],
      'other token' => ["made-up\x01value", TRUE, 'node-1'],
      'tag' => [self::MADE_UP_VALUE, TRUE, "\xB1\x31"],
    ];
  }

  /**
   * A failed request gives one short log entry that names the error type.
   *
   * @param callable|\GuzzleHttp\Psr7\Response $answer
   *   The answer of the server.
   * @param string $named
   *   The text that the log entry must contain.
   * @param bool $temporary
   *   Whether the same request can work later.
   *
   * @dataProvider failedRequests
   */
  #[DataProvider('failedRequests')]
  public function testFailedRequestGivesShortLogEntry(callable|Response $answer, string $named, bool $temporary): void {
    foreach ([TRUE, FALSE] as $useBearerToken) {
      [$result, $entries] = $this->send($answer, useBearerToken: $useBearerToken);

      $this->assertFalse($result->isSuccess());
      $this->assertSame($temporary, $result->isTemporaryFailure());
      $this->assertCount(1, $entries);
      $this->assertStringContainsString($named, $entries[0]);
      foreach ([$entries[0], $result->getMessage(), (string) json_encode($result->getData())] as $text) {
        $this->assertStringNotContainsString('made-up', $text);
        $this->assertStringNotContainsString('#0 ', $text);
      }
    }
  }

  /**
   * Provides failed requests.
   *
   * @return array<string, array{callable|\GuzzleHttp\Psr7\Response, string, bool}>
   *   The answer, the text to log, and whether the failure can pass.
   */
  public static function failedRequests(): array {
    $answer = static fn(int $status): callable => static fn(RequestInterface $request): Response => new Response($status, [], (string) json_encode([
      'success' => FALSE,
      'errors' => [
        [
          'code' => 6003,
          'message' => 'Invalid headers: ' . $request->getHeaderLine('Authorization') . $request->getHeaderLine('X-Auth-Key'),
        ],
      ],
    ]));
    return [
      'server error' => [new Response(500, [], 'made-up answer'), 'not JSON', TRUE],
      'answer that is not JSON' => [new Response(200, [], '<p>made-up answer</p>'), 'not JSON', FALSE],
      'bad request' => [$answer(400), 'Invalid headers', FALSE],
      'unexpected status' => [$answer(202), 'Invalid headers', FALSE],
      'no connection' => [
        static fn(RequestInterface $request) => throw new ConnectException('cURL error 6: ' . self::headers($request), $request),
        'ConnectException, cURL error 6',
        TRUE,
      ],
      'broken request' => [
        static fn(RequestInterface $request) => throw new RequestException(self::headers($request), $request),
        'RequestException',
        TRUE,
      ],
      'other transfer error' => [
        static fn(RequestInterface $request) => throw self::transferException($request),
        'TransferException',
        TRUE,
      ],
      'error in another module' => [
        static fn(RequestInterface $request) => throw new \RuntimeException(self::headers($request)),
        'RuntimeException',
        FALSE,
      ],
      'PHP error' => [
        static fn(RequestInterface $request) => throw new \TypeError(self::headers($request)),
        'TypeError',
        FALSE,
      ],
    ];
  }

  /**
   * Creates a transfer error with the constructor of Guzzle 7 or 8.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   */
  private static function transferException(RequestInterface $request): TransferException {
    $class = new \ReflectionClass(TransferException::class);
    // Guzzle 8 needs the request too.
    return $class->newInstanceArgs($class->hasMethod('getRequest') ? [self::headers($request), $request] : [self::headers($request)]);
  }

  /**
   * Returns the text that the made-up handlers use.
   *
   * It has the headers of the request.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   */
  private static function headers(RequestInterface $request): string {
    return $request->getHeaderLine('Authorization') . $request->getHeaderLine('X-Auth-Key') . $request->getHeaderLine('X-Auth-Email');
  }

  /**
   * The log and the result have the status, the code and the message.
   *
   * @param string $value
   *   The credential.
   * @param callable $write
   *   Writes the credential in the answer.
   *
   * @dataProvider answers
   */
  #[DataProvider('answers')]
  public function testAnswerGivesStatusCodeAndMessage(string $value, callable $write): void {
    foreach ([400, 202] as $status) {
      foreach ([TRUE, FALSE] as $useBearerToken) {
        $body = '{"success":false,"note":"' . $write($value) . '","errors":[{"code":6003,"message":"Invalid request headers"},{"message":"' . $write($value) . '"}]}';
        [$result, $entries] = $this->send(new Response($status, [], $body), $value, $useBearerToken);

        $this->assertSame('Invalid request headers (code: 6003)', $result->getMessage());
        $this->assertCount(1, $entries);
        $this->assertStringContainsString((string) $status, $entries[0]);
        $this->assertStringContainsString('Invalid request headers (code: 6003)', $entries[0]);
        $this->assertStringNotContainsString('note', $entries[0]);
        $this->assertSame('[removed]', $result->getData()['note'] ?? NULL);

        $body = '{"success":false,"errors":[{"code":6003,"message":"' . $write($value) . '"}]}';
        [$result, $entries] = $this->send(new Response($status, [], $body), $value, $useBearerToken);
        $this->assertSame('[removed] (code: 6003)', $result->getMessage());
        $this->assertStringContainsString('[removed] (code: 6003)', $entries[0]);
        $this->assertStringNotContainsString('made', $entries[0]);
      }
    }
  }

  /**
   * Provides the ways to write a value in an answer.
   *
   * @return array<string, array{string, callable(string): string}>
   *   The value and the function that writes it.
   */
  public static function answers(): array {
    $value = 'made/up+value@example.com';
    $json = static fn(string $text): string => substr((string) json_encode($text), 1, -1);
    return [
      'plain' => [$value, static fn(string $text): string => $text],
      'JSON' => [$value, $json],
      'JSON numbers' => [$value, static fn(string $text): string => strtr($text, ['+' => '\\u002b', '@' => '\\u0040'])],
      'JSON in JSON' => [$value, static fn(string $text): string => $json($json($text))],
      'JSON numbers in JSON' => [$value, static fn(string $text): string => str_replace('+', '\\\\u002B', $text)],
      'URL' => [$value, rawurlencode(...)],
      'HTML' => [$value, static fn(string $text): string => str_replace('+', '&#43;', $text)],
      'upper case' => [$value, strtoupper(...)],
    ];
  }

  /**
   * The purge result does not depend on the log backend.
   */
  public function testResultWithoutLogBackend(): void {
    $logger = $this->createStub(LoggerChannelInterface::class);
    $logger->method('error')->willThrowException(new \RuntimeException('No log'));
    $logger->method('warning')->willThrowException(new \RuntimeException('No log'));
    foreach ([400, 202, 503] as $status) {
      $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response($status, [], '{}')]))]);
      $result = (new CloudflarePurgeApi($client, $logger))->purgeByTags(TRUE, self::TEST_ZONE_ID, self::MADE_UP_VALUE, NULL, NULL, range('a', 'z'));
      $this->assertSame([$status, 'Unknown error'], [$result->getStatusCode(), $result->getMessage()]);
    }
    $result = (new CloudflarePurgeApi(new Client(), $logger))->purgeEverything(TRUE, 'zone', self::MADE_UP_VALUE, NULL, NULL);
    $this->assertFalse($result->isSuccess());
  }

  /**
   * The credential parameters are marked as sensitive in both API services.
   *
   * @param class-string $class
   *   The class.
   * @param int $expected
   *   The number of credential parameters.
   *
   * @testWith ["Drupal\\cloudflare_purge\\CloudflarePurgeApi", 18]
   *           ["Drupal\\cloudflare_purge_relay\\RelayPurgeApi", 18]
   */
  #[TestWith([CloudflarePurgeApi::class, 18])]
  #[TestWith([RelayPurgeApi::class, 18])]
  public function testCredentialParametersAreMarked(string $class, int $expected): void {
    if (!class_exists($class)) {
      require_once dirname(__DIR__, 3) . '/modules/cloudflare_purge_relay/src/RelayPurgeApi.php';
    }
    $marked = 0;
    foreach ((new \ReflectionClass($class))->getMethods() as $method) {
      foreach ($method->getParameters() as $parameter) {
        if (in_array($parameter->getName(), ['bearerToken', 'authorization', 'email'], TRUE)) {
          $this->assertCount(1, $parameter->getAttributes('SensitiveParameter'), $method->getName() . ' ' . $parameter->getName());
          $marked++;
        }
      }
    }
    $this->assertSame($expected, $marked);
  }

  /**
   * The request does not depend on client settings or keep the credentials.
   */
  public function testRequestOptionsAndArguments(): void {
    $calls = [];
    $answer = static function (RequestInterface $request, array $options) use (&$calls): Response {
      foreach (debug_backtrace() as $frame) {
        if (($frame['class'] ?? '') === CloudflarePurgeApi::class && str_starts_with($frame['function'], 'purge')) {
          // The token, the API key and the email.
          $calls[$frame['function']] = [
            $options['debug'] ?? NULL,
            array_map(
              static fn(mixed $value): mixed => $value instanceof \SensitiveParameterValue ? $value->getValue() : $value,
              array_slice($frame['args'] ?? [], 2, 3),
            ),
            $request->getHeaderLine('X-Auth-Key'),
          ];
        }
      }
      return new Response(200, [], '{"success":true}');
    };
    $handler = HandlerStack::create(new MockHandler(array_fill(0, 5, $answer)));
    $client = new Client(['debug' => TRUE, 'handler' => $handler]);
    $api = new CloudflarePurgeApi($client, $this->createStub(LoggerChannelInterface::class));
    $arguments = [FALSE, self::TEST_ZONE_ID, self::MADE_UP_VALUE, self::MADE_UP_VALUE, self::MADE_UP_VALUE];
    $api->purgeEverything(...$arguments);
    $api->purgeByUrls(...[...$arguments, ['https://example.com/']]);
    $api->purgeByTags(...[...$arguments, ['node-1']]);
    $api->purgeByPrefixes(...[...$arguments, ['example.com/a']]);
    $api->purgeByHostnames(...[...$arguments, ['example.com']]);

    $expected = [FALSE, ['', NULL, NULL], self::MADE_UP_VALUE];
    $this->assertSame([
      'purgeEverything' => $expected,
      'purgeByUrls' => $expected,
      'purgeByTags' => $expected,
      'purgeByPrefixes' => $expected,
      'purgeByHostnames' => $expected,
    ], $calls);
  }

  /**
   * A wrong Zone ID gives a fixed sentence in the log.
   */
  public function testInvalidZoneIdGivesFixedSentence(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('error')
      ->with('Cloudflare purge failed: the Zone ID must be a 32-character hexadecimal string.');

    (new CloudflarePurgeApi($this->createStub(ClientInterface::class), $logger))
      ->purgeEverything(TRUE, 'made-up-zone', self::MADE_UP_VALUE, NULL, NULL);
  }

}
