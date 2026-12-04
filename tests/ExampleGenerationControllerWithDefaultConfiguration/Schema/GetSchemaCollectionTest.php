<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Schema;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

class GetSchemaCollectionTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin (`*`); the token carries the capability schema.manage */
    private const string TOKEN = 'secret-token:oP1d1n8nXDUJE8OJBBBnWI';

    /**
     * The names sort before the other schemas, so that the first page of the recording shows one schema of every
     * variant: both kinds, all three modes, rules, file settings, indices, placement, vectors and geo data.
     */
    private function prepareSchemaVariants(): void
    {
        $definitions = [
            'ALBUM_HAS_TRACK' => ['mode' => 'partial', 'properties' => ['position' => ['type' => 'integer', 'required' => true, 'index' => 'exact'], 'remastered' => ['type' => 'boolean']]],
            'Account' => ['mode' => 'strict', 'properties' => ['owner' => ['type' => 'string', 'required' => true, 'maxLength' => 64, 'index' => 'exact'], 'balance' => ['type' => 'number']], 'rules' => [['name' => 'balance-not-negative', 'expression' => 'document.balance >= 0', 'description' => 'The balance must not be negative.']], 'files' => ['maxSize' => 1048576, 'mimeTypes' => ['application/pdf', 'image/*']]],
            'Address' => ['mode' => 'partial', 'properties' => ['street' => ['type' => 'string', 'index' => ['exact', 'fulltext']], 'floor' => ['type' => 'integer'], 'location' => ['type' => 'point', 'index' => 'geo'], 'embedding' => ['type' => 'vector', 'dimensions' => 3, 'similarity' => 'cosine', 'index' => 'vector'], 'tags' => ['type' => 'list', 'items' => ['type' => 'string']], 'details' => ['type' => 'object', 'additionalProperties' => true, 'storage' => 'document']], 'placement' => ['roles' => ['geo' => 'document'], 'search' => true]],
        ];
        foreach ($definitions as $type => $definition) {
            $response = $this->runPutRequest('/schema/'.$type, self::TOKEN, $definition);
            $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        }
    }

    public function testGetSchemaCollectionSuccess(): void
    {
        $this->prepareSchemaVariants();
        $response = $this->runGetRequest('/schema?pageSize=5', 'secret-token:oP1d1n8nXDUJE8OJBBBnWI');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-collection/200-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-collection/200-response-body.json',
            $response,
            true,
            ['"id":', '"createdAt"', '"updatedAt"', '"createdBy"', '"updatedBy"', '"startedAt"', '"finishedAt"', '"queuedAt"', '"statement"']
        );
    }

    public function testGetSchemaCollectionFailure401(): void
    {
        $response = $this->runGetRequest('/schema?pageSize=5', 'tokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-collection/401-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            'tests/Recordings/api-endpoints/schema/get-schema-collection/401-response-body.json',
            $response,
            true,
            []
        );
    }
}
