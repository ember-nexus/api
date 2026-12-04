<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class SchemaRevisionsTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testEverySaveCreatesARevisionNewestFirst(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['properties' => ['isbn' => ['type' => 'string']]]);

        $revisions = $this->getRevisions($type);

        $this->assertCount(2, $revisions);
        $this->assertSame([2, 1], array_map(static fn (array $revision): int => $revision['data']['schemaVersion'], $revisions));
        $this->assertSame('update', $revisions[0]['data']['action']);
        $this->assertContains('properties.isbn', $revisions[0]['data']['changes']);
        $this->assertSame('SchemaRevision', $revisions[0]['type']);
    }

    public function testRevisionsAreLinkedToTheSchema(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);
        $schemaId = $this->getBody($this->runGetRequest('/schema/'.$type, null))['id'];

        $response = $this->runGetRequest(sprintf('/schema/%s/revisions', $type), $this->getSchemaAdminToken());

        $body = $this->getBody($response);
        $this->assertSame('_PartialCollection', $body['type']);
        $this->assertSame($schemaId, $this->getBody($this->runGetRequest('/schema/'.$type, null))['id']);
    }

    public function testDefinitionsOfRevisionsAreOnlyVisibleForCapabilityHolders(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());

        $privileged = $this->getRevisions($type)[0]['data'];
        $this->assertArrayHasKey('_after', $privileged);
        $this->assertSame('partial', $privileged['_after']['mode']);

        foreach ([null, $this->getAdminWithoutCapabilityToken(), $this->registerSchemaTestUser()['token']] as $token) {
            $revision = $this->getRevisions($type, $token)[0]['data'];
            $this->assertArrayNotHasKey('_before', $revision);
            $this->assertArrayNotHasKey('_after', $revision);
            $this->assertSame(1, $revision['schemaVersion']);
        }
    }

    public function testRevisionsCanNotBeChangedOrDeletedGenerically(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);
        $revisionId = $this->getRevisions($type)[0]['id'];
        $this->grantAdminAccess($revisionId, 'UPDATE');
        $this->grantAdminAccess($revisionId, 'DELETE');
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$revisionId, $token, ['data' => ['schemaVersion' => 5]]), 403);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$revisionId, $token, ['type' => 'SchemaRevision', 'data' => []]), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest('/'.$revisionId, $token), 403);
    }

    public function testRevisionsAreCreatedForResets(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $this->runDeleteRequest('/schema/'.$type, $this->getSchemaAdminToken());

        $this->assertSame(['reset', 'update'], array_map(static fn (array $revision): string => $revision['data']['action'], $this->getRevisions($type)));
    }
}
