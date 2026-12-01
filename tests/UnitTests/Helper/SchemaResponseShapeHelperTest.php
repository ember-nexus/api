<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\SchemaResponseShapeHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use stdClass;

#[Small]
#[CoversClass(SchemaResponseShapeHelper::class)]
class SchemaResponseShapeHelperTest extends TestCase
{
    public function testSchemasHaveEveryKeyInAFixedOrder(): void
    {
        $shaped = SchemaResponseShapeHelper::shape('Schema', [
            'properties' => ['title' => ['type' => 'string', 'index' => 'exact']],
            'mode' => 'partial',
            'version' => 2,
            'name' => 'Book',
            'builtIn' => false,
            'kind' => 'node',
            'createdAt' => 'x',
        ]);

        $this->assertSame(['name', 'kind', 'builtIn', 'version', 'mode', 'properties', 'files', 'rules', 'placement', 'indices', 'createdAt'], array_keys($shaped));
        $this->assertNull($shaped['files']);
        $this->assertSame([], $shaped['rules']);
        $this->assertSame(['exact'], $shaped['properties']['title']['index']);
    }

    public function testEmptyPropertiesAreAnObject(): void
    {
        $shaped = SchemaResponseShapeHelper::shape('Schema', ['name' => 'Book', 'mode' => 'auto']);

        $this->assertEquals(new stdClass(), $shaped['properties']);
    }

    public function testIndicesAreAlwaysLists(): void
    {
        $definition = SchemaResponseShapeHelper::canonicalDefinition(['mode' => 'partial', 'properties' => [
            'a' => ['type' => 'string', 'index' => ['exact', 'fulltext']],
            'b' => ['type' => 'string', 'index' => ['default' => 'exact', 'neo4j' => false, 'elasticsearch' => ['fulltext']]],
            'c' => ['type' => 'object', 'properties' => ['d' => ['type' => 'string', 'index' => 'exact']]],
            'e' => ['type' => 'list', 'items' => ['type' => 'string', 'index' => 'exact']],
        ]]);
        $properties = $definition['properties'];
        $this->assertIsArray($properties);

        $this->assertSame(['exact', 'fulltext'], $properties['a']['index']);
        $this->assertSame(['default' => ['exact'], 'neo4j' => false, 'elasticsearch' => ['fulltext']], $properties['b']['index']);
        $this->assertSame(['exact'], $properties['c']['properties']['d']['index']);
        $this->assertSame(['exact'], $properties['e']['items']['index']);
    }

    public function testTheFirstRevisionHasBeforeNull(): void
    {
        $shaped = SchemaResponseShapeHelper::shape('SchemaRevision', ['changes' => ['mode'], 'schemaName' => 'Book', '_after' => ['mode' => 'auto'], 'schemaVersion' => 1, 'kind' => 'node', 'action' => 'update']);

        $this->assertSame(['schemaName', 'kind', 'schemaVersion', 'action', 'changes', '_before', '_after'], array_keys($shaped));
        $this->assertNull($shaped['_before']);
        $this->assertSame('auto', $shaped['_after']['mode']);
        $this->assertNull($shaped['_after']['files']);
    }

    public function testTheReducedViewOfRevisionsGetsNoDefinitions(): void
    {
        $shaped = SchemaResponseShapeHelper::shape('SchemaRevision', ['schemaName' => 'Book', 'schemaVersion' => 1]);

        $this->assertArrayNotHasKey('_before', $shaped);
        $this->assertArrayNotHasKey('_after', $shaped);
    }

    public function testOtherTypesAreNotChanged(): void
    {
        $this->assertSame(['b' => 1, 'a' => 2], SchemaResponseShapeHelper::shape('Data', ['b' => 1, 'a' => 2]));
    }
}
