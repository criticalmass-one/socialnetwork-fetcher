<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Tests\Functional\AbstractWebTestCase;

class LoginThrottlingWebTest extends AbstractWebTestCase
{
    public function testTooManyWrongPasswordsLockTheLogin(): void
    {
        $this->client->disableReboot();

        for ($i = 0; $i < 5; ++$i) {
            $this->login('wrong');
            self::assertStringEndsWith('/login', $this->target());
        }

        // Even the right password is refused now.
        $this->login('adminpass');
        self::assertStringEndsWith('/login', $this->target());
    }

    public function testCorrectPasswordLogsIn(): void
    {
        $this->login('adminpass');
        self::assertStringEndsNotWith('/login', $this->target());
    }

    private function target(): string
    {
        self::assertResponseRedirects();

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    private function login(string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form')->reduce(
            static fn ($form) => $form->filter('input[name="_password"]')->count() > 0,
        )->form(['_username' => 'admin', '_password' => $password]));
    }
}
