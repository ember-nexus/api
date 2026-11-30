<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Controller\Upload;

use App\Contract\NodeElementInterface;
use App\Contract\UploadInterface;
use App\Controller\Upload\DeleteUploadController;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client404NotFoundExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\UploadFactory;
use App\Security\AuthProvider;
use App\Service\ElementManager;
use App\Service\UploadLockService;
use App\Service\UploadService;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

#[Small]
#[CoversClass(DeleteUploadController::class)]
class DeleteUploadControllerTest extends TestCase
{
    use ProphecyTrait;

    private const string UPLOAD_ID = '02IiNr0G8viOVKjbso133HjMjY1fDvYfd7Wub';

    private function buildController(?string $lockToken, $uploadService, $lockService, ?UploadFinalizationState $state = null): DeleteUploadController
    {
        $userId = Uuid::generate();
        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->willReturn(Uuid::fromString(self::UPLOAD_ID));
        $upload->getUploadOwner()->willReturn($userId);
        $upload->getUploadTarget()->willReturn(Uuid::generate());
        $upload->getFinalizationState()->willReturn($state);
        $uploadFactory = $this->prophesize(UploadFactory::class);
        $uploadFactory->createUploadFromElement(Argument::any())->willReturn($upload->reveal());
        $elementManager = $this->prophesize(ElementManager::class);
        $elementManager->getElementOrFail(Argument::any())->willReturn($this->prophesize(NodeElementInterface::class)->reveal());
        $elementManager->flush()->willReturn($elementManager->reveal());
        $authProvider = $this->prophesize(AuthProvider::class);
        $authProvider->getUserId()->willReturn($userId);
        $lockService->acquire(Argument::any())->willReturn($lockToken);
        $conflictFactory = $this->prophesize(Client409ConflictExceptionFactory::class);
        $conflictFactory->createFromDetail(Argument::cetera())->will(fn ($args) => new Client409ConflictException('type', detail: $args[0]));

        return new DeleteUploadController(
            $authProvider->reveal(),
            $elementManager->reveal(),
            $this->prophesize(LoggerInterface::class)->reveal(),
            $uploadFactory->reveal(),
            $uploadService->reveal(),
            $lockService->reveal(),
            $this->prophesize(Client404NotFoundExceptionFactory::class)->reveal(),
            $conflictFactory->reveal(),
        );
    }

    public function testHeldLockIsAnsweredWithConflict(): void
    {
        $uploadService = $this->prophesize(UploadService::class);
        $uploadService->deleteUploadAndChunks(Argument::any())->shouldNotBeCalled();
        $lockService = $this->prophesize(UploadLockService::class);
        $lockService->release(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Client409ConflictException::class);
        $this->buildController(null, $uploadService, $lockService)->deleteUpload(self::UPLOAD_ID);
    }

    public function testUploadIsDeletedUnderLockAndLockIsReleased(): void
    {
        $uploadService = $this->prophesize(UploadService::class);
        $uploadService->deleteUploadAndChunks(Argument::any())->shouldBeCalledOnce();
        $lockService = $this->prophesize(UploadLockService::class);
        $lockService->release(Argument::any(), 'token')->shouldBeCalledOnce();

        $this->buildController('token', $uploadService, $lockService)->deleteUpload(self::UPLOAD_ID);
    }

    public function testFinalizingUploadCanNotBeDeletedAndLockIsReleased(): void
    {
        $uploadService = $this->prophesize(UploadService::class);
        $uploadService->deleteUploadAndChunks(Argument::any())->shouldNotBeCalled();
        $lockService = $this->prophesize(UploadLockService::class);
        $lockService->release(Argument::any(), 'token')->shouldBeCalledOnce();

        try {
            $this->buildController('token', $uploadService, $lockService, UploadFinalizationState::FINALIZING)->deleteUpload(self::UPLOAD_ID);
            $this->fail('Expected exception was not thrown.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString('being finalized', $exception->getDetail());
        }
    }

    #[DataProvider('terminalStateProvider')]
    public function testRecordOfAFinishedUploadCanBeDeleted(UploadFinalizationState $state): void
    {
        $uploadService = $this->prophesize(UploadService::class);
        $uploadService->deleteUploadAndChunks(Argument::any())->shouldBeCalledOnce();
        $lockService = $this->prophesize(UploadLockService::class);
        $lockService->release(Argument::any(), 'token')->shouldBeCalledOnce();

        $this->buildController('token', $uploadService, $lockService, $state)->deleteUpload(self::UPLOAD_ID);
    }

    /**
     * @return array<string, array{UploadFinalizationState}>
     */
    public static function terminalStateProvider(): array
    {
        return [
            'completed' => [UploadFinalizationState::COMPLETED],
            'failed' => [UploadFinalizationState::FAILED],
        ];
    }
}
