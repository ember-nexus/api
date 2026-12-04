<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * What a property is used for. The placement of properties is configured per role, e.g. "all geometries live in
 * MongoDB", and per property.
 */
enum PropertyRole: string
{
    /** booleans, numbers, strings, dates and element ids */
    case SCALAR = 'scalar';
    /** objects and lists */
    case STRUCTURED = 'structured';
    /** embeddings, lists of numbers with a fixed length */
    case VECTOR = 'vector';
    /** points, lines, polygons and their multi variants */
    case GEO = 'geo';

    public static function fromPropertyType(SchemaPropertyType $type): self
    {
        return match ($type) {
            SchemaPropertyType::BOOLEAN, SchemaPropertyType::INTEGER, SchemaPropertyType::NUMBER, SchemaPropertyType::STRING, SchemaPropertyType::DATETIME, SchemaPropertyType::ELEMENT_ID => self::SCALAR,
            SchemaPropertyType::OBJECT, SchemaPropertyType::LIST => self::STRUCTURED,
            SchemaPropertyType::VECTOR => self::VECTOR,
            SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON => self::GEO,
        };
    }

    /**
     * Neo4j has no native types for documents and lists, and of the geometries only for points. As a role covers all
     * geometries, single points are placed in Neo4j with the setting `storage` of the property.
     */
    public function isSupportedBy(StorageBackend $backend): bool
    {
        return StorageBackend::NEO4J !== $backend || in_array($this, [self::SCALAR, self::VECTOR], true);
    }

    /**
     * Where properties of this role are stored if nothing else is configured. Strings which are long stay in MongoDB, see
     * {@see StorageLayout::LONG_STRING_LENGTH}.
     */
    public function getDefaultBackend(): StorageBackend
    {
        return self::SCALAR === $this ? StorageBackend::NEO4J : StorageBackend::MONGODB;
    }
}
