<?php

declare(strict_types=1);

namespace App\Service\Worker;

use App\Service\CreateElementFromRawDataService;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Type\AccessType;

use function Safe\preg_match;

/**
 * The type patterns of workers. A pattern is a type name, which matches exactly this type, or contains `*` anywhere
 * for any number of characters (`Image*`, `*File`); `*` alone is every type. Patterns match node labels and relation
 * types alike.
 *
 * Types which belong to the API itself (`User`, `Token`, `Worker`, the schema types, `Group`, `SavedSearch`, ...) are
 * left out of every pattern with a wildcard, they only match if they are named exactly.
 */
class WorkerTypePatternService
{
    public const string PATTERN = '/^[A-Za-z*][A-Za-z0-9_*]{0,127}$/D';

    public function __construct(
        private BuiltInSchemaProvider $builtInSchemaProvider,
    ) {
    }

    public static function isValidPattern(string $pattern): bool
    {
        return 1 === preg_match(self::PATTERN, $pattern);
    }

    public static function isWildcard(string $pattern): bool
    {
        return str_contains($pattern, '*');
    }

    /**
     * @return list<string> the types which wildcards never match, among them the relations which hand out access: a job
     *                      can change and delete its element
     */
    public function getInternalTypes(): array
    {
        $types = [...CreateElementFromRawDataService::RESERVED_TYPES, ...BuiltInSchemaProvider::MANAGED_TYPES, 'OWNS', 'IS_IN_GROUP'];
        foreach (AccessType::cases() as $accessType) {
            $types[] = sprintf('HAS_%s_ACCESS', $accessType->value);
        }
        foreach ($this->builtInSchemaProvider->getAll() as $definition) {
            $types[] = $definition->getName();
        }

        return array_values(array_unique($types));
    }

    /**
     * Whether the pattern matches the type, with the exclusion of internal types for wildcards.
     */
    public function matches(string $pattern, string $type): bool
    {
        if ($pattern === $type) {
            return true;
        }
        if (!self::isWildcard($pattern) || in_array($type, $this->getInternalTypes(), true)) {
            return false;
        }
        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/Ds';

        return 1 === preg_match($regex, $type);
    }
}
