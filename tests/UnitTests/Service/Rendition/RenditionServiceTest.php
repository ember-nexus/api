<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Rendition;

use App\Factory\Exception\Server500InternalServerErrorExceptionFactory;
use App\Factory\Type\S3\S3OperationFactory;
use App\Service\ElementManager;
use App\Service\Rendition\RenditionMetadataStore;
use App\Service\Rendition\RenditionService;
use App\Service\S3Service;
use App\Type\NodeElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Predis\Client as RedisClient;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;

#[Small]
#[CoversClass(RenditionService::class)]
class RenditionServiceTest extends TestCase
{
    use ProphecyTrait;

    private function buildService(): RenditionService
    {
        return new RenditionService(
            $this->prophesize(ElementManager::class)->reveal(),
            $this->prophesize(RenditionMetadataStore::class)->reveal(),
            $this->prophesize(RedisClient::class)->reveal(),
            $this->prophesize(S3OperationFactory::class)->reveal(),
            $this->prophesize(S3Service::class)->reveal(),
            $this->prophesize(LoggerInterface::class)->reveal(),
            $this->prophesize(Server500InternalServerErrorExceptionFactory::class)->reveal(),
        );
    }

    private function buildFileElement(?string $sha256 = 'abc', bool $hasFile = true): NodeElement
    {
        $element = new NodeElement();
        $element->setLabel('File');
        $element->addProperty('hasFile', $hasFile);
        if (null !== $sha256) {
            $element->addProperty('file', ['extension' => 'txt', 'hash' => ['sha256' => $sha256]]);
        }

        return $element;
    }

    public function testSourceHashUsesTheRenditionNotation(): void
    {
        $this->assertSame('sha256:abc', $this->buildService()->getSourceHash($this->buildFileElement('ABC')));
    }

    public function testSourceHashIsNullWithoutFileOrHash(): void
    {
        $service = $this->buildService();

        $this->assertNull($service->getSourceHash($this->buildFileElement(null, false)));
        $this->assertNull($service->getSourceHash($this->buildFileElement(null)));
        $this->assertNull($service->getSourceHash($this->buildFileElement('abc', false)));
    }

    public function testRenditionIsStaleIfItsSourceHashDiffers(): void
    {
        $service = $this->buildService();

        $this->assertFalse($service->isStale(['sourceHash' => 'sha256:abc'], 'sha256:abc'));
        $this->assertTrue($service->isStale(['sourceHash' => 'sha256:old'], 'sha256:abc'));
        $this->assertTrue($service->isStale([], 'sha256:abc'));
        $this->assertTrue($service->isStale(['sourceHash' => 'sha256:abc'], null));
    }

    public function testMetadataIsSortedByName(): void
    {
        $element = $this->buildFileElement();
        $element->addProperty(RenditionService::PROPERTY, ['b' => ['size' => 1], 'a' => ['size' => 2], 'broken' => 'x']);

        $this->assertSame(['a', 'b'], array_keys($this->buildService()->getMetadata($element)));
        $this->assertNull($this->buildService()->getRenditionMetadata($element, 'missing'));
        $this->assertSame(['size' => 2], $this->buildService()->getRenditionMetadata($element, 'a'));
    }

    public function testElementWithoutRenditionsHasNoMetadata(): void
    {
        $this->assertSame([], $this->buildService()->getMetadata($this->buildFileElement()));
    }

    public function testResponseMappingContainsTheStaleFlagAndNotTheSourceHash(): void
    {
        $metadata = ['mimeType' => 'image/webp', 'extension' => 'webp', 'size' => 5, 'hash' => 'sha256:x', 'sourceHash' => 'sha256:old', 'createdAt' => 'c', 'updatedAt' => 'u', 'createdBy' => 'cb', 'updatedBy' => 'ub'];

        $response = $this->buildService()->toResponseArray('thumbnail', $metadata, 'sha256:new');

        $this->assertSame([
            'type' => '_Rendition',
            'name' => 'thumbnail',
            'mimeType' => 'image/webp',
            'extension' => 'webp',
            'contentLength' => 5,
            'hash' => ['sha256' => 'x'],
            'stale' => true,
            'createdAt' => 'c',
            'updatedAt' => 'u',
            'createdBy' => 'cb',
            'updatedBy' => 'ub',
        ], $response);
    }
}
