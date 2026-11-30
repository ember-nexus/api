<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\ElasticsearchMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(ElasticsearchMigrationPlanner::class)]
class ElasticsearchMigrationPlannerTest extends TestCase
{
    private const array VECTOR = ['type' => 'vector', 'required' => false, 'nullable' => false, 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine', 'indexed' => true];

    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function schema(array $properties, ElementKind $kind = ElementKind::NODE, string $name = 'Book'): SchemaDefinition
    {
        return new SchemaDefinition($kind, $name, SchemaMode::PARTIAL, $properties);
    }

    public function testIndexNamesMatchTheNamesOfTheIndexedDocuments(): void
    {
        $planner = new ElasticsearchMigrationPlanner();

        $this->assertSame('node_savedsearch', $planner->getIndexName($this->schema([], name: 'SavedSearch')));
        $this->assertSame('relation_has_file', $planner->getIndexName($this->schema([], ElementKind::RELATION, 'HAS_FILE')));
    }

    public function testGenericTypesAreMappedLikeDynamicMapping(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            'a' => ['type' => 'boolean'],
            'b' => ['type' => 'integer'],
            'c' => ['type' => 'number'],
            'd' => ['type' => 'keyword'],
            'e' => ['type' => 'string'],
            'f' => ['type' => 'text'],
            'g' => ['type' => 'datetime'],
            'h' => ['type' => 'list', 'items' => ['type' => 'keyword']],
            'i' => ['type' => 'list'],
            'j' => ['type' => 'object', 'properties' => ['k' => ['type' => 'integer'], 'l' => ['type' => 'object']]],
            'm' => ['type' => 'object'],
        ]));

        $this->assertSame(['type' => 'boolean'], $mapping['a']);
        $this->assertSame(['type' => 'long'], $mapping['b']);
        $this->assertSame(['type' => 'double'], $mapping['c']);
        $this->assertSame(['type' => 'keyword'], $mapping['d']);
        $this->assertSame('text', $mapping['e']['type']);
        $this->assertSame(256, $mapping['e']['fields']['keyword']['ignore_above']);
        $this->assertSame('text', $mapping['f']['type']);
        $this->assertSame(['type' => 'date'], $mapping['g']);
        $this->assertSame(['type' => 'keyword'], $mapping['h']);
        $this->assertArrayNotHasKey('i', $mapping);
        $this->assertSame(['properties' => ['k' => ['type' => 'long']]], $mapping['j']);
        $this->assertArrayNotHasKey('m', $mapping);
    }

    public function testVectorMapping(): void
    {
        $planner = new ElasticsearchMigrationPlanner();

        $this->assertSame(
            ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => true, 'similarity' => 'cosine'],
            $planner->buildMapping($this->schema(['v' => self::VECTOR]))['v']
        );
        $this->assertSame(
            ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => false],
            $planner->buildMapping($this->schema(['v' => [...self::VECTOR, 'indexed' => false]]))['v']
        );
    }

    public function testRawSettingsReplaceTheGenericMapping(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema(['t' => ['type' => 'string', 'elasticsearch' => ['type' => 'keyword', 'ignore_above' => 10]]]));

        $this->assertSame(['type' => 'keyword', 'ignore_above' => 10], $mapping['t']);
    }

    public function testNothingIsPlannedWithoutMappableProperties(): void
    {
        $planner = new ElasticsearchMigrationPlanner();

        $this->assertSame([], $planner->plan($this->schema([]), null));
        $this->assertSame([], $planner->plan($this->schema(['o' => ['type' => 'object']]), []));
    }

    public function testMissingIndexIsCreatedWithTheMapping(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan($this->schema(['v' => self::VECTOR]), null);

        $this->assertCount(1, $steps);
        $this->assertSame('elasticsearch', $steps[0]['target']);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, $steps[0]['action']);
        $request = json_decode($steps[0]['statement'], true);
        $this->assertSame('node_book', $request['index']);
        $this->assertSame('dense_vector', $request['properties']['v']['type']);
    }

    public function testMissingFieldsAreAddedToAnExistingIndex(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['title' => ['type' => 'keyword'], 'v' => self::VECTOR, 'o' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer'], 'y' => ['type' => 'integer']]]]);

        $steps = $planner->plan($schema, ['title' => ['type' => 'keyword'], 'o' => ['properties' => ['x' => ['type' => 'long']]]]);

        $this->assertCount(1, $steps);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING, $steps[0]['action']);
        $properties = json_decode($steps[0]['statement'], true)['properties'];
        $this->assertSame(['v', 'o'], array_keys($properties));
        $this->assertSame(['y' => ['type' => 'long']], $properties['o']['properties']);
    }

    public function testAppliedSchemaNeedsNoSteps(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['title' => ['type' => 'string'], 'v' => self::VECTOR, 'n' => ['type' => 'integer']]);

        $this->assertSame([], $planner->plan($schema, $planner->buildMapping($schema)));
    }

    public function testDynamicallyMappedFieldsDoNotConflict(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan(
            $this->schema(['k' => ['type' => 'keyword'], 'n' => ['type' => 'number'], 'i' => ['type' => 'integer']]),
            ['k' => ['type' => 'text'], 'n' => ['type' => 'float'], 'i' => ['type' => 'long']]
        );

        $this->assertSame([], $steps);
    }

    public function testConflictsAreReportedAsFailingSteps(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan(
            $this->schema([
                'a' => ['type' => 'integer', 'elasticsearch' => ['type' => 'integer']],
                'b' => ['type' => 'boolean'],
                'v' => self::VECTOR,
                'w' => self::VECTOR,
                'o' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]],
            ]),
            [
                'a' => ['type' => 'long'],
                'b' => ['type' => 'keyword'],
                'v' => ['type' => 'dense_vector', 'dims' => 4, 'element_type' => 'float'],
                'w' => ['type' => 'long'],
                'o' => ['type' => 'keyword'],
            ]
        );

        $this->assertCount(5, $steps);
        foreach ($steps as $step) {
            $this->assertSame(ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING, $step['action']);
            $this->assertSame('NONE', json_decode($step['statement'], true)['method']);
        }
    }

    public function testVectorWithTheSameDimensionsIsCompatible(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan(
            $this->schema(['v' => self::VECTOR]),
            ['v' => ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => true, 'similarity' => 'cosine']]
        );

        $this->assertSame([], $steps);
    }

    public function testRelationsUseTheirOwnIndex(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan($this->schema(['w' => ['type' => 'integer']], ElementKind::RELATION, 'RATED'), null);

        $this->assertSame('relation_rated', json_decode($steps[0]['statement'], true)['index']);
    }
}
