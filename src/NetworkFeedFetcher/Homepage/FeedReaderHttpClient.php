<?php declare(strict_types=1);

namespace App\NetworkFeedFetcher\Homepage;

use App\Http\SafeHttpFetcher;
use Laminas\Feed\Reader\Http\ClientInterface;
use Laminas\Feed\Reader\Http\Response;

/**
 * Lets the Laminas feed reader fetch through {@see SafeHttpFetcher}. Without it, the
 * reader falls back to laminas/laminas-http, which is not installed.
 *
 * Both URLs the reader requests are untrusted: the homepage is client-supplied and
 * the feed link is taken from that page. The fetcher guards them and every redirect.
 */
class FeedReaderHttpClient implements ClientInterface
{
    /** Some sites answer the default User-Agent of the Symfony HttpClient with a 403. */
    private const string USER_AGENT = 'FeedFetcher/1.0';

    public function __construct(
        private readonly SafeHttpFetcher $httpFetcher,
    ) {
    }

    /** @param string $uri */
    public function get($uri): Response
    {
        $resource = $this->httpFetcher->get($uri, headers: ['User-Agent' => self::USER_AGENT]);

        return new Response(
            $resource->statusCode,
            $resource->content,
            array_map(
                static fn (array $values): string => implode(', ', $values),
                $resource->headers,
            ),
        );
    }
}
