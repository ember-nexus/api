<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Contract\NodeElementInterface;
use App\Contract\S3\MergeFileChunksOperationInterface;
use App\Contract\UploadInterface;
use App\EventSystem\ElementFileReplace\Event\ElementFileReplaceEvent;
use App\Exception\Client400BadContentException;
use App\Exception\Client409ConflictException;
use App\Exception\QueueConsumerStopException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Exception\Client409ConflictExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Security\AuthProvider;
use App\Service\DigestService;
use App\Service\ElementFileDeletionService;
use App\Service\ElementManager;
use App\Service\ElementService;
use App\Service\FileCreationLockService;
use App\Service\FileSizeLimitService;
use App\Service\IncrementalHashService;
use App\Service\QueueService;
use App\Service\S3Service;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\UploadFinalizationService;
use App\Service\UploadService;
use App\Type\RabbitMQQueueType;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\Core\Exception\Http\ServerException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * @SuppressWarnings(PHPMD.TooManyFields)
 */
#[Small]
#[CoversClass(UploadFinalizationService::class)]
class UploadFinalizationServiceTest extends TestCase
{
    use ProphecyTrait;

    private const string HASH = '2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824';

    private Uuid $targetId;
    private ObjectProphecy $upload;
    private ObjectProphecy $element;
    private ObjectProphecy $elementManager;
    private ObjectProphecy $schemaFileRuleService;
    private ObjectProphecy $eventDispatcher;
    private ObjectProphecy $s3Service;
    private ObjectProphecy $uploadService;
    private ObjectProphecy $fileSizeLimitService;
    private ObjectProphecy $elementFileDeletionService;
    private ObjectProphecy $incrementalHashService;
    private ObjectProphecy $logger;
    private ObjectProphecy $elementService;
    private ObjectProphecy $fileCreationLockService;
    private ObjectProphecy $queueService;
    private ObjectProphecy $authProvider;
    private ObjectProphecy $uploadFactory;
    private ObjectProphecy $finalizingUpload;
    private Uuid $uploadId;
    private UploadFinalizationService $service;

    protected function setUp(): void
    {
        $this->targetId = Uuid::generate();
        $this->upload = $this->prophesize(UploadInterface::class);
        $this->upload->getUploadTarget()->willReturn($this->targetId);
        $this->upload->targetHadFileAtCreation()->willReturn(false);
        $this->uploadId = Uuid::generate();
        $this->upload->getId()->willReturn($this->uploadId);
        $this->upload->getFinalizationState()->willReturn(UploadFinalizationState::FINALIZING);
        $this->upload->getHashState()->willReturn('final-state');
        $this->upload->getUploadOwner()->willReturn(Uuid::generate());
        $this->upload->getUploadOffset()->willReturn(5);
        $this->upload->getExtension()->willReturn('txt');

        $this->element = $this->prophesize(NodeElementInterface::class);
        $this->element->hasProperty('file')->willReturn(false);
        $this->elementManager = $this->prophesize(ElementManager::class);
        $this->elementManager->getElementOrFail(Argument::any())->willReturn($this->element->reveal());
        $this->elementManager->getElement($this->targetId)->willReturn($this->element->reveal());
        $uploadElement = $this->prophesize(NodeElementInterface::class)->reveal();
        $this->elementManager->getElement($this->uploadId)->willReturn($uploadElement);
        $this->uploadFactory = $this->prophesize(UploadFactory::class);
        $this->uploadFactory->createUploadFromElement($uploadElement)->willReturn($this->upload->reveal());
        $this->finalizingUpload = $this->prophesize(UploadInterface::class);
        $this->uploadFactory->markUploadAsFinalizing(Argument::cetera())->willReturn($this->finalizingUpload->reveal());
        $this->elementManager->merge(Argument::any())->willReturn($this->elementManager->reveal());
        $this->elementManager->delete(Argument::any())->willReturn($this->elementManager->reveal());
        $this->elementManager->flush()->willReturn($this->elementManager->reveal());
        $this->elementManager->clear()->willReturn($this->elementManager->reveal());

        $mergeOperation = $this->prophesize(MergeFileChunksOperationInterface::class)->reveal();
        $mergeFactory = $this->prophesize(S3OperationFactory::class);
        $mergeFactory->createMergeFileOperationFromUpload(Argument::any())->willReturn($mergeOperation);

        $this->s3Service = $this->prophesize(S3Service::class);
        $this->s3Service->getChunksContentLength(Argument::any())->willReturn(5);
        $this->s3Service->mergeFileChunks(Argument::any())->willReturn(5);
        $this->s3Service->getMimeTypeFromMergeFileChunksOperation(Argument::any())->willReturn('text/plain');
        $this->s3Service->deleteFileChunks(Argument::any())->will(function () {});

        $this->uploadService = $this->prophesize(UploadService::class);
        $this->uploadService->deleteUpload(Argument::any())->will(function () {});
        $this->uploadService->markUploadAsUnfinalized(Argument::cetera())->willReturn(true);
        $this->uploadService->markUploadAsFinalizing(Argument::cetera())->willReturn(true);
        $this->uploadService->markUploadAsFinalized(Argument::any())->will(function () {});
        $this->uploadService->markUploadAsFailed(Argument::cetera())->will(function () {});
        $this->incrementalHashService = $this->prophesize(IncrementalHashService::class);
        $this->incrementalHashService->unserializeContextFromStorage('final-state')->willReturn(hash_init('sha256'));
        $this->queueService = $this->prophesize(QueueService::class);
        $this->queueService->publishEvent(Argument::cetera())->will(function () {});
        $this->authProvider = $this->prophesize(AuthProvider::class);
        $this->authProvider->setUserAndToken(Argument::cetera())->willReturn($this->authProvider->reveal());
        $this->incrementalHashService->serializeContextForStorage(Argument::any())->willReturn('final-state');
        $this->incrementalHashService->finalize(Argument::any())->willReturn(self::HASH);
        $this->logger = $this->prophesize(LoggerInterface::class);
        $this->elementFileDeletionService = $this->prophesize(ElementFileDeletionService::class);
        $this->elementFileDeletionService->deletePreviousFileAfterReplace(Argument::any())->will(function () {});
        $this->fileSizeLimitService = $this->prophesize(FileSizeLimitService::class);
        $this->eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
        $this->eventDispatcher->dispatch(Argument::any())->will(fn (array $args) => $args[0]);

        $badContentFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $badContentFactory->createFromDetail(Argument::type('string'))->will(
            fn (array $args) => new Client400BadContentException('bad-content', detail: $args[0])
        );

        $conflictFactory = $this->prophesize(Client409ConflictExceptionFactory::class);
        $conflictFactory->createFromDetail(Argument::type('string'))->will(
            fn (array $args) => new Client409ConflictException('conflict', detail: $args[0])
        );

        $this->elementService = $this->prophesize(ElementService::class);
        $this->elementService->hasFile(Argument::any())->willReturn(false);

        $this->fileCreationLockService = $this->prophesize(FileCreationLockService::class);
        $this->fileCreationLockService->acquire(Argument::any())->willReturn('lock-token');
        $this->fileCreationLockService->release(Argument::any(), Argument::any())->will(function () {});

        $this->schemaFileRuleService = $this->prophesize(SchemaFileRuleService::class);

        $this->service = new UploadFinalizationService(
            $this->elementManager->reveal(),
            $this->eventDispatcher->reveal(),
            $mergeFactory->reveal(),
            $this->s3Service->reveal(),
            $this->uploadService->reveal(),
            $this->uploadFactory->reveal(),
            new DigestService($badContentFactory->reveal()),
            $this->fileSizeLimitService->reveal(),
            $this->logger->reveal(),
            $this->elementFileDeletionService->reveal(),
            $this->incrementalHashService->reveal(),
            $this->elementService->reveal(),
            $this->fileCreationLockService->reveal(),
            $this->queueService->reveal(),
            $this->authProvider->reveal(),
            $this->schemaFileRuleService->reveal(),
            $badContentFactory->reveal(),
            $conflictFactory->reveal(),
        );
    }

    private function digestHeader(string $hexHash = self::HASH): string
    {
        return sprintf('sha-256=:%s:', base64_encode(\Safe\hex2bin($hexHash)));
    }

    private function expectFileToBeMerged(): void
    {
        $this->s3Service->mergeFileChunks(Argument::any())->shouldBeCalledOnce()->willReturn(5);
        $this->element->addProperty('file', [
            'contentLength' => 5,
            'extension' => 'txt',
            'mimeType' => 'text/plain',
            'hash' => ['sha256' => self::HASH],
        ])->shouldBeCalledOnce()->willReturn($this->element->reveal());
        $this->element->addProperty('hasFile', true)->shouldBeCalledOnce()->willReturn($this->element->reveal());
        $this->uploadService->markUploadAsFinalized($this->upload->reveal())->shouldBeCalledOnce();
        $this->eventDispatcher->dispatch(Argument::that(
            fn ($event) => $event instanceof ElementFileReplaceEvent
        ))->shouldBeCalledOnce();
    }

    private function expectUploadToBeDiscarded(): void
    {
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();
        $this->s3Service->deleteFileChunks(Argument::any())->shouldBeCalledOnce();
        $this->uploadService->deleteUpload(Argument::any())->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFinalizing(Argument::cetera())->shouldNotBeCalled();
        $this->queueService->publishEvent(Argument::cetera())->shouldNotBeCalled();
        $this->eventDispatcher->dispatch(Argument::any())->shouldNotBeCalled();
    }

    private function expectUploadToFail(string $errorFragment): void
    {
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();
        $this->s3Service->deleteFileChunks(Argument::any())->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFailed($this->upload->reveal(), Argument::containingString($errorFragment))->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFinalized(Argument::any())->shouldNotBeCalled();
        $this->eventDispatcher->dispatch(Argument::any())->shouldNotBeCalled();
    }

    private function schedule(?string $digest = null): UploadInterface
    {
        return $this->service->scheduleFinalization($this->upload->reveal(), hash_init('sha256'), $digest);
    }

    // scheduleFinalization() -----------------------------------------------------------------------------------------

    public function testScheduleMarksUploadAsFinalizingAndPublishesIt(): void
    {
        $this->uploadService->markUploadAsFinalizing($this->upload->reveal(), 'final-state')->willReturn(true)->shouldBeCalledOnce();
        $this->queueService->publishEvent(RabbitMQQueueType::UPLOAD_FINALIZATION_QUEUE, ['uploadId' => $this->uploadId->toString()])->shouldBeCalledOnce();
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();

        $this->assertSame($this->finalizingUpload->reveal(), $this->schedule());
    }

    public function testScheduleWithMatchingReprDigestSucceeds(): void
    {
        $this->queueService->publishEvent(Argument::cetera())->shouldBeCalledOnce();

        $this->assertSame($this->finalizingUpload->reveal(), $this->schedule($this->digestHeader()));
    }

    public function testScheduleWithMismatchingDigestDiscardsUpload(): void
    {
        $this->expectUploadToBeDiscarded();

        try {
            $this->schedule($this->digestHeader(hash('sha256', 'other')));
            $this->fail('Expected digest mismatch to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString('does not match', $exception->getDetail());
        }
    }

    public function testScheduleWithUnsupportedDigestAlgorithmDiscardsUpload(): void
    {
        $this->expectUploadToBeDiscarded();

        try {
            $this->schedule('md5=:AAAA:');
            $this->fail('Expected unsupported digest algorithm to be rejected.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringContainsString("'Repr-Digest' header", $exception->getDetail());
        }
    }

    public function testScheduleAboveMaxFileSizeDiscardsUpload(): void
    {
        $this->fileSizeLimitService->assertWithinMaxFileSize(5)->shouldBeCalledOnce()->willThrow(new Client400BadContentException('too-big'));
        $this->expectUploadToBeDiscarded();

        $this->expectException(Client400BadContentException::class);
        $this->schedule();
    }

    public function testScheduleChecksTheDetectedMimeType(): void
    {
        $this->queueService->publishEvent(Argument::cetera())->shouldBeCalledOnce();

        $this->schedule();

        $this->schemaFileRuleService->assertMimeTypeAllowed($this->element->reveal(), 'text/plain')->shouldHaveBeenCalledOnce();
    }

    public function testScheduleWithForbiddenMimeTypeDiscardsUpload(): void
    {
        $this->schemaFileRuleService->assertSizeAllowed(Argument::cetera())->will(function () {});
        $this->schemaFileRuleService->assertMimeTypeAllowed(Argument::cetera())->willThrow(new Client400BadContentException('mime type not allowed'));
        $this->schemaFileRuleService->assertRulesAllowFile(Argument::cetera())->shouldNotBeCalled();
        $this->expectUploadToBeDiscarded();

        $this->expectException(Client400BadContentException::class);
        $this->schedule();
    }

    public function testScheduleWithStoredChunksNotAddingUpToOffsetDiscardsUpload(): void
    {
        $this->s3Service->getChunksContentLength(Argument::any())->willReturn(4);
        $this->expectUploadToBeDiscarded();

        try {
            $this->schedule();
            $this->fail('Expected inconsistent upload to be rejected.');
        } catch (Client409ConflictException $exception) {
            $this->assertStringContainsString('restart the upload', $exception->getDetail());
        }
    }

    public function testScheduleWithMissingChunkDiscardsUpload(): void
    {
        $this->s3Service->getChunksContentLength(Argument::any())->willReturn(null);
        $this->expectUploadToBeDiscarded();

        $this->expectException(Client409ConflictException::class);
        $this->schedule();
    }

    public function testScheduleOfAnUploadWhichWasModifiedConcurrentlyIsAConflict(): void
    {
        $this->uploadService->markUploadAsFinalizing(Argument::cetera())->willReturn(false);
        $this->queueService->publishEvent(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(Client409ConflictException::class);
        $this->schedule();
    }

    public function testScheduleWithUnreachableQueuePutsTheUploadBackToUnfinalized(): void
    {
        $this->queueService->publishEvent(Argument::cetera())->willThrow(new RuntimeException('queue down'));
        $this->uploadService->markUploadAsUnfinalized($this->upload->reveal(), 'final-state')->willReturn(true)->shouldBeCalledOnce();
        // all chunks stay, so that the client can complete the upload again
        $this->s3Service->deleteFileChunks(Argument::any())->shouldNotBeCalled();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('queue down');
        $this->schedule();
    }

    public function testFailureWhilePuttingTheUploadBackIsLoggedAndTheOriginalFailureIsThrown(): void
    {
        $this->queueService->publishEvent(Argument::cetera())->willThrow(new RuntimeException('queue down'));
        $this->uploadService->markUploadAsUnfinalized(Argument::cetera())->willThrow(new RuntimeException('graph down'));
        $this->logger->error(Argument::containingString('graph down'))->shouldBeCalledOnce();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('queue down');
        $this->schedule();
    }

    public function testUploadWhichCanNotBePutBackIsLogged(): void
    {
        $this->queueService->publishEvent(Argument::cetera())->willThrow(new RuntimeException('queue down'));
        $this->uploadService->markUploadAsUnfinalized(Argument::cetera())->willReturn(false);
        $this->logger->error(Argument::containingString('does not exist or is not complete anymore'))->shouldBeCalledOnce();

        $this->expectException(RuntimeException::class);
        $this->schedule();
    }

    // finalize() -----------------------------------------------------------------------------------------------------

    public function testFinalizeMergesChunksSetsFileAndMarksUploadAsFinalized(): void
    {
        $this->expectFileToBeMerged();
        $this->authProvider->setUserAndToken(Argument::type(Uuid::class))->shouldBeCalledOnce()->willReturn($this->authProvider->reveal());

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeDoesNothingIfUploadDoesNotExist(): void
    {
        $this->elementManager->getElement($this->uploadId)->willReturn(null);
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();

        $this->service->finalize($this->uploadId);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('notFinalizingStateProvider')]
    public function testFinalizeDoesNothingIfUploadIsNotBeingFinalized(?UploadFinalizationState $state): void
    {
        $this->upload->getFinalizationState()->willReturn($state);
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFinalized(Argument::any())->shouldNotBeCalled();

        $this->service->finalize($this->uploadId);
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{UploadFinalizationState|null}>
     */
    public static function notFinalizingStateProvider(): array
    {
        return [
            'none' => [null],
            'completed' => [UploadFinalizationState::COMPLETED],
            'failed' => [UploadFinalizationState::FAILED],
        ];
    }

    public function testFinalizeFailsUploadWithoutHashState(): void
    {
        $this->upload->getHashState()->willReturn(null);
        $this->expectUploadToFail('could not be created');

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeFailsUploadIfTargetDoesNotExistAnymore(): void
    {
        $this->elementManager->getElement($this->targetId)->willReturn(null);
        $this->expectUploadToFail('does not exist anymore');

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeFailsUploadIfChunkDeletionOfAFailedUploadFails(): void
    {
        $this->upload->getHashState()->willReturn(null);
        $this->s3Service->deleteFileChunks(Argument::any())->willThrow(new RuntimeException('s3 down'));
        $this->uploadService->markUploadAsFailed($this->upload->reveal(), Argument::any())->shouldBeCalledOnce();
        $this->logger->error(Argument::containingString('s3 down'))->shouldBeCalledOnce();
        $this->logger->error(Argument::containingString('has no hash state'))->shouldBeCalledOnce();
        $this->logger->error(Argument::containingString('Finalization of upload'))->shouldBeCalledOnce();

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeFailsUploadIfTargetAlreadyHasAFile(): void
    {
        $this->elementService->hasFile(Argument::any())->willReturn(true);
        $this->expectUploadToFail('already has an associated file');

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeSucceedsWithHasFileTrueWhenTargetAlreadyHadAFileAtUploadCreation(): void
    {
        $this->upload->targetHadFileAtCreation()->willReturn(true);
        $this->elementService->hasFile(Argument::any())->willReturn(true);
        $this->element->hasProperty('file')->willReturn(false);
        $this->expectFileToBeMerged();

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeFailsUploadIfLockCanNotBeAcquired(): void
    {
        $this->fileCreationLockService->acquire(Argument::any())->willReturn(null);
        $this->fileCreationLockService->release(Argument::cetera())->shouldNotBeCalled();
        $this->expectUploadToFail('currently creating the file');

        $this->service->finalize($this->uploadId);
    }

    public function testFinalizeOfAnAlreadyStoredFileOnlyFinishesTheUpload(): void
    {
        $this->elementService->hasFile(Argument::any())->willReturn(true);
        $this->element->hasProperty('file')->willReturn(true);
        $this->element->getProperty('file')->willReturn(['hash' => ['sha256' => self::HASH]]);
        $this->s3Service->mergeFileChunks(Argument::any())->shouldNotBeCalled();
        $this->elementFileDeletionService->deletePreviousFileAfterReplace(Argument::any())->shouldNotBeCalled();
        $this->s3Service->deleteFileChunks(Argument::any())->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFinalized($this->upload->reveal())->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();
        $this->fileCreationLockService->release($this->targetId, 'lock-token')->shouldBeCalledOnce();

        $this->service->finalize($this->uploadId);
        $this->addToAssertionCount(1);
    }

    public function testFinalizeDeletesPreviousFileOnlyAfterFlushOfTheElement(): void
    {
        $log = [];
        $this->s3Service->mergeFileChunks(Argument::any())->will(function () use (&$log) {
            $log[] = 'merge-chunks';

            return 5;
        });
        $this->element->addProperty(Argument::cetera())->willReturn($this->element->reveal());
        $this->elementManager->flush()->will(function () use (&$log) {
            $log[] = 'flush';

            return $this->reveal();
        });
        $this->elementFileDeletionService->deletePreviousFileAfterReplace(Argument::any())->will(function () use (&$log) {
            $log[] = 'delete-previous';
        });
        $this->s3Service->deleteFileChunks(Argument::any())->will(function () use (&$log) {
            $log[] = 'delete-chunks';
        });
        $this->uploadService->markUploadAsFinalized(Argument::any())->will(function () use (&$log) {
            $log[] = 'mark-finalized';
        });

        $this->service->finalize($this->uploadId);

        $this->assertSame(['merge-chunks', 'flush', 'delete-previous', 'delete-chunks', 'mark-finalized'], $log);
    }

    public function testFinalizeRethrowsFailureOfTheMergeSoThatTheWorkerRetries(): void
    {
        $this->s3Service->mergeFileChunks(Argument::any())->willThrow(new RuntimeException('merge failed'));
        // all chunks stay and the upload stays finalizing, so that the retry can merge them
        $this->s3Service->deleteFileChunks(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFinalized(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsUnfinalized(Argument::cetera())->shouldNotBeCalled();
        $this->eventDispatcher->dispatch(Argument::any())->shouldNotBeCalled();
        // the lock is released nonetheless
        $this->fileCreationLockService->release($this->targetId, 'lock-token')->shouldBeCalledOnce();
        // writes which were queued before the failure must not make later writes of the worker fail
        $this->elementManager->clear()->shouldBeCalledOnce()->willReturn($this->elementManager->reveal());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('merge failed');
        $this->service->finalize($this->uploadId);
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function storageOutageProvider(): array
    {
        $transportException = new class('timeout') extends RuntimeException implements TransportExceptionInterface {};

        return [
            'network exception' => [new NetworkException('not reachable')],
            'server exception' => [(new ReflectionClass(ServerException::class))->newInstanceWithoutConstructor()],
            'transport exception' => [$transportException],
            'wrapped network exception' => [new RuntimeException("Caught exception 'not reachable' during multipart upload.", 0, new NetworkException('not reachable'))],
            'deeply wrapped transport exception' => [new RuntimeException('outer', 0, new RuntimeException('inner', 0, $transportException))],
        ];
    }

    #[DataProvider('storageOutageProvider')]
    public function testFinalizeAsksTheWorkerToStopIfTheStorageIsUnavailable(Throwable $outage): void
    {
        $this->s3Service->mergeFileChunks(Argument::any())->willThrow($outage);
        // the upload stays finalizing and untouched, it is not the upload's fault
        $this->s3Service->deleteFileChunks(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();
        $this->uploadService->markUploadAsFinalized(Argument::any())->shouldNotBeCalled();
        $this->uploadService->markUploadAsUnfinalized(Argument::cetera())->shouldNotBeCalled();
        $this->fileCreationLockService->release($this->targetId, 'lock-token')->shouldBeCalledOnce();

        try {
            $this->service->finalize($this->uploadId);
            $this->fail('Expected a QueueConsumerStopException.');
        } catch (QueueConsumerStopException $exception) {
            $this->assertSame($outage, $exception->getPrevious());
            $this->assertStringContainsString('storage is unavailable', $exception->getMessage());
        }
    }

    public function testFinalizeRethrowsFailingFlushAndDoesNotDeletePreviousFileOrChunks(): void
    {
        $this->element->addProperty(Argument::cetera())->willReturn($this->element->reveal());
        $this->elementManager->flush()->willThrow(new RuntimeException('flush failed'));
        $this->elementFileDeletionService->deletePreviousFileAfterReplace(Argument::any())->shouldNotBeCalled();
        $this->s3Service->deleteFileChunks(Argument::any())->shouldNotBeCalled();

        $this->expectException(RuntimeException::class);
        $this->service->finalize($this->uploadId);
    }

    /**
     * The merge already succeeded, so a failing cleanup step must not fail the upload, and must not skip the other,
     * independent cleanup steps.
     */
    #[DataProvider('cleanupStepProvider')]
    public function testFailingCleanupStepIsLoggedButOtherStepsStillRun(string $failingStep): void
    {
        $this->element->addProperty(Argument::cetera())->willReturn($this->element->reveal());
        $message = $failingStep.' failed';
        $steps = [
            'delete previous file' => fn () => $this->elementFileDeletionService->deletePreviousFileAfterReplace(Argument::any()),
            'delete chunks' => fn () => $this->s3Service->deleteFileChunks(Argument::any()),
            'mark finalized' => fn () => $this->uploadService->markUploadAsFinalized(Argument::any()),
        ];
        $steps[$failingStep]()->willThrow(new RuntimeException($message));
        foreach ($steps as $step => $prophecyFactory) {
            if ($step !== $failingStep) {
                $prophecyFactory()->shouldBeCalledOnce();
            }
        }
        $this->eventDispatcher->dispatch(Argument::that(fn ($event) => $event instanceof ElementFileReplaceEvent))->shouldBeCalledOnce();
        $uploadId = $this->uploadId->toString();
        $this->logger->error(Argument::that(
            fn (string $logMessage) => str_contains($logMessage, $uploadId) && str_contains($logMessage, $message)
        ))->shouldBeCalledOnce();

        $this->service->finalize($this->uploadId);
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cleanupStepProvider(): array
    {
        return [
            'previous file' => ['delete previous file'],
            'chunks' => ['delete chunks'],
            'record' => ['mark finalized'],
        ];
    }

    // markUploadAsFailedAfterGivingUp() ------------------------------------------------------------------------------

    public function testGivingUpFailsTheUploadAndDeletesItsChunks(): void
    {
        $this->s3Service->deleteFileChunks(Argument::any())->shouldBeCalledOnce();
        $this->uploadService->markUploadAsFailed($this->upload->reveal(), UploadFinalizationService::ERROR_FILE_CREATION_FAILED)->shouldBeCalledOnce();

        $this->service->markUploadAsFailedAfterGivingUp($this->uploadId);
        $this->addToAssertionCount(1);
    }

    public function testGivingUpDiscardsQueuedWritesOfTheFailedAttemptsFirst(): void
    {
        $this->upload->getFinalizationState()->willReturn(UploadFinalizationState::FINALIZING);
        $this->elementManager->clear()->shouldBeCalledOnce()->willReturn($this->elementManager->reveal());
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldBeCalledOnce();

        $this->service->markUploadAsFailedAfterGivingUp($this->uploadId);
    }

    public function testGivingUpDoesNothingIfUploadDoesNotExist(): void
    {
        $this->elementManager->getElement($this->uploadId)->willReturn(null);
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();

        $this->service->markUploadAsFailedAfterGivingUp($this->uploadId);
        $this->addToAssertionCount(1);
    }

    public function testGivingUpDoesNothingIfUploadIsNotBeingFinalized(): void
    {
        $this->upload->getFinalizationState()->willReturn(UploadFinalizationState::COMPLETED);
        $this->uploadService->markUploadAsFailed(Argument::cetera())->shouldNotBeCalled();

        $this->service->markUploadAsFailedAfterGivingUp($this->uploadId);
        $this->addToAssertionCount(1);
    }
}
