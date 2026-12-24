<?php declare(strict_types=1);

namespace App\Tests\Unit\Push;

use App\Entity\PushSubscription;
use App\Push\WebPushSender;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class WebPushSenderTest extends TestCase
{
    // The dummy VAPID key pair from .env.test; its public key is a valid point.
    private const PUBLIC_KEY = 'BMT5_U4QEeMM_XQA3vRfvj-KZyNDpkJ4mkSnw0w-MqKSxuof5sm3_qPdmHWGDgaJZhuxlyHYv3z_Zs9QMhftNYw';
    private const PRIVATE_KEY = 'kBQ4Vybnbs_QyXwkCbad-_oHG9P9Kp7iYmpuXUxkMGg';

    public function testUnusableSubscriptionDoesNotStopTheOthers(): void
    {
        $sent = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$sent): MockResponse {
            $sent[] = $url;

            return new MockResponse('', ['http_code' => 201]);
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');

        $this->sender($httpClient, $em, $logger)->send([
            $this->subscription('one', self::PUBLIC_KEY),
            $this->subscription('broken', 'AAAA'),
            // Right length, but no point on the curve.
            $this->subscription('off-curve', rtrim(strtr(base64_encode("\x04" . str_repeat("\xff", 64)), '+/', '-_'), '=')),
            $this->subscription('two', self::PUBLIC_KEY),
        ], ['title' => 'Test']);

        self::assertSame(['https://fcm.googleapis.com/fcm/send/one', 'https://fcm.googleapis.com/fcm/send/two'], $sent);
    }

    public function testExpiredSubscriptionIsPruned(): void
    {
        $gone = $this->subscription('gone', self::PUBLIC_KEY);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('remove')->with($gone);
        $em->expects(self::once())->method('flush');

        $this->sender(new MockHttpClient(new MockResponse('', ['http_code' => 410])), $em, $this->createStub(LoggerInterface::class))
            ->send([$gone], ['title' => 'Test']);
    }

    private function sender(MockHttpClient $httpClient, EntityManagerInterface $em, LoggerInterface $logger): WebPushSender
    {
        return new WebPushSender($em, $logger, $httpClient, self::PUBLIC_KEY, self::PRIVATE_KEY, 'mailto:test@example.com');
    }

    private function subscription(string $id, string $publicKey): PushSubscription
    {
        return (new PushSubscription())
            ->setEndpoint('https://fcm.googleapis.com/fcm/send/' . $id)
            ->setP256dh($publicKey)
            ->setAuth('AAAAAAAAAAAAAAAAAAAAAA');
    }
}
