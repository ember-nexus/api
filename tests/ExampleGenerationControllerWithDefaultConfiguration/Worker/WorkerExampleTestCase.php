<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Worker;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

abstract class WorkerExampleTestCase extends BaseRequestTestCase
{
    protected const string PATH_TO_ROOT = __DIR__.'/../../../';

    /** user with the role admin; the token carries the capability worker.define */
    protected const string ADMIN_TOKEN = 'secret-token:iHXMA3AqhiAWud9pw38hQv';
    protected const string WRITER_TOKEN = 'secret-token:Dl7pDGoss7H2PgPhaKMgFa';
    protected const string RUNNER_ID = '02IiNr0GQHMsdj5QkGaqAqfO8Nh08VPWUjnjS';
    protected const string RUNNER_TOKEN = 'secret-token:guUs3KFuJKXv9YMVqQ0XQu';
    protected const string OUTSIDER_TOKEN = 'secret-token:JuXpKApDwnIzPMhXz15In2';

    /** lines which differ per run: ids, timestamps, tokens and elements */
    protected const array VOLATILE = ['"id"', 'At"', '"token"', '"worker"', '"instance"', '"element"', '"normal"', '"high"', '"low"', '"data"', '"name"', '"created"', '"kid"', '"x"', 'is not in progress'];

    /**
     * @param string[] $ignore
     */
    protected function assertRecorded(ResponseInterface $response, string $endpoint, int $statusCode, bool $hasBody = false, array $ignore = []): void
    {
        $this->assertSame($statusCode, $response->getStatusCode(), (string) $response->getBody());
        $base = sprintf('tests/Recordings/api-endpoints/%s/%d-response-', $endpoint, $statusCode);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(self::PATH_TO_ROOT, $base.'header.txt', $response, ['ETag', 'Location', 'Content-Length']);
        if ($hasBody) {
            $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(self::PATH_TO_ROOT, $base.'body.json', $response, true, $ignore);
        }
    }

    /**
     * @param array<array-key, mixed> $extra
     */
    protected function defineWorker(string $name, array $extra = []): string
    {
        $response = $this->runPutRequest('/worker/'.$name, self::ADMIN_TOKEN, array_merge([
            'name' => $name,
            'events' => ['postCreate'],
            'types' => ['ExampleDocument'],
            'user' => self::RUNNER_ID,
        ], $extra));
        $this->assertContains($response->getStatusCode(), [201, 204], (string) $response->getBody());

        return $name;
    }

    /**
     * Defines a worker, creates a matching element and fetches its job.
     *
     * @return array<string, mixed> the job
     */
    protected function prepareJob(string $workerName): array
    {
        $data = json_decode((string) $this->prepareJobResponse($workerName)->getBody(), true);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * The response of `next` which hands out the job of a new element of a new worker.
     */
    protected function prepareJobResponse(string $workerName): ResponseInterface
    {
        $this->defineWorker($workerName);
        $response = $this->runPostRequest('/', self::WRITER_TOKEN, ['type' => 'ExampleDocument', 'data' => ['name' => 'Quarterly report']]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        for ($try = 0; $try < 20; ++$try) {
            $next = $this->runPostRequest('/worker/'.$workerName.'/next', self::RUNNER_TOKEN, []);
            if (200 === $next->getStatusCode()) {
                return $next;
            }
            $this->assertSame(204, $next->getStatusCode(), (string) $next->getBody());
            usleep(250000);
        }
        $this->fail('The worker did not get a job.');
    }
}
