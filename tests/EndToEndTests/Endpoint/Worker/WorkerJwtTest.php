<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;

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

    public function testTokensDoNotCarryCapabilitiesAndCanNotDefineWorkers(): void
    {
        [$job] = $this->startJob();

        $this->assertIsProblemResponse($this->runWithJwt('GET', '/worker', $job['token']), 403);
    }
}
