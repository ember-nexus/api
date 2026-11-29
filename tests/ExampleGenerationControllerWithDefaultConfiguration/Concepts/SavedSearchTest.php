<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Concepts;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;

/**
 * The requests of the guide "Saved searches", on the scenario `endpoint.search.postSavedSearch` of the reference
 * dataset: alice owns the saved searches, bob may only run `hidden`. The request bodies are the recordings which the
 * guide shows. Creating a saved search and handing out access is only run once per loaded dataset, as the guide
 * shares the saved search `shareable` with erin.
 */
class SavedSearchTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS = 'tests/Recordings/concepts/saved-search/';
    private const string TOKEN_ALICE = 'secret-token:0FRdQiGVBRB3eoUl42crKA';
    private const string TOKEN_BOB = 'secret-token:Qlp6che6ZV3Rc8Hwf0D5UQ';
    private const string TOKEN_ERIN = 'secret-token:qL70zVy6YT4VnOWMIGLQrg';
    private const string HIDDEN = '02IiNr0GPCxzIN6MBCVarijiwsZnovxnRLwTk';
    private const string SHAREABLE = '02IiNr0GPCzFieWU2rTfKsjYiT2yK4AKikSZF';
    private const string ERIN = '02IiNr0GPCxzIN6P6HyyHLXSpBnMGoAbxIhFL';

    /**
     * @return array<string, mixed>
     */
    private function getRecordedRequest(string $name): array
    {
        /** @var array<string, mixed> $body */
        $body = \Safe\json_decode(\Safe\file_get_contents(\Safe\realpath(self::PATH_TO_ROOT.self::RECORDINGS.$name)), true);

        return $body;
    }

    public function testCreateSavedSearch(): void
    {
        $response = $this->runPostRequest('/', self::TOKEN_ALICE, $this->getRecordedRequest('create-request-body.json'));
        $this->assertIsCreatedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'create-response-header.txt',
            $response
        );
    }

    public function testRunHiddenSavedSearch(): void
    {
        $response = $this->runPostRequest(sprintf('/search/%s', self::HIDDEN), self::TOKEN_BOB, []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSearchResultInDocumentationIsIdenticalToSearchResultFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'run-hidden-response-body.json',
            $response
        );
    }

    public function testGrantExecuteAccess(): void
    {
        $body = $this->getRecordedRequest('grant-execute-access-request-body.json');
        $this->assertSame(self::ERIN, $body['start']);
        $this->assertSame(self::SHAREABLE, $body['end']);

        $response = $this->runPostRequest('/', self::TOKEN_ALICE, $body);
        $this->assertIsCreatedResponse($response);
        $this->assertHeadersInDocumentationAreIdenticalToHeadersFromRequest(
            self::PATH_TO_ROOT,
            self::RECORDINGS.'grant-execute-access-response-header.txt',
            $response
        );

        // erin can run the saved search now, but still not read it
        $this->assertSame(200, $this->runPostRequest(sprintf('/search/%s', self::SHAREABLE), self::TOKEN_ERIN, [])->getStatusCode());
        $this->assertSame(404, $this->runGetRequest(sprintf('/%s', self::SHAREABLE), self::TOKEN_ERIN)->getStatusCode());
    }
}
