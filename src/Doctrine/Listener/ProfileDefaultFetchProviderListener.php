<?php declare(strict_types=1);

namespace App\Doctrine\Listener;

use App\Entity\Profile;
use App\Profile\DefaultFetchProvider;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/** Covers every way a profile is created: web form, API, commands. */
#[AsEntityListener(event: Events::prePersist, entity: Profile::class)]
final class ProfileDefaultFetchProviderListener
{
    public function __construct(private readonly DefaultFetchProvider $defaultFetchProvider)
    {
    }

    public function prePersist(Profile $profile): void
    {
        $this->defaultFetchProvider->apply($profile);
    }
}
