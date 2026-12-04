<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\BaseRequestTestCase;

class PatchDeleteSchemaTest extends BaseRequestTestCase
{
    use SchemaTestTrait;

    public function testPatchMergesTheDefinition(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());

        $response = $this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), [
            'properties' => ['year' => null, 'isbn' => ['type' => 'string']],
            'files' => null,
        ]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $data = $this->getSchemaData($type);
        $this->assertSame(2, $data['version']);
        $this->assertSame('partial', $data['mode']);
        $this->assertEqualsCanonicalizing(['title', 'tags', 'isbn'], array_keys($data['properties']));
        $this->assertNull($data['files']);
    }

    public function testPatchOfAnUnknownTypeIsNotFound(): void
    {
        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$this->newLabel(), $this->getSchemaAdminToken(), ['mode' => 'auto']), 404);
    }

    public function testPatchResultIsValidated(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());

        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, $this->getSchemaAdminToken(), ['mode' => 'auto']), 400);
        $this->assertSame(1, $this->getSchemaData($type)['version']);
    }

    public function testPatchRequiresTheCapability(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, ['mode' => 'auto']);

        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, $this->getAdminWithoutCapabilityToken(), ['mode' => 'auto']), 403);
        $this->assertIsProblemResponse($this->runPatchRequest('/schema/'.$type, null, ['mode' => 'auto']), 403);
    }

    public function testDeleteResetsTheSchemaToItsDefault(): void
    {
        $type = $this->newLabel();
        $this->putSchema($type, $this->bookDefinition());

        $response = $this->runDeleteRequest('/schema/'.$type, $this->getSchemaAdminToken());

        $this->assertSame(204, $response->getStatusCode());
        $data = $this->getSchemaData($type);
        $this->assertSame('auto', $data['mode']);
        $this->assertSame(2, $data['version']);
        $this->assertSame('reset', $this->getRevisions($type)[0]['data']['action']);
    }

    public function testDeleteOfAnUnknownTypeIsNotFound(): void
    {
        $this->assertIsProblemResponse($this->runDeleteRequest('/schema/'.$this->newLabel(), $this->getSchemaAdminToken()), 404);
    }

    public function testDeleteRequiresTheCapability(): void
    {
        $this->assertIsProblemResponse($this->runDeleteRequest('/schema/Data', $this->getAdminWithoutCapabilityToken()), 403);
        $this->assertIsProblemResponse($this->runDeleteRequest('/schema/Data', null), 403);
    }

    public function testResetOfABuiltInSchemaKeepsTheBuiltInDefinition(): void
    {
        $this->runDeleteRequest('/schema/User', $this->getSchemaAdminToken());

        $data = $this->getSchemaData('User');
        $this->assertSame('partial', $data['mode']);
        $this->assertArrayHasKey('email', $data['properties']);
    }
}
