<?php declare(strict_types=1);

namespace App\Controller;

use App\Form\SettingsType;
use App\Settings\AppSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/settings')]
#[IsGranted('ROLE_ADMIN')]
class SettingsController extends AbstractController
{
    #[Route('', name: 'app_settings', methods: ['GET', 'POST'])]
    public function index(Request $request, AppSettings $settings): Response
    {
        $form = $this->createForm(SettingsType::class, [
            'smartFetchMinHours' => $settings->getSmartFetchMinHours(),
            'smartFetchMaxHours' => $settings->getSmartFetchMaxHours(),
            'smartFetchWindowDays' => $settings->getSmartFetchWindowDays(),
            'scrapeCreatorsPricePer1000' => $settings->getScrapeCreatorsPricePer1000(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $settings->save([
                AppSettings::SMART_FETCH_MIN_HOURS => (int) $data['smartFetchMinHours'],
                AppSettings::SMART_FETCH_MAX_HOURS => (int) $data['smartFetchMaxHours'],
                AppSettings::SMART_FETCH_WINDOW_DAYS => (int) $data['smartFetchWindowDays'],
                AppSettings::SCRAPECREATORS_PRICE_PER_1000 => (float) $data['scrapeCreatorsPricePer1000'],
            ]);

            $this->addFlash('success', 'Einstellungen gespeichert.');

            return $this->redirectToRoute('app_settings');
        }

        return $this->render('settings/index.html.twig', [
            'form' => $form,
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
