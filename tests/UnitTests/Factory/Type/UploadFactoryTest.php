<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Type;

use App\Contract\NodeElementInterface;
use App\Contract\RelationElementInterface;
use App\Contract\UploadInterface;
use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Factory\Type\UploadFactory;
use App\Service\PropertyParseService;
use App\Type\UploadFinalizationState;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Safe\DateTime;

#[Small]
#[CoversClass(UploadFactory::class)]
class UploadFactoryTest extends TestCase
{
    use ProphecyTrait;

    public function buildUploadFactory(
        ?PropertyParseService $propertyParseService = null,
        ?Client400BadContentExceptionFactory $client400BadContentExceptionFactory = null,
    ): UploadFactory {
        return new UploadFactory(
            $propertyParseService ?? $this->prophesize(PropertyParseService::class)->reveal(),
            $client400BadContentExceptionFactory ?? $this->prophesize(Client400BadContentExceptionFactory::class)->reveal(),
        );
    }

    public function testCreateUploadFromElement(): void
    {
        $elementId = Uuid::fromString('02IiNr0G8viOVKkW9qIia8QHPAo5WuJZFMjRP');
        $uploadTarget = Uuid::fromString('02IiNr0G8viOVKk4HN2WPugRtxpWwFgvE9ArW');
        $uploadOwner = Uuid::fromString('02IiNr0G8viOVKk3uiBdSMyv8DMvmb2xGhIia');
        $expires = new DateTime();

        $properties = [];

        $element = $this->prophesize(NodeElementInterface::class);
        $element->getLabel()->shouldBeCalledOnce()->willReturn('Upload');
        $element->getId()->shouldBeCalledOnce()->willReturn($elementId);
        $element->getProperties()->shouldBeCalledOnce()->willReturn($properties);

        $propertyParseService = $this->prophesize(PropertyParseService::class);
        $propertyParseService->getUploadLengthFromProperties(Argument::is($properties))->willReturn(1111);
        $propertyParseService->getUploadOffsetFromProperties(Argument::is($properties))->willReturn(2222);
        $propertyParseService->isUploadCompleteFromProperties(Argument::is($properties))->willReturn(false);
        $propertyParseService->getUploadTargetFromProperties(Argument::is($properties))->willReturn($uploadTarget);
        $propertyParseService->getChunkIdsFromProperties(Argument::is($properties))->willReturn(['a', 'b', 'c', 'd', 'e']);
        $propertyParseService->getUploadOwnerFromProperties(Argument::is($properties))->willReturn($uploadOwner);
        $propertyParseService->getExtensionFromProperties(Argument::is($properties))->willReturn('some-ext');
        $propertyParseService->getExpiresFromProperties(Argument::is($properties))->willReturn($expires);
        $propertyParseService->getHashStateFromProperties(Argument::is($properties))->willReturn('some-hash-state');
        $propertyParseService->targetHadFileAtCreationFromProperties(Argument::is($properties))->willReturn(true);
        $propertyParseService->getFinalizationStateFromProperties(Argument::is($properties))->willReturn(UploadFinalizationState::FAILED);
        $propertyParseService->getFinalizationErrorFromProperties(Argument::is($properties))->willReturn('some-error');

        $uploadFactory = $this->buildUploadFactory(
            propertyParseService: $propertyParseService->reveal()
        );

        $upload = $uploadFactory->createUploadFromElement($element->reveal());

        $this->assertSame($elementId, $upload->getId());
        $this->assertSame(1111, $upload->getUploadLength());
        $this->assertSame(2222, $upload->getUploadOffset());
        $this->assertSame(false, $upload->isUploadComplete());
        $this->assertSame($uploadTarget, $upload->getUploadTarget());
        $this->assertSame(5, $upload->getAlreadyUploadedChunks());
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $upload->getChunkIds());
        $this->assertSame($uploadOwner, $upload->getUploadOwner());
        $this->assertSame('some-ext', $upload->getExtension());
        $this->assertSame($expires, $upload->getExpires());
        $this->assertSame('some-hash-state', $upload->getHashState());
        $this->assertTrue($upload->targetHadFileAtCreation());
        $this->assertSame(UploadFinalizationState::FAILED, $upload->getFinalizationState());
        $this->assertSame('some-error', $upload->getFinalizationError());
    }

    public function testCreateUploadFromElementThrowsWhenElementIsNotANode(): void
    {
        $element = $this->prophesize(RelationElementInterface::class);

        $exception = $this->prophesize(Client400BadContentException::class)->reveal();

        $client400BadContentExceptionFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $client400BadContentExceptionFactory->createFromDetail(Argument::is('Upload element must be a node, not a relation.'))->shouldBeCalledOnce()->willReturn($exception);

        $uploadFactory = $this->buildUploadFactory(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory->reveal()
        );

        $this->expectException(Client400BadContentException::class);

        $uploadFactory->createUploadFromElement($element->reveal());
    }

    public function testCreateUploadFromElementThrowsWhenNodeIsNotOfTypeUpload(): void
    {
        $element = $this->prophesize(NodeElementInterface::class);
        $element->getLabel()->shouldBeCalledOnce()->willReturn('NotAnUpload');

        $exception = $this->prophesize(Client400BadContentException::class)->reveal();

        $client400BadContentExceptionFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $client400BadContentExceptionFactory->createFromDetail(Argument::is('Can not cast element of type NotAnUpload to upload.'))->shouldBeCalledOnce()->willReturn($exception);

        $uploadFactory = $this->buildUploadFactory(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory->reveal()
        );

        $this->expectException(Client400BadContentException::class);

        $uploadFactory->createUploadFromElement($element->reveal());
    }

    public function testCreateUploadFromElementThrowsWhenNodeHasMissingId(): void
    {
        $element = $this->prophesize(NodeElementInterface::class);
        $element->getLabel()->shouldBeCalledOnce()->willReturn('Upload');
        $element->getId()->shouldBeCalledOnce()->willReturn(null);

        $exception = $this->prophesize(Client400BadContentException::class)->reveal();

        $client400BadContentExceptionFactory = $this->prophesize(Client400BadContentExceptionFactory::class);
        $client400BadContentExceptionFactory->createFromDetail(Argument::is('Upload expects element id to not be null.'))->shouldBeCalledOnce()->willReturn($exception);

        $uploadFactory = $this->buildUploadFactory(
            client400BadContentExceptionFactory: $client400BadContentExceptionFactory->reveal()
        );

        $this->expectException(Client400BadContentException::class);

        $uploadFactory->createUploadFromElement($element->reveal());
    }

    public function testMarkUploadAsComplete(): void
    {
        $uploadId = Uuid::fromString('02IiNr0G8viOVKkt0rKwvY8EAusajdmyQpCSK');
        $uploadTarget = Uuid::fromString('02IiNr0G8viOVKkZLyYogVHqzHc1pxIWhCQ1b');
        $uploadOwner = Uuid::fromString('02IiNr0G8viOVKl3wKlr2IyBHgxJvDnt8szk5');
        $expires = new DateTime();

        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->shouldBeCalledOnce()->willReturn($uploadId);
        $upload->getUploadLength()->shouldBeCalledOnce()->willReturn(1111);
        $upload->getUploadOffset()->shouldBeCalledOnce()->willReturn(2222);
        $upload->isUploadComplete()->shouldNotBeCalled();
        $upload->getUploadTarget()->shouldBeCalledOnce()->willReturn($uploadTarget);
        $upload->getChunkIds()->shouldBeCalledOnce()->willReturn(['a', 'b', 'c']);
        $upload->getUploadOwner()->shouldBeCalledOnce()->willReturn($uploadOwner);
        $upload->getExtension()->shouldBeCalledOnce()->willReturn('ext');
        $upload->getExpires()->shouldBeCalledOnce()->willReturn($expires);
        $upload->getHashState()->shouldBeCalledOnce()->willReturn('some-hash-state');
        $upload->targetHadFileAtCreation()->shouldBeCalledOnce()->willReturn(true);

        $uploadFactory = $this->buildUploadFactory();

        $result = $uploadFactory->markUploadAsComplete($upload->reveal());

        $this->assertSame($uploadId, $result->getId());
        $this->assertSame(1111, $result->getUploadLength());
        $this->assertSame(2222, $result->getUploadOffset());
        $this->assertSame(true, $result->isUploadComplete());
        $this->assertSame($uploadTarget, $result->getUploadTarget());
        $this->assertSame(3, $result->getAlreadyUploadedChunks());
        $this->assertSame($uploadOwner, $result->getUploadOwner());
        $this->assertSame('ext', $result->getExtension());
        $this->assertSame($expires, $result->getExpires());
        $this->assertSame('some-hash-state', $result->getHashState());
        $this->assertTrue($result->targetHadFileAtCreation());
    }

    public function testAddNewChunkToUpload(): void
    {
        $uploadId = Uuid::fromString('02IiNr0G8viOVKkL6pMgLICKFfUwWK04zNFK2');
        $uploadTarget = Uuid::fromString('02IiNr0G8viOVKlFCU9pq7WPHAOzwIFS71Ztb');
        $uploadOwner = Uuid::fromString('02IiNr0G8viOVKjgZNNsE8ZFvu4Vh8rJRpKgt');
        $expires = new DateTime();

        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->shouldBeCalledOnce()->willReturn($uploadId);
        $upload->getUploadLength()->shouldBeCalledOnce()->willReturn(20000);
        $upload->getUploadOffset()->shouldBeCalledOnce()->willReturn(10000);
        $upload->isUploadComplete()->shouldBeCalledOnce()->willReturn(false);
        $upload->getUploadTarget()->shouldBeCalledOnce()->willReturn($uploadTarget);
        $upload->getChunkIds()->shouldBeCalledOnce()->willReturn(['a', 'b', 'c']);
        $upload->getUploadOwner()->shouldBeCalledOnce()->willReturn($uploadOwner);
        $upload->getExtension()->shouldBeCalledOnce()->willReturn('ext');
        $upload->getExpires()->shouldBeCalledOnce()->willReturn($expires);
        $upload->getHashState()->shouldBeCalledOnce()->willReturn('some-hash-state');
        $upload->targetHadFileAtCreation()->shouldBeCalledOnce()->willReturn(true);

        $uploadFactory = $this->buildUploadFactory();

        $result = $uploadFactory->addNewChunkToUpload($upload->reveal(), 9999, 'd');

        $this->assertSame($uploadId, $result->getId());
        $this->assertSame(20000, $result->getUploadLength());
        $this->assertSame(19999, $result->getUploadOffset());
        $this->assertSame(false, $result->isUploadComplete());
        $this->assertSame($uploadTarget, $result->getUploadTarget());
        $this->assertSame(4, $result->getAlreadyUploadedChunks());
        $this->assertSame(['a', 'b', 'c', 'd'], $result->getChunkIds());
        $this->assertSame($uploadOwner, $result->getUploadOwner());
        $this->assertSame('ext', $result->getExtension());
        $this->assertSame($expires, $result->getExpires());
        $this->assertSame('some-hash-state', $result->getHashState());
        $this->assertTrue($result->targetHadFileAtCreation());
    }

    public function testAddNewChunkToUploadUsesProvidedHashStateInsteadOfExistingUploadHashState(): void
    {
        $uploadId = Uuid::fromString('02IiNr0G8viOVKkL6pMgLICKFfUwWK04zNFK2');
        $uploadTarget = Uuid::fromString('02IiNr0G8viOVKlFCU9pq7WPHAOzwIFS71Ztb');
        $uploadOwner = Uuid::fromString('02IiNr0G8viOVKjgZNNsE8ZFvu4Vh8rJRpKgt');
        $expires = new DateTime();

        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->shouldBeCalledOnce()->willReturn($uploadId);
        $upload->getUploadLength()->shouldBeCalledOnce()->willReturn(20000);
        $upload->getUploadOffset()->shouldBeCalledOnce()->willReturn(10000);
        $upload->isUploadComplete()->shouldBeCalledOnce()->willReturn(false);
        $upload->getUploadTarget()->shouldBeCalledOnce()->willReturn($uploadTarget);
        $upload->getChunkIds()->shouldBeCalledOnce()->willReturn(['a', 'b', 'c']);
        $upload->getUploadOwner()->shouldBeCalledOnce()->willReturn($uploadOwner);
        $upload->getExtension()->shouldBeCalledOnce()->willReturn('ext');
        $upload->getExpires()->shouldBeCalledOnce()->willReturn($expires);
        $upload->getHashState()->shouldNotBeCalled();
        $upload->targetHadFileAtCreation()->shouldBeCalledOnce()->willReturn(false);

        $uploadFactory = $this->buildUploadFactory();

        $result = $uploadFactory->addNewChunkToUpload($upload->reveal(), 9999, 'd', 'new-hash-state');

        $this->assertSame('new-hash-state', $result->getHashState());
    }

    private function buildUploadDouble(array $chunkIds = ['a', 'b']): UploadInterface
    {
        $upload = $this->prophesize(UploadInterface::class);
        $upload->getId()->willReturn(Uuid::fromString('02IiNr0G8viOVKkt0rKwvY8EAusajdmyQpCSK'));
        $upload->getUploadLength()->willReturn(1111);
        $upload->getUploadOffset()->willReturn(2222);
        $upload->getUploadTarget()->willReturn(Uuid::fromString('02IiNr0G8viOVKkZLyYogVHqzHc1pxIWhCQ1b'));
        $upload->getChunkIds()->willReturn($chunkIds);
        $upload->getUploadOwner()->willReturn(Uuid::fromString('02IiNr0G8viOVKl3wKlr2IyBHgxJvDnt8szk5'));
        $upload->getExtension()->willReturn('ext');
        $upload->getExpires()->willReturn(new DateTime('2020-01-01'));
        $upload->getHashState()->willReturn('some-hash-state');
        $upload->targetHadFileAtCreation()->willReturn(true);

        return $upload->reveal();
    }

    public function testMarkUploadAsFinalizing(): void
    {
        $result = $this->buildUploadFactory()->markUploadAsFinalizing($this->buildUploadDouble());

        $this->assertTrue($result->isUploadComplete());
        $this->assertSame(UploadFinalizationState::FINALIZING, $result->getFinalizationState());
        $this->assertNull($result->getFinalizationError());
        $this->assertSame(['a', 'b'], $result->getChunkIds());
        $this->assertSame(2222, $result->getUploadOffset());
        $this->assertSame('some-hash-state', $result->getHashState());
        $this->assertTrue($result->targetHadFileAtCreation());
    }

    public function testMarkUploadAsFinalizingUsesProvidedHashState(): void
    {
        $result = $this->buildUploadFactory()->markUploadAsFinalizing($this->buildUploadDouble(), 'final-state');

        $this->assertSame('final-state', $result->getHashState());
    }

    public function testMarkUploadAsFinalizedKeepsOnlyTheRecord(): void
    {
        $expires = new DateTime('+3 hours');

        $result = $this->buildUploadFactory()->markUploadAsFinalized($this->buildUploadDouble(), $expires);

        $this->assertTrue($result->isUploadComplete());
        $this->assertSame(UploadFinalizationState::COMPLETED, $result->getFinalizationState());
        $this->assertNull($result->getFinalizationError());
        $this->assertSame([], $result->getChunkIds());
        $this->assertNull($result->getHashState());
        $this->assertSame($expires, $result->getExpires());
        $this->assertSame(2222, $result->getUploadOffset());
        $this->assertSame(1111, $result->getUploadLength());
        $this->assertTrue($result->targetHadFileAtCreation());
    }

    public function testMarkUploadAsFailedKeepsTheErrorAndOnlyTheRecord(): void
    {
        $expires = new DateTime('+3 hours');

        $result = $this->buildUploadFactory()->markUploadAsFailed($this->buildUploadDouble(), $expires, 'some-error');

        $this->assertTrue($result->isUploadComplete());
        $this->assertSame(UploadFinalizationState::FAILED, $result->getFinalizationState());
        $this->assertSame('some-error', $result->getFinalizationError());
        $this->assertSame([], $result->getChunkIds());
        $this->assertNull($result->getHashState());
        $this->assertSame($expires, $result->getExpires());
    }
}
