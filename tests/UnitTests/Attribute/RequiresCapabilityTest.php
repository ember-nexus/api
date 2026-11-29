<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Attribute;

use App\Attribute\RequiresCapability;
use Attribute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[Small]
#[CoversClass(RequiresCapability::class)]
class RequiresCapabilityTest extends TestCase
{
    public function testGetCapability(): void
    {
        $this->assertSame('index.manage', (new RequiresCapability('index.manage'))->getCapability());
    }

    public function testAttributeIsRepeatable(): void
    {
        $attribute = (new ReflectionClass(RequiresCapability::class))->getAttributes(Attribute::class)[0]->newInstance();
        $this->assertSame(Attribute::IS_REPEATABLE, $attribute->flags & Attribute::IS_REPEATABLE);
    }
}
