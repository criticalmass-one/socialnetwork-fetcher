<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\Profile;
use App\Tests\Functional\AbstractWebTestCase;

/**
 * The fetch rhythm (fetchMode/fetchIntervalHours) is set in the profile form and
 * shown on the profile page.
 */
class ProfileFetchScheduleWebTest extends AbstractWebTestCase
{
    private const PROFILE_ID = 90005; // fixture Instagram profile

    public function testSetFixedInterval(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/profiles/' . self::PROFILE_ID . '/edit');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="profile"]')->form([
            'profile[fetchMode]' => 'interval',
            'profile[fetchIntervalHours]' => '12',
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects();
        $profile = $this->reloadProfile();
        self::assertSame('interval', $profile->getFetchMode());
        self::assertSame(12, $profile->getFetchIntervalHours());

        $this->client->request('GET', '/profiles/' . self::PROFILE_ID);
        self::assertSelectorTextContains('body', 'Festes Intervall: alle 12 h');
    }

    public function testFixedIntervalNeedsHours(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/profiles/' . self::PROFILE_ID . '/edit');

        $form = $crawler->filter('form[name="profile"]')->form([
            'profile[fetchMode]' => 'interval',
            'profile[fetchIntervalHours]' => '',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reloadProfile()->getFetchMode());
    }

    public function testSmartModeShowsTheComputedInterval(): void
    {
        $em = $this->entityManager();
        $em->getRepository(Profile::class)->find(self::PROFILE_ID)->setFetchMode('smart');
        $em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/profiles/' . self::PROFILE_ID);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Intelligent: alle');
        self::assertSelectorTextContains('body', 'Beiträge in 60 Tagen');
    }

    private function reloadProfile(): Profile
    {
        $em = $this->entityManager();
        $em->clear();

        return $em->getRepository(Profile::class)->find(self::PROFILE_ID);
    }
}
