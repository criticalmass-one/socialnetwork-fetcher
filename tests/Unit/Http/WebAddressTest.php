<?php declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Entity\Group;
use App\Entity\Item;
use App\Http\WebAddress;
use App\PublicPage\OutboundLinkSigner;
use App\Twig\PublicOutboundExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class WebAddressTest extends TestCase
{
    /** @return iterable<array{?string, ?string}> */
    public static function addresses(): iterable
    {
        yield ['https://example.com/post?a=b#c', 'https://example.com/post?a=b#c'];
        yield ['HTTPS://Example.com/Post', 'https://Example.com/Post'];
        yield ["\n  https://example.com/post\n", 'https://example.com/post'];
        yield ['https://', null];
        yield ['https:///post', null];
        yield ['javascript:void(0)', null];
        yield ['data:text/plain,x', null];
        yield ['mailto:post@example.com', null];
        yield ['//example.com/post', null];
        yield ['/post', null];
        yield ['', null];
        yield [null, null];
    }

    #[DataProvider('addresses')]
    public function testOnlyAbsoluteHttpAddressesCount(?string $url, ?string $expected): void
    {
        self::assertSame($expected, WebAddress::normalize($url));
        self::assertSame($expected, (new Item())->setPermalink($url)->getPermalink());
    }

    public function testStoredValuesAreCheckedOnOutput(): void
    {
        $item = new Item();
        (new \ReflectionProperty(Item::class, 'permalink'))->setValue($item, 'data:text/plain,x');

        self::assertNull($item->getPermalink());
    }

    public function testPublicLinksLeadToWebAddressesOrThisSite(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => '/p/slug/go?u=' . $parameters['u']);
        $extension = new PublicOutboundExtension($urlGenerator, new OutboundLinkSigner('secret'));
        $group = (new Group())->setPublicSlug('slug');

        self::assertSame('/p/slug/go?u=https://example.com/', $extension->outbound($group, 'https://example.com/'));
        self::assertSame('/p/slug/go?u=https://example.com/', $extension->outbound($group, 'HTTPS://example.com/'));
        self::assertSame('/media/1/2/photo_0.jpg', $extension->outbound($group, '/media/1/2/photo_0.jpg'));
        self::assertSame('', $extension->outbound($group, null));
        self::assertSame('#', $extension->outbound($group, 'data:text/plain,x'));
        self::assertSame('#', $extension->outbound($group, '//example.com/'));
    }
}
