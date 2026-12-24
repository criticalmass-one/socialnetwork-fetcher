<?php declare(strict_types=1);

namespace App\Rss;

use App\Entity\Item;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Renders the text and title of an item for the RSS output. Feed readers treat
 * both as HTML, but only websites and Mastodon deliver HTML; the texts of all
 * other networks are plain text and get escaped.
 */
class ItemContentRenderer
{
    private const array HTML_NETWORKS = ['homepage', 'mastodon'];
    private const int MAX_HTML_BYTES = 200_000;
    private const int TITLE_LENGTH = 80;

    public function __construct(
        #[Target('feed_item')]
        private readonly HtmlSanitizerInterface $sanitizer,
    ) {
    }

    public function renderText(Item $item): string
    {
        $text = $item->getText() ?? '';

        if ($this->isHtml($item)) {
            // Cut on a character boundary: the sanitizer cuts by bytes and then
            // drops the whole text if that leaves invalid UTF-8.
            return $this->sanitizer->sanitize(mb_strcut($text, 0, self::MAX_HTML_BYTES, 'UTF-8'));
        }

        return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    public function renderTitle(Item $item): string
    {
        $title = $item->getTitle() ?: $this->excerpt($item);

        // Titles are plain text, so only what would start a tag is escaped;
        // "Tom & Jerry" and "a < b" stay readable in every feed reader.
        return preg_replace('~<(?=[a-z/!?])~i', '&lt;', $title) ?? '';
    }

    private function excerpt(Item $item): string
    {
        $text = $item->getText() ?? '';

        if ($this->isHtml($item)) {
            // Keep the words of neighbouring blocks apart.
            $text = preg_replace('~<(?=/?(?:p|br|div|li|h[1-6])\b)~i', ' <', $text) ?? '';
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        if ($text === '') {
            return '(ohne Titel)';
        }

        return mb_strlen($text) > self::TITLE_LENGTH ? mb_substr($text, 0, self::TITLE_LENGTH - 3) . '…' : $text;
    }

    private function isHtml(Item $item): bool
    {
        return in_array($item->getProfile()?->getNetwork()?->getIdentifier(), self::HTML_NETWORKS, true);
    }
}
