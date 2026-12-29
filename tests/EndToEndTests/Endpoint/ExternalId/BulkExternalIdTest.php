<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\ExternalId;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use stdClass;

/**
 * External ids with the bulk mode of `POST /` and `POST /<uuid>`.
 */
class BulkExternalIdTest extends BaseRequestTestCase
{
    use ExternalIdScenarioTrait;

    public function testRelationsCanReferToNodesOfTheSameRequest(): void
    {
        $key = $this->randomKey();
        $customer = ['collection' => self::CUSTOMERS, 'key' => [$key]];
        $order = ['collection' => self::ORDERS, 'key' => [$key]];
        $lines = [
            // relations first: the order of the lines does not matter
            ['externalId' => ['collection' => self::PLACED, 'key' => [$key]], 'start' => $customer, 'end' => $this->externalId(self::ORDERS, [$key])],
            ['type' => 'RELATED', 'start' => $this->externalId(self::CUSTOMERS, [$key]), 'end' => $order],
            ['externalId' => $customer, 'data' => ['name' => 'customer']],
            ['type' => 'PurchaseOrder', 'externalId' => $order],
        ];

        $results = $this->bulk($lines);

        $this->assertSame([201, 201, 201, 201], array_column($results, 'status'), \Safe\json_encode($results));
        $this->assertSame(['id' => $this->externalId(self::CUSTOMERS, [$key]), ...$customer], $results[2]['externalId']);
        $customerElement = $this->getElement($this->externalId(self::CUSTOMERS, [$key]));
        $this->assertSame(substr($results[2]['location'], 1), $customerElement['id']);
        $relation = $this->getElement($this->externalId(self::PLACED, [$key]));
        $this->assertSame($customerElement['id'], $relation['start']);
        $this->assertSame(substr($results[3]['location'], 1), $relation['end']);
        $parents = $this->getElement($customerElement['id'].'/parents');
        $this->assertSame([self::CUSTOMERS], array_column($parents['nodes'], 'id'));

        // sending the request again creates nothing twice, records which exist can still be referred to
        $results = $this->bulk($lines);

        $this->assertSame([409, 201, 409, 409], array_column($results, 'status'), \Safe\json_encode($results));
        $this->assertSame($customerElement['id'], $this->getElement($this->externalId(self::CUSTOMERS, [$key]))['id']);
    }

    public function testRecordsCanBeChangedAndDeletedByExternalIdInTheirCollection(): void
    {
        $first = $this->randomKey();
        $second = $this->randomKey();
        $results = $this->bulk([
            ['externalId' => ['key' => [$first]], 'data' => ['name' => 'first']],
            ['externalId' => ['key' => [$second]], 'data' => ['name' => 'second']],
        ], self::CUSTOMERS);
        $this->assertSame([201, 201], array_column($results, 'status'), \Safe\json_encode($results));
        $elementId = substr($results[0]['location'], 1);

        $results = $this->bulk([
            ['method' => 'PATCH', 'externalId' => ['key' => [$first]], 'data' => ['name' => 'changed']],
            ['method' => 'PUT', 'id' => $this->externalId(self::CUSTOMERS, [$second]), 'data' => ['name' => 'replaced']],
            ['method' => 'PUT', 'externalId' => ['key' => ['unknown-'.$first]], 'data' => []],
            // the same element with both ids
            ['method' => 'DELETE', 'id' => $elementId],
        ], self::CUSTOMERS);

        $this->assertSame([204, 204, 404, 400], array_column($results, 'status'), \Safe\json_encode($results));
        $this->assertSame('changed', $this->getElement($elementId)['data']['name']);
        $this->assertSame('replaced', $this->getElement($this->externalId(self::CUSTOMERS, [$second]))['data']['name']);

        $results = $this->bulk([
            ['method' => 'DELETE', 'externalId' => ['collection' => self::CUSTOMERS, 'key' => [$first]]],
            ['method' => 'DELETE', 'id' => ['collection' => self::CUSTOMERS, 'key' => [$second]]],
        ]);
        $this->assertSame([204, 204], array_column($results, 'status'), \Safe\json_encode($results));

        $results = $this->bulk([['externalId' => ['key' => [$first]]]], self::CUSTOMERS);
        $this->assertSame([201], array_column($results, 'status'), \Safe\json_encode($results));
        $this->assertNotSame('/'.$elementId, $results[0]['location']);
    }

    public function testFailedLinesDoNotKeepTheirExternalId(): void
    {
        $key = $this->randomKey();
        $customer = ['collection' => self::CUSTOMERS, 'key' => [$key]];
        $order = ['collection' => self::ORDERS, 'key' => [$key]];

        $results = $this->bulk([
            ['externalId' => $customer, 'data' => ['_internal' => 1]],
            ['externalId' => $order],
            ['type' => 'RELATED', 'start' => $customer, 'end' => $order],
            ['type' => 'RELATED', 'start' => ['collection' => self::CUSTOMERS, 'key' => ['unknown']], 'end' => $order],
            ['type' => 'Data', 'externalId' => ['collection' => self::CUSTOMERS, 'key' => ['other-'.$key]]],
        ]);

        $this->assertSame([400, 201, 424, 404, 400], array_column($results, 'status'), \Safe\json_encode($results));
        $results = $this->bulk([['externalId' => $customer]]);
        $this->assertSame([201], array_column($results, 'status'), \Safe\json_encode($results));
    }

    public function testExternalIdsOfAnotherCollectionAreRejectedInACollection(): void
    {
        $results = $this->bulk([['externalId' => ['collection' => self::ORDERS, 'key' => [$this->randomKey()]]]], self::CUSTOMERS);

        $this->assertSame([400], array_column($results, 'status'));
    }

    public function testCreatingNeedsCreateAccessOnTheCollection(): void
    {
        $line = ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$this->randomKey()]]];

        $this->assertSame([403], array_column($this->bulk([$line], token: self::READER), 'status'));
        $this->assertSame([404], array_column($this->bulk([$line], token: self::OUTSIDER), 'status'));
        $this->assertSame([201], array_column($this->bulk([$line], token: self::WRITER), 'status'));
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return list<array<string, mixed>>
     */
    private function bulk(array $lines, string $parent = '', string $token = self::OWNER): array
    {
        $body = implode("\n", array_map(
            static fn (array $line): string => \Safe\json_encode([...$line, ...(array_key_exists('data', $line) && [] === $line['data'] ? ['data' => new stdClass()] : [])]),
            $lines
        ));
        $response = $this->runUploadRequest('POST', '/'.$parent, $body, $token, ['Content-Type' => 'application/x-ndjson']);
        $this->assertStatus(207, $response);

        /** @var array{results: list<array<string, mixed>>} $body */
        $body = \Safe\json_decode((string) $response->getBody(), true);

        return $body['results'];
    }
}
