<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Schema;

use App\Tests\EndToEndTests\Endpoint\User\UserRolesTestTrait;
use Psr\Http\Message\ResponseInterface;

/**
 * Tokens of the user of the reference dataset scenario `endpoint.user.roles` who has the role admin (`*`).
 *
 * @mixin \App\Tests\EndToEndTests\BaseRequestTestCase
 */
trait SchemaTestTrait
{
    use UserRolesTestTrait;

    /** @var array<string, string> */
    private static array $schemaTestTokens = [];

    /**
     * Token with the capability `schema.manage` of a user who holds it through the role admin.
     */
    private function getSchemaAdminToken(): string
    {
        return self::$schemaTestTokens['manage'] ??= $this->createTokenWithCapabilities(self::ADMIN_EMAIL, ['schema.manage']);
    }

    /**
     * Token of the same user without any capability, which is not allowed to manage schemas even though the user is.
     */
    private function getAdminWithoutCapabilityToken(): string
    {
        return self::$schemaTestTokens['none'] ??= $this->createTokenWithCapabilities(self::ADMIN_EMAIL, []);
    }

    /**
     * @return array{id: string, email: string, token: string}
     */
    private function registerSchemaTestUser(string $prefix = 'schema'): array
    {
        $email = sprintf('%s-%s@localhost.dev', $prefix, bin2hex(random_bytes(6)));
        $response = $this->runPostRequest('/register', null, [
            'type' => 'User',
            'password' => '1234',
            'uniqueUserIdentifier' => $email,
        ]);
        $this->assertIsCreatedResponse($response);

        return ['id' => $this->getUuidFromLocation($response), 'email' => $email, 'token' => $this->createTokenWithCapabilities($email, [])];
    }

    /**
     * Node label which was not used before.
     */
    private function newLabel(string $prefix = 'Sch'): string
    {
        return $prefix.bin2hex(random_bytes(5));
    }

    /**
     * Relation type which was not used before.
     */
    private function newRelationType(string $prefix = 'SCH'): string
    {
        return $prefix.'_'.strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * @return array<string, mixed>
     */
    private function bookDefinition(): array
    {
        return [
            'mode' => 'partial',
            'properties' => [
                'title' => ['type' => 'string', 'required' => true],
                'year' => ['type' => 'integer'],
                'tags' => ['type' => 'list', 'items' => ['type' => 'keyword']],
            ],
            'files' => ['maxSize' => 1024, 'mimeTypes' => ['image/*']],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function putSchema(string $type, array $definition, ?string $token = null): ResponseInterface
    {
        return $this->runPutRequest('/schema/'.$type, $token ?? $this->getSchemaAdminToken(), $definition);
    }

    /**
     * @param string|false|null $token false: token of the schema manager, null: no token
     *
     * @return array<string, mixed>
     */
    private function getSchemaData(string $type, string|false|null $token = false): array
    {
        $response = $this->runGetRequest('/schema/'.$type, false === $token ? $this->getSchemaAdminToken() : $token);
        $this->assertIsNodeResponse($response, 'Schema');

        return $this->getBody($response)['data'];
    }

    /**
     * @return list<array<string, mixed>> the revisions of the schema, newest first
     */
    private function getRevisions(string $type, string|false|null $token = false): array
    {
        $response = $this->runGetRequest(sprintf('/schema/%s/revisions', $type), false === $token ? $this->getSchemaAdminToken() : $token);
        $this->assertIsCollectionResponse($response);

        return $this->getBody($response)['nodes'];
    }

    /**
     * Gives the admin user read access to the node, which schema managers may do for schemas and revisions without
     * having access to them.
     */
    private function grantAdminAccess(string $nodeId, string $accessType = 'READ'): void
    {
        $response = $this->runPostRequest('/', $this->getSchemaAdminToken(), [
            'type' => sprintf('HAS_%s_ACCESS', $accessType),
            'start' => self::ADMIN_ID,
            'end' => $nodeId,
        ]);
        $this->assertSame(201, $response->getStatusCode());
    }
}
