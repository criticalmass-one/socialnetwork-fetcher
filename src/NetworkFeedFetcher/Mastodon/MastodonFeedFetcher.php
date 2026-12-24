<?php declare(strict_types=1);

namespace App\NetworkFeedFetcher\Mastodon;

use App\FeedFetcher\FetchInfo;
use App\Http\SafeHttpFetcher;
use App\Model\Profile;
use App\NetworkFeedFetcher\AbstractNetworkFeedFetcher;
use App\NetworkFeedFetcher\Mastodon\Model\Account;
use App\NetworkFeedFetcher\Mastodon\Model\AccountInfo;
use App\NetworkFeedFetcher\Mastodon\Model\Status;
use App\Serializer\SerializerInterface;
use Psr\Log\LoggerInterface;

class MastodonFeedFetcher extends AbstractNetworkFeedFetcher
{
    /** JSON from an instance API — a timeline page never gets anywhere near this. */
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly SafeHttpFetcher $httpFetcher,
        LoggerInterface $logger
    ) {
        parent::__construct($logger);
    }

    public function fetch(Profile $profile, FetchInfo $fetchInfo): array
    {
        try {
            $account = IdentifierParser::parse($profile);

            if (null === $account) {
                $this->markAsFailed($profile, sprintf('Failed to fetch social network profile %d: no Mastodon account in identifier "%s"', $profile->getId(), $profile->getIdentifier()));

                return [];
            }

            $accountInfo = $this->getAccountInfo($account);
            $response = $this->fetchTimeline($account, $accountInfo, $fetchInfo->getCount());

            $timeline = $this->serializer->deserialize($response, sprintf('%s[]', Status::class), 'json');
            $rawEntries = json_decode($response, true) ?: [];

            // The instance decides itself how many entries it sends, whatever limit was asked for.
            return $this->convertTimeline($profile, array_slice($timeline, 0, $fetchInfo->getCount(), true), $rawEntries);
        } catch (\Exception $exception) {
            $this->markAsFailed($profile, sprintf('Failed to fetch social network profile %d: %s', $profile->getId(), $exception->getMessage()));

            return [];
        }
    }

    private function getAccountInfo(Account $account): AccountInfo
    {
        // The instance host comes straight out of the client-supplied profile
        // identifier, so the request is guarded against pointing back into our
        // own network (loopback, private ranges, every redirect hop).
        $url = sprintf('https://%s/api/v1/accounts/lookup?acct=%s', $account->getHostname(), $account->getUsername());

        $response = $this->httpFetcher->get($url, self::MAX_BYTES)->content;

        return $this->serializer->deserialize($response, AccountInfo::class, 'json');
    }

    private function fetchTimeline(Account $account, AccountInfo $accountInfo, int $count): string
    {
        $url = sprintf('https://%s/api/v1/accounts/%s/statuses?limit=%d', $account->getHostname(), $accountInfo->getId(), $count);

        return $this->httpFetcher->get($url, self::MAX_BYTES)->content;
    }

    private function convertTimeline(Profile $profile, array $timeline, array $rawEntries): array
    {
        $feedItemList = [];

        foreach ($timeline as $index => $status) {
            $rawEntry = $rawEntries[$index] ?? null;
            $feedItem = EntryConverter::convert($profile, $status, is_array($rawEntry) ? $rawEntry : null);

            if ($feedItem) {
                $feedItemList[$feedItem->getUniqueIdentifier()] ??= $feedItem;
            }
        }

        return array_values($feedItemList);
    }
}
