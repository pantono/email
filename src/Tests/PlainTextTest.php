<?php

namespace Pantono\Email\Tests;

use Pantono\Email\Email;
use PHPUnit\Framework\TestCase;

class PlainTextTest extends TestCase
{
    private function convert(string $html): string
    {
        $email = (new \ReflectionClass(Email::class))->newInstanceWithoutConstructor();
        return $email->generatePlainText($html);
    }

    public function testOrderEmail(): void
    {
        $html = <<<'HTML'
<html><head><title>Order WCUK30</title><style>p{color:red}</style></head><body>
<p>Hello Chris,</p><p>We have cancelled part of your order <strong>WCUK30</strong>:</p>
<ul><li>1 × SILVIANO 16&quot; ORGANISER &amp; SLEEVE</li><li>2 × Girl&#039;s shoes</li></ul>
<p><a href="https://example.test/profile/order/30">View your order</a></p></body></html>
HTML;
        $expected = <<<'TEXT'
Hello Chris,

We have cancelled part of your order WCUK30:

- 1 × SILVIANO 16" ORGANISER & SLEEVE
- 2 × Girl's shoes

View your order (https://example.test/profile/order/30)
TEXT;
        self::assertSame($expected, $this->convert($html));
    }

    public function testCommentsLinksAndWhitespace(): void
    {
        $html = <<<'HTML'
<!--[if mso]><p>Hidden Outlook text</p><![endif]--><script>hidden()</script><STYLE>hidden</STYLE>
<div>A&nbsp; &lt;tag&gt;<br> B</div><p><a href="https://example.test/?a=1&amp;b=2">https://example.test/?a=1&amp;b=2</a></p><p><a href='mailto:a@example.test'>Email</a> <a href="#top">Top</a></p><table><tr><th>One</th><td>Two</td></tr></table>
HTML;
        self::assertSame("A <tag>\nB\n\nhttps://example.test/?a=1&b=2\n\nEmail Top\n\nOne Two", $this->convert($html));
    }
}