<?php declare(strict_types=1);

namespace App\BrightData;

use App\Model\Item;

/**
 * Converts a Bright Data record into a feed item. raw keeps a compact summary
 * with direct media URLs in the same shape as the ScrapeCreators payload.
 */
class PostConverter
{
    public const PROVIDER = 'brightdata';

    private const TITLE_LENGTH = 120;

    private const SHORTCODE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    public static function convert(string $network, int $profileId, array $post): ?Item
    {
        return match ($network) {
            BrightDataInterface::NETWORK_INSTAGRAM => self::convertInstagram($profileId, $post),
            BrightDataInterface::NETWORK_FACEBOOK => self::convertFacebook($profileId, $post),
            BrightDataInterface::NETWORK_THREADS => self::convertThreads($profileId, $post),
            BrightDataInterface::NETWORK_TIKTOK => self::convertTikTok($profileId, $post),
            default => null,
        };
    }

    /**
     * Bright Data's post_id of an item we already have, for posts_to_not_include.
     * Instagram's id is the shortcode read as a base-64 number, so it also works
     * for items that came from RSS.app. Facebook items carry it in their
     * identifier or, when an RSS.app item was adopted, in raw.
     */
    public static function knownPostId(string $network, string $uniqueIdentifier, ?string $raw): ?string
    {
        if ($network === BrightDataInterface::NETWORK_INSTAGRAM) {
            return preg_match('#instagram\.com/(?:[^/]+/)?(?:p|reels?|tv)/([A-Za-z0-9_-]+)#', $uniqueIdentifier, $match)
                ? self::shortcodeToId($match[1])
                : null;
        }

        if ($network === BrightDataInterface::NETWORK_TIKTOK) {
            return preg_match('#tiktok\.com/@[^/]+/(?:video|photo)/(\d+)#', $uniqueIdentifier, $match) ? $match[1] : null;
        }

        // Threads takes no exclusion list.
        if ($network !== BrightDataInterface::NETWORK_FACEBOOK) {
            return null;
        }

        if (preg_match('#^https://www\.facebook\.com/(\d+)$#', $uniqueIdentifier, $match)) {
            return $match[1];
        }

        $data = json_decode((string) $raw, true);

        return is_array($data) && ($data['provider'] ?? null) === self::PROVIDER ? self::string($data['id'] ?? null) : null;
    }

    /** Longer shortcodes (private posts) carry the id in their first eleven characters. */
    private static function shortcodeToId(string $code): ?string
    {
        $id = 0;

        foreach (str_split(substr($code, 0, 11)) as $char) {
            $value = strpos(self::SHORTCODE_ALPHABET, $char);

            if ($value === false || $id > intdiv(PHP_INT_MAX - $value, 64)) {
                return null;
            }

            $id = $id * 64 + $value;
        }

        return (string) $id;
    }

    /**
     * The permalink has exactly the form RSS.app and ScrapeCreators items carry
     * (also for reels), so a switched profile's items are updated, not duplicated.
     */
    private static function convertInstagram(int $profileId, array $post): ?Item
    {
        $code = self::string($post['shortcode'] ?? null);

        if ($code === null && preg_match('#/(?:p|reels?|tv)/([^/?]+)#', (string) self::string($post['url'] ?? null), $match)) {
            $code = $match[1];
        }

        if ($code === null) {
            return null;
        }

        $permalink = 'https://www.instagram.com/p/' . $code;
        $media = [];

        foreach (self::rows($post['post_content'] ?? null) as $entry) {
            $media[] = self::media(($entry['type'] ?? null) === 'Video', $entry['url'] ?? null, $entry['thumbnail'] ?? null);
        }

        return self::build($profileId, $post, $permalink, $permalink, trim((string) self::string($post['description'] ?? null)), array_values(array_filter($media)), [
            'network' => 'instagram',
            'id' => self::string($post['post_id'] ?? null),
            'code' => $code,
            'owner' => self::string($post['user_posted'] ?? null),
        ]);
    }

    /**
     * Facebook's pfbid addresses differ from one request to the next, so the
     * numeric post id identifies the post. A shared post carries its text and
     * pictures in original_post.
     */
    private static function convertFacebook(int $profileId, array $post): ?Item
    {
        $id = self::string($post['post_id'] ?? null);
        $permalink = self::string($post['url'] ?? null);

        if ($id === null || $permalink === null) {
            return null;
        }

        $original = is_array($post['original_post'] ?? null) ? $post['original_post'] : [];
        $texts = array_filter([
            trim((string) self::string($post['content'] ?? null)),
            trim((string) self::string($original['content'] ?? null)),
        ], static fn (string $text): bool => $text !== '');

        $attachments = self::rows($post['attachments'] ?? null) ?: self::rows($original['attachments'] ?? null);
        $media = [];

        foreach ($attachments as $attachment) {
            $video = self::string($attachment['video_url'] ?? null);

            if ($video !== null) {
                $media[] = self::media(true, $video, $attachment['thumbnail_url'] ?? $attachment['url'] ?? null);
            } elseif (($attachment['type'] ?? null) === 'Photo') {
                $media[] = self::media(false, $attachment['url'] ?? null, null);
            }
        }

        return self::build($profileId, $post, 'https://www.facebook.com/' . $id, $permalink, implode("\n\n", array_unique($texts)), array_values(array_filter($media)), [
            'network' => 'facebook',
            'id' => $id,
            'owner' => self::string($post['user_username_raw'] ?? null),
            'original_url' => self::string($original['post_url'] ?? null),
            'link' => self::string($post['post_external_link'] ?? null),
        ]);
    }

    /**
     * Same permalink form as RSS.app and ScrapeCreators (threads.net, without
     * www), so items of a switched profile are updated, not duplicated.
     */
    private static function convertThreads(int $profileId, array $post): ?Item
    {
        $code = self::string($post['post_id'] ?? null);
        $name = self::string($post['profile_name'] ?? null);

        if (preg_match('#threads\.(?:net|com)/@([^/]+)/post/([^/?]+)#', (string) self::string($post['url'] ?? null), $match)) {
            [, $name, $code] = $match;
        }

        if ($code === null || $name === null) {
            return null;
        }

        $permalink = sprintf('https://threads.net/@%s/post/%s', $name, $code);
        $images = array_values(array_filter(is_array($post['images'] ?? null) ? $post['images'] : [], 'is_string'));
        $videos = array_values(array_filter(is_array($post['videos'] ?? null) ? $post['videos'] : [], 'is_string'));
        $media = [];

        // A video's poster is the picture at the same position.
        foreach ($videos as $index => $video) {
            $media[] = self::media(true, $video, $images[$index] ?? null);
        }

        foreach (array_slice($images, count($videos)) as $image) {
            $media[] = self::media(false, $image, null);
        }

        return self::build($profileId, $post + ['date_posted' => $post['post_time'] ?? null, 'likes' => $post['number_of_likes'] ?? null, 'num_comments' => $post['number_of_comments'] ?? null],
            $permalink, $permalink, trim((string) self::string($post['post_content'] ?? null)), array_values(array_filter($media)), [
                'network' => 'threads',
                'id' => $code,
                'code' => $code,
                'owner' => $name,
            ]);
    }

    /**
     * TikTok's CDN addresses expire and want the session's cookies, so the
     * video entry names the post itself, which yt-dlp reads reliably.
     */
    private static function convertTikTok(int $profileId, array $post): ?Item
    {
        $id = self::string($post['post_id'] ?? null);
        $permalink = self::string($post['url'] ?? null);

        if ($permalink === null || !preg_match('#^https://www\.tiktok\.com/@[^/]+/(?:video|photo)/\d+#', $permalink)) {
            $handle = preg_match('#tiktok\.com/@([^/?]+)#', (string) self::string($post['profile_url'] ?? null), $match) ? $match[1] : null;
            $permalink = $id !== null && $handle !== null ? sprintf('https://www.tiktok.com/@%s/video/%s', $handle, $id) : null;
        }

        if ($id === null || $permalink === null) {
            return null;
        }

        $media = [];
        $carousel = is_array($post['carousel_images'] ?? null) ? $post['carousel_images'] : [];

        foreach ($carousel as $image) {
            $media[] = self::media(false, is_array($image) ? ($image['url'] ?? null) : $image, null);
        }

        if ($carousel === []) {
            $media[] = self::media(true, $permalink, $post['preview_image'] ?? null);
        }

        return self::build($profileId, $post + ['date_posted' => $post['create_time'] ?? null, 'likes' => $post['digg_count'] ?? null, 'num_comments' => $post['comment_count'] ?? null],
            $permalink, $permalink, trim((string) self::string($post['description'] ?? null)), array_values(array_filter($media)), [
                'network' => 'tiktok',
                'id' => $id,
                'owner' => self::string($post['profile_username'] ?? null),
            ]);
    }

    private static function build(int $profileId, array $post, string $uniqueIdentifier, string $permalink, string $text, array $media, array $details): ?Item
    {
        try {
            $date = self::string($post['date_posted'] ?? null);
            $dateTime = $date !== null ? (new \DateTime($date))->setTimezone(new \DateTimeZone('UTC')) : null;
        } catch (\Exception) {
            $dateTime = null;
        }

        if ($dateTime === null) {
            return null;
        }

        $raw = ['provider' => self::PROVIDER] + $details + [
            'url' => $permalink,
            'taken_at' => $dateTime->getTimestamp(),
            'caption' => $text,
            'like_count' => $post['likes'] ?? null,
            'comment_count' => $post['num_comments'] ?? null,
            'media' => $media,
        ];

        $title = trim((string) preg_replace('/\s+/u', ' ', $text));

        return (new Item())
            ->setUniqueIdentifier($uniqueIdentifier)
            ->setProfileId($profileId)
            ->setPermalink($permalink)
            ->setTitle(mb_strlen($title) <= self::TITLE_LENGTH ? $title : mb_substr($title, 0, self::TITLE_LENGTH) . '...')
            ->setText($text)
            ->setDateTime($dateTime)
            ->setRaw(json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{type: string, url: string, thumbnail?: string}|null */
    private static function media(bool $video, mixed $url, mixed $thumbnail): ?array
    {
        if (($url = self::string($url)) === null) {
            return null;
        }

        $entry = ['type' => $video ? 'video' : 'image', 'url' => $url];

        if ($video && ($thumbnail = self::string($thumbnail)) !== null) {
            $entry['thumbnail'] = $thumbnail;
        }

        return $entry;
    }

    private static function string(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
