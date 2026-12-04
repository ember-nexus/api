<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Schema;

use App\Type\Schema\PropertyRole;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaPropertyType::class)]
#[CoversClass(PropertyRole::class)]
#[CoversClass(SchemaIndexIntent::class)]
class SchemaPropertyTypeTest extends TestCase
{
    public function testRoles(): void
    {
        $expected = [
            'boolean' => PropertyRole::SCALAR,
            'integer' => PropertyRole::SCALAR,
            'number' => PropertyRole::SCALAR,
            'string' => PropertyRole::SCALAR,
            'datetime' => PropertyRole::SCALAR,
            'elementId' => PropertyRole::SCALAR,
            'object' => PropertyRole::STRUCTURED,
            'list' => PropertyRole::STRUCTURED,
            'vector' => PropertyRole::VECTOR,
            'point' => PropertyRole::GEO,
            'linestring' => PropertyRole::GEO,
            'polygon' => PropertyRole::GEO,
            'multipoint' => PropertyRole::GEO,
            'multilinestring' => PropertyRole::GEO,
            'multipolygon' => PropertyRole::GEO,
        ];

        $this->assertCount(count(SchemaPropertyType::cases()), $expected);
        foreach (SchemaPropertyType::cases() as $type) {
            $this->assertSame($expected[$type->value], $type->getRole(), $type->value);
            $this->assertSame(PropertyRole::GEO === $type->getRole(), $type->isGeo(), $type->value);
        }
    }

    public function testStorability(): void
    {
        $notInNeo4j = ['object', 'list', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon'];

        foreach (SchemaPropertyType::cases() as $type) {
            $this->assertTrue($type->isStorableIn(StorageBackend::MONGODB), $type->value);
            $this->assertSame(!in_array($type->value, $notInNeo4j, true), $type->isStorableIn(StorageBackend::NEO4J), $type->value);
        }
    }

    public function testIndexIntentsSupportTypes(): void
    {
        $expected = [
            'exact' => ['boolean', 'integer', 'number', 'string', 'datetime', 'elementId'],
            'fulltext' => ['string'],
            'vector' => ['vector'],
            'geo' => ['point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon'],
        ];

        foreach (SchemaIndexIntent::cases() as $intent) {
            $supported = array_map(static fn (SchemaPropertyType $type): string => $type->value, array_values(array_filter(SchemaPropertyType::cases(), static fn (SchemaPropertyType $type): bool => $intent->supportsType($type))));
            $this->assertSame($expected[$intent->value], $supported, $intent->value);
        }
    }
}
