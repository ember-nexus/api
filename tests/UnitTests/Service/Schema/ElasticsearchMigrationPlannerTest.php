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
    private const array INDEXED_VECTOR = ['type' => 'vector', 'required' => false, 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine', 'index' => 'vector'];
    private const array VECTOR = ['type' => 'vector', 'required' => false, 'dimensions' => 3, 'elementType' => 'float', 'similarity' => 'cosine'];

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
            'e' => ['type' => 'string'],
            'g' => ['type' => 'datetime'],
            'h' => ['type' => 'list', 'items' => ['type' => 'string']],
            'i' => ['type' => 'list'],
            'j' => ['type' => 'object', 'properties' => ['k' => ['type' => 'integer'], 'l' => ['type' => 'object']]],
            'm' => ['type' => 'object'],
        ]));

        $this->assertSame(['type' => 'boolean'], $mapping['a']);
        $this->assertSame(['type' => 'long'], $mapping['b']);
        $this->assertSame(['type' => 'double'], $mapping['c']);
        $this->assertSame('text', $mapping['e']['type']);
        $this->assertSame(256, $mapping['e']['fields']['keyword']['ignore_above']);
        $this->assertSame(['type' => 'date'], $mapping['g']);
        $this->assertSame('text', $mapping['h']['type']);
        $this->assertArrayNotHasKey('i', $mapping);
        $this->assertSame(['properties' => ['k' => ['type' => 'long']]], $mapping['j']);
        $this->assertArrayNotHasKey('m', $mapping);
    }

    public function testEnumsAreMappedAsKeywords(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
            'title' => ['type' => 'string', 'enum' => ['a'], 'index' => ['elasticsearch' => 'fulltext']],
        ]));

        $this->assertSame(['type' => 'keyword'], $mapping['status']);
        $this->assertSame(['type' => 'text'], $mapping['title'], 'an explicit index wins');
    }

    public function testVectorMapping(): void
    {
        $planner = new ElasticsearchMigrationPlanner();

        $this->assertSame(
            ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => true, 'similarity' => 'cosine'],
            $planner->buildMapping($this->schema(['v' => [...self::VECTOR, 'index' => 'vector']]))['v']
        );
        $this->assertSame(
            ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => false],
            $planner->buildMapping($this->schema(['v' => self::VECTOR]))['v']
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
        $request = $steps[0]['statement'];
        $this->assertSame('node_book', $request['index']);
        $this->assertSame('dense_vector', $request['properties']['v']['type']);
    }

    public function testMissingFieldsAreAddedToAnExistingIndex(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['title' => ['type' => 'string'], 'v' => self::VECTOR, 'o' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer'], 'y' => ['type' => 'integer']]]]);

        $steps = $planner->plan($schema, ['title' => ['type' => 'text'], 'o' => ['properties' => ['x' => ['type' => 'long']]]]);

        $this->assertCount(1, $steps);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING, $steps[0]['action']);
        $properties = $steps[0]['statement']['properties'];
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
            $this->schema(['k' => ['type' => 'string'], 'n' => ['type' => 'number'], 'i' => ['type' => 'integer']]),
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
            $this->assertSame('NONE', $step['statement']['method']);
        }
    }

    public function testVectorWithTheSameDimensionsIsCompatible(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan(
            $this->schema(['v' => self::INDEXED_VECTOR]),
            ['v' => ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => true, 'similarity' => 'cosine']]
        );

        $this->assertSame([], $steps);
    }

    public function testRelationsUseTheirOwnIndex(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan($this->schema(['w' => ['type' => 'integer']], ElementKind::RELATION, 'RATED'), null);

        $this->assertSame('relation_rated', $steps[0]['statement']['index']);
    }

    public function testVectorFeaturesOfNewerVersionsFailBeforeAnythingChanges(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema([
            'name' => ['type' => 'string'],
            'v' => [...self::VECTOR, 'elementType' => 'bit', 'dimensions' => 16, 'similarity' => 'l2_norm'],
        ]);

        $steps = $planner->plan($schema, null, '8.13.0');

        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING, ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX], array_map(static fn (array $step): string => $step['action'], $steps));
        $this->assertStringContainsString('bit vectors needs Elasticsearch 8.15', $steps[0]['description']);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, $planner->plan($schema, null, '8.15.0')[0]['action']);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, $planner->plan($schema, null)[0]['action']);
    }

    public function testVectorIndexNeedsElasticsearchEight(): void
    {
        $schema = $this->schema(['v' => [...self::VECTOR, 'index' => 'vector']]);

        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING, (new ElasticsearchMigrationPlanner())->plan($schema, null, '7.17.0')[0]['action']);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, (new ElasticsearchMigrationPlanner())->plan($schema, null, '8.19.0')[0]['action']);
    }

    public function testStringsAreMappedForFullTextAndExactLookupsByDefault(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            's' => ['type' => 'string', 'index' => 'fulltext'],
            't' => ['type' => 'string'],
        ]));

        $this->assertSame($mapping['t'], $mapping['s'], 'intents without a database do not narrow the Elasticsearch mapping');
        $this->assertSame('keyword', $mapping['t']['fields']['keyword']['type']);
    }

    public function testExplicitIntentsNarrowTheMapping(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            'a' => ['type' => 'string', 'index' => ['elasticsearch' => 'fulltext']],
            'b' => ['type' => 'string', 'index' => ['elasticsearch' => 'exact']],
            'c' => ['type' => 'string', 'index' => ['elasticsearch' => ['fulltext', 'exact']]],
            'd' => ['type' => 'string', 'index' => ['default' => 'exact', 'elasticsearch' => false]],
        ]));

        $this->assertSame(['type' => 'text'], $mapping['a']);
        $this->assertSame(['type' => 'keyword', 'ignore_above' => 256], $mapping['b']);
        $this->assertSame('text', $mapping['c']['type']);
        $this->assertSame('keyword', $mapping['c']['fields']['keyword']['type']);
        $this->assertSame('text', $mapping['d']['type']);
    }

    public function testExplicitIntentsDoNotAcceptDynamicMappings(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan(
            $this->schema(['b' => ['type' => 'string', 'index' => ['elasticsearch' => 'exact']]]),
            ['b' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]]
        );

        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_map(static fn (array $step): string => $step['action'], $steps));
    }

    public function testClosedObjectsAreMappedStrictly(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            'closed' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false],
            'empty' => ['type' => 'object', 'additionalProperties' => false],
            'open' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        ]));

        $this->assertSame(['properties' => ['a' => ['type' => 'long']], 'dynamic' => 'strict'], $mapping['closed']);
        $this->assertSame(['type' => 'object', 'dynamic' => 'strict'], $mapping['empty']);
        $this->assertSame(['properties' => ['a' => ['type' => 'long']]], $mapping['open']);
    }

    public function testDynamicStrictOfExistingObjectsIsUpdated(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['c' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false]]);

        $steps = $planner->plan($schema, ['c' => ['properties' => ['a' => ['type' => 'long']]]]);
        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING], array_column($steps, 'action'));
        $this->assertStringContainsString('"dynamic":"strict"', json_encode($steps[0]['statement']));
        $this->assertSame([], $planner->plan($schema, ['c' => ['dynamic' => 'strict', 'properties' => ['a' => ['type' => 'long']]]]));

        $open = $this->schema(['c' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]]]);
        $reopen = $planner->plan($open, ['c' => ['dynamic' => 'strict', 'properties' => ['a' => ['type' => 'long']]]]);
        $this->assertStringContainsString('"dynamic":"true"', json_encode($reopen[0]['statement']));
    }

    public function testTypedAdditionalPropertiesBecomeDynamicTemplates(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema([
            'labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'deep' => ['type' => 'object', 'properties' => ['inner' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]],
        ]);

        $templates = $planner->buildDynamicTemplates($schema);

        $this->assertSame([
            ['ember_labels' => ['path_match' => 'labels.*', 'mapping' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]]],
            ['ember_deep_inner' => ['path_match' => 'deep.inner.*', 'mapping' => ['type' => 'long']]],
        ], $templates);
        $create = $planner->plan($schema, null);
        $this->assertSame(ElasticsearchMigrationPlanner::ACTION_CREATE_INDEX, $create[0]['action']);
        $this->assertStringContainsString('"dynamic_templates":[{"ember_labels"', json_encode($create[0]['statement']));
    }

    public function testTemplatesAreOnlyUpdatedIfTheyDiffer(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['labels' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]);
        $existing = $planner->buildDynamicTemplates($schema);
        $foreign = ['other' => ['match' => 'x*', 'mapping' => ['type' => 'keyword']]];

        $this->assertSame([], $planner->plan($schema, [], null, [...$existing, $foreign]));
        $steps = $planner->plan($schema, [], null, [$foreign]);
        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING], array_column($steps, 'action'));
        $this->assertStringContainsString('"other"', json_encode($steps[0]['statement']), 'foreign templates are kept');
        $this->assertStringContainsString('"ember_labels"', json_encode($steps[0]['statement']));
        $removed = $planner->plan($this->schema(['labels' => ['type' => 'object']]), [], null, [...$existing, $foreign]);
        $this->assertSame([], array_filter($removed, static fn (array $step): bool => str_contains(json_encode($step['statement']), 'ember_labels')));
    }

    public function testElementIdsAreKeywords(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema(['ref' => ['type' => 'elementId']]));

        $this->assertSame(['type' => 'keyword'], $mapping['ref']);
    }

    public function testGeoTypesAreMappedAsGeoFields(): void
    {
        $mapping = (new ElasticsearchMigrationPlanner())->buildMapping($this->schema([
            'p' => ['type' => 'point'],
            'l' => ['type' => 'linestring'],
            'a' => ['type' => 'polygon'],
        ]));

        $this->assertSame(['type' => 'geo_point', 'ignore_malformed' => true], $mapping['p']);
        $this->assertSame(['type' => 'geo_shape', 'ignore_malformed' => true], $mapping['l']);
        $this->assertSame(['type' => 'geo_shape', 'ignore_malformed' => true], $mapping['a']);
    }

    public function testGeoFieldsWhichAreMappedAsObjectsConflict(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan($this->schema(['p' => ['type' => 'point']]), ['p' => ['properties' => ['type' => ['type' => 'text']]]]);

        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'));
    }

    public function testChangedVectorIndexSettingsAreIncompatible(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $current = ['type' => 'dense_vector', 'dims' => 3, 'element_type' => 'float', 'index' => true, 'similarity' => 'cosine'];

        foreach ([['similarity' => 'l2_norm'], ['index' => false]] as $change) {
            $steps = $planner->plan($this->schema(['v' => self::INDEXED_VECTOR]), ['v' => [...$current, ...$change]]);

            $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'), json_encode($change));
            $this->assertStringContainsString((string) array_key_first($change), $steps[0]['description']);
            $this->assertTrue($steps[0]['blocking']);
        }
        $this->assertSame([], $planner->plan($this->schema(['v' => self::INDEXED_VECTOR]), ['v' => ['type' => 'dense_vector', 'dims' => 3]]), 'defaults which Elasticsearch does not report are not compared');
    }

    public function testChangedRawMappingParametersAreIncompatible(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['t' => ['type' => 'string', 'elasticsearch' => ['type' => 'text', 'analyzer' => 'german', 'fields' => ['raw' => ['type' => 'keyword']]]]]);
        $same = ['type' => 'text', 'analyzer' => 'german', 'fields' => ['raw' => ['type' => 'keyword'], 'other' => ['type' => 'keyword']], 'norms' => false];

        $this->assertSame([], $planner->plan($schema, ['t' => $same]), 'keys which the schema does not set are not compared');
        foreach ([['analyzer' => 'english'], ['analyzer' => null], ['fields' => ['raw' => ['type' => 'text']]], ['fields' => []]] as $change) {
            $current = [...$same, ...$change];
            if (array_key_exists('analyzer', $change) && null === $change['analyzer']) {
                unset($current['analyzer']);
            }
            $steps = $planner->plan($schema, ['t' => $current]);

            $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'), json_encode($change));
        }
    }

    public function testMissingKeywordSubFieldOfExplicitFieldsIsIncompatible(): void
    {
        $planner = new ElasticsearchMigrationPlanner();
        $schema = $this->schema(['b' => ['type' => 'string', 'index' => ['elasticsearch' => ['exact', 'fulltext']]]]);

        $this->assertSame([], $planner->plan($schema, ['b' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]]));
        $steps = $planner->plan($schema, ['b' => ['type' => 'text']]);
        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'));
        $this->assertStringContainsString("sub field 'keyword'", $steps[0]['description']);
        $steps = $planner->plan($schema, ['b' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 100]]]]);
        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'));
    }

    public function testIncompatibleStepsComeWithTheBlockingFlag(): void
    {
        $steps = (new ElasticsearchMigrationPlanner())->plan($this->schema(['a' => ['type' => 'boolean'], 'new' => ['type' => 'integer']]), ['a' => ['type' => 'keyword']]);

        $this->assertSame([ElasticsearchMigrationPlanner::ACTION_UPDATE_MAPPING, ElasticsearchMigrationPlanner::ACTION_INCOMPATIBLE_MAPPING], array_column($steps, 'action'));
        $this->assertArrayNotHasKey('blocking', $steps[0]);
        $this->assertTrue($steps[1]['blocking']);
    }

    public function testSchemasWithinTheLimitsOfElasticsearchHaveNoViolations(): void
    {
        $this->assertSame([], (new ElasticsearchMigrationPlanner())->findLimitViolations($this->schema(['a' => ['type' => 'string'], 'b' => ['type' => 'integer']])));
    }

    public function testTooManyFieldsAreAViolation(): void
    {
        $properties = [];
        for ($i = 0; $i < 600; ++$i) {
            // a string is mapped as text with a keyword sub-field, two fields each
            $properties['p'.$i] = ['type' => 'string'];
        }

        $violations = (new ElasticsearchMigrationPlanner())->findLimitViolations($this->schema($properties));

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('needs 1200 fields', $violations[0]);
    }

    public function testTooDeepNestingIsAViolation(): void
    {
        $definition = ['type' => 'string'];
        for ($i = 0; $i < 20; ++$i) {
            $definition = ['type' => 'object', 'properties' => ['n' => $definition]];
        }

        $violations = (new ElasticsearchMigrationPlanner())->findLimitViolations($this->schema(['root' => $definition]));

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('nested 21 levels deep', $violations[0]);
    }
}
