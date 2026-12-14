<?php declare(strict_types=1);

namespace App\Controller;

use App\ScrapeCreators\UsageOverview;
use App\Settings\AppSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/scrapecreators')]
#[IsGranted('ROLE_ADMIN')]
class ScrapeCreatorsController extends AbstractController
{
    #[Route('', name: 'app_scrapecreators_usage', methods: ['GET'])]
    public function usage(UsageOverview $usage, AppSettings $settings): Response
    {
        $now = new \DateTimeImmutable();

        return $this->render('scrapecreators/usage.html.twig', [
            'balance' => $usage->balance(),
            'periods' => $usage->periods($now),
            'daily' => $usage->daily($now),
            'topHandles' => $usage->topHandles($now),
            'projection' => $usage->projection($now),
            'pricePer1000' => $settings->getScrapeCreatorsPricePer1000(),
        ]);
    }
}
