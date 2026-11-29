<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDefaultConfiguration\Element;

use App\Tests\ExampleGenerationControllerWithDefaultConfiguration\BaseRequestTestCase;
use Psr\Http\Message\ResponseInterface;

class GetElementAccessTest extends BaseRequestTestCase
{
    private const string PATH_TO_ROOT = __DIR__.'/../../../';
    private const string RECORDINGS_PATH = 'tests/Recordings/api-endpoints/element/get-element-access/';
    private const string TOKEN = 'secret-token:m645AtdO7nx1vOhLE5DPxA';
    private const string TOKEN_VIEWER = 'secret-token:W3cRRAvdCaj01VcmKL36fQ';
    private const string SHARED_UUID = '02IiNr0GPCDq6bIfaIK7rt5QIXdCSXQN3YgMt';
    private const string NESTED_UUID = '02IiNr0GPCDq6cK2ep9sA7HlHnFx8oWFQtP0r';
    private const string BOB_UUID = '02IiNr0GPCDq6MkGxMyqwlXNGinOuJCHfGH92';
    private const string ELEMENT_WHICH_DOES_NOT_EXIST = '02IiNr0G8viOVKkkt30R04iI2cjxQKZ9bnCYA';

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

    public function testGetElementAccessSuccess(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access', self::SHARED_UUID), self::TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertRecordings($response, '200');
    }

    public function testGetElementAccessOfPrincipalSuccess(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access?principal=%s', self::SHARED_UUID, self::BOB_UUID), self::TOKEN);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertRecordings($response, '200-principal');
    }

    public function testGetElementAccessFailure400(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access?principal=notAnId', self::SHARED_UUID), self::TOKEN);
        $this->assertIsProblemResponse($response, 400);
        $this->assertRecordings($response, '400');
    }

    public function testGetElementAccessFailure401(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access', self::SHARED_UUID), 'thisTokenDoesNotExist');
        $this->assertIsProblemResponse($response, 401);
        $this->assertRecordings($response, '401');
    }

    public function testGetElementAccessFailure404(): void
    {
        $response = $this->runGetRequest(sprintf('/%s/access', self::ELEMENT_WHICH_DOES_NOT_EXIST), self::TOKEN);
        $this->assertIsProblemResponse($response, 404);
        $this->assertRecordings($response, '404');
    }

    public function testGetElementAccessFailure404WithoutReadAccess(): void
    {
        // the element exists, but the viewer can not read it
        $response = $this->runGetRequest(sprintf('/%s/access', self::NESTED_UUID), self::TOKEN_VIEWER);
        $this->assertIsProblemResponse($response, 404);
    }
}
