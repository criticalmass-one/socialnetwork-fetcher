<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\Item;
use App\Media\MediaFileLocator;
use App\Media\MediaUrlGenerator;
use App\Repository\ItemRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Delivers stored photos and videos. Admins see everything. Everybody else
 * needs a signed address, and only as long as neither the item nor its profile
 * is hidden or deleted.
 */
class MediaController extends AbstractController
{
    private const array CONTENT_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo',
        'm4a' => 'audio/mp4',
    ];

    public function __construct(
        private readonly ItemRepository $itemRepository,
        private readonly MediaUrlGenerator $urlGenerator,
        private readonly MediaFileLocator $fileLocator,
        private readonly string $mediaUnsignedBefore,
    ) {
    }

    #[Route(
        '/media/{profileId}/{itemId}/{file}',
        name: 'app_media',
        requirements: ['profileId' => '\d{1,9}', 'itemId' => '\d{1,9}', 'file' => '[A-Za-z0-9_-]+\.[A-Za-z0-9]+'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, int $profileId, int $itemId, string $file): Response
    {
        $contentType = self::CONTENT_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        $mediaPath = sprintf('%d/%d/%s', $profileId, $itemId, $file);

        if ($contentType === null || !$this->mayView($request, $mediaPath, $itemId)) {
            throw $this->createNotFoundException();
        }

        $path = $this->fileLocator->find($mediaPath) ?? throw $this->createNotFoundException();

        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => $contentType,
            'X-Robots-Tag' => 'noindex',
        ], public: false);
        $response->setMaxAge(86400);
        $response->isNotModified($request);

        return $response;
    }

    private function mayView(Request $request, string $mediaPath, int $itemId): bool
    {
        $item = $this->itemRepository->find($itemId);

        if ($item !== null && $this->isVisible($item)
            && ($this->isSigned($request, $mediaPath) || $this->isUnsignedAllowed($item))
        ) {
            return true;
        }

        return $this->isGranted('ROLE_ADMIN');
    }

    private function isVisible(Item $item): bool
    {
        return !$item->isHidden() && !$item->isDeleted() && $item->getProfile()?->isDeleted() === false;
    }

    private function isSigned(Request $request, string $mediaPath): bool
    {
        $expires = $request->query->getString('e');

        return $this->urlGenerator->isValid(
            $mediaPath,
            $request->query->getString('s'),
            $expires === '' ? null : (int) $expires,
        );
    }

    /** Consumers still hold addresses from before the signatures (see MEDIA_UNSIGNED_BEFORE). */
    private function isUnsignedAllowed(Item $item): bool
    {
        return $this->mediaUnsignedBefore !== ''
            && $item->getCreatedAt() <= new \DateTimeImmutable($this->mediaUnsignedBefore);
    }
}
