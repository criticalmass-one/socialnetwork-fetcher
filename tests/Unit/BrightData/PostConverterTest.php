<?php declare(strict_types=1);

namespace App\Tests\Unit\BrightData;

use App\BrightData\PostConverter;
use App\Entity\Item;
use App\MediaDownloader\MediaUrlExtractor;
use PHPUnit\Framework\TestCase;

class PostConverterTest extends TestCase
{
    public static function instagram(array $override = []): array
    {
        return $override + [
            'url' => 'https://www.instagram.com/reel/DgMsHI_sm3L',
            'shortcode' => 'DgMsHI_sm3L',
            'post_id' => '4038796970585910731',
            'user_posted' => 'criticalmassbern',
            'description' => "Diesen Freitag – wieder CM\n",
            'date_posted' => '2026-11-26T08:36:17.000Z',
            'post_content' => [
                ['type' => 'Photo', 'url' => 'https://cdn.example/1.jpg', 'thumbnail' => 'https://cdn.example/1.jpg'],
                ['type' => 'Video', 'url' => 'https://cdn.example/2.mp4', 'thumbnail' => 'https://cdn.example/2.jpg'],
            ],
            'discovery_input' => ['url' => 'https://www.instagram.com/criticalmassbern/'],
            'input' => ['url' => 'https://www.instagram.com/reel/DgMsHI_sm3L'],
        ];
    }

    public static function facebook(array $override = []): array
    {
        return $override + [
            'url' => 'https://www.facebook.com/criticalneuss/posts/pfbidNeu',
            'post_id' => '1197023436184901',
            'content' => 'Lesenswert',
            'date_posted' => '2026-12-19T20:10:43.000Z',
            'attachments' => null,
            'original_post' => null,
            'input' => ['url' => 'https://www.facebook.com/criticalneuss'],
        ];
    }

    public function testInstagramReelGetsTheKnownPermalinkForm(): void
    {
        $item = PostConverter::convert('instagram_profile', 7, self::instagram());

        self::assertSame('https://www.instagram.com/p/DgMsHI_sm3L', $item->getPermalink());
        self::assertSame($item->getPermalink(), $item->getUniqueIdentifier());
        self::assertSame('Diesen Freitag – wieder CM', $item->getText());
        self::assertSame('2026-11-26 08:36:17', $item->getDateTime()->format('Y-m-d H:i:s'));
        self::assertSame(7, $item->getProfileId());
    }

    public function testMediaIsReadableForTheDownloader(): void
    {
        $entity = (new Item())
            ->setPermalink('https://www.instagram.com/p/x')
            ->setRaw(PostConverter::convert('instagram_profile', 7, self::instagram())->getRaw());
        $extractor = new MediaUrlExtractor();

        self::assertTrue($extractor->hasDirectMedia($entity));
        self::assertSame(['https://cdn.example/1.jpg', 'https://cdn.example/2.jpg'], $extractor->extractPhotoUrls($entity));
        self::assertSame('https://cdn.example/2.mp4', $extractor->extractVideoUrl($entity));
    }

    public function testSharedFacebookPostTakesTextAndPicturesFromTheOriginal(): void
    {
        $item = PostConverter::convert('facebook_page', 7, self::facebook(['original_post' => [
            'content' => 'Kennt ihr alle Regeln?',
            'attachments' => [['type' => 'Photo', 'url' => 'https://cdn.example/o.png']],
        ]]));

        self::assertSame("Lesenswert\n\nKennt ihr alle Regeln?", $item->getText());
        self::assertSame('https://www.facebook.com/1197023436184901', $item->getUniqueIdentifier());
        self::assertSame('https://www.facebook.com/criticalneuss/posts/pfbidNeu', $item->getPermalink());
        self::assertSame([['type' => 'image', 'url' => 'https://cdn.example/o.png']], json_decode($item->getRaw(), true)['media']);
    }

    public function testFacebookVideoAndProfilePicture(): void
    {
        $item = PostConverter::convert('facebook_page', 7, self::facebook(['attachments' => [
            ['type' => 'ProfilePicAttachmentMedia', 'url' => 'https://cdn.example/avatar.jpg'],
            ['type' => 'Video', 'url' => 'https://cdn.example/v.jpg', 'video_url' => 'https://cdn.example/v.mp4', 'thumbnail_url' => 'https://cdn.example/t.jpg'],
        ]]));

        self::assertSame(
            [['type' => 'video', 'url' => 'https://cdn.example/v.mp4', 'thumbnail' => 'https://cdn.example/t.jpg']],
            json_decode($item->getRaw(), true)['media'],
        );
    }

    public function testErrorRowsAndUnreadableDatesAreNoPosts(): void
    {
        self::assertNull(PostConverter::convert('instagram_profile', 7, ['error' => 'This profile is private']));
        self::assertNull(PostConverter::convert('facebook_page', 7, self::facebook(['date_posted' => null])));
        self::assertNull(PostConverter::convert('facebook_page', 7, self::facebook(['date_posted' => 'kaputt'])));
    }

    public function testKnownPostIdsForExclusion(): void
    {
        // Ids as Bright Data returned them for these posts (20.12.2026).
        self::assertSame('4052361701126173585', PostConverter::knownPostId('instagram_profile', 'https://www.instagram.com/p/Dg84X8xBfOR', null));
        self::assertSame('4043943926590994939', PostConverter::knownPostId('instagram_profile', 'https://www.instagram.com/edcriticalmass/reel/Dge-ZNUDfn7/', null));
        self::assertNull(PostConverter::knownPostId('instagram_profile', 'https://www.instagram.com/p/zzzzzzzzzzz', null), 'too large for an int');
        self::assertNull(PostConverter::knownPostId('instagram_profile', 'https://www.instagram.com/edcriticalmass/', null));

        self::assertSame('1482758667321390', PostConverter::knownPostId('facebook_page', 'https://www.facebook.com/1482758667321390', null));
        self::assertSame('77', PostConverter::knownPostId('facebook_page', 'https://m.facebook.com/x/posts/pfbidAlt', '{"provider":"brightdata","id":"77"}'));
        self::assertNull(PostConverter::knownPostId('facebook_page', 'https://m.facebook.com/x/posts/pfbidAlt', '{"title":"RSS.app"}'));
        self::assertNull(PostConverter::knownPostId('twitter', 'https://www.facebook.com/1', null));
    }
}
