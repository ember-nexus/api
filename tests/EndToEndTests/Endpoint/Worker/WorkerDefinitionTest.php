<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class WorkerDefinitionTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    public function testWorkerCanBeCreatedReadChangedAndDeleted(): void
    {
        $name = $this->uniqueName('def');
        $type = $this->uniqueType('Def');

        $created = $this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [
            'name' => $name,
            'description' => 'creates renditions',
            'priority' => 5,
            'exclusiveKey' => 'renditions',
            'events' => ['create'],
            'types' => [$type, 'Image*'],
            'rule' => 'document.name != ""',
            'user' => self::RUNNER_ID,
        ]);
        $this->assertIsCreatedResponse($created);
        $id = $this->getUuidFromLocation($created);

        foreach ([$name, $id] as $key) {
            $response = $this->runGetRequest('/worker/'.$key, self::ADMIN_TOKEN);
            $this->assertSame(200, $response->getStatusCode());
            $body = $this->getBody($response);
            $this->assertSame(['type', 'id', 'data'], array_keys($body));
            $this->assertSame('Worker', $body['type']);
            $this->assertSame($id, $body['id']);
            $data = $body['data'];
            foreach (['createdAt', 'createdBy', 'updatedAt', 'updatedBy'] as $property) {
                $this->assertNotEmpty($data[$property], $property);
                unset($data[$property]);
            }
            $this->assertSame([
                'name' => $name,
                'description' => 'creates renditions',
                'enabled' => true,
                'priority' => 5,
                'exclusiveKey' => 'renditions',
                'events' => ['create'],
                'types' => [$type, 'Image*'],
                'rule' => 'document.name != ""',
                'renditions' => false,
                'user' => self::RUNNER_ID,
            ], $data);
        }

        $patched = $this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['enabled' => false, 'priority' => 7]);
        $this->assertNoContentResponse($patched);
        $body = $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data'];
        $this->assertFalse($body['enabled']);
        $this->assertSame(7, $body['priority']);
        $this->assertSame('renditions', $body['exclusiveKey'], 'PATCH keeps what it does not name.');

        $replaced = $this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, ['name' => $name, 'events' => ['delete'], 'types' => [$type], 'user' => null]);
        $this->assertNoContentResponse($replaced);
        $body = $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data'];
        $this->assertNull($body['exclusiveKey'], 'PUT resets what it does not name.');
        $this->assertNull($body['user'], 'PUT with the user null removes the RUNS_AS relation.');

        $list = $this->getBody($this->runGetRequest('/worker', self::ADMIN_TOKEN));
        $this->assertSame('_PartialCollection', $list['type']);
        $this->assertContains($id, array_column($list['nodes'], 'id'));

        $this->assertNoContentResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN));
        $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN), 404);
        $this->assertIsProblemResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN), 404);
    }

    public function testTheDataOfAResponseCanBeSentBack(): void
    {
        $name = $this->uniqueName('roundtrip');
        $this->defineWorker($name, $this->uniqueType('RoundTrip'));
        $data = $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data'];

        $this->assertNoContentResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, $data));
        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, $data));
    }

    public function testWorkerEndpointsNeedTheCapabilityOfTheToken(): void
    {
        $name = $this->uniqueName('cap');
        $type = $this->uniqueType('Cap');
        $this->defineWorker($name, $type);

        foreach ([self::ADMIN_NO_CAPABILITY_TOKEN, self::OUTSIDER_TOKEN, self::RUNNER_TOKEN] as $token) {
            $this->assertIsProblemResponse($this->runGetRequest('/worker', $token), 403);
            $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$name, $token), 403);
            $this->assertIsProblemResponse($this->runPutRequest('/worker/'.$name, $token, ['name' => $name, 'events' => ['create'], 'types' => [$type]]), 403);
            $this->assertIsProblemResponse($this->runPatchRequest('/worker/'.$name, $token, ['enabled' => false]), 403);
            $this->assertIsProblemResponse($this->runDeleteRequest('/worker/'.$name, $token), 403);
        }
        $this->assertIsProblemResponse($this->runGetRequest('/worker', null), 403);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidDefinitions(): array
    {
        return [
            'name differs from the path' => [['name' => 'other', 'events' => ['create'], 'types' => ['Data']]],
            'name which is too long' => [['name' => str_repeat('a', 37), 'events' => ['create'], 'types' => ['Data']]],
            'unknown event' => [['events' => ['postFoo'], 'types' => ['Data']]],
            'no events' => [['events' => [], 'types' => ['Data']]],
            'no types' => [['events' => ['create'], 'types' => []]],
            'invalid type pattern' => [['events' => ['create'], 'types' => ['not a type']]],
            'rule which does not compile' => [['events' => ['create'], 'types' => ['Data'], 'rule' => 'document.name ==']],
            'unknown property' => [['events' => ['create'], 'types' => ['Data'], 'speed' => 1]],
            'user which does not exist' => [['events' => ['create'], 'types' => ['Data'], 'user' => '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx']],
            'anonymous user' => [['events' => ['create'], 'types' => ['Data'], 'user' => self::ANONYMOUS_USER_ID]],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsAreRejected(array $body): void
    {
        $name = $this->uniqueName('invalid');
        $response = $this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, ['name' => $name, 'user' => null, ...$body]);

        $this->assertContains($response->getStatusCode(), [400, 404], (string) $response->getBody());
        $this->assertIsProblemResponse($response, $response->getStatusCode());
        $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN), 404);
    }

    public function testNamesAreUnique(): void
    {
        $name = $this->uniqueName('unique');
        $this->defineWorker($name, $this->uniqueType('Unique'));
        $other = $this->uniqueName('unique2');
        $otherId = $this->defineWorker($other, $this->uniqueType('Unique'));

        // workers are renamed through their id
        $response = $this->runPatchRequest('/worker/'.$otherId, self::ADMIN_TOKEN, ['name' => $name]);
        $this->assertIsProblemResponse($response, 409);
        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$otherId, self::ADMIN_TOKEN, ['name' => $this->uniqueName('renamed')]));
    }

    public function testPutReplacesTheUserOfTheWorker(): void
    {
        $name = $this->uniqueName('putuser');
        $type = $this->uniqueType('PutUser');
        $body = ['name' => $name, 'events' => ['create'], 'types' => [$type]];
        $user = fn (): mixed => $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data']['user'];

        $this->assertIsCreatedResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [...$body, 'user' => self::RUNNER_ID]));
        $this->assertSame(self::RUNNER_ID, $user());

        // the same user
        $this->assertNoContentResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [...$body, 'user' => self::RUNNER_ID]));
        $this->assertSame(self::RUNNER_ID, $user());

        // a different user replaces the previous one
        $this->assertNoContentResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [...$body, 'user' => self::RUNNER_TWO_ID]));
        $this->assertSame(self::RUNNER_TWO_ID, $user());
        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$name.'/next', self::RUNNER_TOKEN, []), 403);

        // null removes the user, leaving it out is rejected
        $this->assertNoContentResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [...$body, 'user' => null]));
        $this->assertNull($user());
        $this->assertNoContentResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, [...$body, 'user' => self::RUNNER_ID]));
        $this->assertIsProblemResponse($this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, $body), 400);
        $this->assertSame(self::RUNNER_ID, $user());

        // PATCH keeps the user if it does not name it, and checks it if it does
        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['user' => self::RUNNER_ID]));
        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['priority' => 3]));
        $this->assertSame(self::RUNNER_ID, $user());
        $this->assertIsProblemResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['user' => self::ANONYMOUS_USER_ID]), 400);
        $this->assertIsProblemResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['user' => $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['id']]), 400);
        $this->assertSame(self::RUNNER_ID, $user());
    }

    public function testGenericEndpointsCannotWriteWorkersOrTheirRelation(): void
    {
        $name = $this->uniqueName('managed');
        $workerId = $this->defineWorker($name, $this->uniqueType('Managed'));

        // POST / with the managed types: the type is reserved; for the relation the worker is not even visible, as it has
        // no owner
        foreach ([self::ADMIN_TOKEN, self::ADMIN_NO_CAPABILITY_TOKEN] as $token) {
            $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => 'Worker', 'data' => ['name' => 'generic']]), 400);
            $this->assertIsProblemResponse($this->runPostRequest('/', $token, ['type' => 'RUNS_AS', 'start' => $workerId, 'end' => self::RUNNER_TWO_ID]), 404);
        }

        // workers have no owner, so nobody has access to them or their relation
        $this->assertIsProblemResponse($this->runPatchRequest('/'.$workerId, self::ADMIN_TOKEN, ['enabled' => false]), 404);
        $this->assertIsProblemResponse($this->runPutRequest('/'.$workerId, self::ADMIN_TOKEN, ['name' => 'generic']), 404);
        $this->assertIsProblemResponse($this->runDeleteRequest('/'.$workerId, self::ADMIN_TOKEN), 404);
        $this->assertSame(self::RUNNER_ID, $this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data']['user']);
        $this->assertTrue($this->getBody($this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN))['data']['enabled']);
    }

    public function testQueueShowsTheStateOfTheWorker(): void
    {
        $name = $this->uniqueName('queue');
        $this->defineWorker($name, $this->uniqueType('Queue'));

        $response = $this->runGetRequest('/worker/'.$name.'/queue', self::ADMIN_TOKEN);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->getBody($response);
        $this->assertSame('_WorkerQueue', $body['type']);
        $this->assertSame(['high', 'normal', 'low'], array_keys($body['queued']));
        $this->assertSame(0, $body['inProgress']);
        $this->assertSame(0, $body['dead']);
        $this->assertSame(['completed', 'failed', 'declined', 'expired', 'dropped', 'dead', 'merged'], array_keys($body['jobs']));

        $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$name.'/queue', self::OUTSIDER_TOKEN), 403);
        $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$name.'/queue', 'tokenDoesNotExist'), 401);
        $this->assertIsProblemResponse($this->runGetRequest('/worker/'.$this->uniqueName('missing').'/queue', self::ADMIN_TOKEN), 404);
    }

    public function testChangedWorkersNeedAFreshEtag(): void
    {
        $name = $this->uniqueName('etag');
        $this->defineWorker($name, $this->uniqueType('Etag'));
        $etag = $this->runGetRequest('/worker/'.$name, self::ADMIN_TOKEN)->getHeaderLine('Etag');
        $this->assertNotSame('', $etag);

        $this->assertNoContentResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['priority' => 3], ['If-Match' => $etag]));
        $this->assertIsProblemResponse($this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['priority' => 4], ['If-Match' => $etag]), 412);
    }

    public function testJwksListsThePublicKeysOnly(): void
    {
        $response = $this->runGetRequest('/.well-known/jwks.json', null);

        $this->assertSame(200, $response->getStatusCode());
        $keys = $this->getBody($response)['keys'];
        $byKid = array_column($keys, null, 'kid');
        $this->assertArrayHasKey('test-a', $byKid);
        $this->assertArrayHasKey('test-b', $byKid);
        foreach ($keys as $key) {
            $this->assertSame(['kty' => 'OKP', 'crv' => 'Ed25519', 'alg' => 'Ed25519', 'use' => 'sig', 'kid' => $key['kid'], 'x' => $key['x']], $key);
        }
    }
}
