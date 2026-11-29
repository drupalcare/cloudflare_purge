<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge_relay;

/**
 * Thrown when the relay socket cannot be reached, written or read in time.
 *
 * The message is one fixed reason word, never a path, URL or tag.
 */
final class RelayTransportException extends \RuntimeException {}
