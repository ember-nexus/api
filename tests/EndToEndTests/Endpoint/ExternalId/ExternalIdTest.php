<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\ExternalId;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use App\Type\Uuid;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * External ids with the endpoints of single elements.
 */
class ExternalIdTest extends BaseRequestTestCase
{
    use ExternalIdScenarioTrait;

    public function testElementsOfABackupHaveTheirExternalIds(): void
    {
        $id = $this->externalId(self::CUSTOMERS, ['42', 'DE']);

        $element = $this->getElement($id);

        $this->assertSame(self::CUSTOMER, $element['id']);
        $this->assertSame('Customer', $element['type']);
        $this->assertSame(['id' => $id, 'collection' => self::CUSTOMERS, 'key' => ['42', 'DE']], $element['externalId']);
        $this->assertArrayNotHasKey('_externalId', $element['data']);
        $this->assertSame($element, $this->getElement(self::CUSTOMER));

        $relation = $this->getElement($this->externalId(self::PLACED, ['42', 'DE', '7']));
        $this->assertSame(self::PLACED_ORDER, $relation['id']);
        $this->assertSame(self::CUSTOMER, $relation['start']);
        $this->assertSame(self::ORDER, $relation['end']);
    }

    public function testCollectionsContainExternalIds(): void
    {
        $response = $this->runRequest('GET', '/'.self::ORDERS.'/children?pageSize=100', self::OWNER);
        $this->assertStatus(200, $response);
        $key = $this->randomKey();
        $id = $this->createRecord(self::CUSTOMERS, [$key]);

        $parents = $this->getElement($this->externalId(self::CUSTOMERS, [$key]).'/parents');

        $this->assertContains(self::CUSTOMERS, array_column($parents['nodes'], 'id'));
        $children = $this->getElement($this->externalId(self::CUSTOMERS, ['42', 'DE']).'/related');
        $this->assertContains(self::ORDER, array_column($children['nodes'], 'id'));
        $this->assertSame($id, $this->getElement($this->externalId(self::CUSTOMERS, [$key]))['id']);
    }

    public function testNewNodesAreOwnedByTheirCollection(): void
    {
        $key = $this->randomKey();

        $id = $this->createRecord(self::CUSTOMERS, [$key, 'AT'], ['name' => 'new'], self::WRITER);

        $element = $this->getElement($id);
        $this->assertSame('Customer', $element['type']);
        $this->assertSame([$key, 'AT'], $element['externalId']['key']);
        $parents = $this->getElement($id.'/parents');
        $this->assertSame([self::CUSTOMERS], array_column($parents['nodes'], 'id'));
    }

    public function testElementsCanBeCreatedInTheCollectionWhichMayBeLeftOut(): void
    {
        $key = $this->randomKey();

        $response = $this->runPostRequest('/'.self::CUSTOMERS, self::WRITER, ['type' => 'Customer', 'externalId' => ['key' => [$key]]]);

        $this->assertIsCreatedResponse($response);
        $this->assertSame($this->getUuidFromLocation($response), $this->getElement($this->externalId(self::CUSTOMERS, [$key]))['id']);
    }

    public function testAnExternalIdIsUniquePerCollection(): void
    {
        $key = $this->randomKey();
        $this->createRecord(self::CUSTOMERS, [$key]);

        $this->assertStatus(409, $this->runPostRequest('/', self::OWNER, ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$key]]]));
        // the same key in another collection is another record
        $this->createRecord(self::ORDERS, [$key]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function invalidRequests(): iterable
    {
        $key = ['invalid'];
        yield 'key is missing' => ['/', ['externalId' => ['collection' => self::CUSTOMERS]]];
        yield 'key is empty' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => []]]];
        yield 'key has a number' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [42]]]];
        yield 'key has a line break' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => ["a\nb"]]]];
        yield 'key is not normalized' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => ["Ko\u{0308}ln"]]]];
        yield 'collection is missing' => ['/', ['externalId' => ['key' => $key]]];
        yield 'collection is not a collection' => ['/', ['externalId' => ['collection' => self::CUSTOMER, 'key' => $key]]];
        yield 'type differs' => ['/', ['type' => 'PurchaseOrder', 'externalId' => ['collection' => self::CUSTOMERS, 'key' => $key]]];
        yield 'id and external id' => ['/', ['id' => '02IiNr0GOoKiPMLGyMJWS3qgiTQTqtYduytjo', 'externalId' => ['collection' => self::CUSTOMERS, 'key' => $key]]];
        yield 'id of the external id differs' => ['/', ['externalId' => ['id' => 'wrong', 'collection' => self::CUSTOMERS, 'key' => $key]]];
        yield 'collection of another parent' => ['/'.self::ORDERS, ['externalId' => ['collection' => self::CUSTOMERS, 'key' => $key]]];
        yield 'key with too many parts' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => array_fill(0, 17, 'a')]]];
        yield 'key with too many bytes' => ['/', ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [str_repeat('a', 2000), str_repeat('b', 49)]]]];
        yield 'internal property' => ['/', ['type' => 'Data', 'data' => ['_externalId' => ['collection' => self::CUSTOMERS, 'key' => $key]]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejected(string $path, array $body): void
    {
        $this->assertStatus(400, $this->runPostRequest($path, self::OWNER, $body));
    }

    public function testCreatingNeedsCreateAccessOnTheCollection(): void
    {
        $body = ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$this->randomKey()]]];

        $this->assertStatus(403, $this->runPostRequest('/', self::READER, $body));
        $this->assertStatus(404, $this->runPostRequest('/', self::OUTSIDER, $body));
    }

    public function testElementsWhichCanNotBeReadLookLikeUnknownExternalIds(): void
    {
        $id = $this->externalId(self::CUSTOMERS, ['42', 'DE']);

        $this->assertStatus(200, $this->runRequest('GET', '/'.$id, self::READER));
        $this->assertStatus(404, $this->runRequest('GET', '/'.$id, self::OUTSIDER));
        $this->assertStatus(404, $this->runRequest('GET', '/'.$this->externalId(self::CUSTOMERS, ['unknown']), self::OWNER));
        $this->assertStatus(403, $this->runPatchRequest('/'.$id, self::READER, ['name' => 'changed']));
    }

    public function testElementsCanBeChangedAndDeletedByTheirExternalId(): void
    {
        $key = $this->randomKey();
        $id = $this->externalId(self::CUSTOMERS, [$key]);
        $elementId = $this->createRecord(self::CUSTOMERS, [$key], ['name' => 'first', 'city' => 'Graz']);

        $this->assertStatus(204, $this->runPatchRequest('/'.$id, self::OWNER, ['name' => 'second']));
        $this->assertSame('Graz', $this->getElement($id)['data']['city']);
        $this->assertStatus(204, $this->runPutRequest('/'.$id, self::OWNER, ['name' => 'third']));
        $element = $this->getElement($id);
        $this->assertArrayNotHasKey('city', $element['data']);
        $this->assertSame([$key], $element['externalId']['key']);

        $this->assertStatus(204, $this->runDeleteRequest('/'.$id, self::OWNER));
        $this->assertStatus(404, $this->runRequest('GET', '/'.$id, self::OWNER));
        $this->assertStatus(404, $this->runDeleteRequest('/'.$id, self::OWNER));

        // the external id can be used again, with a new element id
        $this->assertNotSame($elementId, $this->createRecord(self::CUSTOMERS, [$key]));
    }

    public function testPutAndPatchNeverCreate(): void
    {
        $key = $this->randomKey();
        $id = $this->externalId(self::CUSTOMERS, [$key]);

        $this->assertStatus(404, $this->runPutRequest('/'.$id, self::OWNER, ['name' => 'put']));
        $this->assertStatus(404, $this->runPatchRequest('/'.$id, self::OWNER, ['name' => 'patch']));
        $this->assertStatus(404, $this->runRequest('GET', '/'.$id, self::OWNER));
    }

    public function testStartAndEndAcceptExternalIds(): void
    {
        $key = $this->randomKey();
        $customer = $this->createRecord(self::CUSTOMERS, [$key]);
        $order = $this->createRecord(self::ORDERS, [$key]);

        $response = $this->runPostRequest('/', self::OWNER, [
            'externalId' => ['collection' => self::PLACED, 'key' => [$key]],
            'start' => $this->externalId(self::CUSTOMERS, [$key]),
            'end' => ['collection' => self::ORDERS, 'key' => [$key]],
        ]);

        $this->assertIsCreatedResponse($response);
        $relation = $this->getElement($this->externalId(self::PLACED, [$key]));
        $this->assertSame('PLACED_ORDER', $relation['type']);
        $this->assertSame($customer, $relation['start']);
        $this->assertSame($order, $relation['end']);
        $this->assertStatus(404, $this->runPostRequest('/', self::OWNER, ['type' => 'RELATED', 'start' => $this->externalId(self::CUSTOMERS, ['unknown']), 'end' => $order]));
    }

    public function testEtagsAndChildrenWorkWithExternalIds(): void
    {
        $key = $this->randomKey();
        $id = $this->externalId(self::CUSTOMERS, [$key]);
        $elementId = $this->createRecord(self::CUSTOMERS, [$key]);
        $etag = $this->runRequest('GET', '/'.$id, self::OWNER)->getHeaderLine('ETag');

        $this->assertNotSame('', $etag);
        $this->assertSame($etag, $this->runRequest('GET', '/'.$elementId, self::OWNER)->getHeaderLine('ETag'));
        $this->assertStatus(412, $this->runPatchRequest('/'.$id, self::OWNER, ['name' => 'x'], ['If-Match' => '"wrong"']));
        $this->assertStatus(204, $this->runPatchRequest('/'.$id, self::OWNER, ['name' => 'x'], ['If-Match' => $etag]));

        $response = $this->runPostRequest('/'.$id, self::OWNER, ['type' => 'Data', 'data' => ['name' => 'note']]);
        $this->assertIsCreatedResponse($response);
        $children = $this->getElement($id.'/children');
        $this->assertSame([$this->getUuidFromLocation($response)], array_column($children['nodes'], 'id'));
    }

    public function testFilesCanBeSentToExternalIds(): void
    {
        $key = $this->randomKey();
        $id = $this->externalId(self::CUSTOMERS, [$key]);
        $this->createRecord(self::CUSTOMERS, [$key]);

        $this->assertStatus(201, $this->runUploadRequest('POST', '/'.$id.'/file', 'content of the file', self::OWNER));

        $this->assertSame('content of the file', (string) $this->runRequest('GET', '/'.$id.'/file', self::OWNER)->getBody());
    }

    public function testElementTypeOfACollectionIsFixedOnceItHasElements(): void
    {
        $response = $this->runPostRequest('/', self::OWNER, ['type' => 'ExternalCollection', 'data' => ['elementType' => 'Data']]);
        $this->assertIsCreatedResponse($response);
        $collection = $this->getUuidFromLocation($response);
        $this->assertStatus(204, $this->runPatchRequest('/'.$collection, self::OWNER, ['elementType' => 'Customer']));

        $this->createRecord($collection, ['1']);

        $this->assertStatus(400, $this->runPatchRequest('/'.$collection, self::OWNER, ['elementType' => 'Data']));
        $this->assertStatus(400, $this->runPutRequest('/'.$collection, self::OWNER, ['name' => 'without type']));
        $this->assertStatus(204, $this->runPatchRequest('/'.$collection, self::OWNER, ['name' => 'renamed']));
    }

    public function testElementTypeOfACollectionHasToBeAType(): void
    {
        foreach ([[], ['elementType' => 'User'], ['elementType' => 'no type'], ['elementType' => 'my_thing'], ['elementType' => 'Mixed_Case'], ['elementType' => 'lower']] as $data) {
            $this->assertStatus(400, $this->runPostRequest('/', self::OWNER, ['type' => 'ExternalCollection', 'data' => $data]));
        }
    }

    public function testElementTypeCanBeChangedOnceTheRelationsOfADeletedNodeAreGone(): void
    {
        $response = $this->runPostRequest('/', self::OWNER, ['type' => 'ExternalCollection', 'data' => ['elementType' => 'RELATED']]);
        $this->assertIsCreatedResponse($response);
        $collection = $this->getUuidFromLocation($response);
        $node = $this->createRecord(self::CUSTOMERS, [$this->randomKey()]);
        $other = $this->createRecord(self::ORDERS, [$this->randomKey()]);
        $this->assertIsCreatedResponse($this->runPostRequest('/', self::OWNER, ['externalId' => ['collection' => $collection, 'key' => ['1']], 'start' => $node, 'end' => $other]));

        $this->assertStatus(204, $this->runDeleteRequest('/'.$node, self::OWNER));

        $this->assertStatus(204, $this->runPatchRequest('/'.$collection, self::OWNER, ['elementType' => 'Data']));
    }

    public function testARepeatedDeleteWithAnIdempotencyKeyIsReplayed(): void
    {
        $key = $this->randomKey();
        $id = $this->externalId(self::CUSTOMERS, [$key]);
        $this->createRecord(self::CUSTOMERS, [$key]);
        $headers = ['Idempotency-Key' => sprintf('"%s"', $this->randomKey())];

        $this->assertStatus(204, $this->runDeleteRequest('/'.$id, self::OWNER, $headers));
        $response = $this->runDeleteRequest('/'.$id, self::OWNER, $headers);

        $this->assertStatus(204, $response);
        $this->assertSame(['true'], $response->getHeader('Idempotent-Replayed'));
    }

    public function testParallelRequestsCreateARecordOnce(): void
    {
        $client = new Client(['base_uri' => $_ENV['API_DOMAIN'], 'http_errors' => false]);
        $options = [
            'headers' => ['Authorization' => 'Bearer '.self::OWNER],
            'json' => ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$this->randomKey()]]],
        ];
        $promises = [];
        for ($i = 0; $i < 12; ++$i) {
            $promises[] = $client->postAsync('/', $options);
        }

        $statuses = [];
        foreach ($promises as $promise) {
            /** @var ResponseInterface $response */
            $response = $promise->wait();
            $statuses[] = $response->getStatusCode();
            if (409 === $response->getStatusCode()) {
                $this->assertContains($this->getBody($response)['externalIdStatus'], ['exists', 'pending']);
            }
        }

        sort($statuses);
        $this->assertSame([201, ...array_fill(0, 11, 409)], $statuses);
    }

    public function testDeletingARecordByItsIdReleasesTheExternalId(): void
    {
        $key = $this->randomKey();
        $elementId = $this->createRecord(self::CUSTOMERS, [$key]);

        $this->assertStatus(204, $this->runDeleteRequest('/'.$elementId, self::OWNER));

        $newId = $this->createRecord(self::CUSTOMERS, [$key]);
        $this->assertTrue(Uuid::isValid($newId));
        $this->assertNotSame($elementId, $newId);
    }
}
