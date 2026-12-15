<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationControllerWithDifferentConfiguration2\Cors;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * This instance is configured with cors.allowedOrigins set to '*', i.e. the wildcard is sent for every origin instead
 * of the origin of the request.
 */
class CorsWildcardTest extends BaseRequestTestCase
{
    public function testWildcardIsSentInsteadOfTheOrigin(): void
    {
        $response = $this->runGetRequest('/.well-known/security.txt', null, ['Origin' => 'https://app.example.com']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['*'], $response->getHeader('Access-Control-Allow-Origin'));
        // the response does not depend on the origin, only the generic Vary headers of the API are allowed
        $this->assertStringNotContainsString('Origin', implode(', ', $response->getHeader('Vary')));
    }

    public function testPreflightAnswersWithWildcard(): void
    {
        $response = $this->runOptionsRequest('/me', null, [
            'Origin' => 'https://app.example.com',
            'Access-Control-Request-Method' => 'GET',
        ]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(['*'], $response->getHeader('Access-Control-Allow-Origin'));
        $this->assertSame(['Authorization, Content-Type'], $response->getHeader('Access-Control-Allow-Headers'));
    }

    public function testErrorResponsesAnswerWithWildcard(): void
    {
        $response = $this->runGetRequest('/this/route/does/not/exist', null, ['Origin' => 'https://app.example.com']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['*'], $response->getHeader('Access-Control-Allow-Origin'));
    }
}
