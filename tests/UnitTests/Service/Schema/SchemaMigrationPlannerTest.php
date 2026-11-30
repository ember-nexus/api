<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Service\Schema\SchemaMigrationPlanner;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaMigrationPlanner::class)]
class SchemaMigrationPlannerTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $properties
     */
    private function schema(array $properties, ElementKind $kind = ElementKind::NODE, string $name = 'Book'): SchemaDefinition
    {
        return new SchemaDefinition($kind, $name, SchemaMode::PARTIAL, $properties);
    }

    public function testIndexableTypesGetIndices(): void
    {
        $steps = (new SchemaMigrationPlanner())->plan($this->schema([
            'a' => ['type' => 'keyword'],
            'b' => ['type' => 'integer'],
            'c' => ['type' => 'number'],
            'd' => ['type' => 'boolean'],
            'e' => ['type' => 'datetime'],
            'f' => ['type' => 'string'],
            'g' => ['type' => 'text'],
            'h' => ['type' => 'object'],
            'i' => ['type' => 'list'],
        ]), []);

        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_map(static fn (array $step): string => substr($step['name'], strlen('ember_schema_Book_')), $steps));
        $this->assertSame('CREATE RANGE INDEX `ember_schema_Book_a` IF NOT EXISTS FOR (e:`Book`) ON (e.`a`)', $steps[0]['statement']);
        $this->assertSame('CREATE TEXT INDEX `ember_schema_Book_f` IF NOT EXISTS FOR (e:`Book`) ON (e.`f`)', $steps[5]['statement']);
        $this->assertSame(SchemaMigrationPlanner::ACTION_CREATE_INDEX, $steps[0]['action']);
    }

    public function testRelationIndices(): void
    {
        $steps = (new SchemaMigrationPlanner())->plan($this->schema(['weight' => ['type' => 'number']], ElementKind::RELATION, 'LIKES'), []);

        $this->assertSame('CREATE RANGE INDEX `ember_schema_LIKES_weight` IF NOT EXISTS FOR ()-[e:`LIKES`]-() ON (e.`weight`)', $steps[0]['statement']);
    }

    public function testExistingIndicesAreNotCreatedAgain(): void
    {
        $planner = new SchemaMigrationPlanner();

        $steps = $planner->plan($this->schema(['a' => ['type' => 'keyword']]), [['name' => 'ember_schema_Book_a', 'labelsOrTypes' => ['Book']]]);

        $this->assertSame([], $steps);
    }

    public function testIndicesOfRemovedPropertiesAreDropped(): void
    {
        $steps = (new SchemaMigrationPlanner())->plan($this->schema([]), [['name' => 'ember_schema_Book_old', 'labelsOrTypes' => ['Book']]]);

        $this->assertSame(SchemaMigrationPlanner::ACTION_DROP_INDEX, $steps[0]['action']);
        $this->assertSame('DROP INDEX `ember_schema_Book_old` IF EXISTS', $steps[0]['statement']);
    }

    public function testForeignIndicesAreNeverTouched(): void
    {
        $steps = (new SchemaMigrationPlanner())->plan($this->schema([]), [
            ['name' => 'node_id_Book', 'labelsOrTypes' => ['Book']],
            ['name' => 'ember_schema_Other_x', 'labelsOrTypes' => ['Other']],
            ['name' => 'ember_schema_Book_x', 'labelsOrTypes' => ['Book', 'Other']],
        ]);

        $this->assertSame([], $steps);
    }

    public function testIdentifiersAreEscaped(): void
    {
        $steps = (new SchemaMigrationPlanner())->plan($this->schema(['a-b' => ['type' => 'keyword']], name: 'Bo`ok'), []);

        $this->assertSame('ember_schema_Bo_ok_a_b', $steps[0]['name']);
        $this->assertStringContainsString('(e:`Bo``ok`)', $steps[0]['statement']);
        $this->assertStringContainsString('e.`a-b`', $steps[0]['statement']);
    }

    public function testAutoSchemasHaveNoIndices(): void
    {
        $this->assertSame([], (new SchemaMigrationPlanner())->plan(new SchemaDefinition(ElementKind::NODE, 'Book'), []));
    }
}
