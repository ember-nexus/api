<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\RelationElementInterface;
use App\Exception\Client403ForbiddenException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Helper\AccessGrantingRelationTypeHelper;
use App\Security\AccessChecker;
use App\Type\AccessType;
use App\Type\Uuid;

/**
 * Relations which grant access (`OWNS`, `IS_IN_GROUP`, `HAS_<ACCESS>_ACCESS`, including `HAS_GOVERN_ACCESS`) are "grant
 * relations", all other relations are "pointer relations".
 *
 * A pointer relation belongs to its start node: it points from something the user may change to something the user may
 * merely read. A grant relation is a statement about its end node, as it confers rights over it. To create or change one,
 * the user therefore needs
 *
 * - `GOVERN` access to the end node, i.e. the permission to hand out access to it at all, and
 * - the access the relation grants on the end node (`OWNS` and `IS_IN_GROUP` grant everything), as the user can only
 *   pass on what they hold, and
 * - read access to the start node, the recipient, for everything but `OWNS`, which places the end node inside of the
 *   start node and therefore needs create access to it.
 *
 * Both accesses must be unconditional. Without these rules, read access to an element would be enough to make oneself
 * (or any group) its owner.
 */
class AccessGrantingRelationGuardService
{
    private const string TOKEN_LABEL = 'Token';

    public function __construct(
        private AccessChecker $accessChecker,
        private ElementTypeService $elementTypeService,
        private Client403ForbiddenExceptionFactory $client403ForbiddenExceptionFactory,
        private ManagedNodeAccessService $managedNodeAccessService,
    ) {
    }

    /**
     * Whether the relation type is a grant relation, see the class documentation.
     */
    public function isAccessGrantingRelationType(string $relationType): bool
    {
        return AccessGrantingRelationTypeHelper::isAccessGrantingRelationType($relationType);
    }

    /**
     * The access a user needs to the start node of a new relation: create access for pointer relations and `OWNS`,
     * which put something inside of the start node, but only read access for the other grant relations, which do not
     * change the start node but only give it access to the end node. This way an element can be shared with a user (or
     * a user can be added to a group) without being allowed to create anything inside of that user.
     */
    public function getRequiredAccessTypeOnStartNode(string $relationType): AccessType
    {
        if ('OWNS' !== $relationType && $this->isAccessGrantingRelationType($relationType)) {
            return AccessType::READ;
        }

        return AccessType::CREATE;
    }

    /**
     * @return AccessType[] the access types a grant relation hands out, empty for pointer relations
     */
    public function getRequiredAccessTypes(string $relationType): array
    {
        return AccessGrantingRelationTypeHelper::getGrantedAccessTypes($relationType);
    }

    /**
     * Besides the access to the target, the user needs the access without any condition: otherwise a grant which is
     * limited by `onLabel`, `onParentLabel`, `onState` or `onCreatedByUser` could be turned into an unconditional one
     * on an element the condition happens to match, which then also covers everything this element owns.
     *
     * `HAS_STATE` changes which conditional grants apply to an element and everything it owns, so changing the state
     * needs UPDATE access to the element, not only the CREATE access every group member has.
     *
     * Tokens belong to exactly one user, which is set when the token is created and decides who the token acts as;
     * handing a token over to another user would be impersonation.
     *
     * @throws Client403ForbiddenException
     */
    public function assertMayCreate(Uuid $userId, string $relationType, Uuid $endNodeId, ?Uuid $startNodeId = null): void
    {
        if ('OWNS' === $relationType && self::TOKEN_LABEL === $this->elementTypeService->resolveNodeLabel($endNodeId)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Tokens can not be owned by other elements, ownership of a token is set when it is created.');
        }
        if ('HAS_STATE' === $relationType && null !== $startNodeId && !$this->accessChecker->hasAccessToElement($userId, $startNodeId, AccessType::UPDATE)) {
            throw $this->client403ForbiddenExceptionFactory->createFromTemplate('Creating a HAS_STATE relation requires UPDATE access to the start element.');
        }
        $this->assertHoldsAccessUnconditionally($userId, $relationType, $endNodeId, 'Creating');
    }

    /**
     * Changing the properties of an access granting relation can drop its conditions, so it needs the same access
     * as creating it.
     *
     * @throws Client403ForbiddenException
     */
    public function assertMayModify(Uuid $userId, RelationElementInterface $relation): void
    {
        $relationType = $relation->getType();
        $endNodeId = $relation->getEnd();
        if (null === $relationType || null === $endNodeId) {
            return;
        }
        $this->assertHoldsAccessUnconditionally($userId, $relationType, $endNodeId, 'Changing');
    }

    /**
     * @throws Client403ForbiddenException
     */
    private function assertHoldsAccessUnconditionally(Uuid $userId, string $relationType, Uuid $endNodeId, string $action): void
    {
        $grantedAccessTypes = $this->getRequiredAccessTypes($relationType);
        if ([] === $grantedAccessTypes) {
            return;
        }
        // schemas and their revisions are administered with a capability, there is no owner who could hand out access
        if ($this->managedNodeAccessService->holdsCapabilityOverNode($endNodeId)) {
            return;
        }
        foreach (array_unique([AccessType::GOVERN, ...$grantedAccessTypes], SORT_REGULAR) as $accessType) {
            if (!$this->accessChecker->hasUnconditionalAccessToNode($userId, $endNodeId, $accessType)) {
                throw $this->client403ForbiddenExceptionFactory->createFromTemplate(sprintf('%s a %s relation requires unconditional %s access to the target element.', $action, $relationType, $accessType->value));
            }
        }
    }
}
