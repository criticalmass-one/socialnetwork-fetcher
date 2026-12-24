<?php declare(strict_types=1);

namespace App\BrightData;

/**
 * The spelling of a profile address Bright Data accepts: https and, for
 * Instagram and Facebook, the www host. Share parameters are dropped.
 */
final class ProfileUrl
{
    private const HOSTS = [
        BrightDataInterface::NETWORK_INSTAGRAM => 'instagram.com',
        BrightDataInterface::NETWORK_FACEBOOK => 'facebook.com',
    ];

    public static function forRequest(string $network, string $url): string
    {
        $url = 'https://' . preg_replace('#^(?:https?:)?//#i', '', trim($url));

        if (isset(self::HOSTS[$network])) {
            $host = self::HOSTS[$network];
            $url = (string) preg_replace('#^https://(?:www\.|m\.)?' . preg_quote($host, '#') . '(?=[/?\#]|$)#i', 'https://www.' . $host, $url);
        }

        // Facebook addresses may carry the page in the query (profile.php?id=…).
        return $network === BrightDataInterface::NETWORK_INSTAGRAM ? (string) preg_replace('/[?#].*$/s', '', $url) : $url;
    }
}
