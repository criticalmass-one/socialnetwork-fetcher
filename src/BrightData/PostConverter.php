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
