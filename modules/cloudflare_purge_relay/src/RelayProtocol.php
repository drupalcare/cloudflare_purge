<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge_relay;

/**
 * The relay wire protocol: request keys, limits and answer words.
 *
 * The one home of these values in this module. Their source is the DrupalCare
 * edge relay, containers/platform/edge/dc-edge-relay in the DrupalCare host
 * repository: PROTOCOL_V (line 63), MAX_REQUEST_BYTES (64),
 * READ_DEADLINE_SECONDS (65), MAX_ITEMS (66), KINDS (67), KEYS (68),
 * ACCEPTED and BUSY (89-90), and the "refused <reason word>" answer (18).
 * That repository does not ship with this module, so no test can compare the
 * two files; RelayProtocolTest pins the values here instead. A change on the
 * relay side must be copied here by hand and the test updated with it.
 */
final class RelayProtocol {

  /**
   * The protocol version sent as "v".
   */
  public const VERSION = 1;

  /**
   * The largest encoded request the relay reads, in bytes.
   */
  public const MAX_REQUEST_BYTES = 16384;

  /**
   * Connect and read deadline, in seconds.
   */
  public const TIMEOUT_SECONDS = 2.0;

  /**
   * The most items one request may carry.
   */
  public const MAX_ITEMS = 100;

  /**
   * The request kinds the relay accepts.
   */
  public const KIND_URLS = 'urls';
  public const KIND_HOSTNAMES = 'hostnames';
  public const KIND_TAGS = 'tags';
  public const KIND_PREFIXES = 'prefixes';
  public const KIND_EVERYTHING = 'everything';

  /**
   * Every kind, in the relay's order.
   */
  public const KINDS = [
    self::KIND_URLS,
    self::KIND_HOSTNAMES,
    self::KIND_TAGS,
    self::KIND_PREFIXES,
    self::KIND_EVERYTHING,
  ];

  /**
   * The exact request keys; the relay refuses any other key.
   */
  public const KEYS = ['v', 'kind', 'items'];

  /**
   * The answer to an accepted request.
   */
  public const ANSWER_ACCEPTED = "accepted\n";

  /**
   * The answer when the relay cannot take the request now; worth a retry.
   */
  public const ANSWER_BUSY = "busy\n";

  /**
   * The prefix of a refusal answer: "refused <reason word>\n".
   */
  public const ANSWER_REFUSED_PREFIX = 'refused ';

  /**
   * A reason word as this client accepts it before logging it.
   */
  public const REASON_PATTERN = '/^[a-z_]{1,64}$/';

  /**
   * The longest answer this client reads, in bytes.
   */
  public const MAX_ANSWER_BYTES = 128;

}
