<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Factory\Type\Response;

use App\Contract\UploadInterface;
use App\Factory\Type\Response\NoContentResponseFactory;
use App\Type\UploadFinalizationState;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Safe\DateTime;

#[Small]
#[CoversClass(NoContentResponseFactory::class)]
class NoContentResponseFactoryTest extends TestCase
{
    use ProphecyTrait;

    public function testCreateNoContentResponseWithResumableUploadHeadersFromUploadWorks(): void
    {
        $expires = DateTime::createFromFormat('Y-m-d H:i:s', '2026-04-19 13:34:00');

        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->shouldBeCalledOnce()->willReturn(false);
        $upload->getUploadOffset()->shouldBeCalledOnce()->willReturn(1234);
        $upload->getUploadLength()->shouldBeCalledOnce()->willReturn(null);
        $upload->getExpires()->shouldBeCalledOnce()->willReturn($expires);
        $upload->getFinalizationState()->willReturn(null);
        $upload->getFinalizationError()->willReturn(null);

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        $emberNexusConfiguration->getFileUploadExpiresAfterFirstRequestInSeconds()->shouldNotBeCalled();
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->shouldBeCalledOnce()->willReturn(555555);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->shouldBeCalledOnce()->willReturn(444444);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->shouldBeCalledOnce()->willReturn(333333);

        $noContentResponseFactory = new NoContentResponseFactory(
            $emberNexusConfiguration->reveal()
        );

        $response = $noContentResponseFactory->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal());

        $headers = $response->headers;

        $this->assertSame('?0', $headers->get('Upload-Complete'));
        $this->assertSame('1234', $headers->get('Upload-Offset'));
        $this->assertNull($headers->get('Location'));
        $this->assertNull($headers->get('Upload-Length'));
        $this->assertSame('max-age=0, max-size=555555, min-append-size=444444, max-append-size=333333', $headers->get('Upload-Limit'));
        $this->assertSame('Sun, 19 Apr 2026 13:34:00 GMT', $headers->get('Expires'));
        $this->assertSame('no-store, private', $headers->get('Cache-Control'));
    }

    public function testCreateNoContentResponseWithResumableUploadHeadersFromUploadWorksWithOptionalValuesAsWell(): void
    {
        $expires = DateTime::createFromFormat('Y-m-d H:i:s', '2026-04-20 00:00:00');

        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->shouldBeCalledOnce()->willReturn(true);
        $upload->getUploadOffset()->shouldBeCalledOnce()->willReturn(1234);
        $upload->getUploadLength()->shouldBeCalledOnce()->willReturn(4567);
        $upload->getExpires()->shouldBeCalledOnce()->willReturn($expires);
        $upload->getFinalizationState()->willReturn(null);
        $upload->getFinalizationError()->willReturn(null);

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        $emberNexusConfiguration->getFileUploadExpiresAfterFirstRequestInSeconds()->shouldNotBeCalled();
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->shouldBeCalledOnce()->willReturn(555555);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->shouldBeCalledOnce()->willReturn(444444);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->shouldBeCalledOnce()->willReturn(333333);

        $noContentResponseFactory = new NoContentResponseFactory(
            $emberNexusConfiguration->reveal()
        );

        $response = $noContentResponseFactory->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal(), 'new-location');

        $headers = $response->headers;

        $this->assertSame('?1', $headers->get('Upload-Complete'));
        $this->assertSame('1234', $headers->get('Upload-Offset'));
        $this->assertSame('new-location', $headers->get('Location'));
        $this->assertSame('4567', $headers->get('Upload-Length'));
        $this->assertSame('max-age=0, max-size=555555, min-append-size=444444, max-append-size=333333', $headers->get('Upload-Limit'));
        $this->assertSame('Mon, 20 Apr 2026 00:00:00 GMT', $headers->get('Expires'));
        $this->assertSame('no-store, private', $headers->get('Cache-Control'));
    }

    public function testUploadLimitMaxAgeIsRemainingLifetimeOfUpload(): void
    {
        $expires = new DateTime('+1000 seconds');

        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->willReturn(false);
        $upload->getUploadOffset()->willReturn(0);
        $upload->getUploadLength()->willReturn(null);
        $upload->getExpires()->willReturn($expires);
        $upload->getFinalizationState()->willReturn(null);
        $upload->getFinalizationError()->willReturn(null);

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        // the full window must not leak into the header
        $emberNexusConfiguration->getFileUploadExpiresAfterFirstRequestInSeconds()->willReturn(666666);
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->willReturn(555555);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->willReturn(444444);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->willReturn(333333);

        $response = (new NoContentResponseFactory($emberNexusConfiguration->reveal()))
            ->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal());

        $this->assertSame(1, preg_match('/^max-age=(\d+), /', $response->headers->get('Upload-Limit') ?? '', $matches));
        $this->assertGreaterThanOrEqual(998, (int) $matches[1]);
        $this->assertLessThanOrEqual(1000, (int) $matches[1]);
        $this->assertSame(
            $expires->getTimestamp(),
            (new DateTime($response->headers->get('Expires') ?? ''))->getTimestamp()
        );
    }

    public function testUploadLimitMaxAgeIsNeverNegativeForExpiredUpload(): void
    {
        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->willReturn(false);
        $upload->getUploadOffset()->willReturn(0);
        $upload->getUploadLength()->willReturn(null);
        $upload->getExpires()->willReturn(new DateTime('-1000 seconds'));
        $upload->getFinalizationState()->willReturn(null);
        $upload->getFinalizationError()->willReturn(null);

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->willReturn(1);

        $response = (new NoContentResponseFactory($emberNexusConfiguration->reveal()))
            ->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal());

        $this->assertStringStartsWith('max-age=0, ', $response->headers->get('Upload-Limit') ?? '');
    }

    public function testFinalizationStateAndErrorAreReported(): void
    {
        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->willReturn(true);
        $upload->getUploadOffset()->willReturn(10);
        $upload->getUploadLength()->willReturn(10);
        $upload->getExpires()->willReturn(new DateTime('+1000 seconds'));
        $upload->getFinalizationState()->willReturn(UploadFinalizationState::FAILED);
        $upload->getFinalizationError()->willReturn("first line\nsecond line");

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->willReturn(1);

        $response = (new NoContentResponseFactory($emberNexusConfiguration->reveal()))
            ->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal());

        $this->assertSame('failed', $response->headers->get('Upload-Finalization-State'));
        $this->assertSame('first line second line', $response->headers->get('Upload-Finalization-Error'));
    }

    public function testNoFinalizationHeadersWithoutFinalizationState(): void
    {
        $upload = $this->prophesize(UploadInterface::class);
        $upload->isUploadComplete()->willReturn(false);
        $upload->getUploadOffset()->willReturn(0);
        $upload->getUploadLength()->willReturn(null);
        $upload->getExpires()->willReturn(new DateTime('+1000 seconds'));
        $upload->getFinalizationState()->willReturn(null);
        $upload->getFinalizationError()->willReturn(null);

        $emberNexusConfiguration = $this->prophesize(EmberNexusConfiguration::class);
        $emberNexusConfiguration->getFileMaxFileSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMinChunkSizeInBytes()->willReturn(1);
        $emberNexusConfiguration->getFileUploadMaxChunkSizeInBytes()->willReturn(1);

        $response = (new NoContentResponseFactory($emberNexusConfiguration->reveal()))
            ->createNoContentResponseWithResumableUploadHeadersFromUpload($upload->reveal());

        $this->assertFalse($response->headers->has('Upload-Finalization-State'));
        $this->assertFalse($response->headers->has('Upload-Finalization-Error'));
    }
}
