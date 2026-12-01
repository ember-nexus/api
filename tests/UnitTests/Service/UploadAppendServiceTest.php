<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Contract\NodeElementInterface;
use App\Contract\Request\PartialUploadRequestInterface;
use App\Contract\S3\FileOperationInterface;
use App\Contract\S3\UploadFileChunkOperationInterface;
use App\Contract\UploadInterface;
use App\Exception\Client400BadContentException;
use App\Exception\Client409ConflictException;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\IncrementalHashService;
use App\Service\MimeTypeService;
use App\Service\S3Service;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\UploadAppendService;
use App\Service\UploadChunkValidator;
use App\Service\UploadFinalizationService;
use App\Service\UploadService;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use HashContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use RuntimeException;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @SuppressWarnings(PHPMD.TooManyFields)
 */
#[Small]
#[CoversClass(UploadAppendService::class)]
class UploadAppendServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string UPLOAD_ID = '02IiNr0G8viOVKjbso133HjMjY1fDvYfd7Wub';

    private ObjectProphecy $uploadFactory;
    private ObjectProphecy $uploadService;
    private ObjectProphecy $uploadFinalizationService;
    private ObjectProphecy $uploadChunkValidator;
    private ObjectProphecy $s3Service;
    private ObjectProphecy $s3OperationFactory;
    private ObjectProphecy $incrementalHashService;
    private ObjectProphecy $elementManager;
    private ObjectProphecy $elementService;
    private ObjectProphecy $schemaFileRuleService;
    private ObjectProphecy $targetElement;
    private ObjectProphecy $upload;
    private ObjectProphecy $nextUpload;
    private ObjectProphecy $completedUpload;
    private ObjectProphecy $finalizingUpload;
    private ObjectProphecy $partialUploadRequest;
    private FileOperationInterface $chunkFileOperation;
    /** @var resource */
    private $resource;

    /**
     * @param string[] $chunkIds
     */
    private function createService(
        ?int $declaredLength,
        bool $isComplete,
        int $bodyLength,
        int $requestOffset = 200,
        array $chunkIds = ['0123456789abcdef'],
        ?string $hashState = 'stored-state',
        bool $offsetMatches = true,
        bool $targetHasFile = false,
        int $uploadOffset = 200,
    ): UploadAppendService {
        $targetId = Uuid::generate();

        $this->upload = $this->prophesize(UploadInterface::class);
        $this->upload->getId()->willReturn(Uuid::fromString(self::UPLOAD_ID));
        $this->upload->getUploadOffset()->willReturn($uploadOffset);
        $this->upload->getUploadLength()->willReturn(1000);
        $this->upload->getHashState()->willReturn($hashState);
        $this->upload->getChunkIds()->willReturn($chunkIds);
        $this->upload->getAlreadyUploadedChunks()->willReturn(count($chunkIds));
        $this->upload->getUploadTarget()->willReturn($targetId);
        $this->upload->targetHadFileAtCreation()->willReturn(false);
        $this->upload->getFinalizationState()->willReturn(null);

        $this->targetElement = $this->prophesize(NodeElementInterface::class);
        $this->elementManager = $this->prophesize(ElementManager::class);
        $this->elementManager->getElementOrFail($targetId)->willReturn($this->targetElement->reveal());
        $this->elementService = $this->prophesize(ElementService::class);
        $this->elementService->hasFile($this->targetElement->reveal())->willReturn($targetHasFile);
        $this->schemaFileRuleService = $this->prophesize(SchemaFileRuleService::class);

        $this->nextUpload = $this->prophesize(UploadInterface::class);
        $this->completedUpload = $this->prophesize(UploadInterface::class);
        $this->finalizingUpload = $this->prophesize(UploadInterface::class);

        $this->resource = fopen('php://memory', 'r+');
        fwrite($this->resource, str_repeat('a', $bodyLength));
        rewind($this->resource);

        $this->partialUploadRequest = $this->prophesize(PartialUploadRequestInterface::class);
        $this->partialUploadRequest->getUploadOffset()->willReturn($requestOffset);
        $this->partialUploadRequest->getContentLength()->willReturn($declaredLength);
        $this->partialUploadRequest->isUploadComplete()->willReturn($isComplete);
        $this->partialUploadRequest->getContent()->willReturn($this->resource);

        $this->uploadFactory = $this->prophesize(UploadFactory::class);
        $this->uploadFactory->addNewChunkToUpload(Argument::cetera())->willReturn($this->nextUpload->reveal());
        $this->uploadFactory->markUploadAsComplete(Argument::any())->willReturn($this->completedUpload->reveal());

        $this->uploadService = $this->prophesize(UploadService::class);
        $this->uploadService->appendChunkIfOffsetMatches(Argument::cetera())->willReturn($offsetMatches);
        $this->uploadService->generateUploadChunkId()->willReturn('aaaaaaaaaaaaaaaa');
        $this->uploadFinalizationService = $this->prophesize(UploadFinalizationService::class);
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->willReturn($this->finalizingUpload->reveal());
        $this->uploadChunkValidator = $this->prophesize(UploadChunkValidator::class);

        $this->s3Service = $this->prophesize(S3Service::class);
        $this->s3Service->uploadFileChunk(Argument::any())->willReturn($bodyLength);
        $this->s3Service->deleteFile(Argument::any())->will(function () {});
        $this->s3OperationFactory = $this->prophesize(S3OperationFactory::class);
        $this->s3OperationFactory
            ->createUploadFileChunkOperationFromPartialUploadRequest(Argument::cetera())
            ->willReturn($this->prophesize(UploadFileChunkOperationInterface::class)->reveal());
        $this->chunkFileOperation = $this->prophesize(FileOperationInterface::class)->reveal();
        $this->s3OperationFactory->createFileOperationFromUpload(Argument::cetera())->willReturn($this->chunkFileOperation);

        $this->incrementalHashService = $this->prophesize(IncrementalHashService::class);
        $this->incrementalHashService->createContext(Argument::any())->willReturn(hash_init('sha256'));
        $this->incrementalHashService->unserializeContextFromStorage(Argument::any())->willReturn(hash_init('sha256'));
        $this->incrementalHashService->updateFromResource(Argument::cetera())->will(function () {});
        $this->incrementalHashService->serializeContextForStorage(Argument::any())->willReturn('next-state');

        $client409ConflictExceptionFactory = $this->prophesize(Client409ConflictExceptionFactory::class);
        $client409ConflictExceptionFactory->createFromDetail(Argument::cetera())->will(
            fn ($args) => new Client409ConflictException('type', detail: $args[0])
        );

        return new UploadAppendService(
            $this->uploadFactory->reveal(),
            $this->uploadService->reveal(),
            $this->uploadFinalizationService->reveal(),
            $this->uploadChunkValidator->reveal(),
            $this->s3OperationFactory->reveal(),
            $this->s3Service->reveal(),
            $this->incrementalHashService->reveal(),
            $this->elementManager->reveal(),
            $this->elementService->reveal(),
            new Stopwatch(),
            $this->schemaFileRuleService->reveal(),
            new MimeTypeService(),
            $client409ConflictExceptionFactory->reveal(),
        );
    }

    public function testMimeTypeOfTheFirstChunkIsChecked(): void
    {
        $service = $this->createService(100, false, 100, requestOffset: 0, chunkIds: [], hashState: null, uploadOffset: 0);

        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);

        $this->schemaFileRuleService->assertMimeTypeAllowed($this->targetElement->reveal(), 'text/plain')->shouldHaveBeenCalledOnce();
        $this->s3Service->uploadFileChunk(Argument::any())->shouldHaveBeenCalledOnce();
    }

    public function testFirstChunkWithForbiddenMimeTypeIsNotUploaded(): void
    {
        $service = $this->createService(100, false, 100, requestOffset: 0, chunkIds: [], hashState: null, uploadOffset: 0);
        $this->schemaFileRuleService->assertMimeTypeAllowed(Argument::cetera())->willThrow(new Client400BadContentException('mime type not allowed'));

        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();

        $this->expectException(Client400BadContentException::class);
        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testLaterChunksAreNotCheckedForTheirMimeType(): void
    {
        $service = $this->createService(100, false, 100);

        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);

        $this->schemaFileRuleService->assertMimeTypeAllowed(Argument::cetera())->shouldNotHaveBeenCalled();
    }

    public function testChunkIsRejectedWhenTargetAlreadyHasAFile(): void
    {
        $service = $this->createService(500, false, 500, targetHasFile: true);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();

        try {
            $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
            $this->fail('Expected exception was not thrown.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString('already has an associated file', $exception->getDetail());
        }
    }

    public function testChunkIsAcceptedWhenTargetAlreadyHadAFileAtUploadCreation(): void
    {
        $service = $this->createService(500, false, 500, targetHasFile: true);
        $this->upload->targetHadFileAtCreation()->willReturn(true);

        $this->assertSame($this->nextUpload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null));
    }

    public function testOffsetOfRequestHasToMatchTheUpload(): void
    {
        $service = $this->createService(500, false, 500, requestOffset: 100);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();

        try {
            $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
            $this->fail('Expected exception was not thrown.');
        } catch (Client409ConflictException $exception) {
            $this->assertSame('Offset from request does not match offset of resource.', $exception->getDetail());
        }
    }

    public function testDeclaredEmptyIntermediateChunkIsANoOp(): void
    {
        $service = $this->createService(0, false, 0);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();
        $this->uploadService->appendChunkIfOffsetMatches(Argument::cetera())->shouldNotBeCalled();

        $this->assertSame($this->upload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null));
        $this->assertFalse(is_resource($this->resource));
    }

    public function testUndeclaredEmptyIntermediateChunkIsANoOp(): void
    {
        $service = $this->createService(null, false, 0);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();

        $this->assertSame($this->upload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null));
    }

    public function testDeclaredInvalidChunkIsRejectedBeforeAnythingIsStored(): void
    {
        $service = $this->createService(50, false, 50);
        $this->uploadChunkValidator->assertValidChunk(50, false, 200, 1000)->willThrow(new Client400BadContentException('type', detail: 'too short'))->shouldBeCalledOnce();
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();

        $this->expectException(Client400BadContentException::class);
        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testIntermediateChunkContinuesTheStoredHashAndIsAppended(): void
    {
        $service = $this->createService(500, false, 500);
        $this->incrementalHashService->unserializeContextFromStorage('stored-state')->willReturn(hash_init('sha256'))->shouldBeCalledOnce();
        $this->incrementalHashService->createContext(Argument::any())->shouldNotBeCalled();
        $this->uploadChunkValidator->assertValidChunk(500, false, 200, 1000)->shouldBeCalledTimes(2);
        $this->uploadFactory->addNewChunkToUpload($this->upload->reveal(), 500, 'aaaaaaaaaaaaaaaa', 'next-state')->willReturn($this->nextUpload->reveal())->shouldBeCalledOnce();
        $this->uploadService->appendChunkIfOffsetMatches($this->upload->reveal(), $this->nextUpload->reveal())->willReturn(true)->shouldBeCalledOnce();
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->shouldNotBeCalled();

        $this->assertSame($this->nextUpload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null));
        $this->assertFalse(is_resource($this->resource));
    }

    public function testFirstIntermediateChunkStartsANewHash(): void
    {
        $service = $this->createService(500, false, 500, hashState: null);
        $this->incrementalHashService->createContext('sha256')->willReturn(hash_init('sha256'))->shouldBeCalledOnce();
        $this->incrementalHashService->unserializeContextFromStorage(Argument::any())->shouldNotBeCalled();

        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testChunkWithoutDeclaredLengthIsValidatedWithItsRealLength(): void
    {
        $service = $this->createService(null, false, 500);
        $this->uploadChunkValidator->assertValidChunk(500, false, 200, 1000)->shouldBeCalledOnce();

        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testCompletingChunkWithDataIsFinalizedWithTheHashContext(): void
    {
        $service = $this->createService(500, true, 500);
        $this->uploadFactory->addNewChunkToUpload($this->upload->reveal(), 500, 'aaaaaaaaaaaaaaaa', null)->willReturn($this->nextUpload->reveal())->shouldBeCalledOnce();
        $this->uploadFactory->markUploadAsComplete($this->nextUpload->reveal())->willReturn($this->completedUpload->reveal())->shouldBeCalledOnce();
        $this->uploadService->appendChunkIfOffsetMatches($this->upload->reveal(), $this->completedUpload->reveal())->willReturn(true)->shouldBeCalledOnce();
        $this->uploadFinalizationService->scheduleFinalization($this->completedUpload->reveal(), Argument::type(HashContext::class), 'sha-256=:abc=:')->willReturn($this->finalizingUpload->reveal())->shouldBeCalledOnce();

        $this->assertSame($this->finalizingUpload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), 'sha-256=:abc=:'));
    }

    public function testCompletingRequestWithoutBodyCompletesAnUploadWithChunksWithoutStoringAnything(): void
    {
        $service = $this->createService(0, true, 0);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();
        $this->uploadFactory->addNewChunkToUpload(Argument::cetera())->shouldNotBeCalled();
        $this->uploadFactory->markUploadAsComplete($this->upload->reveal())->willReturn($this->completedUpload->reveal())->shouldBeCalledOnce();
        $this->uploadChunkValidator->assertValidChunk(0, true, 200, 1000)->shouldBeCalledTimes(2);
        $this->uploadService->appendChunkIfOffsetMatches($this->upload->reveal(), $this->completedUpload->reveal())->willReturn(true)->shouldBeCalledOnce();
        $this->uploadFinalizationService->scheduleFinalization($this->completedUpload->reveal(), Argument::type(HashContext::class), null)->willReturn($this->finalizingUpload->reveal())->shouldBeCalledOnce();

        $this->assertSame($this->finalizingUpload->reveal(), $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null));
        $this->assertFalse(is_resource($this->resource));
    }

    public function testCompletingRequestWithoutBodyStoresTheEmptyChunkIfTheUploadHasNoChunk(): void
    {
        $service = $this->createService(0, true, 0, chunkIds: [], hashState: null);
        $this->s3Service->uploadFileChunk(Argument::any())->willReturn(0)->shouldBeCalledOnce();
        $this->uploadFactory->addNewChunkToUpload($this->upload->reveal(), 0, 'aaaaaaaaaaaaaaaa', null)->willReturn($this->nextUpload->reveal())->shouldBeCalledOnce();
        $this->uploadFactory->markUploadAsComplete($this->nextUpload->reveal())->willReturn($this->completedUpload->reveal());

        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testChunkWhichIsRejectedAfterItWasStoredIsDeleted(): void
    {
        $service = $this->createService(null, false, 500);
        // without declared length the chunk can only be validated once its real length is known
        $this->uploadChunkValidator->assertValidChunk(500, false, 200, 1000)->willThrow(new Client400BadContentException('type', detail: 'real length is invalid'))->shouldBeCalledOnce();
        $this->s3OperationFactory->createFileOperationFromUpload($this->upload->reveal(), 2, 'aaaaaaaaaaaaaaaa')->willReturn($this->chunkFileOperation)->shouldBeCalledOnce();
        $this->s3Service->deleteFile($this->chunkFileOperation)->shouldBeCalledOnce();
        $this->uploadService->appendChunkIfOffsetMatches(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Client400BadContentException::class);
        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testConcurrentModificationIsAnsweredWithConflictAndDeletesOwnChunk(): void
    {
        $service = $this->createService(500, false, 500, offsetMatches: false);
        $this->s3Service->deleteFile($this->chunkFileOperation)->shouldBeCalledOnce();
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->shouldNotBeCalled();

        try {
            $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
            $this->fail('Expected exception was not thrown.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString('modified by another request', $exception->getDetail());
        }
    }

    public function testConcurrentModificationOfACompletingRequestWithoutBodyDeletesNothing(): void
    {
        $service = $this->createService(0, true, 0, offsetMatches: false);
        $this->s3Service->deleteFile(Argument::any())->shouldNotBeCalled();
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Client409ConflictException::class);
        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    public function testFailedSchedulingIsNotHandledHere(): void
    {
        $service = $this->createService(500, true, 500);
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->willThrow(new RuntimeException('queue unreachable'));
        // the chunk is part of the upload now, it must survive so that the completion can be retried
        $this->s3Service->deleteFile(Argument::any())->shouldNotBeCalled();

        $this->expectException(RuntimeException::class);
        $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
    }

    #[DataProvider('finalizationStateProvider')]
    public function testUploadWhichWasAlreadyCompletedCanNotBeAppendedTo(UploadFinalizationState $state): void
    {
        $service = $this->createService(500, false, 500);
        $this->upload->getFinalizationState()->willReturn($state);
        $this->s3Service->uploadFileChunk(Argument::any())->shouldNotBeCalled();
        $this->uploadFinalizationService->scheduleFinalization(Argument::cetera())->shouldNotBeCalled();

        try {
            $service->append($this->upload->reveal(), $this->partialUploadRequest->reveal(), null);
            $this->fail('Expected exception was not thrown.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString($state->value, $exception->getDetail());
        }
    }

    /**
     * @return array<string, array{UploadFinalizationState}>
     */
    public static function finalizationStateProvider(): array
    {
        return [
            'finalizing' => [UploadFinalizationState::FINALIZING],
            'completed' => [UploadFinalizationState::COMPLETED],
            'failed' => [UploadFinalizationState::FAILED],
        ];
    }
}
