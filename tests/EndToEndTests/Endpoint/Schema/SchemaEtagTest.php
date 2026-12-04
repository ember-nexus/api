<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

class SchemaEtagTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    private function etagOf(ResponseInterface $response): string
    {
        $etag = trim($response->getHeaderLine('ETag'), '"');
        $this->assertNotSame('', $etag, 'the response has an ETag');

        return $etag;
    }

    private function getSchemaEtag(string $type, ?string $token = null): string
    {
        return $this->etagOf($this->runGetRequest('/schema/'.$type, $token ?? $this->getSchemaAdminToken()));
    }

    public function testReducedViewHasItsOwnEtagAndVariesByAuthorization(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $user = $this->registerSchemaTestUser();

        $full = $this->runGetRequest('/schema/'.$type, $this->getSchemaAdminToken());
        $reduced = $this->runGetRequest('/schema/'.$type, $user['token']);
        $anonymous = $this->runGetRequest('/schema/'.$type, null);

        $this->assertStringEndsNotWith('-min', $this->etagOf($full));
        $this->assertSame($this->etagOf($full).'-min', $this->etagOf($reduced));
        $this->assertSame($this->etagOf($reduced), $this->etagOf($anonymous));
        foreach ([$full, $reduced, $anonymous] as $response) {
            $this->assertContains('Authorization', array_map('trim', explode(',', $response->getHeaderLine('Vary'))));
        }
        // the reduced view is not modified for the one who saw it
        $this->assertSame(304, $this->runGetRequest('/schema/'.$type, $user['token'], ['If-None-Match' => '"'.$this->etagOf($reduced).'"'])->getStatusCode());
        // but the full view is a different representation
        $this->assertSame(200, $this->runGetRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['If-None-Match' => '"'.$this->etagOf($reduced).'"'])->getStatusCode());
    }

    public function testEtagChangesWithTheSchema(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $before = $this->getSchemaEtag($type);

        $response = $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['properties' => ['isbn' => ['type' => 'string']]]);

        $this->assertSame(204, $response->getStatusCode());
        $after = $this->getSchemaEtag($type);
        $this->assertNotSame($before, $after);
    }

    public function testPutWithIfMatch(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $etag = $this->getSchemaEtag($type);
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'], ['If-Match' => '"wrong"']), 412);
        $this->assertSame(1, $this->getSchemaData($type)['version']);

        $response = $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'], ['If-Match' => '"'.$etag.'"']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertNotSame($etag, $this->getSchemaEtag($type));

        // the old ETag is stale now, and the one of the reduced view of the same state is accepted
        $this->assertIsProblemResponse($this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'], ['If-Match' => '"'.$etag.'"']), 412);
        $current = $this->getSchemaEtag($type);
        $this->assertSame(204, $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto'], ['If-Match' => '"'.$current.'-min"'])->getStatusCode());
    }

    public function testPutOfASchemaWhichDoesNotExistYet(): void
    {
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPutRequest('/schema/'.$this->newLabel(), $token, ['mode' => 'auto'], ['If-Match' => '"anything"']), 412);
        $this->assertIsProblemResponse($this->runPutRequest('/schema/'.$this->newLabel(), $token, ['mode' => 'auto'], ['If-Match' => '*']), 412);

        $type = $this->newLabel();
        $response = $this->runPutRequest('/schema/'.$type, $token, ['mode' => 'auto']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('/schema/'.$type, $response->getHeaderLine('Location'));
    }

    public function testPatchAndDeleteWithIfMatch(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $token = $this->getSchemaAdminToken();
        $etag = $this->getSchemaEtag($type);

        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, $token, ['properties' => ['isbn' => ['type' => 'string']]], ['If-Match' => '"wrong"']), 412);
        $this->assertIsProblemResponse($this->runDeleteRequest('/schema/'.$type, $token, ['If-Match' => '"wrong"']), 412);
        $this->assertSame(1, $this->getSchemaData($type)['version']);

        $this->assertSame(204, $this->runPatchRequest('/schema/'.$type, $token, ['properties' => ['isbn' => ['type' => 'string']]], ['If-Match' => '"'.$etag.'"'])->getStatusCode());
        $this->assertIsProblemResponse($this->runDeleteRequest('/schema/'.$type, $token, ['If-Match' => '"'.$etag.'"']), 412);
        $this->assertSame(204, $this->runDeleteRequest('/schema/'.$type, $token, ['If-Match' => '"'.$this->getSchemaEtag($type).'"'])->getStatusCode());
    }

    public function testConditionalRequestsOfUsersWithoutTheCapabilityAreDeniedFirst(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertIsProblemResponse($this->runPutRequest('/schema/'.$type, $this->getAdminWithoutCapabilityToken(), ['mode' => 'auto'], ['If-Match' => '"wrong"']), 403);
    }

    public function testSchemaCollectionHasAnEtag(): void
    {
        $token = $this->getSchemaAdminToken();
        // other tests create schemas in parallel, which changes the ETag of this collection at any time; conditional
        // requests on collections are tested with the revisions of a schema, which only this test changes
        $etag = $this->etagOf($this->runGetRequest('/schema?pageSize=1', $token));
        $reduced = $this->runGetRequest('/schema?pageSize=1', $this->getAdminWithoutCapabilityToken());
        $this->assertStringEndsWith('-min', $this->etagOf($reduced));
        $this->assertStringEndsNotWith('-min', $etag);
        $this->assertContains('Authorization', array_map('trim', explode(',', $reduced->getHeaderLine('Vary'))));

        $this->putSchema($this->newLabel(), ['mode' => 'auto']);

        $this->assertNotSame($etag, $this->etagOf($this->runGetRequest('/schema?pageSize=1', $token)));
        $this->assertSame(200, $this->runGetRequest('/schema?pageSize=1', $token, ['If-None-Match' => '"'.$etag.'"'])->getStatusCode());
    }

    public function testRevisionCollectionHasAnEtag(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $token = $this->getSchemaAdminToken();
        $etag = $this->etagOf($this->runGetRequest(sprintf('/schema/%s/revisions', $type), $token));
        $this->assertSame(304, $this->runGetRequest(sprintf('/schema/%s/revisions', $type), $token, ['If-None-Match' => '"'.$etag.'"'])->getStatusCode());

        $this->runPatchRequest('/schema/'.$type, $token, ['properties' => ['isbn' => ['type' => 'string']]]);

        $this->assertNotSame($etag, $this->etagOf($this->runGetRequest(sprintf('/schema/%s/revisions', $type), $token)));
        $current = $this->etagOf($this->runGetRequest(sprintf('/schema/%s/revisions', $type), $token));
        $this->assertSame($current.'-min', $this->etagOf($this->runGetRequest(sprintf('/schema/%s/revisions', $type), $this->getAdminWithoutCapabilityToken())), 'readers without the capability get the reduced view');
    }

    public function testMigrationCollectionHasAnEtag(): void
    {
        $type = $this->newLabel('Mig');
        $this->putSchema($type, ['mode' => 'partial', 'properties' => ['year' => ['type' => 'integer', 'index' => 'exact']]]);
        $token = $this->getSchemaAdminToken();
        $etag = $this->etagOf($this->runGetRequest('/migration?pageSize=1', $token));
        $this->assertSame(304, $this->runGetRequest('/migration?pageSize=1', $token, ['If-None-Match' => '"'.$etag.'"'])->getStatusCode());

        $id = $this->getUuidFromLocation($this->runPostRequest('/migration', $token, ['schemaName' => $type]));

        $afterGenerate = $this->etagOf($this->runGetRequest('/migration?pageSize=1', $token));
        $this->assertNotSame($etag, $afterGenerate);
        $this->assertSame(204, $this->runPatchRequest(sprintf('/migration/%s', $id), $token, ['status' => 'queued'])->getStatusCode());
        $this->assertNotSame($afterGenerate, $this->etagOf($this->runGetRequest('/migration?pageSize=1', $token)), 'the status of a migration is part of the ETag');
    }
}
