<?php

declare(strict_types=1);

namespace App\Service\Index;

use App\Helper\SchemaIndexNameHelper;

/**
 * Names of the Neo4j id indices which are managed by Ember Nexus: `eni_<slug>_<hash>`. They follow the rules of the
 * schema indices (`ens_`, see {@see SchemaIndexNameHelper}): the slug is the lowercased type with every character
 * outside `[a-z0-9_]` replaced by `_`, at most 32 characters, the hash 8 hexadecimal characters of xxh3 over the kind
 * and the exact type, so names stay unique (types differing only in case or special characters) and deterministic.
 *
 * Earlier versions named them `ember_nexus_<kind>_id_<slug>_<hash>`; such indices are still recognized as managed, so
 * that they are replaced by `index:ensure` and dropped by `database:drop`.
 */
class IndexNameService
{
    public const string PREFIX = 'eni_';
    public const string LEGACY_PREFIX = 'ember_nexus_';

    public function getNodeIndexName(string $label): string
    {
        return $this->getName('node', $label);
    }

    public function getRelationIndexName(string $type): string
    {
        return $this->getName('relation', $type);
    }

    public function isManagedIndexName(string $name): bool
    {
        return str_starts_with($name, self::PREFIX) || $this->isLegacyIndexName($name);
    }

    public function isLegacyIndexName(string $name): bool
    {
        return str_starts_with($name, self::LEGACY_PREFIX);
    }

    private function getName(string $kind, string $type): string
    {
        return sprintf('%s%s_%s', self::PREFIX, SchemaIndexNameHelper::slug($type), SchemaIndexNameHelper::shortHash(['neo4j-id', $kind, $type]));
    }
}
