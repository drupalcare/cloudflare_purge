<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\CloudflarePurgeResult;
use Drupal\cloudflare_purge\Commands\CloudflarePurgeCommands;
use Drupal\cloudflare_purge\PurgeInterface;
use Drush\Commands\DrushCommands;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a deploy script can see that a purge command failed.
 *
 * Drush uses an integer return value as the exit code. Without one it exits
 * with 0.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeCommands::class)]
#[Group('cloudflare_purge')]
final class PurgeCommandExitCodeTest extends TestCase {

  /**
   * Runs one command and returns its exit code.
   *
   * @param string $method
   *   The command method.
   * @param array<int, mixed> $arguments
   *   The command arguments.
   * @param bool $success
   *   Whether Cloudflare accepts the purge.
   */
  private function exitCode(string $method, array $arguments, bool $success): int {
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    $result = new CloudflarePurgeResult($success, $success ? 200 : 503, 'Result');
    foreach (['purgeEverything', 'purgeByUrls', 'purgeByTags', 'purgeByPrefixes', 'purgeByHostnames'] as $name) {
      $purge->method($name)->willReturn($result);
    }
    $commands = new CloudflarePurgeCommands($purge);
    $commands->setLogger($this->createStub(DrushLoggerManager::class));
    $return = (new \ReflectionMethod($commands, $method))->invokeArgs($commands, $arguments);
    return is_int($return) ? $return : DrushCommands::EXIT_SUCCESS;
  }

  /**
   * A purge that worked exits with 0, and one that failed with 1.
   *
   * @param string $method
   *   The command method.
   * @param array<int, mixed> $arguments
   *   The command arguments.
   *
   * @dataProvider commands
   */
  #[DataProvider('commands')]
  public function testExitCode(string $method, array $arguments): void {
    $this->assertSame(DrushCommands::EXIT_SUCCESS, $this->exitCode($method, $arguments, TRUE), 'The purge worked.');
    $this->assertSame(DrushCommands::EXIT_FAILURE, $this->exitCode($method, $arguments, FALSE), 'The purge failed.');
  }

  /**
   * A command that cannot start the purge exits with 1.
   */
  public function testExitCodeWithoutPurge(): void {
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(FALSE);
    $commands = new CloudflarePurgeCommands($purge);
    $commands->setLogger($this->createStub(DrushLoggerManager::class));
    $this->assertSame(DrushCommands::EXIT_FAILURE, $commands->purgeAll(), 'No credentials.');
    $this->assertSame(DrushCommands::EXIT_FAILURE, $commands->purgeTags(['node:1']), 'No credentials.');

    $this->assertSame(DrushCommands::EXIT_FAILURE, $this->exitCode('purgeUrls', [['not a url']], TRUE), 'Invalid URL.');
    $this->assertSame(DrushCommands::EXIT_FAILURE, $this->exitCode('purgeTags', [[]], TRUE), 'No tag.');
  }

  /**
   * An unexpected error exits with 1 and is reported with its type.
   *
   * @param string $method
   *   The command method.
   * @param array<int, mixed> $arguments
   *   The command arguments.
   *
   * @dataProvider commands
   */
  #[DataProvider('commands')]
  public function testUnexpectedError(string $method, array $arguments): void {
    $purge = $this->createStub(PurgeInterface::class);
    $purge->method('hasCredentials')->willReturn(TRUE);
    foreach (['purgeEverything', 'purgeByUrls', 'purgeByTags', 'purgeByPrefixes', 'purgeByHostnames'] as $name) {
      $purge->method($name)->willThrowException(new \TypeError('made-up text'));
    }
    $entries = [];
    $logger = $this->createStub(DrushLoggerManager::class);
    $logger->method('error')->willReturnCallback(static function (string|\Stringable $message) use (&$entries): void {
      $entries[] = (string) $message;
    });
    $commands = new CloudflarePurgeCommands($purge);
    $commands->setLogger($logger);

    $this->assertSame(DrushCommands::EXIT_FAILURE, (new \ReflectionMethod($commands, $method))->invokeArgs($commands, $arguments));
    $this->assertCount(1, $entries);
    $this->assertStringContainsString('unexpected error (TypeError)', $entries[0]);
    $this->assertStringNotContainsString('made-up', $entries[0]);
  }

  /**
   * Provides the purge commands.
   *
   * @return array<string, array{string, array<int, mixed>}>
   *   The method and its arguments.
   */
  public static function commands(): array {
    return [
      'all' => ['purgeAll', []],
      'url' => ['purgeUrls', [['https://example.com/page']]],
      'tags' => ['purgeTags', [['node:1']]],
      'prefixes' => ['purgePrefixes', [['example.com/blog/']]],
      'hostnames' => ['purgeHostnames', [['www.example.com']]],
    ];
  }

}
