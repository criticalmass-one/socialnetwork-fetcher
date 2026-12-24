<?php declare(strict_types=1);

namespace App\Tests\Unit\BrightData;

use App\BrightData\ProfileUrl;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ProfileUrlTest extends TestCase
{
    #[TestWith(['instagram_profile', 'https://www.instagram.com/name/', 'https://www.instagram.com/name/'])]
    #[TestWith(['instagram_profile', 'http://instagram.com/name', 'https://www.instagram.com/name'])]
    #[TestWith(['instagram_profile', 'instagram.com/name', 'https://www.instagram.com/name'])]
    #[TestWith(['instagram_profile', ' https://instagram.com/name?igsh=abc#x ', 'https://www.instagram.com/name'])]
    #[TestWith(['facebook_page', 'https://m.facebook.com/Name-123/', 'https://www.facebook.com/Name-123/'])]
    #[TestWith(['facebook_page', 'facebook.com/Name', 'https://www.facebook.com/Name'])]
    #[TestWith(['facebook_page', 'https://www.facebook.com/profile.php?id=1', 'https://www.facebook.com/profile.php?id=1'])]
    #[TestWith(['facebook_page', 'https://facebook.com.example.org/a', 'https://facebook.com.example.org/a'])]
    #[TestWith(['threads_profile', 'https://www.threads.com/@a', 'https://www.threads.com/@a'])]
    public function testSpelling(string $network, string $stored, string $requested): void
    {
        self::assertSame($requested, ProfileUrl::forRequest($network, $stored));
    }
}
