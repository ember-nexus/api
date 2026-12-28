<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The verification of job tokens. The tokens are signed here with the keys of tests/EndToEndTests: key A is the signing
 * key of the API, key B only verifies.
 */
class WorkerJwtTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    /**
     * @return array{0: array<string, mixed>, 1: string} the job and the id of its element
     */
    private function startJob(): array
    {
        $name = $this->uniqueName('jwt');
        $type = $this->uniqueType('Jwt');
        $this->defineWorker($name, $type);
        $elementId = $this->createTyped($type);

        return [$this->waitForJob($name), $elementId];
    }

    public function testTokensSignedWithTheVerifyOnlyKeyAreAccepted(): void
    {
        [$job, $elementId] = $this->startJob();

        $token = $this->signJwt($this->jobClaims($job), 'test-b');

        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $token)->getStatusCode());
        $this->assertSame(200, $this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $token)->getStatusCode());
    }

    public function testTokensWhichAreBrokenAreRejected(): void
    {
        [$job, $elementId] = $this->startJob();
        $claims = $this->jobClaims($job);
        $publicKey = (string) file_get_contents(__DIR__.'/../../jwt/test-a.public.pem');
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $hs256Input = $encode(['alg' => 'HS256', 'typ' => 'JWT', 'kid' => 'test-a']).'.'.$encode($claims);
        $noneInput = $encode(['alg' => 'none', 'typ' => 'JWT', 'kid' => 'test-a']).'.'.$encode($claims);
        $valid = $this->signJwt($claims);
        [$header, $payload, $signature] = explode('.', $valid);

        $tokens = [
            'unknown kid' => $this->signJwt($claims, 'test-unknown', signatureKid: 'test-a'),
            'alg none' => $noneInput.'.',
            'alg none with signature' => $noneInput.'.'.$signature,
            'HS256 signed with the public key' => $hs256Input.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $hs256Input, $publicKey, true)), '+/', '-_'), '='),
            'alg EdDSA' => $this->signJwt($claims, headerOverrides: ['alg' => 'EdDSA']),
            'alg RS256' => $this->signJwt($claims, headerOverrides: ['alg' => 'RS256']),
            'wrong type' => $this->signJwt($claims, headerOverrides: ['typ' => 'at+jwt']),
            'critical header' => $this->signJwt($claims, headerOverrides: ['crit' => ['exp']]),
            'expired' => $this->signJwt([...$claims, 'iat' => time() - 100, 'exp' => time() - 10]),
            'issued in the future' => $this->signJwt([...$claims, 'iat' => time() + 3600, 'exp' => time() + 4000]),
            'other issuer' => $this->signJwt([...$claims, 'iss' => 'someone-else']),
            'no expiration' => $this->signJwt(array_diff_key($claims, ['exp' => 1])),
            'no subject' => $this->signJwt(array_diff_key($claims, ['sub' => 1])),
            'no job' => $this->signJwt(array_diff_key($claims, ['job' => 1])),
            'no worker' => $this->signJwt(array_diff_key($claims, ['worker' => 1])),
            'no attempt' => $this->signJwt(array_diff_key($claims, ['attempt' => 1])),
            'no scope' => $this->signJwt(array_diff_key($claims, ['scope' => 1])),
            'job which does not exist' => $this->signJwt([...$claims, 'job' => '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx']),
            'wrong attempt' => $this->signJwt([...$claims, 'attempt' => 2]),
            'wrong worker' => $this->signJwt([...$claims, 'worker' => '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx']),
            'tampered payload' => $header.'.'.$encode([...$claims, 'scope' => ['elements' => [self::WRITER_ID]]]).'.'.$signature,
            'broken signature' => $header.'.'.$payload.'.'.substr($signature, 0, -4).'AAAA',
            'two segments' => $header.'.'.$payload,
            'no token at all' => 'not.a.token',
        ];
        foreach ($tokens as $description => $token) {
            $response = $this->runWithJwt('GET', '/'.$elementId, $token);
            $this->assertSame(401, $response->getStatusCode(), $description);
            $this->assertIsProblemResponse($response, 401);
        }
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $valid)->getStatusCode());
    }

    public function testJobEndpointsAnswerConflictsForTheWrongAttempt(): void
    {
        [$job] = $this->startJob();

        $token = $this->signJwt($this->jobClaims($job, ['attempt' => 2]));

        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $token), 409);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $token), 409);
        $this->assertNoContentResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']));
    }

    #[Group('serial')]
    public function testKillSwitchOfAKeyRejectsItsTokensOnly(): void
    {
        [$job, $elementId] = $this->startJob();
        $tokenB = $this->signJwt($this->jobClaims($job), 'test-b');
        $redis = $this->getRedis();
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $tokenB)->getStatusCode());

        $redis->set('jwt:kill:kid:test-b', '1');
        try {
            $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $tokenB), 401);
            $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $job['token'])->getStatusCode(), 'Tokens of key A are not affected.');
        } finally {
            $redis->del(['jwt:kill:kid:test-b']);
        }
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $tokenB)->getStatusCode());
    }

    public function testSubjectAndScopeHaveToBeTheOnesOfTheJob(): void
    {
        [$job, $elementId] = $this->startJob();
        $other = $this->createTyped($this->uniqueType('Other'));

        foreach ([
            'other subject' => ['sub' => self::WRITER_ID],
            'other element' => ['scope' => ['elements' => [$other]]],
            'additional element' => ['scope' => ['elements' => [$elementId, $other]]],
        ] as $description => $override) {
            $token = $this->signJwt($this->jobClaims($job, $override));
            $this->assertSame(401, $this->runWithJwt('GET', '/'.$elementId, $token)->getStatusCode(), $description);
            $this->assertSame(401, $this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $token)->getStatusCode(), $description);
        }
    }

    public function testDisablingAWorkerRevokesTheTokensOfItsRunningJobs(): void
    {
        $name = $this->uniqueName('revoke');
        $type = $this->uniqueType('Revoke');
        $this->defineWorker($name, $type);
        $elementId = $this->createTyped($type);
        $job = $this->waitForJob($name);
        $assertStatus = function (int $data, string $description) use ($job, $elementId): void {
            $this->assertSame($data, $this->runWithJwt('GET', '/'.$elementId, $job['token'])->getStatusCode(), $description);
        };
        $assertStatus(200, 'active');

        $this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['enabled' => false]);
        $assertStatus(401, 'disabled');
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']), 401);

        $this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['enabled' => true]);
        $assertStatus(200, 'enabled again');

        $this->runPatchRequest('/worker/'.$name, self::ADMIN_TOKEN, ['user' => self::RUNNER_TWO_ID]);
        $assertStatus(401, 'other user');
    }

    public function testDeletingAWorkerRevokesItsTokensAndRemovesItsJobs(): void
    {
        $name = $this->uniqueName('delete');
        $type = $this->uniqueType('Delete');
        $workerId = $this->defineWorker($name, $type);
        $this->createTyped($type);
        $job = $this->waitForJob($name);
        $waiting = $this->createTyped($type);
        $redis = $this->getRedis();
        $this->assertSame(1, $redis->exists('workers:pending:'.$workerId.':'.$waiting));

        $this->assertNoContentResponse($this->runDeleteRequest('/worker/'.$name, self::ADMIN_TOKEN));

        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']), 401);
        $this->assertSame(0, $redis->exists('workers:pending:'.$workerId.':'.$waiting));
        sleep(3); // the reminder of the job comes back
        $this->runWorkerCron();
        $this->assertSame(0, $redis->exists('workers:job:'.$job['id']));
    }

    #[Group('serial')]
    public function testKilledKeysAreNotPublished(): void
    {
        $redis = $this->getRedis();
        $redis->set('jwt:kill:kid:test-b', '1');
        try {
            $keys = $this->getBody($this->runGetRequest('/.well-known/jwks.json', null))['keys'];
            $this->assertSame(['test-a'], array_column($keys, 'kid'));
        } finally {
            $redis->del(['jwt:kill:kid:test-b']);
        }
    }

    public function testJobTokensHaveNoTokenElement(): void
    {
        [$job] = $this->startJob();

        $this->assertIsProblemResponse($this->runWithJwt('GET', '/token', $job['token']), 403);
    }

    public function testJobTokensCanNotFetchFurtherJobs(): void
    {
        $name = $this->uniqueName('further');
        $type = $this->uniqueType('Further');
        $this->defineWorker($name, $type);
        $this->createTyped($type);
        $job = $this->waitForJob($name);
        $this->createTyped($type);

        $this->assertIsProblemResponse($this->runPostRequest('/worker/'.$name.'/next', $job['token'], []), 403);
    }

    #[Group('serial')]
    public function testKillingAKeyRejectsTheTokensIssuedForItsTokens(): void
    {
        [$job, $elementId] = $this->startJob();
        $tokenB = $this->signJwt($this->jobClaims($job), 'test-b');
        $heartbeat = $this->getBody($this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $tokenB));
        $this->assertSame(['test-b'], $this->claimsOf($heartbeat['token'])['kids']);
        $second = $this->getBody($this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $heartbeat['token']));
        $redis = $this->getRedis();

        $redis->set('jwt:kill:kid:test-b', '1');
        try {
            $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $heartbeat['token']), 401);
            $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $second['token']), 401);
            $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $job['token'])->getStatusCode());
        } finally {
            $redis->del(['jwt:kill:kid:test-b']);
        }
    }

    #[Group('serial')]
    public function testTheKillSwitchOfAllRejectsEveryTokenAndStopsIssuingThem(): void
    {
        $name = $this->uniqueName('killall');
        $type = $this->uniqueType('KillAll');
        $this->defineWorker($name, $type);
        $elementId = $this->createTyped($type);
        $job = $this->waitForJob($name);
        $this->createTyped($type);
        $redis = $this->getRedis();

        $redis->set('jwt:kill:all', '1');
        try {
            $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $job['token']), 401);
            $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/heartbeat', $job['token']), 401);
            $this->assertSame(503, $this->runPostRequest('/worker/'.$name.'/next', self::RUNNER_TOKEN, [])->getStatusCode());
            $this->assertSame([], $this->getBody($this->runGetRequest('/.well-known/jwks.json', null))['keys']);
        } finally {
            $redis->del(['jwt:kill:all']);
        }
        $this->assertNotNull($this->next($name), 'The waiting job was not lost.');
    }

    public function testDeletingTheUserOfAWorkerRevokesItsTokens(): void
    {
        $email = $this->uniqueName('worker-user').'@worker.localhost.dev';
        $register = $this->runPostRequest('/register', null, ['type' => 'User', 'password' => '1234', 'uniqueUserIdentifier' => $email]);
        $this->assertIsCreatedResponse($register);
        $userId = $this->getUuidFromLocation($register);
        $userToken = $this->getBody($this->runPostRequest('/token', null, ['type' => 'Token', 'password' => '1234', 'uniqueUserIdentifier' => $email]))['token'];
        $name = $this->uniqueName('orphan');
        $type = $this->uniqueType('Orphan');
        $this->defineWorker($name, $type, ['user' => $userId]);
        $elementId = $this->createTyped($type);
        $job = $this->waitForJob($name, $userToken);
        $this->assertSame(200, $this->runWithJwt('GET', '/'.$elementId, $job['token'])->getStatusCode());

        $this->assertNoContentResponse($this->runDeleteRequest('/'.$userId, $userToken));

        $this->assertIsProblemResponse($this->runWithJwt('GET', '/'.$elementId, $job['token']), 401);
        $this->assertIsProblemResponse($this->runWithJwt('POST', '/job/'.$job['id'].'/complete', $job['token']), 401);
    }

    public function testTokensDoNotCarryCapabilitiesAndCanNotDefineWorkers(): void
    {
        [$job] = $this->startJob();

        $this->assertIsProblemResponse($this->runWithJwt('GET', '/worker', $job['token']), 403);
    }
}
