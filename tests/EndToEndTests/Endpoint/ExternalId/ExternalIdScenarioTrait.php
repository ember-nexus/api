<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\ExternalId;

use App\Type\ExternalId;
use App\Type\Uuid;
use Psr\Http\Message\ResponseInterface;

/**
 * The scenario `endpoint.externalId` of the reference dataset. Its collections are shared by all tests, which run in
 * parallel: every test uses keys of its own.
 *
 * @mixin \App\Tests\EndToEndTests\BaseRequestTestCase
 */
trait ExternalIdScenarioTrait
{
    private const string OWNER = 'secret-token:NYP13fmKY5MQOzHshzu5ty';
    private const string WRITER = 'secret-token:juYinxVFqnnjqomve3hD6S';
    private const string READER = 'secret-token:aMVswctn3bl8aVGhers9VO';
    private const string OUTSIDER = 'secret-token:KIqj2cIYnOngKvty6JhKcf';
    private const string CUSTOMERS = '02IiNr0GQfxt2C4NIbvtdZKNoe8dTpPgXDma1';
    private const string ORDERS = '02IiNr0GQfxt2D5dtFJK84j0WMeBzyzTVmziY';
    private const string PLACED = '02IiNr0GQfxt2E8d9jjn4WSQbEFCHmb21s2xI';
    private const string CUSTOMER = '02IiNr0GQfxt2HkeYS2N2nuXOlUNQ3fqIU7t1';
    private const string ORDER = '02IiNr0GQfxt2ImxQP3G9uJNO5UMDMX236DCI';
    private const string PLACED_ORDER = '02IiNr0GQfxt2JpoTNGj1LhmJIzK0zBnwrSla';
    private const string OWNER_ID = '02IiNr0GQfxt25oRVzu35p1CHjmvAPg0hCX5V';

    private function randomKey(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * @param list<string> $key
     */
    private function externalId(string $collection, array $key): string
    {
        return ExternalId::fromKey(Uuid::fromString($collection), $key)->toString();
    }

    /**
     * @param list<string>         $key
     * @param array<string, mixed> $data
     *
     * @return string id of the new element
     */
    private function createRecord(string $collection, array $key, array $data = [], string $token = self::OWNER): string
    {
        $response = $this->runPostRequest('/', $token, ['externalId' => ['collection' => $collection, 'key' => $key], 'data' => $data]);
        $this->assertIsCreatedResponse($response);

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function getElement(string $path, string $token = self::OWNER): array
    {
        $response = $this->runRequest('GET', '/'.$path, $token);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->getBody($response);
    }

    private function assertStatus(int $status, ResponseInterface $response): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
    }
}
