<?php

declare(strict_types=1);

namespace App\Type\Schema;

/**
 * Generic property types, independent of the database which stores the property.
 */
enum SchemaPropertyType: string
{
    case BOOLEAN = 'boolean';
    case INTEGER = 'integer';
    case NUMBER = 'number';
    /** string, `maxLength` limits its length in characters */
    case STRING = 'string';
    case DATETIME = 'datetime';
    /** id of an element, a string in the format of Ember Nexus ids; it is not checked that the element exists */
    case ELEMENT_ID = 'elementId';
    /** GeoJSON point, `dimensions` 2 (default) or 3 */
    case POINT = 'point';
    /** GeoJSON line string */
    case LINESTRING = 'linestring';
    /** GeoJSON polygon, with optional holes */
    case POLYGON = 'polygon';
    /** GeoJSON multi point, a list of points */
    case MULTIPOINT = 'multipoint';
    /** GeoJSON multi line string, a list of line strings */
    case MULTILINESTRING = 'multilinestring';
    /** GeoJSON multi polygon, a list of polygons */
    case MULTIPOLYGON = 'multipolygon';
    case OBJECT = 'object';
    case LIST = 'list';
    /** fixed-size vector of numbers, e.g. an embedding; only allowed outside of lists */
    case VECTOR = 'vector';

    public function isGeo(): bool
    {
        return match ($this) {
            self::POINT, self::LINESTRING, self::POLYGON, self::MULTIPOINT, self::MULTILINESTRING, self::MULTIPOLYGON => true,
            self::BOOLEAN, self::INTEGER, self::NUMBER, self::STRING, self::DATETIME, self::ELEMENT_ID, self::OBJECT, self::LIST, self::VECTOR => false,
        };
    }

    public function getRole(): PropertyRole
    {
        return PropertyRole::fromPropertyType($this);
    }

    /**
     * Neo4j stores scalars, vectors and points in native types; it has no type for documents, lists of mixed values and
     * geometries other than points.
     */
    public function isStorableIn(StorageBackend $backend): bool
    {
        if (StorageBackend::MONGODB === $backend) {
            return true;
        }

        return match ($this) {
            self::BOOLEAN, self::INTEGER, self::NUMBER, self::STRING, self::DATETIME, self::ELEMENT_ID, self::POINT, self::VECTOR => true,
            self::LINESTRING, self::POLYGON, self::MULTIPOINT, self::MULTILINESTRING, self::MULTIPOLYGON, self::OBJECT, self::LIST => false,
        };
    }
}
