<?php

declare(strict_types=1);

namespace Drupal\cloudflare_purge_relay;

/**
 * Talks to the relay over a local Unix stream socket.
 *
 * One request per connection: connect, write, shut the write side down
 * (STREAM_SHUT_WR, so the relay sees the end of the request), read the answer
 * until the relay closes, all inside one deadline.
 */
final class UnixSocketRelayTransport implements RelayTransportInterface {

  /**
   * {@inheritdoc}
   */
  public function exchange(string $address, string $request, float $timeoutSeconds, int $maxAnswerBytes): string {
    if (!str_starts_with($address, 'unix://')) {
      throw new RelayTransportException('bad_address');
    }

    $deadline = microtime(TRUE) + $timeoutSeconds;
    $errno = 0;
    $errstr = '';
    // The error text may name the socket path; it is discarded on purpose.
    $stream = @stream_socket_client($address, $errno, $errstr, $timeoutSeconds, STREAM_CLIENT_CONNECT);
    if (!is_resource($stream)) {
      throw new RelayTransportException('unreachable');
    }

    try {
      $this->setTimeout($stream, $deadline);
      $written = 0;
      $length = strlen($request);
      while ($written < $length) {
        $this->setTimeout($stream, $deadline);
        $chunk = @fwrite($stream, substr($request, $written));
        if ($chunk === FALSE || $chunk === 0) {
          throw new RelayTransportException('write_failed');
        }
        $written += $chunk;
      }

      if (!@stream_socket_shutdown($stream, STREAM_SHUT_WR)) {
        throw new RelayTransportException('shutdown_failed');
      }

      $answer = '';
      while (!feof($stream) && strlen($answer) < $maxAnswerBytes) {
        $this->setTimeout($stream, $deadline);
        $chunk = @fread($stream, $maxAnswerBytes - strlen($answer));
        $meta = stream_get_meta_data($stream);
        if ($meta['timed_out']) {
          throw new RelayTransportException('timeout');
        }
        if ($chunk === FALSE) {
          throw new RelayTransportException('read_failed');
        }
        $answer .= $chunk;
      }

      return $answer;
    }
    finally {
      fclose($stream);
    }
  }

  /**
   * Sets the stream timeout to what is left of the deadline.
   *
   * @param resource $stream
   *   The socket stream.
   * @param float $deadline
   *   The deadline as a microtime(TRUE) value.
   *
   * @throws \Drupal\cloudflare_purge_relay\RelayTransportException
   *   When the deadline has already passed.
   */
  private function setTimeout($stream, float $deadline): void {
    $left = $deadline - microtime(TRUE);
    if ($left <= 0) {
      throw new RelayTransportException('timeout');
    }
    $seconds = (int) floor($left);
    stream_set_timeout($stream, $seconds, (int) (($left - $seconds) * 1000000));
  }

}
