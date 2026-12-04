<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\Neo4jIndexGenerator;
use App\Type\Schema\IndexStrategy;
use App\Type\Schema\SchemaIndexIntent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Neo4jIndexGenerator::class)]
#[CoversClass(IndexStrategy::class)]
class Neo4jIndexGeneratorTest extends TestCase
{
    public function testIntentsMapToIndexTypes(): void
    {
        $generator = new Neo4jIndexGenerator();

        $this->assertSame('RANGE', $generator->selectStrategy(SchemaIndexIntent::EXACT, '5.26.0')?->indexType);
        $this->assertSame('FULLTEXT', $generator->selectStrategy(SchemaIndexIntent::FULLTEXT, '5.26.0')?->indexType, 'words are found by full-text indices, text indices only serve CONTAINS and the like');
    }

    public function testNewerVersionsOfNeo4jWithDifferentVersionSchemesAreCapable(): void
    {
        $this->assertSame('FULLTEXT', (new Neo4jIndexGenerator())->selectStrategy(SchemaIndexIntent::FULLTEXT, '2025.01.0')?->indexType);
    }

    public function testUnknownVersionAssumesACapableDatabase(): void
    {
        $this->assertNotNull((new Neo4jIndexGenerator())->selectStrategy(SchemaIndexIntent::FULLTEXT, null));
    }

    public function testOldVersionsDoNotProvideNewIndices(): void
    {
        $generator = new Neo4jIndexGenerator();

        $this->assertNotNull($generator->selectStrategy(SchemaIndexIntent::FULLTEXT, '5.0.3'));
        $this->assertNull($generator->selectStrategy(SchemaIndexIntent::FULLTEXT, '4.4.30'));
        $this->assertNotNull($generator->selectStrategy(SchemaIndexIntent::EXACT, '5.0.3'));
        $this->assertNull($generator->selectStrategy(SchemaIndexIntent::EXACT, '4.4.30'));
    }

    public function testNeo4jHasNoVectorIndexInThisVersionOfTheApi(): void
    {
        $this->assertNull((new Neo4jIndexGenerator())->selectStrategy(SchemaIndexIntent::VECTOR, '5.26.0'));
    }

    public function testTheBestSupportedStrategyIsUsed(): void
    {
        $generator = new class extends Neo4jIndexGenerator {
            public function getStrategies(SchemaIndexIntent $intent): array
            {
                return [new IndexStrategy('MODERN', '5.20'), new IndexStrategy('FALLBACK', '5.0')];
            }
        };

        $this->assertSame('MODERN', $generator->selectStrategy(SchemaIndexIntent::EXACT, '5.26.0')?->indexType);
        $this->assertSame('FALLBACK', $generator->selectStrategy(SchemaIndexIntent::EXACT, '5.10.0')?->indexType);
        $this->assertNull($generator->selectStrategy(SchemaIndexIntent::EXACT, '4.4.0'));
    }
}
