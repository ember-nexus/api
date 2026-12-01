<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * The primary databases, which store the value of a property. Elasticsearch is a secondary database: it holds a copy of
 * the properties for the search, and can be rebuilt from the primary databases.
 */
enum StorageBackend: string
{
    /** the graph database, for the properties which the cypher search reads, orders and filters by */
    case NEO4J = 'neo4j';
    /** the document database, for large and structured values */
    case MONGODB = 'mongodb';

    /**
     * Schemas name the primary databases by what they store, see the placement documentation: `graph` is Neo4j and
     * `document` is MongoDB.
     */
    public const array ROLE_NAMES = ['graph', 'document'];

    public static function fromRoleName(string $name): ?self
    {
        return match ($name) {
            'graph' => self::NEO4J,
            'document' => self::MONGODB,
            default => null,
        };
    }

    public function getRoleName(): string
    {
        return match ($this) {
            self::NEO4J => 'graph',
            self::MONGODB => 'document',
        };
    }
}
