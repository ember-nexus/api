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
    /** short string which is searched by exact value, e.g. an enum value or identifier */
    case KEYWORD = 'keyword';
    /** string which is searched with full text search */
    case STRING = 'string';
    /** long text, always stored outside of the primary database */
    case TEXT = 'text';
    case DATETIME = 'datetime';
    case OBJECT = 'object';
    case LIST = 'list';
    /** fixed-size vector of numbers, e.g. an embedding; only allowed outside of lists */
    case VECTOR = 'vector';
}
