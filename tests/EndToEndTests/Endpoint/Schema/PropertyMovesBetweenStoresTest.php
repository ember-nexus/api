<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * A property lives in exactly one primary database. When a value moves, e.g. a string which grows past the limit of
 * Neo4j, the stale copy in the database it left is removed: it would otherwise win when the element is read.
 */
class PropertyMovesBetweenStoresTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const array POINT = ['type' => 'Point', 'coordinates' => [13.4, 52.5]];
    private const array OTHER_POINT = ['type' => 'Point', 'coordinates' => [1.5, 2.5]];

    private function createTestElement(string $type, array $data): string
    {
        $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => $data]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(string $id): array
    {
        $response = $this->runGetRequest('/'.$id, $this->getSchemaAdminToken());
        $this->assertSame(200, $response->getStatusCode());

        return $this->getBody($response)['data'];
    }

    public function testStringGrowingPastTheLimitAndShrinkingAgainReturnsTheCurrentValue(): void
    {
        $token = $this->getSchemaAdminToken();
        $type = $this->newLabel('Move');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => ['text' => ['type' => 'string']]])->getStatusCode());
        $id = $this->createTestElement($type, ['name' => 'move', 'text' => str_repeat('a', 10)]);
        $this->assertSame(str_repeat('a', 10), $this->getData($id)['text']);

        $long = str_repeat('b', 2000);
        $response = $this->runPatchRequest('/'.$id, $token, ['text' => $long]);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->getData($id);
        $this->assertSame($long, $data['text'], 'the stale short value in the graph database must not win');
        $this->assertSame('move', $data['name']);

        $response = $this->runPatchRequest('/'.$id, $token, ['text' => 'short again']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->getData($id);
        $this->assertSame('short again', $data['text'], 'the stale long value in the document database must be gone');
        $this->assertSame('move', $data['name'], 'properties which live in several stores are untouched');

        $response = $this->runPatchRequest('/'.$id, $token, ['text' => $long.'c']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($long.'c', $this->getData($id)['text']);
    }

    public function testConfiguredPointStaysInTheGraphDatabaseAndIsUpdated(): void
    {
        $token = $this->getSchemaAdminToken();
        $type = $this->newLabel('MovePoint');
        $this->assertSame(201, $this->putSchema($type, ['mode' => 'partial', 'properties' => [
            'configured' => ['type' => 'point', 'storage' => 'graph'],
            'plain' => ['type' => 'point'],
        ]])->getStatusCode());
        $id = $this->createTestElement($type, ['name' => 'points', 'configured' => self::POINT, 'plain' => self::POINT]);

        $response = $this->runPatchRequest('/'.$id, $token, ['configured' => self::OTHER_POINT, 'plain' => self::OTHER_POINT]);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());

        $data = $this->getData($id);
        $this->assertEquals(self::OTHER_POINT, $data['configured']);
        $this->assertEquals(self::OTHER_POINT, $data['plain']);
    }
}
