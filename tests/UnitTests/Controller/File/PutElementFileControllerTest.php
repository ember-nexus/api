<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\File;

use App\Controller\File\PutElementFileController;
use App\Exception\Client403ForbiddenException;
use App\Exception\Client404NotFoundException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client403ForbiddenExceptionFactory;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Security\AccessChecker;
use App\Security\AuthProvider;
use App\Service\ElementAccessGuardService;
use App\Service\FileCreationLockService;
use App\Service\UploadCreationService;
use App\Type\Response\NoContentResponse;
use App\Type\AccessType;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\HttpFoundation\Request;

#[Small]
#[CoversClass(PutElementFileController::class)]
class PutElementFileControllerTest extends TestCase
{
    use ProphecyTrait;

    private const string ID = '02IiNr0G8viOVKkCNJFAUZAABiVkBOm9SiRqR';

    private ObjectProphecy $accessChecker;
    private ObjectProphecy $uploadCreationService;
    private ObjectProphecy $fileCreationLockService;

    private function buildController(): PutElementFileController
    {
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn(Uuid::generate());
        $this->accessChecker = $this->prophesize(AccessChecker::class);
        $this->accessChecker->hasAccessToElement(Argument::cetera())->willReturn(true);
        $this->uploadCreationService = $this->prophesize(UploadCreationService::class);
        $this->fileCreationLockService = $this->prophesize(FileCreationLockService::class);
        $this->fileCreationLockService->isLocked(Argument::any())->willReturn(false);

        $client404 = $this->prophesize(Client404NotFoundExceptionFactory::class);
        $client404->createFromTemplate()->willReturn(new Client404NotFoundException('type'));
        $client409 = $this->prophesize(Client409ConflictExceptionFactory::class);
        $client409->createFromDetail(Argument::cetera())->willReturn(new Client409ConflictException('type'));

        $client403 = $this->prophesize(Client403ForbiddenExceptionFactory::class);
        $client403->createFromTemplate()->willReturn(new Client403ForbiddenException('type'));
        $guard = new ElementAccessGuardService($this->accessChecker->reveal(), $client404->reveal(), $client403->reveal());

        return new PutElementFileController(
            $guard,
            $authProvider->reveal(),
            $this->uploadCreationService->reveal(),
            $this->fileCreationLockService->reveal(),
            $client409->reveal(),
        );
    }

    public function testReplacesFile(): void
    {
        $controller = $this->buildController();
        $request = new Request();
        $response = new NoContentResponse();
        $this->uploadCreationService->handleUploadCreationFromRequest(Argument::any(), $request)->shouldBeCalledOnce()->willReturn($response);
        $this->fileCreationLockService->acquire(Argument::any())->shouldNotBeCalled();

        $this->assertSame($response, $controller->putElementFile(self::ID, $request));
    }

    public function testWithoutUpdateAccessOnAReadableElementAnswers403(): void
    {
        $controller = $this->buildController();
        $this->accessChecker->hasAccessToElement(Argument::any(), Argument::any(), AccessType::UPDATE)->willReturn(false);

        $this->expectException(Client403ForbiddenException::class);
        $controller->putElementFile(self::ID, new Request());
    }

    public function testWhileFileIsBeingCreatedAnswers409(): void
    {
        $controller = $this->buildController();
        $this->fileCreationLockService->isLocked(Argument::any())->willReturn(true);
        $this->uploadCreationService->handleUploadCreationFromRequest(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Client409ConflictException::class);
        $controller->putElementFile(self::ID, new Request());
    }
}
