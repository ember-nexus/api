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
            ['method' => 'DELETE', 'id' => $this->externalId(self::CUSTOMERS, [$second])],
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

    public function testASecondLineOfTheSameRecordDoesNotBreakRelationsToIt(): void
    {
        $key = $this->randomKey();
        $customer = ['collection' => self::CUSTOMERS, 'key' => [$key]];
        $order = ['collection' => self::ORDERS, 'key' => [$key]];

        $results = $this->bulk([
            ['externalId' => $customer],
            ['externalId' => $customer],
            ['externalId' => $order],
            ['type' => 'RELATED', 'start' => $customer, 'end' => $order],
        ]);

        $this->assertSame([201, 400, 201, 201], array_column($results, 'status'), \Safe\json_encode($results));
    }

    public function testAnInvalidLineDoesNotBreakRelationsToAnExistingElement(): void
    {
        $key = $this->randomKey();
        $customer = ['collection' => self::CUSTOMERS, 'key' => [$key]];
        $this->createRecord(self::CUSTOMERS, [$key]);
        $order = $this->createRecord(self::ORDERS, [$key]);

        $results = $this->bulk([
            ['externalId' => $customer, 'data' => ['_internal' => 1], 'unknownField' => true],
            ['type' => 'RELATED', 'start' => $customer, 'end' => $order],
        ]);

        $this->assertSame([400, 201], array_column($results, 'status'), \Safe\json_encode($results));
    }

    public function testAnInvalidLineStillTargetsItsElement(): void
    {
        $key = $this->randomKey();
        $elementId = $this->createRecord(self::CUSTOMERS, [$key]);

        $results = $this->bulk([
            ['method' => 'PATCH', 'externalId' => ['collection' => self::CUSTOMERS, 'key' => [$key]]],
            ['method' => 'DELETE', 'id' => $elementId],
        ]);

        $this->assertSame([400, 400], array_column($results, 'status'), \Safe\json_encode($results));
        $this->getElement($elementId);
    }

    public function testAPostOfAnExistingElementTargetsIt(): void
    {
        $key = $this->randomKey();
        $elementId = $this->createRecord(self::CUSTOMERS, [$key]);
        $creation = ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$key]]];
        $deletion = ['method' => 'DELETE', 'id' => $elementId];

        $this->assertSame([409, 400], array_column($this->bulk([$creation, $deletion]), 'status'));
        $this->getElement($elementId);
        $this->assertSame([204, 400], array_column($this->bulk([$deletion, $creation]), 'status'));
    }

    public function testTheObjectFormOfAnExternalIdIsNotAnId(): void
    {
        $key = $this->randomKey();
        $this->createRecord(self::CUSTOMERS, [$key]);

        $results = $this->bulk([['method' => 'DELETE', 'id' => ['collection' => self::CUSTOMERS, 'key' => [$key]]]]);

        $this->assertSame([400], array_column($results, 'status'), \Safe\json_encode($results));
    }

    public function testATooLongKeyOnlyFailsItsLine(): void
    {
        $line = ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [$this->randomKey()]]];
        $tooLong = ['externalId' => ['collection' => self::CUSTOMERS, 'key' => [str_repeat('a', 2049)]]];

        $this->assertSame([201, 400], array_column($this->bulk([$line, $tooLong]), 'status'));

        $results = $this->bulk([$line]);
        $this->assertSame([409], array_column($results, 'status'));
        $this->assertSame('exists', $results[0]['problem']['externalIdStatus']);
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
