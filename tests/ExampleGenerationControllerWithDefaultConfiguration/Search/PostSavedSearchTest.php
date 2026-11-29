<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Search;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Recordings of `POST /search/<uuid>`, on the scenario `endpoint.search.postSavedSearch` of the reference dataset: alice
 * owns the saved searches, carol may only read and dave may neither read nor run `reports`.
 */
class PostSavedSearchTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS_PATH = 'tests/Recordings/api-endpoints/search/post-saved-search/';
    private const string TOKEN_ALICE = 'secret-token:0FRdQiGVBRB3eoUl42crKA';
    private const string TOKEN_CAROL = 'secret-token:czXeHz8WRFd2GNFzgwrkgQ';
    private const string TOKEN_DAVE = 'secret-token:lPAExnfEQBeGe9N3VKWSqQ';
    private const string REPORTS = '02IiNr0GPCxzIN6hmvSLRX0Rd8SeJCE6GcOJw';

    private function assertRecordings(ResponseInterface $response, string $name): void
    {
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS_PATH.$name.'-response-header.txt',
            $response
        );
        $this->assertBodyInDocumentationIsIdenticalToBodyFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS_PATH.$name.'-response-body.json',
            $response
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getRequestPayload(): array
    {
        /** @var array<string, mixed> $payload */
        $payload = \Safe\json_decode(\Safe\file_get_contents(\Safe\realpath(self::PATH_TO_ROOT.self::RECORDINGS_PATH.'request-payload.json')), true);

        return $payload;
    }

    public function testPostSavedSearchSuccess(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::REPORTS), self::TOKEN_ALICE, $this->getRequestPayload());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertCurlCommandInDocumentationIsIdenticalToRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS_PATH.'request-command.sh',
            sprintf('/search/%s', self::REPORTS),
            self::TOKEN_ALICE,
            $this->getRequestPayload()
        );
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS_PATH.'200-response-header.txt',
            $response
        );
        $this->assertSearchResultInDocumentationIsIdenticalToSearchResultFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS_PATH.'200-response-body.json',
            $response
        );
    }

    public function testPostSavedSearchFailure400(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::REPORTS), self::TOKEN_ALICE, ['steps' => [['type' => 'element-hydration']]]);
        $this->assertIsProblemResponse($response, 400);
        $this->assertRecordings($response, '400');
    }

    public function testPostSavedSearchFailure401(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::REPORTS), 'thisTokenDoesNotExist', []);
        $this->assertIsProblemResponse($response, 401);
        $this->assertRecordings($response, '401');
    }

    public function testPostSavedSearchFailure403(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::REPORTS), self::TOKEN_CAROL, []);
        $this->assertIsProblemResponse($response, 403);
        $this->assertRecordings($response, '403');
    }

    public function testPostSavedSearchFailure404(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::REPORTS), self::TOKEN_DAVE, []);
        $this->assertIsProblemResponse($response, 404);
        $this->assertRecordings($response, '404');
    }
}
