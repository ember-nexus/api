<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use Predis\Client as RedisClient;
use Psr\Http\Message\ResponseInterface;

/**
 * Users, tokens and helpers of the end-to-end tests of workers. The users and tokens are the ones of the reference
 * dataset scenario `endpoint.worker`. The tests of one class use their own worker names, element types and
 * exclusive keys, so that they can run in parallel with all other tests.
 *
 * The API of the tests has short durations configured (tests/EndToEndTests/configuration.yml) and the keys A (signs) and
 * B (verifies only) of tests/EndToEndTests/jwt. Waiting is polling, never a fixed sleep.
 *
 * @mixin \App\Tests\EndToEndTests\BaseRequestTestCase
 */
trait WorkerTestTrait
{
    /** the user `admin` has the role admin; ADMIN_TOKEN carries the capability worker.define, the other one does not */
    private const string ADMIN_TOKEN = 'secret-token:iHXMA3AqhiAWud9pw38hQv';
    private const string ADMIN_NO_CAPABILITY_TOKEN = 'secret-token:Xpytw8p1qL33i8M0zhS7SK';
    /** writes the elements which the workers handle */
    private const string WRITER_ID = '02IiNr0GQHMsdhVOm6I0atqkXswSARndqDicr';
    private const string WRITER_TOKEN = 'secret-token:Dl7pDGoss7H2PgPhaKMgFa';
    /** the users which workers run as */
    private const string RUNNER_ID = '02IiNr0GQHMsdj5QkGaqAqfO8Nh08VPWUjnjS';
    private const string RUNNER_TOKEN = 'secret-token:guUs3KFuJKXv9YMVqQ0XQu';
    private const string RUNNER_TWO_ID = '02IiNr0GQHMsdk74tMrH0xFdIyzC1HVRBvrSH';
    private const string RUNNER_TWO_TOKEN = 'secret-token:S9rG6tV7c0uhBfbMC0m4jf';
    /** a user which has no worker */
    private const string OUTSIDER_ID = '02IiNr0GQHMsdl8CLzwh9XAxf0nmU6ocIoZiA';
    private const string OUTSIDER_TOKEN = 'secret-token:JuXpKApDwnIzPMhXz15In2';
    private const string ANONYMOUS_USER_ID = '02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr';

    private const int POLL_TIMEOUT_IN_SECONDS = 30;

    /**
     * A name which is unique for the test run, at most 36 characters.
     */
    private function uniqueName(string $prefix): string
    {
        return substr($prefix.'-'.bin2hex(random_bytes(6)), 0, 36);
    }

    /**
     * An element type which is unique for the test run, so that workers of other tests never match its elements.
     */
    private function uniqueType(string $prefix): string
    {
        return $prefix.bin2hex(random_bytes(5));
    }

    /**
     * @param array<string, mixed> $worker properties of the worker, `name`, `events` and `user` get defaults
     *
     * @return string the id of the worker
     */
    private function defineWorker(string $name, string $type, array $worker = [], string $token = self::ADMIN_TOKEN): string
    {
        $body = [
            'name' => $name,
            'enabled' => true,
            'events' => ['postCreate', 'postUpdate'],
            'types' => [$type],
            'user' => self::RUNNER_ID,
            ...$worker,
        ];
        $response = $this->runPutRequest('/worker/'.$name, $token, $body);
        $this->assertContains($response->getStatusCode(), [201, 204], (string) $response->getBody());
        $created = $this->getBody($this->runGetRequest('/worker/'.$name, $token));

        return $created['id'];
    }

    private function createTyped(string $type, array $data = [], string $token = self::WRITER_TOKEN, array $headers = []): string
    {
        $response = $this->runRequest('POST', '/', $token, ['type' => $type, 'data' => ['name' => 'worker test', ...$data]], $headers);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->getUuidFromLocation($response);
    }

    /**
     * @return array<string, mixed>|null the job of the response of `next`
     */
    private function next(string $worker, string $token = self::RUNNER_TOKEN): ?array
    {
        $response = $this->runPostRequest(sprintf('/worker/%s/next', $worker), $token, []);
        if (204 === $response->getStatusCode()) {
            return null;
        }
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->getBody($response);
        $this->assertSame('_Job', $body['type']);

        return $body;
    }

    /**
     * Asks for jobs until one is handed out, the cron command runs in between as it would in the background.
     *
     * @return array<string, mixed>
     */
    private function waitForJob(string $worker, string $token = self::RUNNER_TOKEN, bool $runCron = false): array
    {
        $deadline = time() + self::POLL_TIMEOUT_IN_SECONDS;
        do {
            $job = $this->next($worker, $token);
            if (null !== $job) {
                return $job;
            }
            if ($runCron) {
                $this->runWorkerCron();
            }
            usleep(200_000);
        } while (time() < $deadline);
        $this->fail(sprintf("The worker '%s' got no job within %d seconds.", $worker, self::POLL_TIMEOUT_IN_SECONDS));
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runWorkerCron(): array
    {
        $output = [];
        $exitCode = 0;
        \Safe\exec('DISABLE_CRON=0 php bin/console cron:worker-jobs --drain 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimsOf(string $jwt): array
    {
        return \Safe\json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    }

    private function runWithJwt(string $method, string $uri, string $jwt, ?array $data = null): ResponseInterface
    {
        return $this->runRequest($method, $uri, $jwt, $data);
    }

    private function getRedis(): RedisClient
    {
        return new RedisClient($_ENV['REDIS_AUTH']);
    }

    /**
     * Signs a JWT like the API does, with the key of the folder tests/EndToEndTests/jwt (A) or jwt-fixtures (B).
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $headerOverrides
     */
    private function signJwt(array $claims, string $kid = 'test-a', array $headerOverrides = [], ?string $signatureKid = null): string
    {
        $header = ['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => $kid, ...$headerOverrides];
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $input = $encode($header).'.'.$encode($claims);
        $signatureKid ??= $kid;
        $folder = 'test-b' === $signatureKid ? __DIR__.'/../../jwt-fixtures' : __DIR__.'/../../jwt';
        $pem = file_get_contents(sprintf('%s/%s.private.pem', $folder, $signatureKid));
        $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $pem));
        $seed = substr($der, -32);
        $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));

        return $input.'.'.rtrim(strtr(base64_encode(sodium_crypto_sign_detached($input, $secretKey)), '+/', '-_'), '=');
    }

    /**
     * The claims of a valid job token with the changes given.
     *
     * @param array<string, mixed> $job            the job of `next`
     * @param array<string, mixed> $claimOverrides
     *
     * @return array<string, mixed>
     */
    private function jobClaims(array $job, array $claimOverrides = []): array
    {
        return [
            ...$this->claimsOf($job['token']),
            ...$claimOverrides,
        ];
    }
}
