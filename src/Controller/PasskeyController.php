<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\Passkey;
use App\Repository\PasskeyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Lists, renames and removes the admin's passkeys. Adding one (POST to the same
 * address) is handled by the WebAuthn bundle.
 */
#[Route('/settings/passkeys')]
#[IsGranted('ROLE_ADMIN')]
class PasskeyController extends AbstractController
{
    #[Route('', name: 'app_settings_passkeys', methods: ['GET'])]
    public function index(PasskeyRepository $passkeyRepository): Response
    {
        return $this->render('settings/passkeys.html.twig', [
            'passkeys' => $passkeyRepository->findBy([], ['id' => 'ASC']),
            'nameMaxLength' => Passkey::NAME_MAX_LENGTH,
        ]);
    }

    #[Route('/{id}/rename', name: 'app_settings_passkey_rename', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rename(Passkey $passkey, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->checkCsrfToken('rename-passkey-' . $passkey->getId(), $request);

        $name = trim($request->request->getString('name'));
        if ($name === '' || mb_strlen($name) > Passkey::NAME_MAX_LENGTH) {
            $this->addFlash('danger', sprintf('Der Name muss 1 bis %d Zeichen lang sein.', Passkey::NAME_MAX_LENGTH));
        } else {
            $passkey->rename($name);
            $entityManager->flush();
            $this->addFlash('success', 'Passkey umbenannt.');
        }

        return $this->redirectToRoute('app_settings_passkeys', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'app_settings_passkey_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Passkey $passkey, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->checkCsrfToken('delete-passkey-' . $passkey->getId(), $request);

        $entityManager->remove($passkey);
        $entityManager->flush();
        $this->addFlash('success', 'Passkey entfernt.');

        return $this->redirectToRoute('app_settings_passkeys', [], Response::HTTP_SEE_OTHER);
    }

    private function checkCsrfToken(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
