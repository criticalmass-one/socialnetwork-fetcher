<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\Network;
use App\Entity\Profile;
use App\FeedFetcher\FetchScheduler;
use App\ScrapeCreators\ScrapeCreatorsUsageRecorder;
use App\Settings\AppSettings;
use App\Tests\Functional\AbstractWebTestCase;

class SettingsAndUsageWebTest extends AbstractWebTestCase
{
    public function testSaveSmartFetchSettings(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/settings');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="settings"]')->form([
            'settings[smartFetchMinHours]' => '6',
            'settings[smartFetchMaxHours]' => '96',
            'settings[smartFetchWindowDays]' => '30',
            'settings[scrapeCreatorsPricePer1000]' => '0.99',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/settings');

        $settings = static::getContainer()->get(AppSettings::class);
        self::assertSame(6, $settings->getSmartFetchMinHours());
        self::assertSame(96, $settings->getSmartFetchMaxHours());
        self::assertSame(30, $settings->getSmartFetchWindowDays());
        self::assertSame(0.99, $settings->getScrapeCreatorsPricePer1000());
        self::assertSame(30, static::getContainer()->get(FetchScheduler::class)->getWindowDays());
    }

    public function testMaxBelowMinIsRejected(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/settings');

        $form = $crawler->filter('form[name="settings"]')->form([
            'settings[smartFetchMinHours]' => '24',
            'settings[smartFetchMaxHours]' => '12',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Höchstintervall darf nicht kleiner');
    }

    public function testUsagePageShowsCreditsAndCost(): void
    {
        $recorder = static::getContainer()->get(ScrapeCreatorsUsageRecorder::class);
        for ($i = 0; $i < 1000; ++$i) {
            $recorder->record('/v2/instagram/user/posts', 'cm_hh', 200, 1);
        }
        $recorder->record('/v1/threads/user/posts', 'privat', 404, 0, 'HTTP 404: not_found');

        $em = $this->entityManager();
        $network = $em->getRepository(Network::class)->findOneBy(['identifier' => 'instagram_profile']);
        $em->persist((new Profile())->setId(99101)->setIdentifier('https://www.instagram.com/smartusage/')
            ->setNetwork($network)->setFetchProvider('scrapecreators')->setFetchMode('interval')->setFetchIntervalHours(12));
        $em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/scrapecreators');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kein API-Schlüssel gesetzt');
        self::assertSelectorTextContains('body', '1.000');
        self::assertSelectorTextContains('body', '1,88 $');
        self::assertSelectorTextContains('body', 'cm_hh');
        self::assertSelectorTextContains('body', 'Festes Intervall');
    }
}
