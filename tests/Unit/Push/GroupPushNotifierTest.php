<?php declare(strict_types=1);

namespace App\Tests\Unit\Push;

use App\Entity\Group;
use App\Entity\Profile;
use App\Entity\PushSubscription;
use App\Push\GroupPushNotifier;
use App\Push\WebPushSenderInterface;
use App\Repository\GroupRepository;
use App\Repository\PushSubscriptionRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class GroupPushNotifierTest extends TestCase
{
    public function testBundlesNewItemsPerGroupAndSendsOnce(): void
    {
        $group = $this->group(1, 'Wahlkampf', 'slug-1');
        $subscription = (new PushSubscription())->setGroup($group)->setEndpoint('e')->setP256dh('p')->setAuth('a');

        $groupRepo = $this->createStub(GroupRepository::class);
        $groupRepo->method('findByProfile')->willReturn([$group]);

        $subRepo = $this->createMock(PushSubscriptionRepository::class);
        $subRepo->expects($this->once())->method('findByGroup')->with($group)->willReturn([$subscription]);

        $sender = $this->createMock(WebPushSenderInterface::class);
        $sender->method('isEnabled')->willReturn(true);
        $sender->expects(self::once())
            ->method('send')
            ->with(
                [$subscription],
                self::callback(fn (array $p): bool => $p['body'] === '3 neue Beiträge'
                    && $p['title'] === 'Wahlkampf'
                    && str_contains($p['url'], 'slug-1')),
            );

        $notifier = new GroupPushNotifier($groupRepo, $subRepo, $sender, $this->urlGenerator(), new NullLogger());

        // Two profiles of the same group in one run: 2 + 1 = 3 bundled.
        $notifier->recordNewItems(new Profile(), 2);
        $notifier->recordNewItems(new Profile(), 1);
        $notifier->dispatch();
    }

    public function testSingularBody(): void
    {
        $group = $this->group(1, 'G', 's');
        $sub = (new PushSubscription())->setGroup($group)->setEndpoint('e')->setP256dh('p')->setAuth('a');

        $groupRepo = $this->createStub(GroupRepository::class);
        $groupRepo->method('findByProfile')->willReturn([$group]);
        $subRepo = $this->createStub(PushSubscriptionRepository::class);
        $subRepo->method('findByGroup')->willReturn([$sub]);

        $sender = $this->createMock(WebPushSenderInterface::class);
        $sender->method('isEnabled')->willReturn(true);
        $sender->expects(self::once())->method('send')
            ->with(self::anything(), self::callback(fn (array $p): bool => $p['body'] === '1 neuer Beitrag'));

        $notifier = new GroupPushNotifier($groupRepo, $subRepo, $sender, $this->urlGenerator(), new NullLogger());
        $notifier->recordNewItems(new Profile(), 1);
        $notifier->dispatch();
    }

    public function testSkipsGroupsWithoutPublicPage(): void
    {
        $group = $this->group(1, 'G', 's');
        $group->setPublicPageEnabled(false);

        $groupRepo = $this->createStub(GroupRepository::class);
        $groupRepo->method('findByProfile')->willReturn([$group]);
        $subRepo = $this->createStub(PushSubscriptionRepository::class);

        $sender = $this->createMock(WebPushSenderInterface::class);
        $sender->method('isEnabled')->willReturn(true);
        $sender->expects(self::never())->method('send');

        $notifier = new GroupPushNotifier($groupRepo, $subRepo, $sender, $this->urlGenerator(), new NullLogger());
        $notifier->recordNewItems(new Profile(), 5);
        $notifier->dispatch();
    }

    public function testDoesNothingWhenSenderDisabled(): void
    {
        $groupRepo = $this->createMock(GroupRepository::class);
        $groupRepo->expects(self::never())->method('findByProfile');
        $subRepo = $this->createStub(PushSubscriptionRepository::class);

        $sender = $this->createMock(WebPushSenderInterface::class);
        $sender->method('isEnabled')->willReturn(false);
        $sender->expects(self::never())->method('send');

        $notifier = new GroupPushNotifier($groupRepo, $subRepo, $sender, $this->urlGenerator(), new NullLogger());
        $notifier->recordNewItems(new Profile(), 5);
        $notifier->dispatch();
    }

    public function testFailureInOneGroupDoesNotStopTheOthers(): void
    {
        $groupRepo = $this->createStub(GroupRepository::class);
        $groupRepo->method('findByProfile')->willReturn([$this->group(1, 'A', 'a'), $this->group(2, 'B', 'b')]);
        $subRepo = $this->createStub(PushSubscriptionRepository::class);
        $subRepo->method('findByGroup')->willReturn([new PushSubscription()]);

        $titles = [];
        $sender = $this->createStub(WebPushSenderInterface::class);
        $sender->method('isEnabled')->willReturn(true);
        $sender->method('send')->willReturnCallback(static function (iterable $subscriptions, array $payload) use (&$titles): void {
            $titles[] = $payload['title'];
            if ($payload['title'] === 'A') {
                throw new \RuntimeException('broken');
            }
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $notifier = new GroupPushNotifier($groupRepo, $subRepo, $sender, $this->urlGenerator(), $logger);
        $notifier->recordNewItems(new Profile(), 1);
        $notifier->dispatch();

        self::assertSame(['A', 'B'], $titles);
    }

    private function group(int $id, string $name, string $slug): Group
    {
        $group = new Group();
        $group->setName($name);
        $group->setPublicPageEnabled(true);
        $group->setPublicSlug($slug);

        $ref = new \ReflectionProperty(Group::class, 'id');
        $ref->setValue($group, $id);

        return $group;
    }

    private function urlGenerator(): UrlGeneratorInterface
    {
        $generator = $this->createStub(UrlGeneratorInterface::class);
        $generator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => 'https://example.test/p/' . ($params['slug'] ?? ''),
        );

        return $generator;
    }
}
