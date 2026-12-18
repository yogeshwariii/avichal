<?php

declare(strict_types=1);

namespace Drupal\avichal;

use Masterminds\HTML5;

/**
 * Turns a web page into readable plain text.
 */
final class HtmlText {

  /**
   * Elements that never contain learning text.
   */
  private const array SKIP = [
    'head', 'script', 'style', 'noscript', 'template', 'svg', 'iframe',
    'object', 'nav', 'aside', 'footer', 'form', 'button', 'select',
  ];

  /**
   * Elements that start on a new line.
   */
  private const array BLOCKS = [
    'address', 'article', 'blockquote', 'dd', 'div', 'dl', 'dt', 'figcaption',
    'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main',
    'ol', 'p', 'pre', 'section', 'table', 'tr', 'ul',
  ];

  /**
   * Extracts the text of the main part of a page.
   *
   * @param string $html
   *   The page, in UTF-8.
   */
  public static function extract(string $html): string {
    $document = (new HTML5(['disable_html_ns' => TRUE]))->loadHTML($html);
    $xpath = new \DOMXPath($document);
    // Prefer the marked main content, so that menus are left out. The last
    // query is for pages without a body tag, which HTML allows.
    foreach (['//main', '//*[@role="main"]', '//article', '//body', '/*'] as $query) {
      $nodes = $xpath->query($query);
      // Several articles are usually a list, so then the whole body is used.
      if ($nodes->length === 1) {
        $text = self::clean(self::read($nodes->item(0)));
        if ($text !== '') {
          return $text;
        }
      }
    }
    return '';
  }

  /**
   * Removes control characters and surplus white space from text.
   */
  public static function clean(string $text): string {
    $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
    $text = preg_replace('/[^\P{C}\n\t\x{200C}\x{200D}]/u', '', $text);
    $text = preg_replace('/[ \t]+$/mu', '', $text);
    return trim(preg_replace('/\n{3,}/', "\n\n", $text));
  }

  /**
   * Collects the text of an element and its children.
   */
  private static function read(\DOMNode $node, bool $is_preformatted = FALSE): string {
    $text = '';
    foreach ($node->childNodes as $child) {
      if ($child instanceof \DOMText) {
        $text .= $is_preformatted ? $child->data : preg_replace('/\s+/u', ' ', $child->data);
        continue;
      }
      if (!$child instanceof \DOMElement) {
        continue;
      }
      $name = strtolower($child->tagName);
      if (in_array($name, self::SKIP, TRUE)) {
        continue;
      }
      if ($name === 'br') {
        $text .= "\n";
        continue;
      }
      $is_code = $is_preformatted || $name === 'pre';
      $inner = self::read($child, $is_code);
      if (in_array($name, self::BLOCKS, TRUE)) {
        $inner = $is_code ? trim($inner, "\n") : trim($inner);
        $break = in_array($name, ['li', 'tr', 'dt', 'dd'], TRUE) ? "\n" : "\n\n";
        $inner = $inner === '' ? '' : $break . ($name === 'li' ? '- ' : '') . $inner . $break;
      }
      elseif (in_array($name, ['td', 'th'], TRUE)) {
        $inner = trim($inner) . ' ';
      }
      $text .= $inner;
    }
    return $text;
  }

}
