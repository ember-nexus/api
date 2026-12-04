<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Schema;

use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use App\Type\Uuid;
use InvalidArgumentException;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(SchemaDefinition::class)]
#[CoversClass(SchemaMode::class)]
class SchemaDefinitionTest extends TestCase
{
    private const string ID = '02IiNr0G8viOVKjLw41bTmqWXhQO5wSOGT8mk';

    private function create(): SchemaDefinition
    {
        return new SchemaDefinition(
            ElementKind::NODE,
            'Book',
            SchemaMode::PARTIAL,
            ['title' => ['type' => 'string', 'required' => true]],
            ['maxSize' => 10],
            3,
            false,
            Uuid::fromString(self::ID),
        );
    }

    public function testGetters(): void
    {
        $definition = $this->create();

        $this->assertSame(ElementKind::NODE, $definition->getKind());
        $this->assertSame('Book', $definition->getName());
        $this->assertSame(SchemaMode::PARTIAL, $definition->getMode());
        $this->assertSame(['maxSize' => 10], $definition->getFiles());
        $this->assertSame(3, $definition->getVersion());
        $this->assertFalse($definition->isBuiltIn());
        $this->assertSame(self::ID, $definition->getId()?->toString());
        $this->assertSame(
            ['mode' => 'partial', 'properties' => ['title' => ['type' => 'string', 'required' => true]], 'files' => ['maxSize' => 10], 'rules' => [], 'placement' => null],
            $definition->getDefinitionAsArray()
        );
    }

    public function testWithersDoNotChangeTheOriginal(): void
    {
        $definition = new SchemaDefinition(ElementKind::NODE, 'Book');
        $changed = $definition->withVersion(5)->withId(Uuid::fromString(self::ID))->withDefinition(SchemaMode::STRICT, ['a' => ['type' => 'string']], null);

        $this->assertSame(1, $definition->getVersion());
        $this->assertNull($definition->getId());
        $this->assertSame(SchemaMode::AUTO, $definition->getMode());
        $this->assertSame(5, $changed->getVersion());
        $this->assertSame(self::ID, $changed->getId()?->toString());
        $this->assertSame(SchemaMode::STRICT, $changed->getMode());
    }

    public function testNodeRoundTrip(): void
    {
        $node = $this->create()->toNodeElement();

        $this->assertSame('Schema', $node->getLabel());
        $this->assertSame(self::ID, $node->getId()?->toString());
        $this->assertSame('Book', $node->getProperty('name'));
        $this->assertSame('node', $node->getProperty('kind'));
        $this->assertEquals($this->create(), SchemaDefinition::fromNodeElement($node));
    }

    public function testNodeWithoutOptionalPropertiesIsRead(): void
    {
        $node = (new NodeElement())->setLabel('Schema')->setId(Uuid::fromString(self::ID));
        $node->addProperties(['name' => 'OWNS', 'kind' => 'relation', 'mode' => 'auto']);

        $definition = SchemaDefinition::fromNodeElement($node);

        $this->assertSame(ElementKind::RELATION, $definition->getKind());
        $this->assertSame([], $definition->getProperties());
        $this->assertNull($definition->getFiles());
        $this->assertSame(1, $definition->getVersion());
        $this->assertFalse($definition->isBuiltIn());
    }

    public function testDocumentsOfTheDatabaseAreReadAsPlainArrays(): void
    {
        $node = (new NodeElement())->setLabel('Schema');
        $node->addProperties([
            'name' => 'Book',
            'kind' => 'node',
            'mode' => 'partial',
            'properties' => new BSONDocument(['tags' => new BSONDocument(['type' => 'list', 'items' => (object) ['type' => 'string']])]),
            'files' => new BSONDocument(['mimeTypes' => new BSONArray(['image/*'])]),
        ]);

        $definition = SchemaDefinition::fromNodeElement($node);

        $this->assertSame(['tags' => ['type' => 'list', 'items' => ['type' => 'string']]], $definition->getProperties());
        $this->assertSame(['mimeTypes' => ['image/*']], $definition->getFiles());
    }

    public function testEmptyFilesAreNull(): void
    {
        $node = (new NodeElement())->setLabel('Schema');
        $node->addProperties(['name' => 'Book', 'kind' => 'node', 'mode' => 'auto', 'files' => []]);

        $this->assertNull(SchemaDefinition::fromNodeElement($node)->getFiles());
    }

    public function testInvalidNodeIsRejected(): void
    {
        $node = (new NodeElement())->setLabel('Schema');
        $node->addProperties(['name' => 'Book', 'kind' => 'nonsense', 'mode' => 'auto']);

        $this->expectException(InvalidArgumentException::class);
        SchemaDefinition::fromNodeElement($node);
    }

    public function testCacheRoundTrip(): void
    {
        $definition = $this->create();

        $this->assertEquals($definition, SchemaDefinition::fromCacheArray(json_decode((string) json_encode($definition->toCacheArray()), true)));

        $withIndices = $definition->withDefinition(SchemaMode::PARTIAL, ['a' => ['type' => 'integer']], null, [], ['search' => false], ['neo4j' => [['name' => 'x', 'type' => 'range', 'properties' => ['a']]]]);
        $this->assertEquals($withIndices, SchemaDefinition::fromCacheArray(json_decode((string) json_encode($withIndices->toCacheArray()), true)));
    }

    public function testCacheWithoutOptionalValues(): void
    {
        $definition = SchemaDefinition::fromCacheArray(['name' => 'Book', 'kind' => 'node', 'mode' => 'auto', 'files' => []]);

        $this->assertNull($definition->getFiles());
        $this->assertNull($definition->getId());
        $this->assertSame(1, $definition->getVersion());
    }

    public function testInvalidCacheIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SchemaDefinition::fromCacheArray(['name' => 'Book', 'kind' => 'node']);
    }

    public function testModeStrictness(): void
    {
        $this->assertLessThan(SchemaMode::PARTIAL->getStrictness(), SchemaMode::AUTO->getStrictness());
        $this->assertLessThan(SchemaMode::STRICT->getStrictness(), SchemaMode::PARTIAL->getStrictness());
    }

    public function testEmptyMapsOfTheNodeAreObjects(): void
    {
        $definition = (new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::AUTO, []))
            ->withDefinition(SchemaMode::STRICT, [], null);
        $this->assertSame('{}', json_encode($definition->toNodeProperties()['properties']));
        $this->assertSame('{}', json_encode($definition->toCacheArray()['properties']));

        $nested = $definition->withDefinition(SchemaMode::STRICT, [
            'meta' => ['type' => 'object', 'properties' => [], 'additionalProperties' => []],
            'list' => ['type' => 'list', 'items' => ['type' => 'object', 'properties' => []]],
            'plain' => ['type' => 'string'],
        ], null);
        $this->assertSame(
            '{"meta":{"type":"object","properties":{},"additionalProperties":{}},"list":{"type":"list","items":{"type":"object","properties":{}}},"plain":{"type":"string"}}',
            json_encode($nested->toNodeProperties()['properties'])
        );
        // the definition itself and what is read back are plain arrays
        $this->assertSame([], $definition->getProperties());
        $this->assertSame([], SchemaDefinition::fromNodeElement($definition->withId(Uuid::generate())->toNodeElement())->getProperties());
        $this->assertSame([], SchemaDefinition::fromCacheArray($definition->toCacheArray())->getProperties());
    }
}
