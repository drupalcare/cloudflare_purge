<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge_relay\Unit;

use Drupal\cloudflare_purge_relay\RelayProtocol;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the relay protocol values copied from the provider's local relay.
 *
 * The relay is a separate program that does not ship with this module, so
 * this test pins the copied values. A failure here means someone changed one
 * side: change both, on purpose.
 *
 * @group cloudflare_purge
 */
#[CoversClass(RelayProtocol::class)]
#[Group('cloudflare_purge')]
class RelayProtocolTest extends UnitTestCase {

  /**
   * Every protocol value matches the relay's.
   */
  public function testValuesMatchTheRelay(): void {
    $expected = [
      'VERSION' => 1,
      'MAX_REQUEST_BYTES' => 16384,
      'TIMEOUT_SECONDS' => 2.0,
      'MAX_ITEMS' => 100,
      'KINDS' => ['urls', 'hostnames', 'tags', 'prefixes', 'everything'],
      'KEYS' => ['v', 'kind', 'items'],
      'ANSWER_ACCEPTED' => "accepted\n",
      'ANSWER_BUSY' => "busy\n",
      'ANSWER_REFUSED_PREFIX' => 'refused ',
    ];
    $actual = (new \ReflectionClass(RelayProtocol::class))->getConstants();
    foreach ($expected as $name => $value) {
      $this->assertSame($value, $actual[$name] ?? NULL, $name);
    }
  }

  /**
   * Every reason word the relay sends passes the client's word check.
   */
  public function testRelayReasonWordsPassTheWordCheck(): void {
    // Copied from the relay's request parser, its identity checks and its
    // connection handler, which send "refused <reason word>" answers.
    $words = [
      'too_big', 'bad_utf8', 'bad_json', 'second_object', 'not_object',
      'unknown_key', 'missing_key', 'bad_version', 'bad_kind', 'bad_items',
      'bad_count', 'bad_item', 'peer_unreadable', 'no_record',
      'env_id_mismatch', 'record_mismatch', 'user_mismatch', 'no_range',
      'range_mismatch', 'level_mismatch', 'folder_mismatch', 'uid_mismatch',
      'closed', 'internal', 'read_error', 'timeout',
    ];
    foreach ($words as $word) {
      $this->assertSame(1, preg_match(RelayProtocol::REASON_PATTERN, $word), $word);
    }
  }

}
