<?php

declare(strict_types=1);

namespace App\Service\Placement;

use App\Contract\PropertyPlacementResolverInterface;
use App\EventSystem\ElementPropertyChange\EventListener\SavedSearchElementPropertyChangeEventListener;
use App\Service\Schema\BuiltInSchemaProvider;
use App\Type\Schema\PropertyVisibility;

/**
 * The placement rules which are built into the API:
 *
 * - internal properties, which start with an underscore, are never searchable. Search documents are readable and
 *   highlightable by everyone who may search the element, while internal properties hold hashes, roles, the steps of
 *   migrations or the definitions of revisions. The two properties which the search needs to filter by access are the
 *   only exceptions.
 * - a few properties of built-in types are not searchable either, e.g. the hash of a token, the query of a saved search
 *   (whoever can search it may not be allowed to read it) or the definition of a schema (nested objects with names chosen
 *   by clients would add a field to the search index for every property).
 * - properties which a built-in schema declares as `internal`, e.g. the hash state of an upload.
 */
class DefaultPropertyPlacementResolver implements PropertyPlacementResolverInterface
{
    public function __construct(
        private StorageLayoutService $storageLayoutService,
        private BuiltInSchemaProvider $builtInSchemaProvider,
    ) {
    }

    public const string INTERNAL_PROPERTY_PREFIX = '_';

    /**
     * Internal properties which are stored in the search index because the search filters by them.
     *
     * @var list<string>
     */
    public const array INTERNAL_PROPERTIES_IN_SEARCH = ['_groupsWithSearchAccess', '_usersWithSearchAccess', '_renditions'];

    /**
     * @var array<string, list<string>>
     */
    public const array EXCLUDED_FROM_SEARCH_BY_TYPE = [
        'Token' => ['hash'],
        SavedSearchElementPropertyChangeEventListener::LABEL => [SavedSearchElementPropertyChangeEventListener::QUERY_PROPERTY],
        BuiltInSchemaProvider::SCHEMA_LABEL => ['properties', 'files', 'rules', 'placement', 'indices'],
    ];

    public function isIncludedInSearch(?string $typeName, string $property): bool
    {
        if (str_starts_with($property, self::INTERNAL_PROPERTY_PREFIX)) {
            return in_array($property, self::INTERNAL_PROPERTIES_IN_SEARCH, true);
        }

        if (null === $typeName) {
            return true;
        }
        if (in_array($property, self::EXCLUDED_FROM_SEARCH_BY_TYPE[$typeName] ?? [], true)) {
            return false;
        }
        $builtInDefinition = $this->builtInSchemaProvider->get($typeName)?->getProperties()[$property] ?? null;
        if (is_array($builtInDefinition) && PropertyVisibility::INTERNAL->value === ($builtInDefinition['visibility'] ?? null)) {
            return false;
        }

        // the schema of the type can exclude properties, or the whole type, from the search documents
        return $this->storageLayoutService->getLayout($typeName)->getPlacement($property, null)->search;
    }
}
