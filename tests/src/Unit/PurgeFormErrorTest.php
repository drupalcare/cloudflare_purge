<?php

declare(strict_types=1);

namespace Drupal\Tests\cloudflare_purge\Unit;

use Drupal\cloudflare_purge\Form\CloudflarePurgeByHostname;
use Drupal\cloudflare_purge\Form\CloudflarePurgeByPrefix;
use Drupal\cloudflare_purge\Form\CloudflarePurgeByTag;
use Drupal\cloudflare_purge\Form\CloudflarePurgeByUrl;
use Drupal\cloudflare_purge\Form\CloudflarePurgeEverything;
use Drupal\cloudflare_purge\PurgeInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the five purge forms say when the purge service throws.
 *
 * @group cloudflare_purge
 */
#[CoversClass(CloudflarePurgeByHostname::class)]
#[CoversClass(CloudflarePurgeByPrefix::class)]
#[CoversClass(CloudflarePurgeByTag::class)]
#[CoversClass(CloudflarePurgeByUrl::class)]
#[CoversClass(CloudflarePurgeEverything::class)]
#[Group('cloudflare_purge')]
final class PurgeFormErrorTest extends UnitTestCase {

  /**
   * The page and the log get fixed sentences, and the log names the type.
   *
   * @param class-string $class
   *   The form.
   * @param string $method
   *   The method of the purge service.
   * @param string $value
   *   The form state key of the items.
   * @param string $pageText
   *   The end of the sentence on the page.
   * @param string $logText
   *   The start of the log entry.
   * @param \Throwable $error
   *   The error of the purge service.
   *
   * @dataProvider errors
   */
  #[DataProvider('errors')]
  public function testUnexpectedError(string $class, string $method, string $value, string $pageText, string $logText, \Throwable $error): void {
    $purge = $this->createMock(PurgeInterface::class);
    $purge->expects($this->once())->method($method)->willThrowException($error);

    $entries = [];
    $logger = $this->createStub(LoggerChannelInterface::class);
    $logger->method('error')->willReturnCallback(static function (string|\Stringable $message, array $context = []) use (&$entries): void {
      $entries[] = strtr((string) $message, $context);
    });
    $loggerFactory = $this->createStub(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($logger);

    $errors = [];
    $messenger = $this->createStub(MessengerInterface::class);
    $messenger->method('addError')->willReturnCallback(static function (string|\Stringable $message) use (&$errors, $messenger): MessengerInterface {
      $errors[] = (string) $message;
      return $messenger;
    });

    $form = new $class($purge);
    $form->setStringTranslation($this->getStringTranslationStub());
    $form->setLoggerFactory($loggerFactory);
    $form->setMessenger($messenger);
    $formState = (new FormState())->set($value, ['item']);
    $build = [];
    $form->submitForm($build, $formState);

    $this->assertSame(["An unexpected error occurred while $pageText. Check the logs for details."], $errors);
    $this->assertSame(["$logText stopped with an unexpected error (" . $error::class . '). Check the Cloudflare credentials and the modules that provide them.'], $entries);
  }

  /**
   * Provides each form with an exception and with a PHP error.
   *
   * @return array<string, array{class-string, string, string, string, string, \Throwable}>
   *   The form, the method, the form state key, both texts and the error.
   */
  public static function errors(): array {
    $forms = [
      'everything' => [
        CloudflarePurgeEverything::class,
        'purgeEverything',
        'unused',
        'purging everything',
        'The purge of everything',
      ],
      'URL' => [
        CloudflarePurgeByUrl::class,
        'purgeByUrls',
        'parsed_urls',
        'purging URLs',
        'The URL purge',
      ],
      'tag' => [
        CloudflarePurgeByTag::class,
        'purgeByTags',
        'parsed_tags',
        'purging cache tags',
        'The tag purge',
      ],
      'prefix' => [
        CloudflarePurgeByPrefix::class,
        'purgeByPrefixes',
        'parsed_prefixes',
        'purging by prefix',
        'The prefix purge',
      ],
      'hostname' => [
        CloudflarePurgeByHostname::class,
        'purgeByHostnames',
        'parsed_hostnames',
        'purging hostnames',
        'The hostname purge',
      ],
    ];
    $sets = [];
    foreach ($forms as $name => $form) {
      $sets["$name, exception"] = [...$form, new \RuntimeException('made-up text')];
      $sets["$name, PHP error"] = [...$form, new \TypeError('made-up text')];
    }
    return $sets;
  }

}
