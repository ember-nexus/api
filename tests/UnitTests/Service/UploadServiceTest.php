<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service;

use App\Contract\RelationElementInterface;
use App\Contract\S3\FileOperationInterface;
use App\Contract\UploadInterface;
use App\Exception\Server500LogicErrorException;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Factory\Type\UploadFactory;
use App\Service\DeletionService;
use App\Service\ElementManager;
use App\Service\ElementTypeService;
use App\Service\S3Service;
use App\Service\UploadLockService;
use App\Service\UploadService;
use App\Type\NodeElement;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use DateTime;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Types\CypherMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

#[Small]
#[CoversClass(UploadService::class)]
class UploadServiceTest extends TestCase
{
    use ProphecyTrait;

    private function buildElementTypeService(?string $nodeLabel = 'Data'): ElementTypeService
    {
        $elementTypeService = $this->prophesize(ElementTypeService::class);
        $elementTypeService->resolveNodeLabel(Argument::any())->willReturn($nodeLabel);

        return $elementTypeService->reveal();
    }

    /**
     * @return array{0: UploadService, 1: ObjectProphecy<ElementManager>, 2: ObjectProphecy<Server500LogicErrorExceptionFactory>, 3: ObjectProphecy<S3OperationFactory>, 4: ObjectProphecy<S3Service>, 5: ObjectProphecy<UploadFactory>, 6: ObjectProphecy<CypherEntityManager>, 7: ObjectProphecy<DeletionService>}
     */
    private function buildService(
        ?ObjectProphecy $elementManager = null,
        ?ObjectProphecy $server500LogicErrorExceptionFactory = null,
        ?ObjectProphecy $fileOperationFactory = null,
        ?ObjectProphecy $s3Service = null,
        ?ObjectProphecy $uploadFactory = null,
        ?ObjectProphecy $cypherEntityManager = null,
        ?ObjectProphecy $deletionService = null,
        ?string $nodeLabel = 'Data',
        int $retentionInSeconds = 10800,
    ): array {
        $elementManager ??= $this->prophesize(ElementManager::class);
        $server500LogicErrorExceptionFactory ??= $this->prophesize(Server500LogicErrorExceptionFactory::class);
        $fileOperationFactory ??= $this->prophesize(S3OperationFactory::class);
        $s3Service ??= $this->prophesize(S3Service::class);
        $uploadFactory ??= $this->prophesize(UploadFactory::class);
        $cypherEntityManager ??= $this->prophesize(CypherEntityManager::class);
        $deletionService ??= $this->prophesize(DeletionService::class);

        $service = new UploadService(
            $elementManager->reveal(),
            $fileOperationFactory->reveal(),
            $s3Service->reveal(),
            $uploadFactory->reveal(),
            $cypherEntityManager->reveal(),
            $deletionService->reveal(),
            $this->buildElementTypeService($nodeLabel),
            (new EmberNexusConfiguration())->setFileFinishedUploadRetentionInSeconds($retentionInSeconds),
            $this->prophesize(UploadLockService::class)->reveal(),
            $server500LogicErrorExceptionFactory->reveal(),
        );

        return [$service, $elementManager, $server500LogicErrorExceptionFactory, $fileOperationFactory, $s3Service, $uploadFactory, $cypherEntityManager, $deletionService];
    }

    /**
     * @return ObjectProphecy<UploadInterface>
     */
    private function buildUpload(
        ?Uuid $id = null,
        ?int $uploadLength = 1000,
        int $uploadOffset = 0,
        bool $uploadComplete = false,
        ?Uuid $uploadTarget = null,
        array $chunkIds = [],
        ?Uuid $uploadOwner = null,
        string $extension = 'bin',
        ?string $hashState = null,
        ?UploadFinalizationState $finalizationState = null,
        ?string $finalizationError = null,
    ): ObjectProphecy {
        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->willReturn($id ?? Uuid::generate());
        $upload->getUploadLength()->willReturn($uploadLength);
        $upload->getUploadOffset()->willReturn($uploadOffset);
        $upload->isUploadComplete()->willReturn($uploadComplete);
        $upload->getUploadTarget()->willReturn($uploadTarget ?? Uuid::generate());
        $upload->getAlreadyUploadedChunks()->willReturn(count($chunkIds));
        $upload->getChunkIds()->willReturn($chunkIds);
        $upload->getLastChunkId()->willReturn([] === $chunkIds ? null : $chunkIds[array_key_last($chunkIds)]);
        $upload->getUploadOwner()->willReturn($uploadOwner ?? Uuid::generate());
        $upload->getExtension()->willReturn($extension);
        $upload->getExpires()->willReturn(new DateTime('2099-01-01'));
        $upload->getHashState()->willReturn($hashState);
        $upload->targetHadFileAtCreation()->willReturn(false);
        $upload->getFinalizationState()->willReturn($finalizationState);
        $upload->getFinalizationError()->willReturn($finalizationError);

        return $upload;
    }

    public function testGenerateUploadChunkIdIsRandomAndAcceptedInKeys(): void
    {
        [$service] = $this->buildService();

        $first = $service->generateUploadChunkId();
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{1,64}$/', $first);
        // base58 of 16 bytes has at most 22 characters
        $this->assertLessThanOrEqual(22, strlen($first));
        $this->assertGreaterThanOrEqual(16, strlen($first));
        $this->assertNotSame($first, $service->generateUploadChunkId());
    }

    public function testGeneratedUploadChunkIdsAreUnique(): void
    {
        [$service] = $this->buildService();

        $ids = [];
        for ($i = 0; $i < 200; ++$i) {
            $ids[] = $service->generateUploadChunkId();
        }
        $this->assertCount(200, array_unique($ids));
    }

    public function testMergeUploadElementCreatesNewElementWhenNoneExists(): void
    {
        $id = Uuid::generate();
        $uploadTarget = Uuid::generate();
        $uploadOwner = Uuid::generate();
        $upload = $this->buildUpload(id: $id, uploadTarget: $uploadTarget, uploadOwner: $uploadOwner, extension: 'png', hashState: 'abc');

        $capturedElement = null;
        [$service, $elementManager] = $this->buildService();
        $elementManager->getElement($id)->willReturn(null);
        $elementManager->merge(Argument::that(function (NodeElement $element) use (&$capturedElement) {
            $capturedElement = $element;

            return true;
        }))->shouldBeCalledOnce()->willReturn($elementManager->reveal());

        $service->mergeUploadElement($upload->reveal());

        $mergedElement = $capturedElement;
        $this->assertInstanceOf(NodeElement::class, $mergedElement);
        $this->assertTrue($mergedElement->getId()?->equals($id));
        $this->assertSame('Upload', $mergedElement->getLabel());
        $this->assertSame(
            [
                'uploadLength' => 1000,
                'uploadOffset' => 0,
                'uploadComplete' => false,
                'uploadTarget' => $uploadTarget->toString(),
                'chunkIds' => [],
                'lastChunkId' => null,
                'uploadOwner' => $uploadOwner->toString(),
                'extension' => 'png',
                'expires' => $mergedElement->getProperty('expires'),
                'hashState' => 'abc',
                'targetHadFileAtCreation' => false,
                'finalizationState' => null,
                'finalizationError' => null,
            ],
            $mergedElement->getProperties()
        );
    }

    public function testMergeUploadElementUpdatesExistingUploadElement(): void
    {
        $id = Uuid::generate();
        $existingElement = (new NodeElement())->setId($id)->setLabel('Upload');
        $upload = $this->buildUpload(id: $id, uploadLength: null, uploadOffset: 42);

        [$service, $elementManager] = $this->buildService();
        $elementManager->getElement($id)->willReturn($existingElement);
        $elementManager->merge($existingElement)->shouldBeCalledOnce()->willReturn($elementManager->reveal());

        $service->mergeUploadElement($upload->reveal());

        $this->assertNull($existingElement->getProperty('uploadLength'));
        $this->assertSame(42, $existingElement->getProperty('uploadOffset'));
    }

    public function testMergeUploadElementStoresFinalizationStateAndError(): void
    {
        $id = Uuid::generate();
        $existingElement = (new NodeElement())->setId($id)->setLabel('Upload');
        $upload = $this->buildUpload(id: $id, finalizationState: UploadFinalizationState::FAILED, finalizationError: 'broken');

        [$service, $elementManager] = $this->buildService();
        $elementManager->getElement($id)->willReturn($existingElement);
        $elementManager->merge($existingElement)->shouldBeCalledOnce()->willReturn($elementManager->reveal());

        $service->mergeUploadElement($upload->reveal());

        $this->assertSame('failed', $existingElement->getProperty('finalizationState'));
        $this->assertSame('broken', $existingElement->getProperty('finalizationError'));
    }

    public function testMergeUploadElementThrowsWhenExistingElementIsNotANode(): void
    {
        $id = Uuid::generate();
        $relationElement = $this->prophesize(RelationElementInterface::class)->reveal();
        $upload = $this->buildUpload(id: $id);

        $exception = $this->prophesize(Server500LogicErrorException::class)->reveal();
        [$service, $elementManager, $server500LogicErrorExceptionFactory] = $this->buildService();
        $elementManager->getElement($id)->willReturn($relationElement);
        $server500LogicErrorExceptionFactory->createFromTemplate(Argument::containingString('Expected upload element to be a node'))
            ->shouldBeCalledOnce()
            ->willReturn($exception);

        $this->expectException(Server500LogicErrorException::class);
        $service->mergeUploadElement($upload->reveal());
    }

    public function testMergeUploadElementThrowsWhenExistingElementHasWrongLabel(): void
    {
        $id = Uuid::generate();
        $existingElement = (new NodeElement())->setId($id)->setLabel('SomethingElse');
        $upload = $this->buildUpload(id: $id);

        $exception = $this->prophesize(Server500LogicErrorException::class)->reveal();
        [$service, $elementManager, $server500LogicErrorExceptionFactory] = $this->buildService();
        $elementManager->getElement($id)->willReturn($existingElement);
        $server500LogicErrorExceptionFactory->createFromTemplate(Argument::containingString("not 'SomethingElse'"))
            ->shouldBeCalledOnce()
            ->willReturn($exception);

        $this->expectException(Server500LogicErrorException::class);
        $service->mergeUploadElement($upload->reveal());
    }

    public function testMergeUploadElementThrowsWhenExistingElementHasNullLabel(): void
    {
        $id = Uuid::generate();
        $existingElement = (new NodeElement())->setId($id);
        $upload = $this->buildUpload(id: $id);

        $exception = $this->prophesize(Server500LogicErrorException::class)->reveal();
        [$service, $elementManager, $server500LogicErrorExceptionFactory] = $this->buildService();
        $elementManager->getElement($id)->willReturn($existingElement);
        $server500LogicErrorExceptionFactory->createFromTemplate(Argument::containingString("not 'null'"))
            ->shouldBeCalledOnce()
            ->willReturn($exception);

        $this->expectException(Server500LogicErrorException::class);
        $service->mergeUploadElement($upload->reveal());
    }

    public function testDeleteUploadDeletesElement(): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id);
        $element = (new NodeElement())->setId($id)->setLabel('Upload');

        [$service, $elementManager, , , , , , $deletionService] = $this->buildService();
        $elementManager->getElementOrFail($id)->willReturn($element)->shouldBeCalledOnce();
        $deletionService->delete($element)->shouldBeCalledOnce();

        $service->deleteUpload($upload->reveal());
    }

    public function testDeleteUploadAndChunksDeletesOnlyUploadWhenNoChunkUploadedYet(): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id);
        $element = (new NodeElement())->setId($id)->setLabel('Upload');

        [$service, $elementManager, , $fileOperationFactory, $s3Service, , , $deletionService] = $this->buildService();
        $fileOperationFactory->createFileOperationFromUpload(Argument::cetera())->shouldNotBeCalled();
        $s3Service->deleteFile(Argument::any())->shouldNotBeCalled();
        $elementManager->getElementOrFail($id)->willReturn($element);
        $deletionService->delete($element)->shouldBeCalledOnce();

        $service->deleteUploadAndChunks($upload->reveal());
    }

    public function testDeleteUploadAndChunksDeletesAllChunks(): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id, chunkIds: ['aaaaaaaaaaaaaaa1', 'aaaaaaaaaaaaaaa2']);
        $element = (new NodeElement())->setId($id)->setLabel('Upload');

        [$service, $elementManager, , $fileOperationFactory, $s3Service, , , $deletionService] = $this->buildService();
        $fileOperation = $this->prophesize(FileOperationInterface::class)->reveal();
        foreach ([1, 2] as $chunk) {
            $fileOperationFactory->createFileOperationFromUpload($upload->reveal(), $chunk, 'aaaaaaaaaaaaaaa'.$chunk)->willReturn($fileOperation)->shouldBeCalledOnce();
        }
        $s3Service->deleteFile($fileOperation)->shouldBeCalledTimes(2);
        $elementManager->getElementOrFail($id)->willReturn($element);
        $deletionService->delete($element)->shouldBeCalledOnce();

        $service->deleteUploadAndChunks($upload->reveal());
    }

    private function buildSummarizedResultOf(CypherMap ...$maps): SummarizedResult
    {
        $summary = null;

        return new SummarizedResult($summary, $maps);
    }

    #[DataProvider('hasUploadsTargetingProvider')]
    public function testHasUploadsTargeting(bool $uploadFound): void
    {
        [$service, , , , , , $cypherEntityManager] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $maps = $uploadFound ? [new CypherMap(['u.id' => Uuid::generate()->toString()])] : [];
        $client->runStatement(Argument::any())->willReturn($this->buildSummarizedResultOf(...$maps));
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $this->assertSame($uploadFound, $service->hasUploadsTargeting(Uuid::generate()));
    }

    public function testUploadsTargetingQueryIncludesAttachedRelationsOnlyWhenLabelResolves(): void
    {
        foreach ([['Da`ta', true], [null, false]] as [$label, $expectsClause]) {
            [$service, , , , , , $cypherEntityManager] = $this->buildService(nodeLabel: $label);
            $client = $this->prophesize(ClientInterface::class);
            $client->runStatement(Argument::that(function (Statement $statement) use ($expectsClause) {
                $text = $statement->getText();

                return $expectsClause
                    ? str_contains($text, 'OR u.uploadTarget IN [(:`Da``ta` {id: $elementId})-[r]-() | r.id]')
                    : !str_contains($text, ' OR u.uploadTarget IN') && str_contains($text, 'u.uploadTarget = $elementId');
            }))->shouldBeCalledOnce()->willReturn($this->buildSummarizedResultOf());
            $cypherEntityManager->getClient()->willReturn($client->reveal());

            $service->hasUploadsTargeting(Uuid::generate());
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function hasUploadsTargetingProvider(): array
    {
        return ['upload found' => [true], 'no upload' => [false]];
    }

    public function testDeleteUploadsTargetingDoesNothingWhenNoUploadsFound(): void
    {
        $elementId = Uuid::generate();

        [$service, $elementManager, , , , , $cypherEntityManager] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::any())->willReturn($this->buildSummarizedResultOf());
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $elementManager->getElement(Argument::any())->shouldNotBeCalled();

        $service->deleteUploadsTargeting($elementId);
        $this->addToAssertionCount(1);
    }

    public function testDeleteUploadsTargetingSkipsUploadsAlreadyGone(): void
    {
        $elementId = Uuid::generate();
        $uploadId = Uuid::generate();

        [$service, $elementManager, , , , , $cypherEntityManager, $deletionService] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::any())->willReturn($this->buildSummarizedResultOf(new CypherMap(['u.id' => $uploadId->toString()])));
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $elementManager->getElement(Argument::that(fn (Uuid $id) => $id->equals($uploadId)))->willReturn(null);
        $deletionService->delete(Argument::any())->shouldNotBeCalled();

        $service->deleteUploadsTargeting($elementId);
        $this->addToAssertionCount(1);
    }

    public function testDeleteUploadsTargetingSkipsUploadsThatFailToParse(): void
    {
        $elementId = Uuid::generate();
        $uploadId = Uuid::generate();
        $uploadElement = (new NodeElement())->setId($uploadId)->setLabel('Upload');

        [$service, $elementManager, , , , $uploadFactory, $cypherEntityManager, $deletionService] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::any())->willReturn($this->buildSummarizedResultOf(new CypherMap(['u.id' => $uploadId->toString()])));
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $elementManager->getElement(Argument::that(fn (Uuid $id) => $id->equals($uploadId)))->willReturn($uploadElement);
        $uploadFactory->createUploadFromElement($uploadElement)->willThrow(new Exception('bad upload'));
        $deletionService->delete(Argument::any())->shouldNotBeCalled();

        $service->deleteUploadsTargeting($elementId);
        $this->addToAssertionCount(1);
    }

    public function testDeleteUploadsTargetingDeletesFoundUploadsAndTheirChunks(): void
    {
        $elementId = Uuid::generate();
        $uploadId = Uuid::generate();
        $uploadElement = (new NodeElement())->setId($uploadId)->setLabel('Upload');
        $upload = $this->buildUpload(id: $uploadId, chunkIds: ['aaaaaaaaaaaaaaa1'])->reveal();

        [$service, $elementManager, , $fileOperationFactory, $s3Service, $uploadFactory, $cypherEntityManager, $deletionService] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::any())->willReturn($this->buildSummarizedResultOf(new CypherMap(['u.id' => $uploadId->toString()])));
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $elementManager->getElement(Argument::that(fn (Uuid $id) => $id->equals($uploadId)))->willReturn($uploadElement);
        $uploadFactory->createUploadFromElement($uploadElement)->willReturn($upload);

        $fileOperation = $this->prophesize(FileOperationInterface::class)->reveal();
        $fileOperationFactory->createFileOperationFromUpload($upload, 1, 'aaaaaaaaaaaaaaa1')->willReturn($fileOperation);
        $s3Service->deleteFile($fileOperation)->shouldBeCalledOnce();

        $elementManager->getElementOrFail($uploadId)->willReturn($uploadElement);
        $deletionService->delete($uploadElement)->shouldBeCalledOnce();

        $service->deleteUploadsTargeting($elementId);
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function appendChunkResultProvider(): array
    {
        return ['offset matches' => [true, true], 'concurrently modified' => [false, false]];
    }

    #[DataProvider('appendChunkResultProvider')]
    public function testAppendChunkIfOffsetMatchesReportsWhetherUploadWasUpdated(bool $rowReturned, bool $expected): void
    {
        $id = Uuid::generate();
        $expectedUpload = $this->buildUpload(id: $id, uploadOffset: 500, chunkIds: ['aaaaaaaaaaaaaaa1'])->reveal();
        $nextUpload = $this->buildUpload(id: $id, uploadOffset: 1000, uploadComplete: true, chunkIds: ['aaaaaaaaaaaaaaa1', 'aaaaaaaaaaaaaaa2'], hashState: 'state')->reveal();

        [$service, $elementManager, , , , , $cypherEntityManager] = $this->buildService();
        // the list is written by a flushed merge, but only if the compare-and-set succeeded
        $elementManager->getElement($id)->willReturn(null);
        $elementManager->merge(Argument::that(fn (NodeElement $element) => ['aaaaaaaaaaaaaaa1', 'aaaaaaaaaaaaaaa2'] === $element->getProperty('chunkIds') && 'aaaaaaaaaaaaaaa2' === $element->getProperty('lastChunkId')))
            ->shouldBeCalledTimes($rowReturned ? 1 : 0)->willReturn($elementManager->reveal());
        $elementManager->flush()->shouldBeCalledTimes($rowReturned ? 1 : 0)->willReturn($elementManager->reveal());
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::that(function (Statement $statement) use ($id) {
            $parameters = $statement->getParameters();

            return str_contains($statement->getText(), 'WHERE u.uploadOffset = $expectedOffset')
                && str_contains($statement->getText(), 'coalesce(u.lastChunkId, "") = $expectedLastChunkId')
                && $parameters['id'] === $id->toString()
                && 500 === $parameters['expectedOffset']
                && 'aaaaaaaaaaaaaaa1' === $parameters['expectedLastChunkId']
                && 1000 === $parameters['uploadOffset']
                && true === $parameters['uploadComplete']
                && 'aaaaaaaaaaaaaaa2' === $parameters['lastChunkId']
                && 'state' === $parameters['hashState'];
        }))->shouldBeCalledOnce()->willReturn(
            $rowReturned ? $this->buildSummarizedResultOf(new CypherMap(['u.id' => $id->toString()])) : $this->buildSummarizedResultOf()
        );
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $this->assertSame($expected, $service->appendChunkIfOffsetMatches($expectedUpload, $nextUpload));
    }

    #[DataProvider('appendChunkResultProvider')]
    public function testMarkUploadAsUnfinalizedReportsWhetherUploadWasUpdated(bool $rowReturned, bool $expected): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id, uploadOffset: 500, uploadComplete: true, chunkIds: ['aaaaaaaaaaaaaaa1'])->reveal();

        [$service, $elementManager, , , , , $cypherEntityManager] = $this->buildService();
        // only the graph is touched, nothing of the entity manager
        $elementManager->merge(Argument::any())->shouldNotBeCalled();
        $elementManager->flush()->shouldNotBeCalled();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::that(function (Statement $statement) use ($id) {
            $parameters = $statement->getParameters();

            return str_contains($statement->getText(), 'WHERE u.uploadComplete = true')
                && str_contains($statement->getText(), 'SET u.uploadComplete = false, u.finalizationState = null, u.hashState = $hashState')
                && $parameters['id'] === $id->toString()
                && 'final-state' === $parameters['hashState'];
        }))->shouldBeCalledOnce()->willReturn(
            $rowReturned ? $this->buildSummarizedResultOf(new CypherMap(['u.id' => $id->toString()])) : $this->buildSummarizedResultOf()
        );
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $this->assertSame($expected, $service->markUploadAsUnfinalized($upload, 'final-state'));
    }

    #[DataProvider('appendChunkResultProvider')]
    public function testMarkUploadAsFinalizingReportsWhetherUploadWasUpdated(bool $rowReturned, bool $expected): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id, uploadComplete: true)->reveal();

        [$service, $elementManager, , , , , $cypherEntityManager] = $this->buildService();
        $elementManager->merge(Argument::any())->shouldNotBeCalled();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::that(function (Statement $statement) use ($id) {
            $parameters = $statement->getParameters();

            return str_contains($statement->getText(), 'WHERE u.uploadComplete = true AND u.finalizationState IS NULL')
                && str_contains($statement->getText(), 'SET u.finalizationState = $finalizationState, u.hashState = $hashState')
                && $parameters['id'] === $id->toString()
                && 'finalizing' === $parameters['finalizationState']
                && 'final-state' === $parameters['hashState'];
        }))->shouldBeCalledOnce()->willReturn(
            $rowReturned ? $this->buildSummarizedResultOf(new CypherMap(['u.id' => $id->toString()])) : $this->buildSummarizedResultOf()
        );
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $this->assertSame($expected, $service->markUploadAsFinalizing($upload, 'final-state'));
    }

    public function testMarkUploadAsFinalizedStoresTheRecordForTheConfiguredRetentionAndFlushes(): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id, uploadComplete: true, chunkIds: ['aaaaaaaaaaaaaaa1'])->reveal();
        $finalizedUpload = $this->buildUpload(id: $id, uploadComplete: true, finalizationState: UploadFinalizationState::COMPLETED)->reveal();

        [$service, $elementManager, , , , $uploadFactory] = $this->buildService(retentionInSeconds: 7200);
        $uploadFactory->markUploadAsFinalized($upload, Argument::that(function (DateTime $expires) {
            $secondsFromNow = $expires->getTimestamp() - time();

            return abs($secondsFromNow - 7200) <= 5;
        }))->shouldBeCalledOnce()->willReturn($finalizedUpload);
        $elementManager->getElement($id)->willReturn(null);
        $elementManager->merge(Argument::that(fn (NodeElement $element) => 'completed' === $element->getProperty('finalizationState')))->shouldBeCalledOnce()->willReturn($elementManager->reveal());
        $elementManager->flush()->shouldBeCalledOnce()->willReturn($elementManager->reveal());

        $service->markUploadAsFinalized($upload);
    }

    public function testMarkUploadAsFailedStoresTheErrorAndFlushes(): void
    {
        $id = Uuid::generate();
        $upload = $this->buildUpload(id: $id, uploadComplete: true)->reveal();
        $failedUpload = $this->buildUpload(id: $id, uploadComplete: true, finalizationState: UploadFinalizationState::FAILED, finalizationError: 'broken')->reveal();

        [$service, $elementManager, , , , $uploadFactory] = $this->buildService();
        $uploadFactory->markUploadAsFailed($upload, Argument::type(DateTime::class), 'broken')->shouldBeCalledOnce()->willReturn($failedUpload);
        $elementManager->getElement($id)->willReturn(null);
        $elementManager->merge(Argument::that(fn (NodeElement $element) => 'failed' === $element->getProperty('finalizationState') && 'broken' === $element->getProperty('finalizationError')))->shouldBeCalledOnce()->willReturn($elementManager->reveal());
        $elementManager->flush()->shouldBeCalledOnce()->willReturn($elementManager->reveal());

        $service->markUploadAsFailed($upload, 'broken');
    }

    public function testHasUploadsTargetingIgnoresFinalizedAndFailedUploads(): void
    {
        [$service, , , , , , $cypherEntityManager] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::that(
            fn (Statement $statement) => str_contains($statement->getText(), 'AND (u.finalizationState IS NULL OR u.finalizationState = "finalizing")')
        ))->shouldBeCalledOnce()->willReturn($this->buildSummarizedResultOf());
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $this->assertFalse($service->hasUploadsTargeting(Uuid::generate()));
    }

    public function testDeleteUploadsTargetingAlsoFindsFinalizedAndFailedUploads(): void
    {
        [$service, , , , , , $cypherEntityManager] = $this->buildService();
        $client = $this->prophesize(ClientInterface::class);
        $client->runStatement(Argument::that(
            fn (Statement $statement) => !str_contains($statement->getText(), 'finalizationState')
        ))->shouldBeCalledOnce()->willReturn($this->buildSummarizedResultOf());
        $cypherEntityManager->getClient()->willReturn($client->reveal());

        $service->deleteUploadsTargeting(Uuid::generate());
    }
}
