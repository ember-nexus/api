<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Attribute;

use App\Attribute\EndpointCorsHeaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(EndpointCorsHeaders::class)]
class EndpointCorsHeadersTest extends TestCase
{
    public function testDefaultsAreEmpty(): void
    {
        $attribute = new EndpointCorsHeaders();
        $this->assertSame([], $attribute->getRequestHeaders());
        $this->assertSame([], $attribute->getExposedHeaders());
    }

    public function testEndpointCorsHeaders(): void
    {
        $attribute = new EndpointCorsHeaders(['Range'], ['Content-Range']);
        $this->assertSame(['Range'], $attribute->getRequestHeaders());
        $this->assertSame(['Content-Range'], $attribute->getExposedHeaders());
    }
}
