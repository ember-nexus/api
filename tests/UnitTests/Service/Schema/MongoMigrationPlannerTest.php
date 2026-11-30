<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\MongoMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(MongoMigrationPlanner::class)]
class MongoMigrationPlannerTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function schema(array $properties): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, $properties);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function properties(): array
    {
        return [
            'title' => ['type' => 'keyword'],
            'meta' => ['type' => 'object'],
            'tags' => ['type' => 'list'],
            'body' => ['type' => 'text'],
            'v' => ['type' => 'vector', 'dimensions' => 16, 'elementType' => 'bit', 'similarity' => 'l2_norm', 'indexed' => true],
            'e' => ['type' => 'vector', 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine', 'indexed' => true],
        ];
    }

    public function testValidatorOnlyContainsPropertiesWhichAreStoredInMongo(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema($this->properties()));

        $json = $validator['$jsonSchema'];
        $this->assertSame('ember_nexus_schema', $json['title']);
        $this->assertSame(['body', 'e', 'meta', 'tags', 'v'], array_keys($json['properties']));
        $this->assertSame(['object', 'null'], $json['properties']['meta']['bsonType']);
        $this->assertSame(['string', 'null'], $json['properties']['body']['bsonType']);
        $this->assertSame(3, $json['properties']['e']['minItems']);
        $this->assertSame(2, $json['properties']['v']['maxItems']);
    }

    public function testNoValidatorWithoutMongoProperties(): void
    {
        $this->assertNull((new MongoMigrationPlanner())->buildValidator($this->schema(['title' => ['type' => 'keyword']])));
    }

    public function testMissingCollectionIsCreated(): void
    {
        $steps = (new MongoMigrationPlanner())->plan($this->schema($this->properties()), null);

        $this->assertCount(1, $steps);
        $this->assertSame('mongodb', $steps[0]['target']);
        $this->assertSame(MongoMigrationPlanner::ACTION_CREATE_COLLECTION, $steps[0]['action']);
        $this->assertSame('create', json_decode($steps[0]['statement'], true)['operation']);
    }

    public function testMissingCollectionWithoutNeedIsNotCreated(): void
    {
        $this->assertSame([], (new MongoMigrationPlanner())->plan($this->schema([]), null));
    }

    public function testAppliedValidatorNeedsNoSteps(): void
    {
        $planner = new MongoMigrationPlanner();
        $schema = $this->schema($this->properties());
        $existing = json_decode(json_encode($planner->buildValidator($schema)), true);

        $this->assertSame([], $planner->plan($schema, ['validator' => $existing]));
    }

    public function testChangedValidatorIsUpdated(): void
    {
        $planner = new MongoMigrationPlanner();
        $existing = $planner->buildValidator($this->schema(['meta' => ['type' => 'object']]));

        $steps = $planner->plan($this->schema($this->properties()), ['validator' => $existing]);

        $this->assertSame(MongoMigrationPlanner::ACTION_UPDATE_VALIDATOR, $steps[0]['action']);
    }

    public function testMissingValidatorIsSet(): void
    {
        $steps = (new MongoMigrationPlanner())->plan($this->schema($this->properties()), ['validator' => null]);

        $this->assertSame(MongoMigrationPlanner::ACTION_UPDATE_VALIDATOR, $steps[0]['action']);
    }

    public function testValidatorIsRemovedIfNotNeededAnymore(): void
    {
        $planner = new MongoMigrationPlanner();
        $existing = $planner->buildValidator($this->schema(['meta' => ['type' => 'object']]));

        $steps = $planner->plan($this->schema(['title' => ['type' => 'keyword']]), ['validator' => $existing]);

        $this->assertSame(MongoMigrationPlanner::ACTION_REMOVE_VALIDATOR, $steps[0]['action']);
        $this->assertSame([], $planner->plan($this->schema([]), ['validator' => null]));
    }

    public function testForeignValidatorsAreNeverTouched(): void
    {
        $foreign = ['$jsonSchema' => ['bsonType' => 'object']];

        $this->assertSame([], (new MongoMigrationPlanner())->plan($this->schema($this->properties()), ['validator' => $foreign]));
        $this->assertSame([], (new MongoMigrationPlanner())->plan($this->schema([]), ['validator' => $foreign]));
    }
}
