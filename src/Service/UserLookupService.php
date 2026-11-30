<?php

declare(strict_types=1);

namespace App\Service;

use App\Helper\Regex;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use RuntimeException;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

use function Safe\preg_match;

/**
 * Finds users by the identifier which the CLI commands accept: the unique identifier of the user (e.g. the email) or
 * the UUID of the user.
 */
class UserLookupService
{
    public function __construct(
        private CypherEntityManager $cypherEntityManager,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * @throws RuntimeException if the user was not found or the identifier is ambiguous; the message is meant for the user
     */
    public function findUserId(string $identifier): Uuid
    {
        if (preg_match(Regex::UUID, $identifier)) {
            return Uuid::fromString($identifier);
        }
        $res = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                sprintf(
                    'MATCH (user:User {%s: $uniqueIdentifierValue}) RETURN user.id as id',
                    $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
                ),
                [
                    'uniqueIdentifierValue' => $identifier,
                ]
            )
        );
        if (0 === $res->count()) {
            throw new RuntimeException(sprintf("Unable to find user with %s '%s'.", $this->emberNexusConfiguration->getRegisterUniqueIdentifier(), $identifier));
        }
        if ($res->count() > 1) {
            throw new RuntimeException(sprintf("Unexpectedly found multiple users for %s '%s'.", $this->emberNexusConfiguration->getRegisterUniqueIdentifier(), $identifier));
        }
        $rawId = $res->first()->get('id');
        if (!is_string($rawId)) {
            throw new RuntimeException(sprintf('Expected cypher response to return property id as string, not %s.', get_debug_type($rawId)));
        }

        return Uuid::fromString($rawId);
    }
}
