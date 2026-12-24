<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\Group;
use App\Http\WebAddress;
use App\PublicPage\OutboundLinkSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * public_out(group, url): rewrites an outbound public-page link to the signed
 * click-tracking redirect (/p/{slug}/go), so every click is counted. Paths on
 * this site are returned unchanged, everything else that is not http(s) becomes "#".
 */
class PublicOutboundExtension extends AbstractExtension
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly OutboundLinkSigner $signer,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_out', $this->outbound(...)),
        ];
    }

    public function outbound(Group $group, ?string $url): string
    {
        $path = (string) $url;
        $url = WebAddress::normalize($path);

        if ($url === null) {
            return $path === '' || preg_match('~^/(?![/\\\\])~', $path) === 1 ? $path : '#';
        }

        if ($group->getPublicSlug() === null) {
            return $url;
        }

        return $this->urlGenerator->generate('app_public_group_go', [
            'slug' => $group->getPublicSlug(),
            'u' => $url,
            's' => $this->signer->sign($url),
        ]);
    }
}
