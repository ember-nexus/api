<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Schema;

use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaIndexIntent::class)]
class SchemaIndexIntentTest extends TestCase
{
    public function testTargets(): void
    {
        $this->assertSame(['neo4j', 'mongodb', 'elasticsearch'], SchemaIndexIntent::EXACT->getTargets());
        $this->assertSame(['neo4j', 'mongodb', 'elasticsearch'], SchemaIndexIntent::FULLTEXT->getTargets());
        $this->assertSame(['elasticsearch'], SchemaIndexIntent::VECTOR->getTargets());
        $this->assertSame(['mongodb', 'neo4j'], SchemaIndexIntent::GEO->getTargets());
    }

    public function testDefaultTargetIsTheDatabaseWhichStoresTheValue(): void
    {
        foreach ([SchemaIndexIntent::EXACT, SchemaIndexIntent::FULLTEXT, SchemaIndexIntent::GEO] as $intent) {
            $this->assertSame(['neo4j'], $intent->getDefaultTargets(StorageBackend::NEO4J), $intent->value);
            $this->assertSame(['mongodb'], $intent->getDefaultTargets(StorageBackend::MONGODB), $intent->value);
            $this->assertSame([], $intent->getDefaultTargets(null), $intent->value);
        }
    }

    public function testDefaultTargetOfVectorsIsElasticsearch(): void
    {
        $this->assertSame(['elasticsearch'], SchemaIndexIntent::VECTOR->getDefaultTargets(StorageBackend::MONGODB));
        $this->assertSame(['elasticsearch'], SchemaIndexIntent::VECTOR->getDefaultTargets(null));
    }

    public function testEveryDefaultTargetIsATarget(): void
    {
        foreach (SchemaIndexIntent::cases() as $intent) {
            foreach ([null, ...StorageBackend::cases()] as $primary) {
                foreach ($intent->getDefaultTargets($primary) as $target) {
                    $this->assertContains($target, $intent->getTargets(), sprintf('%s, %s', $intent->value, $primary?->value ?? 'null'));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{SchemaPropertyType, list<SchemaIndexIntent>}>
     */
    public static function provideSupportedIntents(): iterable
    {
        foreach ([SchemaPropertyType::BOOLEAN, SchemaPropertyType::INTEGER, SchemaPropertyType::NUMBER, SchemaPropertyType::DATETIME, SchemaPropertyType::ELEMENT_ID] as $type) {
            yield $type->value => [$type, [SchemaIndexIntent::EXACT]];
        }
        yield 'string' => [SchemaPropertyType::STRING, [SchemaIndexIntent::EXACT, SchemaIndexIntent::FULLTEXT]];
        yield 'vector' => [SchemaPropertyType::VECTOR, [SchemaIndexIntent::VECTOR]];
        foreach ([SchemaPropertyType::POINT, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON] as $type) {
            yield $type->value => [$type, [SchemaIndexIntent::GEO]];
        }
        yield 'object' => [SchemaPropertyType::OBJECT, []];
        yield 'list' => [SchemaPropertyType::LIST, []];
    }

    /**
     * @param list<SchemaIndexIntent> $supported
     */
    #[DataProvider('provideSupportedIntents')]
    public function testSupportedTypes(SchemaPropertyType $type, array $supported): void
    {
        foreach (SchemaIndexIntent::cases() as $intent) {
            $this->assertSame(in_array($intent, $supported, true), $intent->supportsType($type), $intent->value);
        }
    }

    public function testEveryPropertyTypeIsCovered(): void
    {
        $covered = array_map(static fn (array $case): SchemaPropertyType => $case[0], iterator_to_array(self::provideSupportedIntents()));

        $this->assertEqualsCanonicalizing(SchemaPropertyType::cases(), array_values($covered));
    }
}
