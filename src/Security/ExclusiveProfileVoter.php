<?php declare(strict_types=1);

namespace App\Security;

use App\Entity\Client;
use App\Entity\Item;
use App\Entity\Profile;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Profiles and their items are shared between clients, and linking one only
 * takes its public URL. A client may therefore change a profile or its items
 * only while no other client uses that profile. Read-only clients do not count.
 *
 * @extends Voter<string, Profile|Item>
 */
class ExclusiveProfileVoter extends Voter
{
    public const string EDIT = 'PROFILE_EXCLUSIVE_EDIT';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::EDIT && ($subject instanceof Profile || $subject instanceof Item);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $client = $token->getUser();
        $profile = $subject instanceof Item ? $subject->getProfile() : $subject;

        if (!$client instanceof Client || $profile === null) {
            return false;
        }

        $clients = $profile->getOwningClients();

        return $clients->count() === 1 && $clients->contains($client);
    }
}
