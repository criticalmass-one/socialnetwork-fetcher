<?php declare(strict_types=1);

namespace App\Profile;

use App\BrightData\BrightDataInterface;
use App\Entity\Profile;

/**
 * Instagram, Threads, Facebook pages and TikTok have no fetcher of their own
 * since RSS.app was removed. A new (or reactivated) profile of those networks
 * therefore goes to Bright Data, unless a provider was chosen explicitly.
 *
 * Links to single Facebook events or groups stay without a provider: Bright
 * Data's page collector cannot read them.
 */
final class DefaultFetchProvider
{
    public function apply(Profile $profile): void
    {
        if (null !== $profile->getFetchProvider()) {
            return;
        }

        $network = $profile->getNetwork()?->getIdentifier();

        if (!in_array($network, BrightDataInterface::NETWORKS, true)) {
            return;
        }

        if (BrightDataInterface::NETWORK_FACEBOOK === $network && self::isFacebookEventOrGroup((string) $profile->getIdentifier())) {
            return;
        }

        $profile->setFetchProvider(Profile::FETCH_PROVIDER_BRIGHTDATA);
    }

    private static function isFacebookEventOrGroup(string $identifier): bool
    {
        return 1 === preg_match('#facebook\.com/(?:events|groups)/#i', $identifier);
    }
}
