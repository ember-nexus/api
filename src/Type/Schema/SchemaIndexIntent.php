<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * What an index of a property is for, independent of the database which provides it. Every database which supports
 * the intent chooses the best index it has for it, see {@see \App\Helper\SchemaIndexHelper}.
 *
 * Indices of the primary databases (Neo4j, MongoDB) cost compute and storage, so they index no property unless its
 * definition asks for it. Elasticsearch is the exception on purpose: it is the search engine of the API and is optimized
 * for the common search queries, so it maps every property by its type unless the definition says `"search": false`,
 * see {@see getDefaultTargets()}.
 */
enum SchemaIndexIntent: string
{
    /** find by exact value, ranges and sorting */
    case EXACT = 'exact';
    /** find by the words of a string */
    case FULLTEXT = 'fulltext';
    /** find the nearest vectors */
    case VECTOR = 'vector';
    /** find geometries by their position, MongoDB `2dsphere` index, Neo4j point index for points stored in Neo4j */
    case GEO = 'geo';

    /**
     * The databases which can be asked for this intent, by their target.
     *
     * @return list<string>
     */
    public function getTargets(): array
    {
        return match ($this) {
            self::EXACT, self::FULLTEXT => ['neo4j', 'mongodb', 'elasticsearch'],
            self::VECTOR => ['elasticsearch'],
            self::GEO => ['mongodb', 'neo4j'],
        };
    }

    /**
     * The databases which provide an index for this intent if the definition does not name a database: the database
     * which stores the value, Elasticsearch for vectors. The other databases of {@see getTargets()} only do so if the
     * definition names them, e.g. Elasticsearch maps strings so that both full text and exact lookups work, and only maps
     * them more narrowly if it is asked to.
     *
     * @param StorageBackend|null $primary the database which stores the value, null if it is not known
     *
     * @return list<string>
     */
    public function getDefaultTargets(?StorageBackend $primary): array
    {
        if (self::VECTOR === $this) {
            return ['elasticsearch'];
        }

        return null === $primary ? [] : [$primary->value];
    }

    public function supportsType(SchemaPropertyType $type): bool
    {
        return match ($type) {
            SchemaPropertyType::BOOLEAN, SchemaPropertyType::INTEGER, SchemaPropertyType::NUMBER, SchemaPropertyType::DATETIME, SchemaPropertyType::ELEMENT_ID => self::EXACT === $this,
            SchemaPropertyType::STRING => self::EXACT === $this || self::FULLTEXT === $this,
            SchemaPropertyType::VECTOR => self::VECTOR === $this,
            SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => self::GEO === $this,
            SchemaPropertyType::OBJECT, SchemaPropertyType::LIST => false,
        };
    }
}
