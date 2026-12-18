<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\HtmlText;
use Drupal\Core\Http\ClientFactory;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Downloads a public web page as plain text.
 *
 * Users choose the address, so without these checks they could make the server
 * open private pages, such as a router or a database on the same network.
 */
class PageFetcher {

  /**
   * The largest page that is downloaded, in bytes.
   */
  private const int MAX_BYTES = 3 * 1024 * 1024;

  /**
   * The most redirects that are followed.
   */
  private const int MAX_REDIRECTS = 5;

  /**
   * A shorter text is usually an error or a page that needs JavaScript.
   */
  private const int MIN_CHARACTERS = 100;

  public function __construct(
    private readonly ClientFactory $httpClientFactory,
  ) {}

  /**
   * Checks the form of an address. Does not use the network.
   */
  public static function isAllowedUrl(string $url): bool {
    if (strlen($url) > 2048) {
      return FALSE;
    }
    try {
      return self::isAllowedUri(new Uri($url));
    }
    catch (\InvalidArgumentException) {
      return FALSE;
    }
  }

  /**
   * Downloads a page and returns its text.
   *
   * @throws \RuntimeException
   *   If the page is not allowed, not available or has no readable text.
   */
  public function fetch(string $url): string {
    if (!self::isAllowedUrl($url)) {
      throw new \RuntimeException('The address is not allowed.');
    }
    $uri = new Uri($url);
    for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
      $body = '';
      $response = $this->request($uri, $body);
      $status = $response->getStatusCode();
      if (in_array($status, [301, 302, 303, 307, 308], TRUE) && $response->hasHeader('Location')) {
        // Every new address goes through the same checks.
        try {
          $uri = UriResolver::resolve($uri, new Uri($response->getHeaderLine('Location')));
        }
        catch (\InvalidArgumentException) {
          throw new \RuntimeException('The page redirects to an invalid address.');
        }
        continue;
      }
      if ($status !== 200) {
        throw new \RuntimeException("The site answered with status $status.");
      }
      return $this->toText($response, $body);
    }
    throw new \RuntimeException('The page redirects too often.');
  }

  /**
   * Finds the IPv4 addresses of a host.
   *
   * @return string[]
   *   The addresses, or an empty array if the host is unknown.
   */
  protected function resolveHost(string $host): array {
    return gethostbynamel($host) ?: [];
  }

  /**
   * Accepts normal web addresses with a domain name.
   */
  private static function isAllowedUri(UriInterface $uri): bool {
    return in_array($uri->getScheme(), ['http', 'https'], TRUE)
      && $uri->getUserInfo() === ''
      && in_array($uri->getPort(), [NULL, 80, 443], TRUE)
      // A domain name with a dot and an ending. This refuses IP addresses in
      // all their notations, and names such as "localhost".
      && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]*[a-z0-9])?\.)+[a-z](?:[a-z0-9-]*[a-z0-9])$/D', $uri->getHost()) === 1;
  }

  /**
   * Sends one request, only to a public IP address.
   */
  private function request(UriInterface $uri, string &$body): ResponseInterface {
    if (!self::isAllowedUri($uri)) {
      throw new \RuntimeException('The address is not allowed.');
    }
    $host = $uri->getHost();
    $ips = $this->resolveHost($host);
    if (!$ips) {
      throw new \RuntimeException('The site was not found.');
    }
    foreach ($ips as $ip) {
      if (!$this->isPublicIp($ip)) {
        throw new \RuntimeException('The address is not public.');
      }
    }
    $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

    // Counts the bytes while they arrive, because a server can lie about size.
    $sink = FnStream::decorate(Utils::streamFor(''), [
      'write' => static function (string $data) use (&$body): int {
        if (strlen($body) + strlen($data) > self::MAX_BYTES) {
          throw new \RuntimeException('The page is too large.');
        }
        $body .= $data;
        return strlen($data);
      },
    ]);
    try {
      return $this->httpClientFactory->fromOptions()->request('GET', $uri, [
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
        'connect_timeout' => 5,
        'timeout' => 20,
        'proxy' => '',
        'decode_content' => FALSE,
        'headers' => [
          'Accept' => 'text/html,application/xhtml+xml,text/plain',
          'Accept-Encoding' => 'identity',
        ],
        'sink' => $sink,
        // Connect to the address that was checked. A second DNS lookup could
        // give a different, private address.
        'curl' => [CURLOPT_RESOLVE => ["$host:$port:" . implode(',', $ips)]],
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException('The page could not be downloaded.', 0, $e);
    }
  }

  /**
   * Checks that an IPv4 address belongs to the public internet.
   */
  private function isPublicIp(string $ip): bool {
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== FALSE
      // Multicast, and the old IPv6 relay addresses.
      && !IpUtils::checkIp($ip, ['224.0.0.0/4', '192.88.99.0/24']);
  }

  /**
   * Turns a downloaded page into text.
   */
  private function toText(ResponseInterface $response, string $body): string {
    if (!in_array(strtolower($response->getHeaderLine('Content-Encoding')), ['', 'identity'], TRUE)) {
      throw new \RuntimeException('The page uses an unexpected compression.');
    }
    $type = strtolower($response->getHeaderLine('Content-Type'));
    $mime = trim(explode(';', $type)[0]);
    if (!in_array($mime, ['text/html', 'application/xhtml+xml', 'text/plain'], TRUE)) {
      throw new \RuntimeException('The address is not a web page or text.');
    }
    // The character set is in the header, or near the start of the page.
    if (preg_match('/charset=["\']?([a-z0-9_-]+)/', $type, $match)
      || preg_match('/<meta[^>]+charset=["\']?([a-z0-9_-]+)/i', substr($body, 0, 4096), $match)) {
      try {
        $body = mb_convert_encoding($body, 'UTF-8', $match[1]);
      }
      catch (\ValueError) {
        throw new \RuntimeException('The page uses an unknown character set.');
      }
    }
    $body = mb_scrub($body, 'UTF-8');
    $text = $mime === 'text/plain' ? HtmlText::clean($body) : HtmlText::extract($body);
    if (mb_strlen($text) < self::MIN_CHARACTERS) {
      throw new \RuntimeException('The page has too little readable text.');
    }
    return $text;
  }

}
