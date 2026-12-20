<?php declare(strict_types=1);

namespace App\Tests\Unit\Profile;

use App\Entity\Network;
use App\Entity\Profile;
use App\Profile\IdentifierChangeException;
use App\Profile\IdentifierChanger;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

// Shared setUp() mocks: only some tests configure expectations on each of them.
#[AllowMockObjectsWithoutExpectations]
class IdentifierChangerTest extends TestCase
{
    private ProfileRepository&Stub $profileRepository;
    private EntityManagerInterface&MockObject $em;
    private IdentifierChanger $changer;

    protected function setUp(): void
    {
        $this->profileRepository = $this->createStub(ProfileRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);

        $this->changer = new IdentifierChanger(
            $this->profileRepository,
            $this->em,
        );
    }

    public function testUnchangedIdentifierDoesNotFlush(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/samename/');

        $this->em->expects($this->never())->method('flush');

        $this->assertFalse($this->changer->change($profile, 'https://www.instagram.com/samename/'));
    }

    public function testEmptyIdentifierThrows(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/foo/');

        $this->expectException(IdentifierChangeException::class);

        $this->changer->change($profile, '   ');
    }

    public function testInvalidIdentifierForNetworkThrows(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/foo/');


        $this->expectException(IdentifierChangeException::class);

        $this->changer->change($profile, 'not-a-valid-instagram-url');
    }

    public function testDuplicateIdentifierThrows(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/foo/', 1);

        $other = $this->makeProfile('https://www.instagram.com/newname/', 2);

        $this->profileRepository->method('findOneByNetworkAndIdentifier')->willReturn($other);


        $this->expectException(IdentifierChangeException::class);

        $this->changer->change($profile, 'https://www.instagram.com/newname/');
    }

    public function testValidChangeSetsIdentifierAndFlushes(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/oldname/', 1);

        $this->profileRepository->method('findOneByNetworkAndIdentifier')->willReturn(null);

        $this->em->expects($this->once())->method('flush');

        $this->assertTrue($this->changer->change($profile, 'https://www.instagram.com/newname/'));
        $this->assertSame('https://www.instagram.com/newname/', $profile->getIdentifier());
    }

    public function testDuplicateCheckIgnoresSameProfile(): void
    {
        $profile = $this->makeProfile('https://www.instagram.com/oldname/', 7);

        // Repository returns the very same profile (its own row) — must not be treated as a conflict.
        $this->profileRepository->method('findOneByNetworkAndIdentifier')->willReturn($profile);

        $this->assertTrue($this->changer->change($profile, 'https://www.instagram.com/newname/'));
    }

    private function makeProfile(string $identifier, ?int $id = null): Profile
    {
        $network = new Network();
        $network->setIdentifier('instagram_profile');
        $network->setName('Instagram-Profil');
        $network->setProfileUrlPattern('#^https?://(www\.)?instagram\.[A-Za-z]{2,3}/[A-Za-z0-9\-_]{5,}/?$#i');

        $profile = new Profile();
        $profile->setNetwork($network);
        $profile->setIdentifier($identifier);

        if ($id !== null) {
            $profile->setId($id);
        }

        return $profile;
    }
}
