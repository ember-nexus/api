<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Element;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Tests\EndToEndTests\Endpoint\Schema\SchemaTestTrait;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Empty objects (`{}`) are not turned into empty lists (`[]`), on every level of every element property.
 */
class EmptyObjectsTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private const string TOKEN = 'secret-token:NMASHc1jOGZdU7pEl3j68T';

    private function getRawData(ResponseInterface $response): string
    {
        $body = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertIsObject($body);

        return json_encode($body->data, JSON_THROW_ON_ERROR);
    }

    private function getRawDataOf(string $id, ?string $token = null): string
    {
        $response = $this->runGetRequest('/'.$id, $token ?? self::TOKEN);
        $this->assertSame(200, $response->getStatusCode());

        return $this->getRawData($response);
    }

    private function assertDataContains(string $expectedProperties, string $rawData): void
    {
        $actual = json_decode($rawData, false, 512, JSON_THROW_ON_ERROR);
        $expected = json_decode($expectedProperties, false, 512, JSON_THROW_ON_ERROR);
        foreach (get_object_vars($expected) as $name => $value) {
            $this->assertSame(json_encode($value), json_encode($actual->{$name} ?? null), $name);
        }
    }

    public function testEmptyObjectsAreReturnedAsObjectsOnEveryLevel(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN, [
            'type' => 'Data',
            'data' => ['a' => new stdClass(), 'b' => [], 'c' => ['d' => new stdClass()], 'e' => [new stdClass(), []], 'scenario' => 'empty-objects'],
        ]);
        $this->assertIsCreatedResponse($response);
        $id = $this->getUuidFromLocation($response);

        $this->assertDataContains('{"a": {}, "b": [], "c": {"d": {}}, "e": [{}, []]}', $this->getRawDataOf($id));
        $this->assertSame('{}', json_encode(json_decode($this->getRawDataOf($id), false)->a));
    }

    public function testEmptyObjectsSurvivePutAndPatch(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN, ['type' => 'Data', 'data' => ['scenario' => 'empty-objects-update']]);
        $id = $this->getUuidFromLocation($response);

        $this->assertSame(204, $this->runPatchRequest('/'.$id, self::TOKEN, ['a' => new stdClass(), 'b' => [], 'c' => ['d' => new stdClass()]])->getStatusCode());
        $this->assertDataContains('{"a": {}, "b": [], "c": {"d": {}}}', $this->getRawDataOf($id));

        $this->assertSame(204, $this->runPutRequest('/'.$id, self::TOKEN, ['x' => ['y' => new stdClass()], 'z' => [], 'scenario' => 'empty-objects-update'])->getStatusCode());
        $rawData = $this->getRawDataOf($id);
        $this->assertDataContains('{"x": {"y": {}}, "z": []}', $rawData);
        $this->assertStringNotContainsString('"a"', $rawData);
    }

    public function testEmptyMapsOfSchemasAreObjects(): void
    {
        $type = $this->newLabel('Empty');
        $this->assertContains($this->putSchema($type, ['mode' => 'auto'])->getStatusCode(), [200, 201]);

        $response = $this->runGetRequest('/schema/'.$type, $this->getSchemaAdminToken());
        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR)->data;
        $this->assertSame('{}', json_encode($data->properties));
    }
}
