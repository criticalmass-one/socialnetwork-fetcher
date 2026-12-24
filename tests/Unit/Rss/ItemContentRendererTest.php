<?php declare(strict_types=1);

namespace App\Tests\Unit\Rss;

use App\Entity\Item;
use App\Entity\Network;
use App\Entity\Profile;
use App\Rss\ItemContentRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ItemContentRendererTest extends KernelTestCase
{
    public function testPlainTextIsEscapedAndKeepsLineBreaks(): void
    {
        self::assertSame(
            "a &lt; b &amp; &lt;b&gt;c&lt;/b&gt;<br />\nd",
            $this->renderer()->renderText($this->item('instagram_profile', "a < b & <b>c</b>\nd")),
        );
    }

    #[DataProvider('htmlNetworks')]
    public function testHtmlTextIsSanitized(string $network): void
    {
        $html = $this->renderer()->renderText($this->item(
            $network,
            '<p onclick="x()">Hallo <a href="https://example.com/">Link</a><script>x()</script></p><img src="https://example.com/a.jpg" alt="Bild" />',
        ));

        self::assertStringContainsString('<p>Hallo <a href="https://example.com/">Link</a></p>', $html);
        self::assertStringContainsString('src="https://example.com/a.jpg"', $html);
        self::assertStringNotContainsString('script', $html);
        self::assertStringNotContainsString('onclick', $html);
    }

    /** @return iterable<array{string}> */
    public static function htmlNetworks(): iterable
    {
        yield ['homepage'];
        yield ['mastodon'];
    }

    public function testLongHtmlTextIsNotCutOff(): void
    {
        $text = str_repeat('<p>Absatz</p>', 5000) . '<p>Ende</p>';

        self::assertStringEndsWith('<p>Ende</p>', $this->renderer()->renderText($this->item('homepage', $text)));
    }

    public function testVeryLongHtmlTextIsCutOnACharacterBoundary(): void
    {
        $html = $this->renderer()->renderText($this->item('homepage', 'a<p>' . str_repeat('ä', 150_000) . '</p>'));

        self::assertStringStartsWith('a<p>ä', $html);
        self::assertStringEndsWith('ä</p>', $html);
        self::assertLessThan(200_100, strlen($html));

        // One byte further, so that the limit falls inside a character either here or above.
        $html = $this->renderer()->renderText($this->item('homepage', 'ab<p>' . str_repeat('ä', 150_000) . '</p>'));

        self::assertStringEndsWith('ä</p>', $html);
    }

    public function testRelativeAddressesAreKept(): void
    {
        $html = $this->renderer()->renderText($this->item(
            'homepage',
            '<img src="//cdn.example.org/bild.jpg" /><a href="/termine">Termine</a><a href="javascript:x()">x</a>',
        ));

        self::assertStringContainsString('src="//cdn.example.org/bild.jpg"', $html);
        self::assertStringContainsString('<a href="/termine">Termine</a>', $html);
        self::assertStringNotContainsString('javascript', $html);
    }

    #[DataProvider('titles')]
    public function testTitle(string $network, string $text, ?string $title, string $expected): void
    {
        self::assertSame($expected, $this->renderer()->renderTitle($this->item($network, $text)->setTitle($title)));
    }

    /** @return iterable<string, array{string, string, ?string, string}> */
    public static function titles(): iterable
    {
        yield 'plain excerpt' => ['instagram_profile', "Tom & Jerry\n<3 a < b", null, 'Tom & Jerry <3 a < b'];
        yield 'tag in a plain text' => ['instagram_profile', '<b>fett</b>', null, '&lt;b>fett&lt;/b>'];
        yield 'excerpt of an HTML text' => ['mastodon', '<p>Eins &amp; zwei</p><p>#<span>tag</span></p>', null, 'Eins & zwei #tag'];
        yield 'encoded tag in an HTML text' => ['mastodon', '<p>&lt;b&gt;</p>', null, '&lt;b>'];
        yield 'own title' => ['homepage', '<p>Text</p>', 'Titel <i>x</i>', 'Titel &lt;i>x&lt;/i>'];
        yield 'nothing' => ['homepage', '<p></p>', null, '(ohne Titel)'];
    }

    private function renderer(): ItemContentRenderer
    {
        return static::getContainer()->get(ItemContentRenderer::class);
    }

    private function item(string $network, string $text): Item
    {
        $profile = (new Profile())->setNetwork((new Network())->setIdentifier($network));

        return (new Item())->setProfile($profile)->setText($text);
    }
}
