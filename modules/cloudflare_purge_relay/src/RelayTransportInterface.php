<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge_relay;

/**
 * Sends one request to the relay and returns its one-line answer.
 */
interface RelayTransportInterface {

  /**
   * Connects, writes the request, shuts the write side down, reads the answer.
   *
   * @param string $address
   *   The socket address, "unix://" followed by an absolute path.
   * @param string $request
   *   The encoded request.
   * @param float $timeoutSeconds
   *   The connect and read deadline.
   * @param int $maxAnswerBytes
   *   The most answer bytes to read; a longer answer is returned cut short.
   *
   * @return string
   *   The raw answer bytes.
   *
   * @throws \Drupal\cloudflare_purge_relay\RelayTransportException
   *   When the socket cannot be connected, written or read in time.
   */
  public function exchange(string $address, string $request, float $timeoutSeconds, int $maxAnswerBytes): string;

}
