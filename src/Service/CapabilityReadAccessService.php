<?php

declare(strict_types=1);

namespace App\Service;

use App\Security\AuthProvider;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The explicit exception to "roles never grant access to elements": holders of `user.manage` may read and search all
 * `User` nodes, holders of `group.manage` all `Group` nodes, regardless of the graph. Only the nodes themselves are
 * covered, not what they own (e.g. the tokens of a user or the data of a group); relations follow the normal rule,
 * they are readable once both of their nodes are. With both capabilities, the memberships (`IS_IN_GROUP`) between users
 * and groups become readable, i.e. who shares data with whom, not the data itself.
 *
 * Capabilities belong to the token of the current request, so only the current user can read through them; access of
 * other principals, e.g. in the access list of an element, is never extended. Writes are not covered either.
 */
class CapabilityReadAccessService implements ResetInterface
{
    /**
     * @var array<string, string> capability => node label which it makes readable
     */
    public const array LABELS_BY_CAPABILITY = [
        EmberNexusConfiguration::CAPABILITY_USER_MANAGE => 'User',
        EmberNexusConfiguration::CAPABILITY_GROUP_MANAGE => 'Group',
    ];

    /** @var list<string>|null readable labels of the current request, null until they were calculated */
    private ?array $labels = null;

    public function __construct(
        private AuthProvider $authProvider,
        #[Autowire(lazy: true)]
        private CapabilityService $capabilityService,
    ) {
    }

    public function reset(): void
    {
        $this->labels = null;
    }

    /**
     * @return list<string> the node labels which the user can read through the capabilities of the current request
     */
    public function getReadableLabels(Uuid $userId): array
    {
        if ($userId->toString() !== $this->authProvider->getUserId()->toString()) {
            return [];
        }
        if (null === $this->labels) {
            $labels = [];
            foreach (self::LABELS_BY_CAPABILITY as $capability => $label) {
                if ($this->capabilityService->hasEffectiveCapability($capability)) {
                    $labels[] = $label;
                }
            }
            $this->labels = $labels;
        }

        return $this->labels;
    }

    public function canReadLabel(Uuid $userId, ?string $label): bool
    {
        return null !== $label && in_array($label, $this->getReadableLabels($userId), true);
    }
}
