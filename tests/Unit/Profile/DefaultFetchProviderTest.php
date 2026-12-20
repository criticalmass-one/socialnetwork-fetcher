<?php declare(strict_types=1);

namespace App\Tests\Unit\Profile;

use App\Entity\Network;
use App\Entity\Profile;
use App\Profile\DefaultFetchProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DefaultFetchProviderTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string}> */
    public static function cases(): iterable
    {
        yield 'Instagram' => ['instagram_profile', 'https://www.instagram.com/cmhamburg/', 'brightdata'];
        yield 'Threads' => ['threads_profile', 'https://www.threads.com/@cmhamburg', 'brightdata'];
        yield 'TikTok' => ['tiktok', 'https://www.tiktok.com/@cmhamburg', 'brightdata'];
        yield 'Facebook page' => ['facebook_page', 'https://www.facebook.com/criticalmasshamburg', 'brightdata'];
        yield 'Facebook event link' => ['facebook_page', 'https://www.facebook.com/events/123456789/', null];
        yield 'Facebook group link' => ['facebook_page', 'https://www.facebook.com/groups/criticalmass/', null];
        yield 'Mastodon' => ['mastodon', 'https://mastodon.social/@cm', null];
        yield 'Twitter' => ['twitter', 'https://twitter.com/cm', null];
    }

    #[DataProvider('cases')]
    public function testDefault(string $network, string $identifier, ?string $expected): void
    {
        $profile = $this->profile($network, $identifier);

        (new DefaultFetchProvider())->apply($profile);

        self::assertSame($expected, $profile->getFetchProvider());
    }

    public function testExplicitProviderIsKept(): void
    {
        $profile = $this->profile('instagram_profile', 'https://www.instagram.com/cmhamburg/')
            ->setFetchProvider(Profile::FETCH_PROVIDER_SCRAPECREATORS);

        (new DefaultFetchProvider())->apply($profile);

        self::assertSame(Profile::FETCH_PROVIDER_SCRAPECREATORS, $profile->getFetchProvider());
    }

    private function profile(string $network, string $identifier): Profile
    {
        return (new Profile())
            ->setNetwork((new Network())->setIdentifier($network))
            ->setIdentifier($identifier);
    }
}
