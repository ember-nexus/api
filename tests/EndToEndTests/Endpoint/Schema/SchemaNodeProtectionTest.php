<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaNodeProtectionTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedTypes(): iterable
    {
        yield 'Schema' => ['Schema'];
        yield 'SchemaRevision' => ['SchemaRevision'];
        yield 'Migration' => ['Migration'];
    }

    #[DataProvider('reservedTypes')]
    public function testReservedTypesCanNotBeCreatedGenerically(string $type): void
    {
        $this->assertIsProblemResponse($this->runPostRequest('/', $this->getSchemaAdminToken(), ['type' => $type, 'data' => []]), 400);
    }

    public function testSchemaNodesCanNotBeChangedOrDeletedGenerically(): void
    {
        $id = $this->getBody($this->runGetRequest('/schema/Data', null))['id'];
        $this->grantAdminAccess($id, 'UPDATE');
        $this->grantAdminAccess($id, 'DELETE');
        $token = $this->getSchemaAdminToken();

        $this->assertIsProblemResponse($this->runPatchRequest('/'.$id, $token, ['data' => ['mode' => 'strict']]), 403);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$id, $token, ['type' => 'Schema', 'data' => ['mode' => 'strict']]), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest('/'.$id, $token), 403);
        $this->assertSame('auto', $this->getSchemaData('Data')['mode']);
    }

    public function testFullViewOfARevisionNeedsTheCapability(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());
        $revisionId = $this->getRevisions($type)[0]['id'];
        $this->grantAdminAccess($revisionId);

        $full = $this->getBody($this->runGetRequest('/'.$revisionId, $this->getSchemaAdminToken()))['data'];
        $normal = $this->getBody($this->runGetRequest('/'.$revisionId, $this->getAdminWithoutCapabilityToken()))['data'];

        $this->assertSame('partial', $full['_after']['mode']);
        $this->assertArrayNotHasKey('_after', $normal);
        $this->assertSame(1, $normal['schemaVersion']);
    }

    public function testNewTypesOfRelationsAndNodesGetASchemaImplicitly(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();
        $label = $this->newLabel('Imp');
        $created = $this->runPostRequest('/', $token, ['type' => $label, 'data' => ['name' => 'a']]);
        $this->assertIsCreatedResponse($created);

        $data = $this->getSchemaData($label, null);
        $this->assertSame('node', $data['kind']);
        $this->assertSame('auto', $data['mode']);
    }

    public function testNewTypesHaveToFollowTheCasingRules(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();

        $response = $this->runPostRequest('/', $token, ['type' => 'lowercase'.bin2hex(random_bytes(3)), 'data' => []]);

        $this->assertIsProblemResponse($response, 400);
    }

    public function testRelationTypesHaveToBeScreamingSnakeCase(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();
        $a = $this->createElement($token, 'a');
        $b = $this->createElement($token, 'b');

        $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => 'HasThing'.bin2hex(random_bytes(3)), 'start' => $a, 'end' => $b]), 400);
        $type = $this->newRelationType('IMP');
        $this->assertIsCreatedResponse($this->runPostRequest('/', $token, ['type' => $type, 'start' => $a, 'end' => $b]));
        $this->assertSame('relation', $this->getSchemaData($type, null)['kind']);
    }

    public function testExistingTypesStayUsableEvenIfTheyDoNotFollowTheRules(): void
    {
        $token = $this->getAdminWithoutCapabilityToken();

        $this->assertIsCreatedResponse($this->runPostRequest('/', $token, ['type' => 'Data', 'data' => ['name' => 'still fine']]));
    }

    public function testSchemaManagersCanGrantAccessToSchemaNodes(): void
    {
        $revisionId = $this->getRevisions($this->createdType())[0]['id'];
        $this->assertSame(404, $this->runGetRequest('/'.$revisionId, $this->getAdminWithoutCapabilityToken())->getStatusCode());

        $this->grantAdminAccess($revisionId);

        $this->assertSame(200, $this->runGetRequest('/'.$revisionId, $this->getAdminWithoutCapabilityToken())->getStatusCode());
    }

    public function testTokenWithoutCapabilityCanNotGrantAccessToSchemaNodes(): void
    {
        $revisionId = $this->getRevisions($this->createdType())[0]['id'];

        $response = $this->runPostRequest('/', $this->getAdminWithoutCapabilityToken(), [
            'type' => 'HAS_READ_ACCESS',
            'start' => self::ADMIN_ID,
            'end' => $revisionId,
        ]);

        $this->assertContains($response->getStatusCode(), [403, 404]);
    }

    private function createdType(): string
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);

        return $type;
    }
}
