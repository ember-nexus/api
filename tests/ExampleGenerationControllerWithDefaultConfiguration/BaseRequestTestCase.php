<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration;

use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
abstract class BaseRequestTestCase extends \App\Tests\EndToEndTests\BaseRequestTestCase
{
    /**
     * @var string[] IGNORED_HEADERS
     */
    private const array IGNORED_HEADERS = ['Date', 'Etag', 'Last-Modified', 'Location', 'Expires'];

    /**
     * @var string[] ELASTICSEARCH_SCORE_KEYS
     */
    private const array ELASTICSEARCH_SCORE_KEYS = ['score', 'maxScore'];

    /**
     * @var string[] REMOVED_HEADERS
     */
    private const array REMOVED_HEADERS = ['X-Debug-Token', 'X-Debug-Token-Link'];

    /**
     * Some tests run against an API instance configured with a different domain, to prove that it is not
     * hardcoded. Documentation examples should still look consistent with those generated against the default
     * instance, so the different domain is normalized away here.
     */
    private const string DIFFERENT_CONFIGURATION_DOMAIN = 'http://api-different-configuration-1';
    private const string DEFAULT_DOMAIN = 'http://api';

    /**
     * If the environment variable FIX_CONTROLLER_OUTPUT is set, differing documentation files are updated
     * automatically instead of failing the test.
     */
    private function isFixControllerOutputEnabled(): bool
    {
        return array_key_exists('FIX_CONTROLLER_OUTPUT', $_ENV);
    }

    private function fixDocumentationFile(string $pathToProjectRoot, string $pathToDocumentationFile, string $content): void
    {
        echo sprintf(
            "\nAutomatically updated file %s.\n",
            $pathToDocumentationFile
        );
        \Safe\file_put_contents($pathToProjectRoot.$pathToDocumentationFile, $content);
        $this->assertTrue(true);
    }

    /**
     * Builds the curl command of a recorded request, as shown in the documentation, and compares it with the recording.
     * If FIX_CONTROLLER_OUTPUT is set, the recording gets updated.
     *
     * @param array<string, mixed>|null $payload
     */
    protected function assertCurlCommandInDocumentationIsIdenticalToRequest(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        string $path,
        string $token,
        ?array $payload,
    ): void {
        $lines = [
            'curl -X POST \\',
            sprintf("  -H 'Authorization: Bearer %s' \\", $token),
            "  -H 'Content-Type: application/json' \\",
        ];
        if (null !== $payload) {
            $json = \Safe\json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $json = \Safe\preg_replace_callback('/^( +)/m', static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $json);
            $lines[] = "  -d '".str_replace("\n", "\n      ", $json)."' \\";
        }
        $lines[] = '  https://api.example.com'.$path;
        $expected = implode("\n", $lines)."\n";

        $actual = \Safe\file_get_contents($pathToProjectRoot.$pathToDocumentationFile);
        if ($actual === $expected) {
            $this->assertTrue(true);

            return;
        }
        if ($this->isFixControllerOutputEnabled()) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $expected);

            return;
        }
        $this->assertSame($expected, $actual, sprintf('Content of file %s should be as following.', $pathToDocumentationFile));
    }

    protected function createDocumentedElement(string $id, string $name, string $token): void
    {
        $response = $this->runPostRequest(
            '/',
            $token,
            [
                'id' => $id,
                'type' => 'Data',
                'data' => [
                    'name' => $name,
                ],
            ]
        );
        $this->assertIsCreatedResponse($response, false);
    }

    public function getHeadersFromRequest(ResponseInterface $response): string
    {
        $cleanedHeaders = [];
        foreach ($response->getHeaders() as $key => $values) {
            if (in_array($key, self::REMOVED_HEADERS)) {
                continue;
            }
            foreach ($values as $value) {
                $cleanedHeaders[] = sprintf(
                    '%s: %s',
                    $key,
                    $value
                );
            }
        }
        sort($cleanedHeaders);

        return implode("\n", $cleanedHeaders);
    }

    private function removeFramingHeaders(string $headers): string
    {
        return implode("\n", array_filter(
            explode("\n", $headers),
            static fn (string $header): bool => !str_starts_with($header, 'Content-Length:') && !str_starts_with($header, 'Transfer-Encoding:')
        ));
    }

    /**
     * @param string[] $additionalIgnoredHeaders headers to ignore on top of self::IGNORED_HEADERS, for responses
     *                                           whose body legitimately varies in byte length between runs (e.g.
     *                                           a freshly generated secret token), which would otherwise make
     *                                           Content-Length flaky
     */
    public function checkHeadersAreIdentical(string $headers1, string $headers2, array $additionalIgnoredHeaders = []): bool
    {
        // the remaining lifetime of an upload depends on the timing of the test run, allow a deviation of +-5 seconds
        if (
            1 === preg_match('/^Upload-Limit: max-age=(\d+),/m', $headers1, $matches1)
            && 1 === preg_match('/^Upload-Limit: max-age=(\d+),/m', $headers2, $matches2)
            && abs((int) $matches1[1] - (int) $matches2[1]) <= 5
        ) {
            $headers2 = str_replace(sprintf('max-age=%s,', $matches2[1]), sprintf('max-age=%s,', $matches1[1]), $headers2);
        }

        // the development server streams responses (`Transfer-Encoding: chunked`), the production image answers with a
        // `Content-Length`; the framing is not part of what the examples document, so it is not compared if it differs
        if (str_contains($headers1, 'Transfer-Encoding: chunked') xor str_contains($headers2, 'Transfer-Encoding: chunked')) {
            $headers1 = $this->removeFramingHeaders($headers1);
            $headers2 = $this->removeFramingHeaders($headers2);
        }

        $headers1 = explode("\n", $headers1);
        $headers2 = explode("\n", $headers2);

        /**
         * @see https://www.php.net/manual/en/function.array-diff.php#120821
         */
        $intersect = array_intersect($headers1, $headers2);
        $headersWhichAreUnique = array_merge(array_diff($headers1, $intersect), array_diff($headers2, $intersect));

        $ignoredHeaders = array_merge(self::IGNORED_HEADERS, $additionalIgnoredHeaders);
        foreach ($headersWhichAreUnique as $headerWhichIsUnique) {
            foreach ($ignoredHeaders as $ignoredHeader) {
                if (str_starts_with($headerWhichIsUnique, $ignoredHeader)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @param string[] $additionalIgnoredHeaders see {@see checkHeadersAreIdentical}
     */
    public function assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(string $pathToProjectRoot, string $pathToDocumentationFile, ResponseInterface $response, array $additionalIgnoredHeaders = []): void
    {
        $headers = $this->getHeadersFromRequest($response);
        $documentationHeaders = file_get_contents($pathToProjectRoot.$pathToDocumentationFile);
        $areHeadersIdentical = $this->checkHeadersAreIdentical($documentationHeaders, $headers, $additionalIgnoredHeaders);
        if (!$areHeadersIdentical && $this->isFixControllerOutputEnabled()) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $headers);

            return;
        }
        $this->assertTrue(
            $areHeadersIdentical,
            sprintf(
                "Content of file %s should be as following:\n\n%s\n",
                $pathToDocumentationFile,
                $headers
            )
        );
    }

    private function isProblemJsonResponse(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 400
            && str_starts_with($response->getHeaderLine('Content-Type'), 'application/problem+json');
    }

    public function assertBodyInDocumentationIsIdenticalToBodyFromRequest(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        ResponseInterface $response,
        bool $isJson = true,
        array $ignoreLinesContainingString = [],
    ): void {
        $body = (string) $response->getBody();
        if ($isJson) {
            $body = $this->getFormattedResponseBodyAsJsonString($response);
        }
        $body = str_replace(self::DIFFERENT_CONFIGURATION_DOMAIN, self::DEFAULT_DOMAIN, $body);
        if ($this->isProblemJsonResponse($response)) {
            // every problem json response identifies its request as `urn:uuid:<id>`, which differs per request
            $ignoreLinesContainingString[] = '"instance": "urn:uuid:';
        }
        $documentationBody = file_get_contents($pathToProjectRoot.$pathToDocumentationFile);

        $filteredBody = [];
        foreach (explode("\n", $body) as $line) {
            foreach ($ignoreLinesContainingString as $ignoredLine) {
                if (str_contains($line, $ignoredLine)) {
                    continue 2;
                }
            }
            $filteredBody[] = $line;
        }

        $filteredDocumentationBody = [];
        foreach (explode("\n", $documentationBody) as $line) {
            foreach ($ignoreLinesContainingString as $ignoredLine) {
                if (str_contains($line, $ignoredLine)) {
                    continue 2;
                }
            }
            $filteredDocumentationBody[] = $line;
        }

        $isBodyIdentical = $filteredDocumentationBody === $filteredBody;
        if (!$isBodyIdentical && $this->isFixControllerOutputEnabled()) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $body);

            return;
        }
        $this->assertTrue(
            $isBodyIdentical,
            sprintf(
                "Content of file %s should be as following:\n\n%s\n",
                $pathToDocumentationFile,
                $body
            )
        );
    }

    public function getSignatureOfPathResult(array $path): string
    {
        $nodeIds = $path['nodeIds'] ?? [];
        $relationIds = $path['relationIds'] ?? [];

        $parts = [];
        $count = max(count($nodeIds), count($relationIds));

        for ($i = 0; $i < $count; ++$i) {
            if (isset($nodeIds[$i])) {
                $parts[] = $nodeIds[$i];
            }
            if (isset($relationIds[$i])) {
                $parts[] = $relationIds[$i];
            }
        }

        return implode('-', $parts);
    }

    /**
     * Updates the documentation of a search result: if it differs from the response ignoring volatile values, the
     * whole file is replaced; otherwise only the Elasticsearch scores are updated in place, so unrelated values
     * like timestamps stay untouched.
     */
    private function fixSearchResultDocumentation(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        array $rawResponseData,
        string $prettyPrintedRawResponse,
        bool $isIdenticalIgnoringScores,
    ): void {
        if (!$isIdenticalIgnoringScores) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $prettyPrintedRawResponse);

            return;
        }

        // same order as in the file: scores of the hydrated elements, then the ones of the debug data
        $scores = [];
        foreach ($rawResponseData['results'] ?? [] as $result) {
            if (is_array($result) && is_array($result['metadata'] ?? null) && array_key_exists('score', $result['metadata'])) {
                $scores[] = $result['metadata']['score'];
            }
        }
        array_push($scores, ...$this->collectElasticsearchScores($rawResponseData['debug'] ?? []));
        $documentation = file_get_contents($pathToProjectRoot.$pathToDocumentationFile);
        $replacedScores = 0;
        $updatedDocumentation = preg_replace_callback(
            '/("(?:score|maxScore)": )(-?[0-9.eE+-]+)/',
            function (array $matches) use ($scores, &$replacedScores): string {
                return $matches[1].json_encode($scores[$replacedScores++] ?? null);
            },
            $documentation
        );
        if ($replacedScores !== count($scores)) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $prettyPrintedRawResponse);

            return;
        }
        if ($updatedDocumentation !== $documentation) {
            $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $updatedDocumentation);

            return;
        }
        $this->assertTrue(true);
    }

    /**
     * @return array<int, float|int>
     */
    public function collectElasticsearchScores(array $data): array
    {
        $scores = [];
        foreach ($data as $key => $value) {
            if (in_array($key, self::ELASTICSEARCH_SCORE_KEYS, true)) {
                $scores[] = $value;
            } elseif (is_array($value)) {
                array_push($scores, ...$this->collectElasticsearchScores($value));
            }
        }

        return $scores;
    }

    /**
     * The order of Elasticsearch hits depends on their scores, which are not stable between runs. Therefore, elements
     * of step results are compared in the order of their ids.
     */
    public function sortElementsById(array &$stepResult): void
    {
        if (is_array($stepResult['elements'] ?? null)) {
            usort($stepResult['elements'], static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
        }
    }

    /**
     * Results are compared in the order of their ids, unless the order is requested explicitly by a sort definition.
     */
    public function sortResultsByIdUnlessSorted(array &$results): void
    {
        foreach ($results as $result) {
            if (is_array($result) && is_array($result['metadata'] ?? null) && array_key_exists('sort', $result['metadata'])) {
                return;
            }
        }
        usort($results, static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
    }

    /**
     * Elasticsearch scores are not stable between runs (e.g. they depend on shard statistics), therefore they are
     * removed before comparing responses.
     */
    public function removeElasticsearchScores(array &$data): void
    {
        foreach (self::ELASTICSEARCH_SCORE_KEYS as $scoreKey) {
            unset($data[$scoreKey]);
        }
        // scores of named queries: only their names are compared
        if (is_array($data['matchedQueries'] ?? null) && !array_is_list($data['matchedQueries'])) {
            $data['matchedQueries'] = array_keys($data['matchedQueries']);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->removeElasticsearchScores($value);
            }
        }
    }

    /**
     * Vectors of embedding providers can differ in their last digits between machines, and tests must not depend on
     * their values: lists of more than 16 numbers are replaced by their number of dimensions before comparing.
     */
    public function replaceVectorsByTheirDimensions(array &$data): void
    {
        foreach ($data as &$value) {
            if (!is_array($value)) {
                continue;
            }
            if (count($value) > 16 && array_is_list($value) && [] === array_filter($value, static fn (mixed $number): bool => !is_int($number) && !is_float($number))) {
                $value = sprintf('vector with %d dimensions', count($value));
                continue;
            }
            $this->replaceVectorsByTheirDimensions($value);
        }
    }

    /**
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function assertSearchResultInDocumentationIsIdenticalToSearchResultFromRequest(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        ResponseInterface $response,
    ): void {
        $rawResponseData = \Safe\json_decode((string) $response->getBody(), true);
        $responseData = $rawResponseData;

        foreach ($responseData['results'] as &$result) {
            unset($result['data']['createdAt']);
            unset($result['data']['updatedAt']);
            unset($result['metadata']['score']);
            // scores of named queries are as unstable as the score itself, only their names are compared
            if (is_array($result['metadata']['matchedQueries'] ?? null)) {
                $result['metadata']['matchedQueries'] = array_keys($result['metadata']['matchedQueries']);
            }
        }
        unset($result);
        $this->sortResultsByIdUnlessSorted($responseData['results']);
        if (!array_key_exists('debug', $responseData)) {
            $responseData['debug'] = [];
        }
        foreach ($responseData['debug'] as &$debug) {
            unset($debug['start']);
            unset($debug['end']);
            unset($debug['duration']);
            $this->removeElasticsearchScores($debug);
            $this->replaceVectorsByTheirDimensions($debug);
            if (is_array($debug['accessibleElementIds'] ?? null)) {
                sort($debug['accessibleElementIds']);
            }
            foreach ($debug['input']['parameters']['stepResults'] as &$stepResult) {
                $this->sortElementsById($stepResult);
                if (array_key_exists('paths', $stepResult)) {
                    usort($stepResult['paths'], function ($a, $b) {
                        return strcmp($this->getSignatureOfPathResult($a), $this->getSignatureOfPathResult($b));
                    });
                }
            }
        }

        $documentationData = json_decode(file_get_contents($pathToProjectRoot.$pathToDocumentationFile), true);

        foreach ($documentationData['results'] as &$result) {
            unset($result['data']['createdAt']);
            unset($result['data']['updatedAt']);
            unset($result['metadata']['score']);
            // scores of named queries are as unstable as the score itself, only their names are compared
            if (is_array($result['metadata']['matchedQueries'] ?? null)) {
                $result['metadata']['matchedQueries'] = array_keys($result['metadata']['matchedQueries']);
            }
        }
        unset($result);
        $this->sortResultsByIdUnlessSorted($documentationData['results']);
        if (!array_key_exists('debug', $documentationData)) {
            $documentationData['debug'] = [];
        }
        foreach ($documentationData['debug'] as &$debug) {
            unset($debug['start']);
            unset($debug['end']);
            unset($debug['duration']);
            $this->removeElasticsearchScores($debug);
            $this->replaceVectorsByTheirDimensions($debug);
            if (is_array($debug['accessibleElementIds'] ?? null)) {
                sort($debug['accessibleElementIds']);
            }
            foreach ($debug['input']['parameters']['stepResults'] as &$stepResult) {
                $this->sortElementsById($stepResult);
                if (array_key_exists('paths', $stepResult)) {
                    usort($stepResult['paths'], function ($a, $b) {
                        return strcmp($this->getSignatureOfPathResult($a), $this->getSignatureOfPathResult($b));
                    });
                }
            }
        }

        $prettyPrintedRawResponse = json_encode(
            $rawResponseData,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        $prettyPrintedRawResponse = str_replace('    ', '  ', $prettyPrintedRawResponse);

        if ($this->isFixControllerOutputEnabled()) {
            $this->fixSearchResultDocumentation(
                $pathToProjectRoot,
                $pathToDocumentationFile,
                $rawResponseData,
                $prettyPrintedRawResponse,
                $responseData == $documentationData
            );

            return;
        }

        $this->assertEquals(
            $responseData,
            $documentationData,
            sprintf(
                "Content of file %s should be as following:\n\n%s\n",
                $pathToDocumentationFile,
                $prettyPrintedRawResponse
            )
        );
    }

    /**
     * Removes everything which is not stable between runs from the debug data of a search step: timings, Elasticsearch
     * scores, and the order of hits, which depends on the scores.
     *
     * @param array<string, mixed> $debug
     */
    private function normalizeStepDebugData(array &$debug): void
    {
        unset($debug['start'], $debug['end'], $debug['duration']);
        $this->removeElasticsearchScores($debug);
        foreach (array_keys($debug['input']['parameters']['stepResults'] ?? []) as $index) {
            $elements = $debug['input']['parameters']['stepResults'][$index]['elements'] ?? null;
            if (is_array($elements)) {
                usort($elements, static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
                $debug['input']['parameters']['stepResults'][$index]['elements'] = $elements;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function normalizeSearchErrorForComparison(array $data): array
    {
        unset($data['instance'], $data['exception']);
        foreach (array_keys($data['debug'] ?? []) as $index) {
            $this->normalizeStepDebugData($data['debug'][$index]);
        }
        if (array_key_exists('failedStep', $data) && is_array($data['failedStep']['debug'] ?? null)) {
            $this->normalizeStepDebugData($data['failedStep']['debug']);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     *
     * @return string[] dotted paths of all values which differ
     */
    private function collectDifferingPaths(array $left, array $right, string $prefix = ''): array
    {
        $paths = [];
        foreach (array_unique([...array_keys($left), ...array_keys($right)]) as $key) {
            $path = '' === $prefix ? (string) $key : $prefix.'.'.$key;
            if (!array_key_exists($key, $left) || !array_key_exists($key, $right)) {
                $paths[] = $path;
                continue;
            }
            if (is_array($left[$key]) && is_array($right[$key])) {
                $paths = [...$paths, ...$this->collectDifferingPaths($left[$key], $right[$key], $path)];
                continue;
            }
            if ($left[$key] !== $right[$key]) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Compares the recorded error response of a failed search step with the real one.
     *
     * Everything is compared strictly, except for the data which got passed through from the database
     * (`failedStep.diagnostics`, `expressionError.diagnostics`): its content depends on the version of the database,
     * and tests are run against multiple versions of it. Differences there never fail a test and do not change the
     * exit code, they are only reported on stderr. If FIX_CONTROLLER_OUTPUT is set, the recording gets updated.
     */
    public function assertSearchErrorInDocumentationIsSimilarToSearchErrorFromRequest(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        ResponseInterface $response,
    ): void {
        $rawResponseData = \Safe\json_decode(
            str_replace(self::DIFFERENT_CONFIGURATION_DOMAIN, self::DEFAULT_DOMAIN, (string) $response->getBody()),
            true
        );
        $responseData = $this->normalizeSearchErrorForComparison($rawResponseData);
        $documentationData = $this->normalizeSearchErrorForComparison(
            \Safe\json_decode(\Safe\file_get_contents($pathToProjectRoot.$pathToDocumentationFile), true)
        );

        $responseDatabaseData = [];
        $documentationDatabaseData = [];
        foreach (['failedStep', 'expressionError'] as $key) {
            $responseDatabaseData[$key] = $responseData[$key]['diagnostics'] ?? null;
            $documentationDatabaseData[$key] = $documentationData[$key]['diagnostics'] ?? null;
            unset($responseData[$key]['diagnostics'], $documentationData[$key]['diagnostics']);
        }

        $prettyPrintedRawResponse = str_replace(
            '    ',
            '  ',
            json_encode(
                $this->normalizeSearchErrorForRecording($rawResponseData),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
            )
        );

        if ($this->isFixControllerOutputEnabled()) {
            if ($responseData != $documentationData || $responseDatabaseData != $documentationDatabaseData) {
                $this->fixDocumentationFile($pathToProjectRoot, $pathToDocumentationFile, $prettyPrintedRawResponse);

                return;
            }
            $this->assertTrue(true);

            return;
        }

        $this->assertEquals(
            $documentationData,
            $responseData,
            sprintf(
                "Content of file %s should be as following:\n\n%s\n",
                $pathToDocumentationFile,
                $prettyPrintedRawResponse
            )
        );

        $differingPaths = $this->collectDifferingPaths($documentationDatabaseData, $responseDatabaseData);
        if (count($differingPaths) > 0) {
            fwrite(STDERR, sprintf(
                "\nNOTICE: database payload of %s differs from the recording at %s; the database version might differ.\n",
                $pathToDocumentationFile,
                implode(', ', $differingPaths)
            ));
        }
        $this->assertTrue(true);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function normalizeSearchErrorForRecording(array $data): array
    {
        unset($data['exception']);

        return $data;
    }

    public function getFormattedResponseBodyAsJsonString(ResponseInterface $response): string
    {
        // decoded as objects, so that empty objects stay `{}` instead of becoming `[]`
        $data = json_decode((string) $response->getBody(), false);
        if ($data instanceof stdClass && property_exists($data, 'exception')) {
            unset($data->exception);
        }
        $jsonString = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        return str_replace('    ', '  ', $jsonString);
    }
}
