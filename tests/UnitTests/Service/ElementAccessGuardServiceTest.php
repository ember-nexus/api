<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Security\AccessChecker;
use App\Service\ElementAccessGuardService;
use App\Type\AccessType;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(ElementAccessGuardService::class)]
class ElementAccessGuardServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param array<string, bool> $access access by access type name
     */
    private function createService(array $access): ElementAccessGuardService
    {
        $accessChecker = $this->prophesize(AccessChecker::class);
        $accessChecker->hasAccessToElement(Argument::any(), Argument::any(), Argument::any())->will(
            static fn (array $args): bool => $access[$args[2]->value] ?? false
        );
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new ElementAccessGuardService(
            $accessChecker->reveal(),
            new Client403ForbiddenExceptionFactory($urlGenerator->reveal()),
            new Client404NotFoundExceptionFactory($urlGenerator->reveal())
        );
    }

    public function testGrantedAccessPasses(): void
    {
        $this->createService(['UPDATE' => true])->assertHasAccessToElement(Uuid::generate(), Uuid::generate(), AccessType::UPDATE);
        $this->addToAssertionCount(1);
    }

    public function testReadableElementWithoutTheAccessIsForbidden(): void
    {
        $this->expectException(Client403ForbiddenException::class);
        $this->createService(['READ' => true])->assertHasAccessToElement(Uuid::generate(), Uuid::generate(), AccessType::DELETE);
    }

    public function testElementWhichCanNotBeReadDoesNotExist(): void
    {
        $this->expectException(Client404NotFoundException::class);
        $this->createService([])->assertHasAccessToElement(Uuid::generate(), Uuid::generate(), AccessType::UPDATE);
    }

    public function testMissingReadAccessIsNeverForbidden(): void
    {
        $this->expectException(Client404NotFoundException::class);
        $this->createService(['READ' => false])->assertHasAccessToElement(Uuid::generate(), Uuid::generate(), AccessType::READ);
    }
}
