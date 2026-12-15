<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Type\Response;

use App\Type\Response\ProblemJsonResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(ProblemJsonResponse::class)]
class ProblemJsonResponseTest extends TestCase
{
    public function testEmptyProblemJsonResponse(): void
    {
        $response = new ProblemJsonResponse();
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('{}', $response->getContent());
        $this->assertSame('application/problem+json; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('UTF-8', $response->getCharset());
    }

    public function testBasicProblemJsonResponse(): void
    {
        $response = new ProblemJsonResponse(['some' => 'data']);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('{"some":"data"}', $response->getContent());
        $this->assertSame('application/problem+json; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('UTF-8', $response->getCharset());
    }

    public function testErrorsAreNeverStored(): void
    {
        $this->assertSame('no-store, private', (new ProblemJsonResponse(['status' => 404], 404))->headers->get('Cache-Control'));
    }
}
