<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\MongoMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaMode;
use App\Type\Schema\SchemaPropertyType;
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
    private function schema(array $properties, string $name = 'Book'): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, $name, SchemaMode::PARTIAL, $properties);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function properties(): array
    {
        return [
            'title' => ['type' => 'string'],
            'meta' => ['type' => 'object'],
            'tags' => ['type' => 'list'],
            'v' => ['type' => 'vector', 'dimensions' => 16, 'elementType' => 'bit', 'similarity' => 'l2_norm'],
            'e' => ['type' => 'vector', 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine'],
        ];
    }

    public function testValidatorOnlyContainsPropertiesWhichAreStoredInMongo(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema($this->properties()));

        $json = $validator['$jsonSchema'];
        $this->assertSame('ember_nexus_schema', $json['title']);
        $this->assertSame(['e', 'meta', 'tags', 'v'], array_keys($json['properties']));
        $this->assertSame(['object', 'null'], $json['properties']['meta']['bsonType']);
        $this->assertSame(3, $json['properties']['e']['minItems']);
        $this->assertSame(2, $json['properties']['v']['maxItems']);
    }

    public function testEnumsOfDocumentsAreValidated(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema([
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]],
        ]));

        $this->assertSame(['bsonType' => ['string', 'null'], 'enum' => ['a', 'b', null]], $validator['$jsonSchema']['properties']['tags']['items']);
    }

    public function testPropertiesAreIndexedAtEveryDepth(): void
    {
        $schema = $this->schema([
            'title' => ['type' => 'string', 'index' => ['exact', 'fulltext']],
            'summary' => ['type' => 'string', 'storage' => 'document', 'index' => ['exact', 'fulltext']],
            'address' => ['type' => 'object', 'properties' => [
                'city' => ['type' => 'string', 'index' => ['exact', 'fulltext']],
                'location' => ['type' => 'point', 'index' => 'geo'],
            ]],
            'authors' => ['type' => 'list', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'index' => 'exact']]]],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string', 'index' => 'exact']],
            'where' => ['type' => 'point', 'index' => 'geo'],
            'spot' => ['type' => 'point', 'storage' => 'graph', 'index' => 'geo'],
        ]);

        $this->assertSame([
            $this->indexName('summary', 'exact') => ['summary' => 1],
            $this->indexName('address.city', 'exact') => ['address.city' => 1],
            $this->indexName('address.location', 'geo') => ['address.location' => '2dsphere'],
            $this->indexName('authors.name', 'exact') => ['authors.name' => 1],
            $this->indexName('tags', 'exact') => ['tags' => 1],
            $this->indexName('where', 'geo') => ['where' => '2dsphere'],
            $this->textName() => ['address.city' => 'text', 'summary' => 'text'],
        ], (new MongoMigrationPlanner())->getDesiredIndices($schema), 'title and spot are stored and indexed in Neo4j');
    }

    public function testTextIndexIsRecreatedWhenItsPropertiesChange(): void
    {
        $planner = new MongoMigrationPlanner();
        $schema = $this->schema(['meta' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'index' => 'fulltext'], 'b' => ['type' => 'string', 'index' => 'fulltext']]]]);
        $textName = $this->textName();
        $collection = static fn (array $key): array => ['validator' => $planner->buildValidator($schema), 'indexes' => [['name' => $textName, 'key' => $key]]];

        $this->assertSame([], $planner->plan($schema, $collection(['meta.a' => 'text', 'meta.b' => 'text'])));
        $steps = $planner->plan($schema, $collection(['meta.a' => 'text']));
        $this->assertSame(['drop-index', 'create-index'], array_column($steps, 'action'));
        $this->assertStringContainsString("'meta.a', 'meta.b'", $steps[1]['description']);
    }

    public function testNoValidatorWithoutMongoProperties(): void
    {
        $this->assertNull((new MongoMigrationPlanner())->buildValidator($this->schema(['title' => ['type' => 'string']])));
    }

    public function testMissingCollectionIsCreated(): void
    {
        $steps = (new MongoMigrationPlanner())->plan($this->schema($this->properties()), null);

        $this->assertCount(1, $steps);
        $this->assertSame('mongodb', $steps[0]['target']);
        $this->assertSame(MongoMigrationPlanner::ACTION_CREATE_COLLECTION, $steps[0]['action']);
        $this->assertSame('create', $steps[0]['statement']['operation']);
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

        $steps = $planner->plan($this->schema(['title' => ['type' => 'string']]), ['validator' => $existing]);

        $this->assertSame(MongoMigrationPlanner::ACTION_REMOVE_VALIDATOR, $steps[0]['action']);
        $this->assertSame([], $planner->plan($this->schema([]), ['validator' => null]));
    }

    public function testForeignValidatorsAreNeverTouched(): void
    {
        $foreign = ['$jsonSchema' => ['bsonType' => 'object']];

        $this->assertSame([], (new MongoMigrationPlanner())->plan($this->schema($this->properties()), ['validator' => $foreign]));
        $this->assertSame([], (new MongoMigrationPlanner())->plan($this->schema([]), ['validator' => $foreign]));
    }

    public function testObjectsAndListsAreValidatedDeeply(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema([
            'meta' => ['type' => 'object', 'properties' => [
                'count' => ['type' => 'integer', 'required' => true],
                'ratio' => ['type' => 'number'],
                'flag' => ['type' => 'boolean'],
                'name' => ['type' => 'string'],
                'when' => ['type' => 'datetime'],
                'inner' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
            ]],
            'tags' => ['type' => 'list', 'items' => ['type' => 'string']],
            'dates' => ['type' => 'list', 'items' => ['type' => 'datetime']],
        ]));

        $meta = $validator['$jsonSchema']['properties']['meta'];
        $this->assertSame(['int', 'long', 'null'], $meta['properties']['count']['bsonType']);
        $this->assertSame(['count'], $meta['required']);
        $this->assertSame(['int', 'long', 'double', 'decimal', 'null'], $meta['properties']['ratio']['bsonType']);
        $this->assertSame(['bool', 'null'], $meta['properties']['flag']['bsonType']);
        $this->assertSame(['string', 'null'], $meta['properties']['name']['bsonType']);
        $this->assertSame(['string', 'null'], $meta['properties']['when']['bsonType'], 'nested dates are RFC 3339 strings');
        $this->assertSame(['string', 'null'], $meta['properties']['inner']['properties']['x']['bsonType']);
        $this->assertArrayNotHasKey('additionalProperties', $meta);
        $this->assertSame(['string', 'null'], $validator['$jsonSchema']['properties']['tags']['items']['bsonType']);
        $this->assertSame(['string', 'null'], $validator['$jsonSchema']['properties']['dates']['items']['bsonType']);
    }

    public function testAdditionalPropertiesAreValidated(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema([
            'closed' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'when' => ['type' => 'datetime']], 'additionalProperties' => false],
            'typed' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'untypedDates' => ['type' => 'object', 'additionalProperties' => ['type' => 'datetime']],
        ]));

        $properties = $validator['$jsonSchema']['properties'];
        $this->assertFalse($properties['closed']['additionalProperties']);
        $this->assertSame(['a', 'when'], array_keys($properties['closed']['properties']));
        $this->assertSame(['string', 'null'], $properties['typed']['additionalProperties']['bsonType']);
        $this->assertSame(['string', 'null'], $properties['untypedDates']['additionalProperties']['bsonType']);
        $this->assertSame(['string', 'null'], $properties['closed']['properties']['when']['bsonType']);
    }

    public function testTopLevelScalarsAreNotValidated(): void
    {
        $this->assertNull((new MongoMigrationPlanner())->buildValidator($this->schema(['when' => ['type' => 'datetime'], 'name' => ['type' => 'string']])));
    }

    public function testEveryTypeHasARuleOrIsASkippedScalar(): void
    {
        $planner = new MongoMigrationPlanner();
        foreach (SchemaPropertyType::cases() as $type) {
            $definition = match ($type) {
                SchemaPropertyType::VECTOR => ['type' => 'vector', 'dimensions' => 3, 'elementType' => 'float'],
                default => ['type' => $type->value],
            };
            $validator = $planner->buildValidator($this->schema(['holder' => ['type' => 'object', 'properties' => ['value' => $definition]]]));

            $this->assertArrayHasKey('value', $validator['$jsonSchema']['properties']['holder']['properties'], $type->value);
        }
    }

    public function testGeoValuesAreValidatedAsGeoJson(): void
    {
        $validator = (new MongoMigrationPlanner())->buildValidator($this->schema(['p' => ['type' => 'point'], 'a' => ['type' => 'polygon']]));

        $properties = $validator['$jsonSchema']['properties'];
        $this->assertSame(['object', 'null'], $properties['p']['bsonType']);
        $this->assertSame(['coordinates', 'type'], $properties['p']['required']);
        $this->assertSame(['enum' => ['Point']], $properties['p']['properties']['type']);
        $this->assertSame(['enum' => ['Polygon']], $properties['a']['properties']['type']);
    }

    public function testGeoIndicesAreCreatedAsTwoDSphereIndices(): void
    {
        $planner = new MongoMigrationPlanner();
        $schema = $this->schema(['where' => ['type' => 'point', 'index' => 'geo'], 'area' => ['type' => 'polygon'], 'route' => ['type' => 'linestring', 'index' => ['geo']]]);

        $steps = $planner->plan($schema, null);

        $this->assertSame([MongoMigrationPlanner::ACTION_CREATE_COLLECTION, MongoMigrationPlanner::ACTION_CREATE_INDEX, MongoMigrationPlanner::ACTION_CREATE_INDEX], array_column($steps, 'action'));
        $this->assertSame(['Book', $this->indexName('where', 'geo'), $this->indexName('route', 'geo')], array_column($steps, 'name'));
        $this->assertSame(['where' => '2dsphere'], $steps[1]['statement']['key']);
        $this->assertSame('create-index', $steps[2]['statement']['operation']);
    }

    public function testGeoIndicesWhichExistAreNotCreatedAgainAndOutdatedOnesAreDropped(): void
    {
        $planner = new MongoMigrationPlanner();
        $schema = $this->schema(['where' => ['type' => 'point', 'index' => 'geo']]);
        $existing = [
            'validator' => null,
            'indexes' => [
                ['name' => '_id_', 'key' => ['_id' => 1]],
                ['name' => 'own_index', 'key' => ['x' => 1]],
                ['name' => $this->indexName('where', 'geo'), 'key' => ['where' => '2dsphere']],
                ['name' => 'ens_book_old_geo_00000000', 'key' => ['old' => '2dsphere']],
            ],
        ];

        $steps = $planner->plan($schema, $existing);

        $this->assertSame([MongoMigrationPlanner::ACTION_UPDATE_VALIDATOR, MongoMigrationPlanner::ACTION_DROP_INDEX], array_column($steps, 'action'));
        $this->assertSame('ens_book_old_geo_00000000', $steps[1]['name']);
    }

    public function testGeoIndicesWithAnotherKeyAreRecreated(): void
    {
        $schema = $this->schema(['where' => ['type' => 'point', 'index' => 'geo']]);
        $steps = (new MongoMigrationPlanner())->plan($schema, ['validator' => (new MongoMigrationPlanner())->buildValidator($schema), 'indexes' => [['name' => $this->indexName('where', 'geo'), 'key' => ['where' => '2d']]]]);

        $this->assertSame([MongoMigrationPlanner::ACTION_DROP_INDEX, MongoMigrationPlanner::ACTION_CREATE_INDEX], array_column($steps, 'action'));
    }

    private function indexName(string $path, string $intent): string
    {
        return (new MongoMigrationPlanner())->getIndexName($this->schema([]), $path, SchemaIndexIntent::from($intent));
    }

    private function textName(): string
    {
        return (new MongoMigrationPlanner())->getTextIndexName($this->schema([]));
    }

    public function testIndexNamesAreSlugsWithAHashAndNeverCollide(): void
    {
        $planner = new MongoMigrationPlanner();
        $schema = $this->schema([]);
        $names = [
            $planner->getIndexName($schema, 'a-b', SchemaIndexIntent::EXACT),
            $planner->getIndexName($schema, 'a_b', SchemaIndexIntent::EXACT),
            $planner->getIndexName($schema, 'a.b', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], 'Foo_bar'), 'x', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], 'Foo'), 'bar_x', SchemaIndexIntent::EXACT),
            $planner->getIndexName($schema, str_repeat('p', 40).'1', SchemaIndexIntent::EXACT),
            $planner->getIndexName($schema, str_repeat('p', 40).'2', SchemaIndexIntent::EXACT),
            $planner->getTextIndexName($schema),
            $planner->getTextIndexName($this->schema([], 'Other')),
        ];

        $this->assertCount(count($names), array_unique($names));
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^ens_[a-z0-9_]+_[0-9a-f]{8}$/', $name);
            $this->assertLessThanOrEqual(100, strlen($name));
        }
        $this->assertMatchesRegularExpression('/^ens_book_fulltext_[0-9a-f]{8}$/', $planner->getTextIndexName($schema));
    }
}
