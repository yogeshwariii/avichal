<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Unit;

use Drupal\avichal\Service\PageFetcher;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that only public web pages are downloaded. Does not use the network.
 */
#[CoversClass(PageFetcher::class)]
#[Group('avichal')]
class PageFetcherTest extends UnitTestCase {

  /**
   * The prepared answers.
   */
  protected MockHandler $handler;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);
    $this->handler = new MockHandler();
  }

  /**
   * Creates a fetcher with prepared answers and a fixed DNS result.
   */
  protected function fetcher(array $responses, array $dns = []): PageFetcher {
    $this->handler->append(...$responses);
    $fetcher = new class (new ClientFactory(HandlerStack::create($this->handler))) extends PageFetcher {

      /**
       * IP addresses by host name.
       */
      public array $dns = [];

      /**
       * {@inheritdoc}
       */
      protected function resolveHost(string $host): array {
        return $this->dns[$host] ?? [];
      }

    };
    $fetcher->dns = $dns + ['example.com' => ['93.184.215.14']];
    return $fetcher;
  }

  /**
   * Creates a successful answer with enough text.
   */
  protected function page(string $text = 'Lesson ', string $type = 'text/html; charset=utf-8'): Response {
    return new Response(200, ['Content-Type' => $type], '<main>' . str_repeat($text, 30) . '</main>');
  }

  /**
   * Tests the form of addresses.
   */
  #[DataProvider('urlProvider')]
  public function testAllowedUrls(string $url, bool $expected): void {
    $this->assertSame($expected, PageFetcher::isAllowedUrl($url));
  }

  /**
   * Addresses, and whether they are allowed.
   */
  public static function urlProvider(): array {
    return [
      ['https://example.com/lesson?a=1#part', TRUE],
      ['HTTP://Docs.Example.com:80/', TRUE],
      ['https://example.com:8443/', FALSE],
      ['http://example.com:3306/', FALSE],
      ['ftp://example.com/', FALSE],
      ['file:///etc/passwd', FALSE],
      ['javascript:alert(1)', FALSE],
      ['//example.com/', FALSE],
      ['https://user:pass@example.com/', FALSE],
      ['http://localhost/', FALSE],
      ['http://127.0.0.1/', FALSE],
      ['http://127.1/', FALSE],
      ['http://2130706433/', FALSE],
      ['http://0x7f.0.0.0x1/', FALSE],
      ['http://[::1]/', FALSE],
      ['http://example.com./', FALSE],
      ['', FALSE],
    ];
  }

  /**
   * Tests that a name for a private address is refused before connecting.
   */
  #[DataProvider('privateIpProvider')]
  public function testPrivateAddresses(string $ip): void {
    $fetcher = $this->fetcher([$this->page()], ['trap.example.com' => ['93.184.215.14', $ip]]);
    try {
      $fetcher->fetch('https://trap.example.com/');
      $this->fail('The address was accepted.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('The address is not public.', $e->getMessage());
    }
    $this->assertNull($this->handler->getLastRequest());
  }

  /**
   * Addresses that are not on the public internet.
   */
  public static function privateIpProvider(): array {
    return array_map(fn (string $ip): array => [$ip], [
      '127.0.0.1',
      '10.0.0.5',
      '172.16.0.1',
      '192.168.1.1',
      '169.254.169.254',
      '100.64.0.1',
      '0.0.0.0',
      '224.0.0.1',
      '255.255.255.255',
    ]);
  }

  /**
   * Tests redirects to public and private addresses.
   */
  public function testRedirects(): void {
    $redirect = fn (string $to): Response => new Response(302, ['Location' => $to]);
    $fetcher = $this->fetcher([$redirect('/new'), $this->page()]);
    $this->assertStringStartsWith('Lesson Lesson', $fetcher->fetch('https://example.com/old'));
    $this->assertSame('https://example.com/new', (string) $this->handler->getLastRequest()->getUri());

    $dns = ['router.example.com' => ['192.168.1.1']];
    foreach (['http://127.0.0.1/', 'https://router.example.com/', 'file:///etc/passwd'] as $target) {
      $fetcher = $this->fetcher([$redirect($target)], $dns);
      try {
        $fetcher->fetch('https://example.com/');
        $this->fail("The redirect to $target was followed.");
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString('address is not', $e->getMessage());
      }
    }

    $this->expectExceptionMessage('redirects too often');
    $this->fetcher(array_fill(0, 10, $redirect('/again')))->fetch('https://example.com/');
  }

  /**
   * Tests answers that cannot be used.
   */
  #[DataProvider('badResponseProvider')]
  public function testBadResponses(Response $response, string $message): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);
    $this->fetcher([$response])->fetch('https://example.com/');
  }

  /**
   * Answers with the expected reason.
   */
  public static function badResponseProvider(): array {
    $html = ['Content-Type' => 'text/html'];
    return [
      'missing' => [new Response(404, $html, 'Gone'), 'status 404'],
      'pdf' => [new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'), 'not a web page'],
      'empty' => [new Response(200, $html, '<div id="app"></div>'), 'too little'],
      'compressed' => [new Response(200, $html + ['Content-Encoding' => 'gzip'], 'x'), 'compression'],
      'large' => [new Response(200, $html, str_repeat('a', 4 * 1024 * 1024)), 'too large'],
    ];
  }

  /**
   * Tests other character sets and plain text.
   */
  public function testCharacterSets(): void {
    $fetcher = $this->fetcher([
      $this->page("caf\xE9 ", 'text/html; charset=ISO-8859-1'),
      new Response(200, ['Content-Type' => 'text/plain'], str_repeat('1 < 2 ', 30)),
    ]);
    $this->assertStringStartsWith('café café', $fetcher->fetch('https://example.com/'));
    $this->assertStringStartsWith('1 < 2 1 < 2', $fetcher->fetch('https://example.com/'));
  }

}
