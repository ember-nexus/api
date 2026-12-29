<?php

declare(strict_types=1);

namespace App\Service\ExternalId;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Type\ExternalId;
use App\Type\Uuid;

/**
 * Elements keep their collection and key in an internal property, from which the mappings can be rebuilt.
 */
class ExternalIdPropertyHelper
{
    public const string PROPERTY = '_externalId';

    public static function set(NodeElementInterface|RelationElementInterface $element, ExternalId $externalId): void
    {
        $element->addProperty(self::PROPERTY, ['collection' => $externalId->collection->toString(), 'key' => $externalId->key]);
    }

    public static function get(NodeElementInterface|RelationElementInterface $element): ?ExternalId
    {
        $value = $element->getProperties()[self::PROPERTY] ?? null;
        if (!is_array($value) || !is_string($value['collection'] ?? null) || !is_array($value['key'] ?? null)) {
            return null;
        }
        /** @var list<string> $key */
        $key = array_values($value['key']);

        return ExternalId::fromKey(Uuid::fromString($value['collection']), $key);
    }
}
