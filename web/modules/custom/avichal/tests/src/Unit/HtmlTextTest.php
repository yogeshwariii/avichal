<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Unit;

use Drupal\avichal\HtmlText;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests turning web pages into text.
 */
#[CoversClass(HtmlText::class)]
#[Group('avichal')]
class HtmlTextTest extends UnitTestCase {

  /**
   * Tests that only the main text is kept, with its structure.
   */
  public function testExtract(): void {
    $html = <<<'HTML'
      <!DOCTYPE html><html><head><title>Site</title><style>p { color: red }</style></head>
      <body><nav>Menu</nav><main><h1>Loops</h1>
      <p>A <b>for</b> loop
         repeats &amp; counts.</p><ul><li>One</li><li>नमस्ते</li></ul>
      <pre>for i in x:
          print(i)</pre><script>alert(1)</script></main><footer>Contact</footer></body></html>
      HTML;
    $expected = "Loops\n\nA for loop repeats & counts.\n\n- One\n\n- नमस्ते\n\nfor i in x:\n    print(i)";
    $this->assertSame($expected, HtmlText::extract($html));
  }

  /**
   * Tests pages without marked main content.
   */
  public function testFallbacks(): void {
    $this->assertSame("First\n\nSecond", HtmlText::extract('<article>First</article><article>Second</article>'));
    $this->assertSame('Text', HtmlText::extract('<main></main><p>Text</p>'));
    $this->assertSame('', HtmlText::extract(''));
  }

  /**
   * Tests cleaning pasted text.
   */
  public function testClean(): void {
    $this->assertSame("a\n\nb\tc", HtmlText::clean(" a  \r\n\r\n\r\n\r\nb\tc\0\n"));
    $this->assertTrue(mb_check_encoding(HtmlText::clean("bad \xC3 byte"), 'UTF-8'));
  }

}
