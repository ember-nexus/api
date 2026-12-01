<?php

declare(strict_types=1);

namespace App\Helper;

use App\Type\ElementKind;

use function Safe\preg_match;

/**
 * Naming rules of new types: node labels are `UpperCamelCase`, relation types `SCREAMING_SNAKE_CASE`.
 *
 * The two rules exclude each other, a node label has to contain a lowercase letter and a relation type does not
 * contain any. Therefore the kind of a type can be derived from its name alone, which is what the schema endpoints
 * rely on, and a node label and a relation type can't collide in a new instance.
 */
class SchemaTypeNameHelper
{
    /** route requirement of `{type}`: every name which a type can have, existing types are not bound to the naming rules */
    public const string ROUTE_REQUIREMENT = Regex::TYPE_PATTERN;
    public const string NODE_LABEL_REGEX = '/^(?=.*[a-z])[A-Z][A-Za-z0-9]{0,127}$/D';
    public const string RELATION_TYPE_REGEX = '/^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)*$/D';

    public static function isValidNodeLabel(string $name): bool
    {
        return 1 === preg_match(self::NODE_LABEL_REGEX, $name);
    }

    public static function isValidRelationType(string $name): bool
    {
        return strlen($name) <= 128 && 1 === preg_match(self::RELATION_TYPE_REGEX, $name);
    }

    public static function isValid(ElementKind $kind, string $name): bool
    {
        return ElementKind::NODE === $kind ? self::isValidNodeLabel($name) : self::isValidRelationType($name);
    }

    /**
     * @return ElementKind|null null if the name follows neither of the naming rules
     */
    public static function getKindFromName(string $name): ?ElementKind
    {
        if (self::isValidNodeLabel($name)) {
            return ElementKind::NODE;
        }
        if (self::isValidRelationType($name)) {
            return ElementKind::RELATION;
        }

        return null;
    }

    /**
     * @param iterable<string> $existing names of existing types
     *
     * @return string|null the existing name which differs from the name only in its case
     */
    public static function findCaseInsensitiveDuplicate(string $name, iterable $existing): ?string
    {
        $lowercase = strtolower($name);
        foreach ($existing as $other) {
            if ($other !== $name && strtolower($other) === $lowercase) {
                return $other;
            }
        }

        return null;
    }

    /**
     * @param iterable<string> $names
     *
     * @return list<array{string, string}> pairs of names which differ only in their case
     */
    public static function findCaseInsensitiveDuplicates(iterable $names): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($names as $name) {
            $lowercase = strtolower($name);
            if (array_key_exists($lowercase, $seen) && $seen[$lowercase] !== $name) {
                $duplicates[] = [$seen[$lowercase], $name];
                continue;
            }
            $seen[$lowercase] = $name;
        }

        return $duplicates;
    }
}
