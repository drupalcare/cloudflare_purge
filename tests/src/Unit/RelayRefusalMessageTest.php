<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\CloudflarePurgeSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the one home of the relay refusal message: build, then parse.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeSettings::class)]
#[Group('cloudflare_purge')]
class RelayRefusalMessageTest extends TestCase {

  /**
   * A built message parses back to the same word.
   *
   * @dataProvider wordProvider
   */
  #[DataProvider('wordProvider')]
  public function testRoundTrip(string $word): void {
    $message = CloudflarePurgeSettings::relayRefusalMessage($word);
    $this->assertStringStartsWith(CloudflarePurgeSettings::RELAY_REFUSAL_PREFIX, $message);
    $this->assertSame($word, CloudflarePurgeSettings::relayRefusalReason($message));
  }

  /**
   * Data provider for testRoundTrip().
   *
   * @return array<string, array{string}>
   *   The reason word.
   */
  public static function wordProvider(): array {
    return [
      'too_many_items' => ['too_many_items'],
      'too_big' => ['too_big'],
      'encode_error' => ['encode_error'],
      'bad_item' => ['bad_item'],
      'bad_utf8' => ['bad_utf8'],
    ];
  }

  /**
   * Any other message gives "unknown", never part of its text.
   *
   * @dataProvider otherMessageProvider
   */
  #[DataProvider('otherMessageProvider')]
  public function testOtherMessageGivesUnknown(string $message): void {
    $this->assertSame('unknown', CloudflarePurgeSettings::relayRefusalReason($message));
  }

  /**
   * Data provider for testOtherMessageGivesUnknown().
   *
   * @return array<string, array{string}>
   *   The message.
   */
  public static function otherMessageProvider(): array {
    $prefix = CloudflarePurgeSettings::RELAY_REFUSAL_PREFIX;
    return [
      'url after prefix' => [$prefix . 'https://example.com/secret'],
      'word then url' => [$prefix . 'too_big https://example.com/a'],
      'word then newline' => [$prefix . "too_big\n"],
      'upper case word' => [$prefix . 'Too_Big'],
      'empty word' => [$prefix],
      'text before prefix' => ['x ' . $prefix . 'too_big'],
      'unexpected answer' => ['Purge relay sent an unexpected answer.'],
      'retry message' => ['Purge relay could not take the request: busy'],
      'empty' => [''],
    ];
  }

}
