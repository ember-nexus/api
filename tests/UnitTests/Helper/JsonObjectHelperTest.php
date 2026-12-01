<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Helper;

use App\Helper\JsonObjectHelper;
use JsonException;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use stdClass;

#[Small]
#[CoversClass(JsonObjectHelper::class)]
class JsonObjectHelperTest extends TestCase
{
    private function roundTrip(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public function testDecodeKeepsEmptyObjectsOnEveryLevel(): void
    {
        $json = '{"a": {}, "b": [], "c": {"d": {}, "e": [{}, []], "f": {"g": {}}}, "h": 1, "i": {"j": 1}}';

        $decoded = JsonObjectHelper::decode($json);

        $this->assertIsArray($decoded);
        $this->assertTrue(JsonObjectHelper::isEmptyObject($decoded['a']));
        $this->assertSame([], $decoded['b']);
        $this->assertTrue(JsonObjectHelper::isEmptyObject($decoded['c']['d']));
        $this->assertTrue(JsonObjectHelper::isEmptyObject($decoded['c']['e'][0]));
        $this->assertSame([], $decoded['c']['e'][1]);
        $this->assertTrue(JsonObjectHelper::isEmptyObject($decoded['c']['f']['g']));
        $this->assertSame(['j' => 1], $decoded['i']);
        $this->assertSame('{"a":{},"b":[],"c":{"d":{},"e":[{},[]],"f":{"g":{}}},"h":1,"i":{"j":1}}', $this->roundTrip($decoded));
    }

    public function testDecodeWithoutEmptyObjectsIsPlainJsonDecode(): void
    {
        $this->assertSame(['a' => [1, 2], 'b' => ['c' => null]], JsonObjectHelper::decode('{"a": [1, 2], "b": {"c": null}}'));
        $this->assertSame([], JsonObjectHelper::decode('{}'));
        $this->assertSame([], JsonObjectHelper::decode('[]'));
    }

    public function testObjectsAboveTheMinimalDepthAreArrays(): void
    {
        $this->assertSame([], JsonObjectHelper::decode('{}', 1));
        $decoded = JsonObjectHelper::decode('{"data": {}, "file": {"hash": {}}}', 2);
        $this->assertSame([], $decoded['data']);
        $this->assertInstanceOf(stdClass::class, $decoded['file']['hash']);
    }

    public function testKeysWhichLookLikeNumbersAndEmptyKeysAreKept(): void
    {
        $decoded = JsonObjectHelper::decode('{"1": {}, "": 2, "x": {"0": 3}}');

        $this->assertInstanceOf(stdClass::class, $decoded[1]);
        $this->assertSame(2, $decoded['']);
        $this->assertSame([0 => 3], $decoded['x']);
    }

    public function testInvalidJsonThrows(): void
    {
        $this->expectException(JsonException::class);
        JsonObjectHelper::decode('{"a": {}');
    }

    public function testFromDatabaseKeepsEmptyDocumentsAndListsApart(): void
    {
        $value = new BSONDocument([
            'a' => new BSONDocument(),
            'b' => new BSONArray(),
            'c' => new BSONDocument(['d' => new BSONDocument(), 'e' => new BSONArray([new BSONDocument(), 1])]),
            'f' => 'text',
        ]);

        $plain = JsonObjectHelper::fromDatabase($value);

        $this->assertSame('{"a":{},"b":[],"c":{"d":{},"e":[{},1]},"f":"text"}', $this->roundTrip($plain));
        $this->assertTrue(JsonObjectHelper::isEmptyObject(JsonObjectHelper::fromDatabase(new BSONDocument())));
        $this->assertSame([], JsonObjectHelper::fromDatabase(new BSONArray()));
        $this->assertSame([1, 2], JsonObjectHelper::fromDatabase(new BSONArray([1, 2])));
        $this->assertSame(['a' => 1], JsonObjectHelper::fromDatabase(new BSONDocument(['a' => 1])));
    }

    public function testFromDatabaseHandlesNeo4jMapsAndLists(): void
    {
        $plain = JsonObjectHelper::fromDatabase(new CypherMap(['a' => new CypherMap([]), 'b' => new CypherList([]), 'c' => new CypherList([new CypherMap(['d' => 1])])]));

        $this->assertSame('{"a":{},"b":[],"c":[{"d":1}]}', $this->roundTrip($plain));
    }

    public function testFromDatabaseKeepsScalarsAndArraysAndConvertsNestedDocumentsInsideArrays(): void
    {
        $this->assertSame(5, JsonObjectHelper::fromDatabase(5));
        $this->assertNull(JsonObjectHelper::fromDatabase(null));
        $this->assertSame('{"a":[{}]}', $this->roundTrip(JsonObjectHelper::fromDatabase(['a' => [new BSONDocument()]])));
    }

    public function testMapOrEmptyObject(): void
    {
        $this->assertSame('{}', $this->roundTrip(JsonObjectHelper::mapOrEmptyObject([])));
        $this->assertSame(['a' => 1], JsonObjectHelper::mapOrEmptyObject(['a' => 1]));
    }

    public function testIsEmptyObject(): void
    {
        $this->assertTrue(JsonObjectHelper::isEmptyObject(new stdClass()));
        $this->assertFalse(JsonObjectHelper::isEmptyObject((object) ['a' => 1]));
        $this->assertFalse(JsonObjectHelper::isEmptyObject([]));
        $this->assertFalse(JsonObjectHelper::isEmptyObject(null));
    }
}
