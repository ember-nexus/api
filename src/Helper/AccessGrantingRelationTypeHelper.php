<?php

declare(strict_types=1);

namespace App\Helper;

use App\Type\AccessType;

use function Safe\preg_match;

/**
 * Grant relations are the relations which hand out access: `OWNS`, `IS_IN_GROUP` and `HAS_<ACCESS>_ACCESS`, see
 * {@see \App\Service\AccessGrantingRelationGuardService}. All other relations are pointer relations.
 */
class AccessGrantingRelationTypeHelper
{
    /**
     * @return AccessType[] the access types the relation hands out, empty for pointer relations
     */
    public static function getGrantedAccessTypes(string $relationType): array
    {
        if ('OWNS' === $relationType || 'IS_IN_GROUP' === $relationType) {
            // ownership and group membership pass on everything
            return AccessType::cases();
        }
        /** @psalm-suppress RedundantCondition */
        if (1 === preg_match('/^HAS_([A-Z]+)_ACCESS$/', $relationType, $matches) && isset($matches[1])) {
            $accessType = AccessType::tryFrom($matches[1]);

            return null === $accessType ? [] : [$accessType];
        }

        return [];
    }

    public static function isAccessGrantingRelationType(string $relationType): bool
    {
        return [] !== self::getGrantedAccessTypes($relationType);
    }
}
