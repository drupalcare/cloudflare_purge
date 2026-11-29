<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge_relay\Unit;

use Drupal\cloudflare_purge_relay\RelayProtocol;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the relay protocol values copied from the DrupalCare edge relay.
 *
 * The source, containers/platform/edge/dc-edge-relay (lines 18, 63-68,
 * 89-90), lives in another repository, so this test pins the copied values.
 * A failure here means someone changed one side: change both, on purpose.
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
    $this->assertSame(1, RelayProtocol::VERSION);
    $this->assertSame(16384, RelayProtocol::MAX_REQUEST_BYTES);
    $this->assertSame(2.0, RelayProtocol::TIMEOUT_SECONDS);
    $this->assertSame(100, RelayProtocol::MAX_ITEMS);
    $this->assertSame(['urls', 'hostnames', 'tags', 'prefixes', 'everything'], RelayProtocol::KINDS);
    $this->assertSame(['v', 'kind', 'items'], RelayProtocol::KEYS);
    $this->assertSame("accepted\n", RelayProtocol::ANSWER_ACCEPTED);
    $this->assertSame("busy\n", RelayProtocol::ANSWER_BUSY);
    $this->assertSame('refused ', RelayProtocol::ANSWER_REFUSED_PREFIX);
  }

  /**
   * Every reason word the relay sends passes the client's word check.
   */
  public function testRelayReasonWordsPassTheWordCheck(): void {
    // Copied from dc-edge-relay parse_request(), the identity checks and
    // the connection handler (Refused("...") and b"refused ...").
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
