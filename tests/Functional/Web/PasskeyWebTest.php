<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\Client;
use App\Entity\Passkey;
use App\Tests\Functional\AbstractWebTestCase;
use App\Tests\Support\VirtualAuthenticator;

/**
 * Runs both WebAuthn ceremonies against the real endpoints with a software
 * passkey.
 */
class PasskeyWebTest extends AbstractWebTestCase
{
    public function testThePasswordLoginStillWorks(): void
    {
        $this->loginWithPassword();

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testAWrongPasswordIsStillRejected(): void
    {
        $this->loginWithPassword('falsch');

        $this->assertAnonymous();
    }

    public function testAnonymousVisitorsAreStillSentToTheLoginPage(): void
    {
        $this->client->request('GET', '/settings/passkeys');

        self::assertResponseRedirects('/login');
    }

    public function testThePasskeyOpensTheDashboard(): void
    {
        $passkey = $this->registeredPasskey();

        $this->loginWithPasskey($passkey);

        self::assertResponseIsSuccessful();
        self::assertSame('/', $this->json()['redirect']);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->passkeys()[0]->getLastUsedAt());
    }

    public function testAnotherPasskeyCanBeAddedAfterAPasskeyLogin(): void
    {
        $this->loginWithPasskey($this->registeredPasskey());

        $this->register(new VirtualAuthenticator());

        self::assertResponseStatusCodeSame(201);
        self::assertCount(2, $this->passkeys());
    }

    public function testTheOptionsAskForAVerifiedDiscoverablePasskey(): void
    {
        $this->loginWithPassword();

        $this->postJson('/settings/passkeys/options');
        $options = $this->json();

        self::assertSame('localhost', $options['rp']['id']);
        self::assertSame('web-admin', base64_decode($options['user']['id']));
        self::assertSame('required', $options['authenticatorSelection']['residentKey']);
        self::assertSame('required', $options['authenticatorSelection']['userVerification']);
    }

    public function testAnonymousVisitorsCannotAddAPasskey(): void
    {
        $this->postJson('/settings/passkeys/options');
        self::assertResponseRedirects('/login');

        $this->postJson('/settings/passkeys', ['id' => 'x']);
        self::assertResponseRedirects('/login');
        self::assertCount(0, $this->passkeys());
    }

    public function testARegistrationFromAnotherOriginIsRejected(): void
    {
        $this->loginWithPassword();
        $passkey = new VirtualAuthenticator();
        $passkey->origin = 'https://feeds.example';

        $this->register($passkey);

        self::assertResponseStatusCodeSame(400);
        self::assertCount(0, $this->passkeys());
    }

    public function testALoginFromAnotherOriginIsRejected(): void
    {
        $passkey = $this->registeredPasskey();
        $passkey->origin = 'https://feeds.example';

        $this->loginWithPasskey($passkey);

        self::assertResponseStatusCodeSame(401);
        $this->assertAnonymous();
    }

    public function testAnUnknownPasskeyIsRejected(): void
    {
        $this->registeredPasskey();

        $this->loginWithPasskey(new VirtualAuthenticator());

        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('hat nicht geklappt', $this->json()['error']);
        $this->assertAnonymous();
    }

    public function testALoginWithoutUserVerificationIsRejected(): void
    {
        $passkey = $this->registeredPasskey();
        $passkey->userVerified = false;

        $this->loginWithPasskey($passkey);

        self::assertResponseStatusCodeSame(401);
        $this->assertAnonymous();
    }

    public function testALoginAnswerCannotBeReplayed(): void
    {
        $passkey = $this->registeredPasskey();
        $this->postJson('/login/passkey/options');
        $answer = $passkey->authenticate($this->json());
        $this->postJson('/login/passkey', $answer);
        self::assertResponseIsSuccessful();
        $this->logout();

        $this->postJson('/login/passkey', $answer);

        self::assertResponseStatusCodeSame(401);
        $this->assertAnonymous();
    }

    public function testAPasskeyCanBeRenamed(): void
    {
        $this->registeredPasskey(logout: false);

        $crawler = $this->client->request('GET', '/settings/passkeys');
        $this->client->submit($crawler->selectButton('Umbenennen')->form(['name' => '  MacBook ']));

        self::assertResponseRedirects('/settings/passkeys');
        self::assertSame('MacBook', $this->passkeys()[0]->getName());
    }

    public function testAnEmptyOrOverlongNameIsRejected(): void
    {
        $this->registeredPasskey(logout: false);

        foreach (['   ', str_repeat('x', 101)] as $name) {
            $crawler = $this->client->request('GET', '/settings/passkeys');
            $this->client->submit($crawler->selectButton('Umbenennen')->form(), ['name' => $name]);
            self::assertStringStartsWith('Passkey vom ', $this->passkeys()[0]->getName());
        }
    }

    public function testARemovedPasskeyNoLongerWorks(): void
    {
        $passkey = $this->registeredPasskey(logout: false);

        $crawler = $this->client->request('GET', '/settings/passkeys');
        $this->client->submit($crawler->selectButton('Entfernen')->form());
        self::assertCount(0, $this->passkeys());
        $this->logout();

        $this->loginWithPasskey($passkey);
        self::assertResponseStatusCodeSame(401);
        $this->assertAnonymous();
    }

    public function testChangesWithoutACsrfTokenAreRejected(): void
    {
        $this->registeredPasskey(logout: false);
        $id = $this->passkeys()[0]->getId();

        $this->client->request('POST', "/settings/passkeys/$id/delete");
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', "/settings/passkeys/$id/rename", ['name' => 'fremd']);
        self::assertResponseStatusCodeSame(403);

        self::assertStringStartsWith('Passkey vom ', $this->passkeys()[0]->getName());
    }

    public function testTheLoginPageOffersThePasskey(): void
    {
        $block = $this->client->request('GET', '/login')->filter('[data-controller="passkey-login"]');

        self::assertSame('/login/passkey/options', $block->attr('data-passkey-login-options-url-value'));
        self::assertSame('/login/passkey', $block->attr('data-passkey-login-result-url-value'));
    }

    public function testTheCheckboxAlsoKeepsThePasskeyLoginAlive(): void
    {
        $passkey = $this->registeredPasskey();
        $this->postJson('/login/passkey/options');
        $this->postJson('/login/passkey', $passkey->authenticate($this->json()));
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->logout();

        $this->postJson('/login/passkey/options');
        $this->postJson('/login/passkey?_remember_me=1', $passkey->authenticate($this->json()));
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testThePasskeyLoginReturnsToTheRequestedPage(): void
    {
        $passkey = $this->registeredPasskey();
        $this->client->request('GET', '/profiles');

        $this->loginWithPasskey($passkey);

        self::assertSame('http://localhost/profiles', $this->json()['redirect']);
    }

    public function testAClientTokenSessionHasNoAccessToThePasskeys(): void
    {
        $this->registeredPasskey();
        $id = $this->passkeys()[0]->getId();
        $this->loginWithClientToken();

        $this->client->request('GET', '/settings/passkeys');
        self::assertResponseStatusCodeSame(403);
        $this->postJson('/settings/passkeys/options');
        self::assertResponseStatusCodeSame(403);
        $this->postJson('/settings/passkeys', ['id' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', "/settings/passkeys/$id/rename", ['name' => 'fremd']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', "/settings/passkeys/$id/delete");
        self::assertResponseStatusCodeSame(403);

        self::assertCount(1, $this->passkeys());
        self::assertStringStartsWith('Passkey vom ', $this->passkeys()[0]->getName());
    }

    /**
     * Options issued to the admin do not help a client that takes over the
     * session: the role is checked again when the passkey is sent.
     */
    public function testAClientCannotFinishARegistrationTheAdminStarted(): void
    {
        $this->loginWithPassword();
        $this->postJson('/settings/passkeys/options');
        $answer = (new VirtualAuthenticator())->register($this->json());
        $this->loginWithClientToken();

        $this->postJson('/settings/passkeys', $answer);

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->passkeys());
    }

    public function testTheClientTokenLoginStillWorks(): void
    {
        $this->loginWithClientToken();

        $this->client->request('GET', '/groups');
        self::assertResponseIsSuccessful();
    }

    public function testWrongPasswordsDoNotLockThePasskey(): void
    {
        $passkey = $this->registeredPasskey();
        self::getContainer()->get('cache.rate_limiter')->clear();
        for ($i = 0; $i < 6; ++$i) {
            $this->loginWithPassword('falsch');
        }
        $this->loginWithPassword();
        $this->assertAnonymous();

        $this->loginWithPasskey($passkey);

        self::assertResponseIsSuccessful();
        self::getContainer()->get('cache.rate_limiter')->clear();
    }

    private function registeredPasskey(bool $logout = true): VirtualAuthenticator
    {
        $this->loginWithPassword();
        $passkey = new VirtualAuthenticator();
        $this->register($passkey);
        self::assertResponseStatusCodeSame(201);

        if ($logout) {
            $this->logout();
        }

        return $passkey;
    }

    private function register(VirtualAuthenticator $passkey): void
    {
        $this->postJson('/settings/passkeys/options');
        $this->postJson('/settings/passkeys', $passkey->register($this->json()));
    }

    private function loginWithPasskey(VirtualAuthenticator $passkey): void
    {
        $this->postJson('/login/passkey/options');
        $this->postJson('/login/passkey', $passkey->authenticate($this->json()));
    }

    private function loginWithPassword(string $password = 'adminpass'): void
    {
        $crawler = $this->client->request('GET', '/login');
        // The token is stateless; the origin of the request is what is checked.
        $this->client->submit(
            $crawler->selectButton('Sign in')->form(['_username' => 'admin', '_password' => $password]),
            [],
            ['HTTP_ORIGIN' => 'http://localhost'],
        );
    }

    private function loginWithClientToken(): void
    {
        $em = $this->entityManager();
        $token = Client::generateToken();
        $em->getRepository(Client::class)->findOneBy(['name' => 'Client A'])->setToken($token);
        $em->flush();

        $this->client->request('POST', '/login/client-token', ['client_token' => $token]);
        self::assertResponseRedirects('/groups');
    }

    private function logout(): void
    {
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
    }

    private function assertAnonymous(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function postJson(string $url, array $data = []): void
    {
        $this->client->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: (string) json_encode((object) $data));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Passkey>
     */
    private function passkeys(): array
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Passkey::class)->findAll();
    }
}
