<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\Neo4jMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaIndexIntent;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(Neo4jMigrationPlanner::class)]
class Neo4jMigrationPlannerTest extends TestCase
{
    private function indexName(string $property, SchemaIndexIntent $intent, string $type = 'Book'): string
    {
        return (new Neo4jMigrationPlanner())->getIndexName($this->schema([], name: $type), $property, $intent);
    }

    private function schema(array $properties, ElementKind $kind = ElementKind::NODE, string $name = 'Book'): SchemaDefinition
    {
        return new SchemaDefinition($kind, $name, SchemaMode::PARTIAL, $properties);
    }

    public function testIndexableTypesGetIndices(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([
            'a' => ['type' => 'string', 'index' => 'exact'],
            'b' => ['type' => 'integer', 'index' => 'exact'],
            'c' => ['type' => 'number', 'index' => 'exact'],
            'd' => ['type' => 'boolean', 'index' => 'exact'],
            'e' => ['type' => 'datetime', 'index' => 'exact'],
            'f' => ['type' => 'string', 'index' => 'fulltext'],
            'g' => ['type' => 'string'],
            'h' => ['type' => 'object'],
            'i' => ['type' => 'list'],
        ]), []);

        $this->assertSame(
            ['a_exact', 'b_exact', 'c_exact', 'd_exact', 'e_exact', 'f_fulltext'],
            array_map(static fn (array $step): string => preg_replace('/^ens_book_|_[0-9a-f]{8}$/', '', $step['name']), $steps)
        );
        $this->assertSame(sprintf('CREATE RANGE INDEX `%s` IF NOT EXISTS FOR (e:`Book`) ON (e.`a`)', $steps[0]['name']), $steps[0]['statement']);
        $this->assertSame(sprintf('CREATE FULLTEXT INDEX `%s` IF NOT EXISTS FOR (e:`Book`) ON EACH [e.`f`]', $steps[5]['name']), $steps[5]['statement']);
        $this->assertSame(Neo4jMigrationPlanner::ACTION_CREATE_INDEX, $steps[0]['action']);
    }

    public function testRelationIndices(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema(['weight' => ['type' => 'number', 'index' => 'exact']], ElementKind::RELATION, 'LIKES'), []);

        $this->assertMatchesRegularExpression('/^CREATE RANGE INDEX `ens_likes_weight_exact_[0-9a-f]{8}` IF NOT EXISTS FOR \(\)-\[e:`LIKES`\]-\(\) ON \(e\.`weight`\)$/', $steps[0]['statement']);
    }

    public function testExistingIndicesAreNotCreatedAgain(): void
    {
        $planner = new Neo4jMigrationPlanner();

        $steps = $planner->plan($this->schema(['a' => ['type' => 'string', 'index' => 'exact']]), [['name' => $this->indexName('a', SchemaIndexIntent::EXACT), 'labelsOrTypes' => ['Book']]]);

        $this->assertSame([], $steps);
    }

    public function testIndexOfAnotherTypeIsReplaced(): void
    {
        $planner = new Neo4jMigrationPlanner();

        $steps = $planner->plan(
            $this->schema(['a' => ['type' => 'integer', 'index' => 'exact']]),
            [['name' => $this->indexName('a', SchemaIndexIntent::EXACT), 'labelsOrTypes' => ['Book'], 'type' => 'TEXT']]
        );

        $this->assertCount(2, $steps);
        $this->assertSame(Neo4jMigrationPlanner::ACTION_DROP_INDEX, $steps[0]['action']);
        $this->assertSame(Neo4jMigrationPlanner::ACTION_CREATE_INDEX, $steps[1]['action']);
        $this->assertStringContainsString('CREATE RANGE INDEX', $steps[1]['statement']);
    }

    public function testIndexOfTheRightTypeIsKept(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan(
            $this->schema(['a' => ['type' => 'string', 'index' => 'fulltext']]),
            [['name' => $this->indexName('a', SchemaIndexIntent::FULLTEXT), 'labelsOrTypes' => ['Book'], 'type' => 'FULLTEXT']]
        );

        $this->assertSame([], $steps);
    }

    public function testTextIndexOfEarlierVersionsIsReplacedWithAFullTextIndex(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan(
            $this->schema(['a' => ['type' => 'string', 'index' => 'fulltext']]),
            [['name' => $this->indexName('a', SchemaIndexIntent::FULLTEXT), 'labelsOrTypes' => ['Book'], 'type' => 'TEXT']]
        );

        $this->assertSame([Neo4jMigrationPlanner::ACTION_DROP_INDEX, Neo4jMigrationPlanner::ACTION_CREATE_INDEX], array_column($steps, 'action'));
        $this->assertStringContainsString('CREATE FULLTEXT INDEX', $steps[1]['statement']);
    }

    public function testIndicesOfRemovedPropertiesAreDropped(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([]), [['name' => 'ens_book_old_exact_00000000', 'labelsOrTypes' => ['Book']]]);

        $this->assertSame(Neo4jMigrationPlanner::ACTION_DROP_INDEX, $steps[0]['action']);
        $this->assertSame('DROP INDEX `ens_book_old_exact_00000000` IF EXISTS', $steps[0]['statement']);
    }

    public function testForeignIndicesAreNeverTouched(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([]), [
            ['name' => 'node_id_Book', 'labelsOrTypes' => ['Book']],
            ['name' => 'ens_other_x_exact_00000000', 'labelsOrTypes' => ['Other']],
            ['name' => 'ens_book_x_exact_00000000', 'labelsOrTypes' => ['Book', 'Other']],
        ]);

        $this->assertSame([], $steps);
    }

    public function testIdentifiersAreEscaped(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema(['a-b' => ['type' => 'string', 'index' => 'exact']], name: 'Bo`ok'), []);

        $this->assertMatchesRegularExpression('/^ens_bo_ok_a_b_exact_[0-9a-f]{8}$/', $steps[0]['name']);
        $this->assertStringContainsString('(e:`Bo``ok`)', $steps[0]['statement']);
        $this->assertStringContainsString('e.`a-b`', $steps[0]['statement']);
    }

    public function testFailedIndicesAreDroppedAndCreatedAgain(): void
    {
        $planner = new Neo4jMigrationPlanner();
        $schema = $this->schema(['a' => ['type' => 'string', 'index' => 'exact']]);
        $name = $this->indexName('a', SchemaIndexIntent::EXACT);

        $steps = $planner->plan($schema, [['name' => $name, 'labelsOrTypes' => ['Book'], 'type' => 'RANGE', 'state' => 'FAILED', 'properties' => ['a']]]);

        $this->assertSame(['drop-index', 'create-index'], array_column($steps, 'action'));
        $this->assertSame([$name, $name], array_column($steps, 'name'));
        $this->assertStringContainsString('FAILED', $steps[0]['description']);
        $this->assertSame([], $planner->plan($schema, [['name' => $name, 'labelsOrTypes' => ['Book'], 'type' => 'RANGE', 'state' => 'ONLINE', 'properties' => ['a']]]), 'populating indices are waited for');
        $this->assertSame([], $planner->plan($schema, [['name' => $name, 'labelsOrTypes' => ['Book'], 'type' => 'RANGE', 'state' => 'POPULATING', 'properties' => ['a']]]));
    }

    public function testFailedIndicesWhichAreNotNeededAreDroppedOnce(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([]), [['name' => 'ens_book_old_exact_00000000', 'labelsOrTypes' => ['Book'], 'type' => 'RANGE', 'state' => 'FAILED']]);

        $this->assertSame(['drop-index'], array_column($steps, 'action'));
    }

    public function testNamesDoNotCollide(): void
    {
        $planner = new Neo4jMigrationPlanner();
        $names = [
            $planner->getIndexName($this->schema([], name: 'Book'), 'a-b', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Book'), 'a_b', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Foo_bar'), 'x', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Foo'), 'bar_x', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Foo_bar'), 'x', SchemaIndexIntent::FULLTEXT),
            $planner->getRawIndexName($this->schema([], name: 'Book'), 'a_b'),
            $planner->getCompositeIndexName($this->schema([], name: 'Book'), 'a_b'),
            $planner->getIndexName($this->schema([], name: str_repeat('x', 50).'1'), 'a', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: str_repeat('x', 50).'2'), 'a', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Book'), str_repeat('p', 50).'1', SchemaIndexIntent::EXACT),
            $planner->getIndexName($this->schema([], name: 'Book'), str_repeat('p', 50).'2', SchemaIndexIntent::EXACT),
        ];

        $this->assertCount(count($names), array_unique($names));
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^ens_[a-z0-9_]{1,32}_[a-z0-9_]{1,32}_[a-z]+_[0-9a-f]{8}$/', $name);
            $this->assertLessThanOrEqual(4 + 32 + 1 + 32 + 1 + 9 + 1 + 8, strlen($name));
        }
    }

    public function testIndexWhichTheVersionDoesNotProvideFailsTheMigration(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([
            'a' => ['type' => 'string', 'index' => 'fulltext'],
        ]), [], '4.4.30');

        $this->assertSame([Neo4jMigrationPlanner::ACTION_UNSUPPORTED_INDEX], array_map(static fn (array $step): string => $step['action'], $steps));
        $this->assertTrue($steps[0]['blocking']);
        $this->assertStringContainsString("intent 'fulltext'", $steps[0]['description']);
        $this->assertStringContainsString("'a'", $steps[0]['description']);
    }

    public function testPropertiesCanHaveSeveralIndices(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema(['a' => ['type' => 'string', 'index' => ['exact', 'fulltext']]]), []);

        $this->assertSame([$this->indexName('a', SchemaIndexIntent::EXACT), $this->indexName('a', SchemaIndexIntent::FULLTEXT)], array_map(static fn (array $step): string => $step['name'], $steps));
        $this->assertStringContainsString('CREATE RANGE INDEX', $steps[0]['statement']);
        $this->assertStringContainsString('CREATE FULLTEXT INDEX', $steps[1]['statement']);
    }

    public function testElasticsearchIntentsDoNotCreateNeo4jIndices(): void
    {
        $this->assertSame([], (new Neo4jMigrationPlanner())->plan($this->schema(['a' => ['type' => 'string', 'index' => ['elasticsearch' => ['exact', 'fulltext']]]]), []));
    }

    public function testPropertiesWithoutIndexSettingAreNotIndexed(): void
    {
        $this->assertSame([], (new Neo4jMigrationPlanner())->plan($this->schema(['a' => ['type' => 'string'], 'b' => ['type' => 'string']]), []));
    }

    public function testIndexSettingPerDatabase(): void
    {
        $planner = new Neo4jMigrationPlanner();

        $this->assertSame([], $planner->plan($this->schema(['a' => ['type' => 'string', 'index' => ['default' => 'exact', 'neo4j' => false]]]), []));
        $this->assertCount(1, $planner->plan($this->schema(['a' => ['type' => 'string', 'index' => ['elasticsearch' => 'exact', 'neo4j' => 'exact']]]), []));
        $this->assertCount(1, $planner->plan($this->schema(['a' => ['type' => 'string', 'index' => ['default' => 'exact']]]), []));
    }

    public function testAutoSchemasHaveNoIndices(): void
    {
        $this->assertSame([], (new Neo4jMigrationPlanner())->plan(new SchemaDefinition(ElementKind::NODE, 'Book'), []));
    }

    public function testRawIndicesOfPropertiesAndCompositeIndicesAreCreated(): void
    {
        $schema = new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, [
            'title' => ['type' => 'string', 'neo4j' => ['type' => 'text', 'options' => ['indexProvider' => 'text-2.0']]],
            'year' => ['type' => 'integer'],
            'where' => ['type' => 'point', 'storage' => 'graph', 'neo4j' => ['type' => 'point', 'options' => ['indexConfig' => ['spatial.wgs-84.min' => [-180.0, -90.0], 'spatial.wgs-84.max' => [180.0, 90.0]]]]],
        ], indices: ['neo4j' => [
            ['name' => 'byYearAndTitle', 'type' => 'range', 'properties' => ['year', 'title']],
            ['name' => 'search', 'type' => 'fulltext', 'properties' => ['title'], 'options' => ['indexConfig' => ['fulltext.analyzer' => "o'brien"]]],
        ]]);

        $steps = (new Neo4jMigrationPlanner())->plan($schema, []);

        $names = array_column($steps, 'name');
        $this->assertMatchesRegularExpression('/^ens_book_title_raw_[0-9a-f]{8}$/', $names[0]);
        $this->assertMatchesRegularExpression('/^ens_book_where_raw_[0-9a-f]{8}$/', $names[1]);
        $this->assertMatchesRegularExpression('/^ens_book_byyearandtitle_composite_[0-9a-f]{8}$/', $names[2]);
        $this->assertMatchesRegularExpression('/^ens_book_search_composite_[0-9a-f]{8}$/', $names[3]);
        $this->assertSame('CREATE TEXT INDEX `'.$names[0].'` IF NOT EXISTS FOR (e:`Book`) ON (e.`title`) OPTIONS {`indexProvider`: \'text-2.0\'}', $steps[0]['statement']);
        $this->assertSame('CREATE POINT INDEX `'.$names[1].'` IF NOT EXISTS FOR (e:`Book`) ON (e.`where`) OPTIONS {`indexConfig`: {`spatial.wgs-84.min`: [-180, -90], `spatial.wgs-84.max`: [180, 90]}}', $steps[1]['statement']);
        $this->assertSame('CREATE RANGE INDEX `'.$names[2].'` IF NOT EXISTS FOR (e:`Book`) ON (e.`year`, e.`title`)', $steps[2]['statement']);
        $this->assertSame('CREATE FULLTEXT INDEX `'.$names[3]."` IF NOT EXISTS FOR (e:`Book`) ON EACH [e.`title`] OPTIONS {`indexConfig`: {`fulltext.analyzer`: 'o\\'brien'}}", $steps[3]['statement']);
    }

    public function testOnlyPropertiesWhichAreStoredInNeo4jAreIndexedInNeo4j(): void
    {
        $steps = (new Neo4jMigrationPlanner())->plan($this->schema([
            'a' => ['type' => 'string', 'index' => 'exact'],
            'b' => ['type' => 'string', 'storage' => 'document', 'index' => 'exact'],
            'c' => ['type' => 'object', 'properties' => ['d' => ['type' => 'string', 'index' => 'exact']]],
            'spot' => ['type' => 'point', 'storage' => 'graph', 'index' => 'geo'],
            'where' => ['type' => 'point', 'index' => 'geo'],
        ]), []);

        $this->assertSame([$this->indexName('a', SchemaIndexIntent::EXACT), $this->indexName('spot', SchemaIndexIntent::GEO)], array_column($steps, 'name'));
        $this->assertStringStartsWith('CREATE POINT INDEX `'.$steps[1]['name'].'`', $steps[1]['statement']);
    }

    public function testChangedOptionsRenameTheIndex(): void
    {
        $schema = fn (array $options): SchemaDefinition => new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, ['title' => ['type' => 'string', 'neo4j' => ['type' => 'text', 'options' => $options]]]);
        $planner = new Neo4jMigrationPlanner();
        $existing = $planner->plan($schema(['indexConfig' => ['a' => 1, 'b' => 2]]), [])[0]['name'];

        $this->assertSame([], $planner->plan($schema(['indexConfig' => ['b' => 2, 'a' => 1]]), [['name' => $existing, 'labelsOrTypes' => ['Book'], 'type' => 'TEXT', 'properties' => ['title']]]), 'the order of the keys does not matter');
        $steps = $planner->plan($schema(['indexConfig' => ['a' => 1, 'b' => 3]]), [['name' => $existing, 'labelsOrTypes' => ['Book'], 'type' => 'TEXT', 'properties' => ['title']]]);
        $this->assertSame(['drop-index', 'create-index'], array_column($steps, 'action'));
        $this->assertSame($existing, $steps[0]['name']);
        $this->assertNotSame($existing, $steps[1]['name']);
    }

    public function testCompositeIndicesOfRelationsWithOtherPropertiesAreRecreated(): void
    {
        $schema = new SchemaDefinition(ElementKind::RELATION, 'LIKES', SchemaMode::PARTIAL, ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']], indices: ['neo4j' => [['name' => 'pair', 'type' => 'range', 'properties' => ['a', 'b']]]]);
        $planner = new Neo4jMigrationPlanner();

        $name = $planner->getCompositeIndexName($schema, 'pair');
        $this->assertSame([], $planner->plan($schema, [['name' => $name, 'labelsOrTypes' => ['LIKES'], 'type' => 'RANGE', 'properties' => ['a', 'b']]]));
        $steps = $planner->plan($schema, [['name' => $name, 'labelsOrTypes' => ['LIKES'], 'type' => 'RANGE', 'properties' => ['b', 'a']]]);
        $this->assertSame(['drop-index', 'create-index'], array_column($steps, 'action'));
        $this->assertStringContainsString('FOR ()-[e:`LIKES`]-() ON (e.`a`, e.`b`)', $steps[1]['statement']);
    }
}
