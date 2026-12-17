<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\WebDav;

use App\Controller\WebDav\OptionsWebDavController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(OptionsWebDavController::class)]
class OptionsWebDavControllerTest extends TestCase
{
    public function testAnnouncesComplianceClasses(): void
    {
        $response = (new OptionsWebDavController())->optionsWebDav();

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('1, 2, 3', $response->headers->get('DAV'));
        $this->assertSame('', $response->getContent());
    }
}
