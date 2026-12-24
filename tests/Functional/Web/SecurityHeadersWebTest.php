<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Tests\Functional\AbstractWebTestCase;

class SecurityHeadersWebTest extends AbstractWebTestCase
{
    public function testLoginMayNotBeEmbedded(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertResponseHasHeader('Content-Security-Policy-Report-Only');
    }

    public function testStylesheetsAndScriptsAreServedLocally(): void
    {
        $crawler = $this->client->request('GET', '/login');

        $urls = [...$crawler->filter('link[rel="stylesheet"]')->extract(['href']), ...$crawler->filter('script[src]')->extract(['src'])];

        self::assertNotEmpty(preg_grep('~^/assets/vendor/@fortawesome/.+\.css$~', $urls));
        self::assertNotEmpty(preg_grep('~^/assets/vendor/@fontsource-variable/inter/.+\.css$~', $urls));
        self::assertSame([], preg_grep('~^(https?:)?//~', $urls));
    }
}
