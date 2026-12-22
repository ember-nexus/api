<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests;

use App\Factory\S3ClientFactory;
use AsyncAws\S3\S3Client;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use GuzzleHttp\Client;
use InvalidArgumentException;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface as CypherClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Process\Process;

/**
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
abstract class BaseRequestTestCase extends TestCase
{
    /**
     * @var string[] IGNORED_HEAD_HEADERS
     */
    private const array IGNORED_HEAD_HEADERS = ['X-Debug-Token', 'X-Debug-Token-Link', 'Date'];

    public function runGetRequest(string $uri, ?string $token, ?array $headers = []): ResponseInterface
    {
        // tests run in parallel: collections which contain data of other tests (e.g. GET /schema) can change between
        // both requests, which changes their ETag; the pair is repeated then
        for ($attempt = 1;; ++$attempt) {
            $headRequest = $this->runRequest('HEAD', $uri, $token, headers: $headers);
            $getRequest = $this->runRequest('GET', $uri, $token, headers: $headers);
            if ($attempt >= 5 || $headRequest->getHeader('Etag') === $getRequest->getHeader('Etag')) {
                break;
            }
        }

        $headHeaders = $headRequest->getHeaders();
        $getHeaders = $getRequest->getHeaders();
        foreach ($headHeaders as $key => $value) {
            $this->assertArrayHasKey($key, $getHeaders);
            if (in_array($key, self::IGNORED_HEAD_HEADERS)) {
                continue;
            }
            if ('Vary' === $key) {
                // the server compresses bodies of GET responses and adds `Accept-Encoding`, HEAD responses have no body
                $withoutEncoding = static fn (array $values): array => array_values(array_filter(array_map('trim', explode(',', implode(',', $values))), static fn (string $token): bool => 'Accept-Encoding' !== $token));
                $this->assertSame($withoutEncoding($value), $withoutEncoding($getHeaders[$key]));
                continue;
            }
            $this->assertSame($value, $getHeaders[$key]);
        }

        return $getRequest;
    }

    public function runPostRequest(string $uri, ?string $token, array $data, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('POST', $uri, $token, $data, $headers);
    }

    public function runPutRequest(string $uri, ?string $token, array $data, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('PUT', $uri, $token, $data, $headers);
    }

    public function runPatchRequest(string $uri, ?string $token, array $data, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('PATCH', $uri, $token, $data, $headers);
    }

    public function runDeleteRequest(string $uri, ?string $token, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('DELETE', $uri, $token, headers: $headers);
    }

    public function runOptionsRequest(string $uri, ?string $token, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('OPTIONS', $uri, $token, headers: $headers);
    }

    public function runHeadRequest(string $uri, ?string $token, ?array $headers = []): ResponseInterface
    {
        return $this->runRequest('HEAD', $uri, $token, headers: $headers);
    }

    public function runRequest(string $method, string $uri, ?string $token = null, ?array $data = null, ?array $headers = []): ResponseInterface
    {
        $client = new Client([
            'base_uri' => $_ENV['API_DOMAIN'],
            'http_errors' => false,
        ]);

        $options = [
            'headers' => $headers,
        ];
        if (null !== $token) {
            $options['headers']['Authorization'] = sprintf(
                'Bearer %s',
                $token
            );
        }

        if (null !== $data) {
            $options['headers']['Content-Type'] = 'application/json; charset=utf-8';
            $options['body'] = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $client->request(
            $method,
            $uri,
            $options
        );
    }

    /**
     * @param resource $body
     */
    public function runUploadRequest(string $method, string $uri, $body, ?string $token = null, ?array $headers = []): ResponseInterface
    {
        $client = new Client([
            'base_uri' => $_ENV['API_DOMAIN'],
            'http_errors' => false,
        ]);

        $options = [
            'headers' => $headers,
            'body' => $body,
        ];
        if (null !== $token) {
            $options['headers']['Authorization'] = sprintf(
                'Bearer %s',
                $token
            );
        }

        return $client->request(
            $method,
            $uri,
            $options
        );
    }

    public function getBody(ResponseInterface $response): array
    {
        return \Safe\json_decode((string) $response->getBody(), true);
    }

    public function assertArrayHasNoNullValues(array $array): void
    {
        foreach ($array as $value) {
            $this->assertNotNull($value);
        }
    }

    public function assertIsCollectionResponse(ResponseInterface $response, ?int $countNodes = null, ?int $countRelations = null): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertSame('_PartialCollection', $body['type']);
        $this->assertArrayHasKey('id', $body);
        $this->assertIsNumeric($body['totalNodes']);
        $this->assertIsArray($body['links']);
        $this->assertArrayHasKey('first', $body['links']);
        $this->assertArrayHasKey('previous', $body['links']);
        $this->assertArrayHasKey('next', $body['links']);
        $this->assertArrayHasKey('last', $body['links']);
        $this->assertIsArray($body['nodes']);
        $this->assertIsArray($body['relations']);
        if ($countNodes) {
            $this->assertCount($countNodes, $body['nodes']);
        }
        if ($countRelations) {
            $this->assertCount($countRelations, $body['relations']);
        }
    }

    /**
     * @param string[] $elementIds
     */
    public function assertIsElementCollectionResponse(ResponseInterface $response, ?int $countElements = null, array $elementIds = []): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertSame('_PartialElementCollection', $body['type']);
        $this->assertArrayHasKey('id', $body);
        $this->assertIsNumeric($body['totalElements']);
        $this->assertIsArray($body['links']);
        $this->assertArrayHasKey('first', $body['links']);
        $this->assertArrayHasKey('previous', $body['links']);
        $this->assertArrayHasKey('next', $body['links']);
        $this->assertArrayHasKey('last', $body['links']);
        $this->assertIsArray($body['elements']);
        if ($countElements) {
            $this->assertCount($countElements, $body['elements']);
        }
        foreach ($elementIds as $elementId) {
            foreach ($body['elements'] as $element) {
                if ($element['id'] === $elementId) {
                    continue 2;
                }
            }
            $this->fail(sprintf(
                "Element with UUID '%s' not found.",
                $elementId
            ));
        }
    }

    public function assertIsSearchResultResponse(ResponseInterface $response): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertSame('_SearchResultResponse', $body['type']);
        $this->assertArrayHasKey('results', $body);
        $this->assertIsArray($body['results']);
    }

    public function assertIsNodeResponse(ResponseInterface $response, string $type): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertSame($type, $body['type']);
        $this->assertArrayHasKey('id', $body);
        $this->assertArrayHasKey('data', $body);
        $this->assertIsArray($body['data']);
    }

    public function assertIsRelationResponse(ResponseInterface $response, string $type): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame('application/json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertSame($type, $body['type']);
        $this->assertArrayHasKey('id', $body);
        $this->assertArrayHasKey('data', $body);
        $this->assertArrayHasKey('start', $body);
        $this->assertArrayHasKey('end', $body);
        $this->assertIsArray($body['data']);
    }

    public function assertIsBinaryStreamResponse(ResponseInterface $response, string $expectedMimeType): void
    {
        $this->assertSame(200, $response->getStatusCode());

        $contentTypeHeaders = $response->getHeader('content-type');
        if (1 !== count($contentTypeHeaders)) {
            $this->fail(sprintf('Expected to find one content-type header in response, got %d.', count($contentTypeHeaders)));
        }
        $contentTypeHeader = $contentTypeHeaders[0];
        $responseMimeType = strtolower(explode(';', $contentTypeHeader)[0]);

        $this->assertSame(strtolower($expectedMimeType), $responseMimeType);
        $this->assertCount(1, $response->getHeader('Content-Disposition'));
    }

    public function assertIsProblemResponse(ResponseInterface $response, int $status): void
    {
        $this->assertSame($status, $response->getStatusCode());

        $this->assertSame('application/problem+json; charset=utf-8', $response->getHeader('content-type')[0]);

        $body = \Safe\json_decode((string) $response->getBody(), true);

        $this->assertArrayHasKey('type', $body);
        $this->assertStringStartsWith('http', $body['type']);
        $this->assertArrayHasKey('title', $body);
        if (array_key_exists('detail', $body)) {
            $this->assertNotEmpty($body['detail']);
        }
        $this->assertArrayHasKey('status', $body);
        $this->assertSame($status, $body['status']);

        $typeDetailResponse = $this->runGetRequest($body['type'], null);
        $this->assertSame(
            200,
            $typeDetailResponse->getStatusCode(),
            sprintf(
                'Expected error type detail page with URL %s to be available, got HTTP status code %d.',
                $body['type'],
                $typeDetailResponse->getStatusCode()
            )
        );
    }

    public function assertIsCreatedResponse(ResponseInterface $response, bool $requireLocation = true): void
    {
        $this->assertSame(201, $response->getStatusCode());
        $this->assertEmpty((string) $response->getBody());
        if ($requireLocation) {
            $this->assertIsString($response->getHeader('Location')[0]);
        }
    }

    public function assertNoContentResponse(ResponseInterface $response, bool $hasHeader = false): void
    {
        $this->assertSame(204, $response->getStatusCode());
        $this->assertEmpty((string) $response->getBody());
        $this->assertSame($hasHeader, $response->hasHeader('Location'));
    }

    public function assertNotModifiedResponse(ResponseInterface $response): void
    {
        $this->assertSame(304, $response->getStatusCode());
        $this->assertEmpty((string) $response->getBody());
        $this->assertFalse($response->hasHeader('Location'));
    }

    public function assertIsDeletedResponse(ResponseInterface $response): void
    {
        $this->assertSame(204, $response->getStatusCode());
        $this->assertEmpty((string) $response->getBody());
        $this->assertFalse($response->hasHeader('Location'));
    }

    public function assertIsTextResponse(ResponseInterface $response, int $status): void
    {
        $this->assertSame($status, $response->getStatusCode());

        $this->assertSame('text/plain; charset=utf-8', $response->getHeader('content-type')[0]);
    }

    public function assertHasSingleOwner(string $token, string $childId, string $parentId): void
    {
        $parentsResponse = $this->runGetRequest(
            sprintf('/%s/parents', $childId),
            $token
        );
        $this->assertIsCollectionResponse($parentsResponse);
        $parentsResponseData = json_decode((string) $parentsResponse->getBody(), true);
        $this->assertSame(1, $parentsResponseData['totalNodes']);
        $this->assertSame($parentId, $parentsResponseData['nodes'][0]['id']);
        $this->assertSame('OWNS', $parentsResponseData['relations'][0]['type']);
    }

    public function assertIsCreatedBy(string $token, string $nodeId, string $userId): void
    {
        $response = $this->runGetRequest(sprintf('/%s', $nodeId), $token);
        $this->assertSame(200, $response->getStatusCode());
        $data = $this->getBody($response)['data'];
        $this->assertArrayHasKey('createdBy', $data, sprintf('Element %s has no createdBy property.', $nodeId));
        $this->assertSame($userId, $data['createdBy']);
    }

    public function assertIsTokenWithState(ResponseInterface $response, string $state): void
    {
        $this->assertIsNodeResponse($response, 'Token');
        $tokenBody = $this->getBody($response);
        $this->assertSame($state, $tokenBody['data']['state']);
    }

    public function getEtagOfElement(string $token, string $id, string $additionalPath, ?string $shouldEtag = null): string
    {
        $response = $this->runGetRequest(
            sprintf('/%s%s', $id, $additionalPath),
            $token
        );
        $etag = $response->getHeader('Etag')[0];
        if ($shouldEtag) {
            $this->assertSame($shouldEtag, $etag);
        }

        return $etag;
    }

    public function getUuidFromLocation(ResponseInterface $response): string
    {
        $location = $response->getHeader('Location')[0];

        return array_reverse(explode('/', $location))[0];
    }

    /**
     * The response of a request which completed a resumable upload: the file is not created yet, so the upload is
     * finalizing; afterwards the worker is run and the upload has to end in the given state.
     */
    public function assertAcceptedAndFinalize(ResponseInterface $response, string $uploadId, string $expectedState = 'completed', string $token = 'secret-token:1nc1pFdBO2QLYRMMvULgtQ'): void
    {
        $this->assertSame(202, $response->getStatusCode());
        $this->assertEmpty((string) $response->getBody());
        $this->assertFalse($response->hasHeader('Location'));
        $this->assertSame('?1', $response->getHeader('Upload-Complete')[0]);
        $this->assertSame('finalizing', $response->getHeader('Upload-Finalization-State')[0]);
        $this->assertSame($expectedState, $this->finalizeUpload($uploadId, $token));
    }

    /**
     * The file of a completed resumable upload is created in the background (`cron:finalize-uploads`), which is not
     * scheduled in the test environment: this processes the queue once and then waits until the upload left the state
     * `finalizing`, as the message may have been taken by a worker of another test in the meantime.
     *
     * @return string the final finalization state of the upload, e.g. `completed` or `failed`
     */
    public function finalizeUpload(string $uploadId, string $token, int $timeoutInSeconds = 60): string
    {
        $deadline = time() + $timeoutInSeconds;
        do {
            $output = [];
            $exitCode = 0;
            \Safe\exec('DISABLE_CRON=0 php bin/console cron:finalize-uploads --drain 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
            $response = $this->runHeadRequest(sprintf('/upload/%s', $uploadId), $token);
            $state = $response->hasHeader('Upload-Finalization-State') ? $response->getHeader('Upload-Finalization-State')[0] : null;
            if (null !== $state && 'finalizing' !== $state) {
                return $state;
            }
            usleep(200_000);
        } while (time() < $deadline);

        $this->fail(sprintf("Upload '%s' was not finalized within %d seconds.", $uploadId, $timeoutInSeconds));
    }

    public function getCypherClient(): CypherClientInterface
    {
        return ClientBuilder::create()
            ->withDriver('bolt', $_ENV['CYPHER_AUTH'])
            ->build();
    }

    public function withoutAnonymousUser(callable $callback): void
    {
        $anonymousUserId = $_ENV['ANONYMOUS_USER_UUID'];
        $cypherClient = $this->getCypherClient();

        $nodeRow = $cypherClient->run(
            'MATCH (n {id: $id}) RETURN labels(n) AS labels, properties(n) AS props',
            ['id' => $anonymousUserId]
        )->first();
        $labels = $nodeRow->get('labels')->toArray();
        $properties = $nodeRow->get('props')->toArray();

        $relationRows = $cypherClient->run(
            'MATCH (n {id: $id})-[r]-(m) RETURN type(r) AS type, properties(r) AS props, m.id AS otherId, startNode(r).id = $id AS outgoing',
            ['id' => $anonymousUserId]
        )->toArray();

        $cypherClient->run('MATCH (n {id: $id}) DETACH DELETE n', ['id' => $anonymousUserId]);

        try {
            $callback();
        } finally {
            $cypherClient->run(
                sprintf('CREATE (n:%s) SET n = $props', implode(':', $labels)),
                ['props' => $properties]
            );
            foreach ($relationRows as $relationRow) {
                $relationType = $relationRow->get('type');
                $query = $relationRow->get('outgoing')
                    ? sprintf('MATCH (n {id: $id}), (m {id: $otherId}) CREATE (n)-[r:%s]->(m) SET r = $props', $relationType)
                    : sprintf('MATCH (n {id: $id}), (m {id: $otherId}) CREATE (m)-[r:%s]->(n) SET r = $props', $relationType);
                $cypherClient->run($query, [
                    'id' => $anonymousUserId,
                    'otherId' => $relationRow->get('otherId'),
                    'props' => $relationRow->get('props')->toArray(),
                ]);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     */
    public function sendFile(string $token, string $method, string $elementId, string $content, array $headers = []): ResponseInterface
    {
        return $this->runUploadRequest(
            $method,
            sprintf('/%s/file', $elementId),
            $content,
            $token,
            array_merge(['Content-Type' => 'application/octet-stream'], $headers)
        );
    }

    public function createElement(string $token, string $name): string
    {
        $response = $this->runPostRequest(
            '/',
            $token,
            [
                'type' => 'Data',
                'data' => [
                    'name' => $name,
                ],
            ]
        );

        return $this->getUuidFromLocation($response);
    }

    /**
     * Creates a relation of type 'Data' between two newly created 'Data' nodes, for tests which need a blank,
     * short-lived relation. Remove it again with {@see deleteEphemeralRelation()}.
     */
    public function createEphemeralRelation(string $token, string $name): string
    {
        $startNodeId = $this->getUuidFromLocation($this->runPostRequest('/', $token, [
            'type' => 'Data',
            'data' => ['name' => $name.'-start'],
        ]));
        $endNodeId = $this->getUuidFromLocation($this->runPostRequest('/', $token, [
            'type' => 'Data',
            'data' => ['name' => $name.'-end'],
        ]));
        $relationResponse = $this->runPostRequest('/', $token, [
            'type' => 'Data',
            'start' => $startNodeId,
            'end' => $endNodeId,
            'data' => ['name' => $name],
        ]);
        $this->assertIsCreatedResponse($relationResponse);

        return $this->getUuidFromLocation($relationResponse);
    }

    /**
     * Removes a relation created by {@see createEphemeralRelation()}, including its start and end node.
     */
    public function deleteEphemeralRelation(string $token, string $relationId): void
    {
        $relation = $this->getBody($this->runGetRequest(sprintf('/%s', $relationId), $token));
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $relationId), $token));
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $relation['start']), $token));
        $this->assertIsDeletedResponse($this->runDeleteRequest(sprintf('/%s', $relation['end']), $token));
    }

    /**
     * Checks the default storage bucket directly, as the file of an element which no longer exists can not be
     * requested through the API.
     */
    public function assertFileExistsInStorage(string $elementId): void
    {
        $this->assertTrue($this->isFileInStorage($elementId), sprintf('Expected file of element %s to exist in storage bucket.', $elementId));
    }

    public function assertFileDoesNotExistInStorage(string $elementId): void
    {
        $this->assertFalse($this->isFileInStorage($elementId), sprintf('Expected file of element %s to be removed from storage bucket.', $elementId));
    }

    protected function createS3ClientForAssertions(): S3Client
    {
        return (new S3ClientFactory(
            $_ENV['S3_ENDPOINT'],
            $_ENV['S3_ACCESS_KEY_ID'],
            $_ENV['S3_SECRET_ACCESS_KEY'],
            new NullLogger(),
            (new EmberNexusConfiguration())->setFileS3MaxHostConnections(16),
        ))->createS3Client();
    }

    private function isFileInStorage(string $elementId): bool
    {
        $s3Client = $this->createS3ClientForAssertions();
        // the object key ends with the element id
        foreach ($s3Client->listObjectsV2(['Bucket' => 'api-storage']) as $object) {
            if (str_contains((string) $object->getKey(), $elementId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts the chunk objects of an upload in the upload bucket, as chunks are not accessible through the API.
     */
    public function countUploadChunksInUploadBucket(string $uploadId): int
    {
        $s3Client = $this->createS3ClientForAssertions();
        $count = 0;
        // the object key contains the upload id
        foreach ($s3Client->listObjectsV2(['Bucket' => 'api-upload']) as $object) {
            if (str_contains((string) $object->getKey(), $uploadId)) {
                ++$count;
            }
        }

        return $count;
    }

    public function generateDeterministicFile(int $seed, int $targetSize, string $outputPath): void
    {
        $lineWidth = 120;
        $chunkLines = 4096;
        $groupSize = 32;

        $fh = \Safe\fopen($outputPath, 'wb');
        mt_srand($seed);

        $written = 0;
        $state = (string) mt_rand(); // rolling state, re-seeded every $groupSize lines

        for ($counter = 0; $written < $targetSize; ++$counter) {
            // Re-seed state from mt_rand every $groupSize lines
            if (0 === $counter % $groupSize) {
                $state = hash('xxh128', (string) mt_rand().$counter);
            }

            // Roll state forward, build 4 × 32 = 128 hex chars, trim to 120
            $a = hash('xxh128', $state.$counter);
            $b = hash('xxh128', $a.$counter);
            $c = hash('xxh128', $b.$counter);
            $d = hash('xxh128', $c.$counter);
            $state = $d; // carry forward into next line / next group seed

            $line = substr($a.$b.$c.$d, 0, $lineWidth);

            // Buffer into chunks for efficient fwrite
            $chunk ??= '';
            $chunk .= $line."\n";

            if ($counter % $chunkLines === $chunkLines - 1 || $written + strlen($chunk) >= $targetSize) {
                if ($written + strlen($chunk) > $targetSize) {
                    $chunk = substr($chunk, 0, $targetSize - $written);
                }
                $written += fwrite($fh, $chunk);
                $chunk = '';
            }
        }

        \Safe\fclose($fh);
    }

    /**
     * @return string[]
     */
    public function splitFileToChunks(string $inputPath, int $chunkSize): array
    {
        if (!is_file($inputPath) || !is_readable($inputPath)) {
            throw new InvalidArgumentException(sprintf('File not readable: %s', $inputPath));
        }

        $uid = bin2hex(random_bytes(8));
        $handle = fopen($inputPath, 'rb');
        $index = 0;
        $paths = [];

        while (!feof($handle)) {
            $chunk = fread($handle, $chunkSize);
            if (false === $chunk || 0 === strlen($chunk)) {
                break;
            }

            $filename = sprintf('/tmp/upload-%s-%02d.part', $uid, $index);
            file_put_contents($filename, $chunk);
            $paths[] = $filename;
            ++$index;
        }

        fclose($handle);

        return $paths;
    }

    /**
     * @param string[] $paths
     */
    public function cleanupChunks(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Computes a file's SHA-256 digest using the standalone `sha256sum` CLI tool, instead of PHP's own hash
     * functions, so that test expectations do not depend on this environment's PHP build/patches.
     */
    public function computeSha256UsingCliTool(string $filePath): string
    {
        $process = new Process(['sha256sum', $filePath]);
        $process->mustRun();

        $output = trim($process->getOutput());
        [$hash] = explode(' ', $output, 2);

        return $hash;
    }

    /**
     * In the end-to-end matrix, requests go to api-prod, a separate container from the one running this test;
     * container-log-collector forwards that whole container's log (not just its audit channel - also e.g. the
     * webserver's own HTTP access log) into a file on a dedicated volume, whose path is given via
     * API_PROD_CONTAINER_LOG_PATH. Falls back to this environment's own audit.log, used by plain single-container
     * dev setups where this test and the server it talks to are the same process.
     */
    public function getContainerLogPath(): string
    {
        $containerLogPath = getenv('API_PROD_CONTAINER_LOG_PATH');
        if (false !== $containerLogPath && '' !== $containerLogPath) {
            return $containerLogPath;
        }

        return __DIR__.'/../../var/log/audit.log';
    }

    public function getContainerLogSize(): int
    {
        return is_file($this->getContainerLogPath()) ? (int) filesize($this->getContainerLogPath()) : 0;
    }

    public function getContainerLogContentsSince(int $offset): string
    {
        if (!is_file($this->getContainerLogPath())) {
            return '';
        }
        $handle = fopen($this->getContainerLogPath(), 'rb');
        fseek($handle, $offset);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return false !== $contents ? $contents : '';
    }

    /**
     * Picks out only the lines belonging to the given Monolog channel from a container's full log output, which
     * (in the end-to-end matrix) also contains unrelated noise, e.g. the webserver's own HTTP access log - whose
     * entries can otherwise coincidentally contain a request's element id, being mistaken for that id having been
     * audit-logged. Matches both the dev environment's LineFormatter output (e.g. "audit.NOTICE: ...") and
     * api-prod's JSON-formatted stderr output, which encodes channel and level as separate fields instead of
     * joining them with a dot.
     */
    public function extractChannelLogLines(string $containerLogContent, string $channel): string
    {
        $matchingLines = array_filter(
            explode("\n", $containerLogContent),
            static fn (string $line): bool => str_contains($line, sprintf('"channel":"%s"', $channel))
                || 1 === preg_match(sprintf('/\b%s\.[A-Z]+: /', preg_quote($channel, '/')), $line)
        );

        return implode("\n", $matchingLines);
    }

    /**
     * Requires the channel and level to belong to the same log line, and the message to appear on one of that
     * channel's lines - stricter than checking the whole (possibly multi-entry, noise-containing) buffer for each
     * substring independently.
     */
    public function assertAuditLogContains(string $containerLogContent, string $channel, string $level, string $message): void
    {
        $channelLines = $this->extractChannelLogLines($containerLogContent, $channel);

        $matchesLineFormat = str_contains($channelLines, sprintf('%s.%s: %s', $channel, $level, $message));
        $matchesJsonFormat = str_contains($channelLines, sprintf('"level_name":"%s"', $level))
            && str_contains($channelLines, sprintf('"message":"%s"', $message));

        $this->assertTrue(
            $matchesLineFormat || $matchesJsonFormat,
            sprintf(
                "Expected the '%s' channel's log lines to contain a %s entry with message '%s', got:\n\n%s",
                $channel,
                $level,
                $message,
                $channelLines
            )
        );
    }
}
