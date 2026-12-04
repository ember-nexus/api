<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Schema;

use App\Type\Schema\PropertyRole;
use App\Type\Schema\SchemaPropertyType;
use App\Type\Schema\StorageBackend;
use App\Type\Schema\StorageLayout;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(StorageLayout::class)]
#[CoversClass(PropertyRole::class)]
class StorageLayoutTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            'count' => ['type' => 'integer'],
            'title' => ['type' => 'string'],
            'body' => ['type' => 'string'],
            'meta' => ['type' => 'object'],
            'embedding' => ['type' => 'vector', 'dimensions' => 3],
            'where' => ['type' => 'point'],
            'pinned' => ['type' => 'point', 'storage' => 'graph'],
            'secret' => ['type' => 'string', 'search' => false],
        ];
    }

    public function testNothingIsConfiguredByDefault(): void
    {
        $layout = new StorageLayout($this->definitions());

        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('count', 1)->storage);
        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('title', 'a')->storage);
        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('body', 'short')->storage, 'short text stays in the graph');
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('body', str_repeat('a', 1025))->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('meta', ['a' => 1])->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('embedding', [1, 2, 3])->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('where', [])->storage);
        $this->assertFalse($layout->getPlacement('count', 1)->configured);
    }

    public function testPropertiesWhichAreNotDefinedFollowTheValue(): void
    {
        $layout = new StorageLayout([], [], false);

        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('anything', 'x')->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('anything', ['a'])->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('anything', str_repeat('a', 2000))->storage);
        $this->assertFalse($layout->getPlacement('anything', 'x')->search, 'the settings of the type decide about the search');
        $this->assertNull($layout->getDefinition('anything'));
    }

    public function testRolesApplyToPropertiesWhichAreNotDefined(): void
    {
        $layout = new StorageLayout([], ['scalar' => 'document']);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('anything', 'x')->storage);
        $this->assertFalse($layout->getPlacement('anything', 'x')->configured, 'nothing fails loudly for undefined properties');

        $layout = new StorageLayout([], ['scalar' => 'graph', 'structured' => 'graph']);
        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('anything', str_repeat('a', 2000))->storage, 'a configured role keeps long strings');
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('anything', ['a'])->storage, 'the graph can not store structured values');
    }

    public function testRolesMoveDefinedProperties(): void
    {
        $layout = new StorageLayout($this->definitions(), ['scalar' => 'document', 'vector' => 'graph']);

        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('count', 1)->storage);
        $this->assertTrue($layout->getPlacement('count', 1)->configured);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('title', str_repeat('a', 2000))->storage);
        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('embedding', [1, 2, 3])->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('meta', [])->storage, 'roles without a setting keep their default');
    }

    public function testStorageOfAPropertyWinsOverTheRoles(): void
    {
        $layout = new StorageLayout($this->definitions(), ['geo' => 'document']);

        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('pinned', [])->storage);
        $this->assertSame(StorageBackend::MONGODB, $layout->getPlacement('where', [])->storage);
    }

    public function testConfiguredStorageIgnoresTheLengthOfStrings(): void
    {
        $layout = new StorageLayout(['title' => ['type' => 'string', 'storage' => 'graph']]);

        $this->assertSame(StorageBackend::NEO4J, $layout->getPlacement('title', str_repeat('a', 5000))->storage);
    }

    public function testSearchCanBeDisabledForPropertiesAndForTheType(): void
    {
        $this->assertFalse((new StorageLayout($this->definitions()))->getPlacement('secret', 'x')->search);
        $this->assertTrue((new StorageLayout($this->definitions()))->getPlacement('title', 'x')->search);
        $closed = new StorageLayout(['open' => ['type' => 'string', 'search' => true], 'closed' => ['type' => 'string']], [], false);
        $this->assertTrue($closed->getPlacement('open', 'x')->search);
        $this->assertFalse($closed->getPlacement('closed', 'x')->search);
    }

    /**
     * @return iterable<string, array{PropertyRole, StorageBackend, bool}>
     */
    public static function supportProvider(): iterable
    {
        yield 'scalar neo4j' => [PropertyRole::SCALAR, StorageBackend::NEO4J, true];
        yield 'vector neo4j' => [PropertyRole::VECTOR, StorageBackend::NEO4J, true];
        yield 'geo neo4j, only points can be placed in neo4j per property' => [PropertyRole::GEO, StorageBackend::NEO4J, false];
        yield 'geo mongodb' => [PropertyRole::GEO, StorageBackend::MONGODB, true];
        yield 'structured neo4j' => [PropertyRole::STRUCTURED, StorageBackend::NEO4J, false];

        yield 'structured mongodb' => [PropertyRole::STRUCTURED, StorageBackend::MONGODB, true];
    }

    #[DataProvider('supportProvider')]
    public function testRolesKnowWhichDatabasesCanStoreThem(PropertyRole $role, StorageBackend $backend, bool $expected): void
    {
        $this->assertSame($expected, $role->isSupportedBy($backend));
    }

    public function testRolesOfTypes(): void
    {
        $this->assertSame(PropertyRole::SCALAR, PropertyRole::fromPropertyType(SchemaPropertyType::DATETIME));
        $this->assertSame(PropertyRole::SCALAR, PropertyRole::fromPropertyType(SchemaPropertyType::ELEMENT_ID));
        $this->assertSame(PropertyRole::STRUCTURED, PropertyRole::fromPropertyType(SchemaPropertyType::LIST));
        $this->assertSame(PropertyRole::GEO, PropertyRole::fromPropertyType(SchemaPropertyType::POLYGON));
        $this->assertSame(PropertyRole::VECTOR, PropertyRole::fromPropertyType(SchemaPropertyType::VECTOR));
        $this->assertSame(PropertyRole::GEO, PropertyRole::fromPropertyType(SchemaPropertyType::MULTIPOLYGON));
    }

    public function testTypesKnowWhichDatabasesCanStoreThem(): void
    {
        foreach (SchemaPropertyType::cases() as $type) {
            $this->assertTrue($type->isStorableIn(StorageBackend::MONGODB), $type->value);
        }
        $this->assertTrue(SchemaPropertyType::POINT->isStorableIn(StorageBackend::NEO4J));
        $this->assertTrue(SchemaPropertyType::VECTOR->isStorableIn(StorageBackend::NEO4J));
        $this->assertTrue(SchemaPropertyType::STRING->isStorableIn(StorageBackend::NEO4J));
        foreach ([SchemaPropertyType::OBJECT, SchemaPropertyType::LIST, SchemaPropertyType::LINESTRING, SchemaPropertyType::POLYGON, SchemaPropertyType::MULTIPOINT, SchemaPropertyType::MULTILINESTRING, SchemaPropertyType::MULTIPOLYGON] as $type) {
            $this->assertFalse($type->isStorableIn(StorageBackend::NEO4J), $type->value);
        }
    }
}
