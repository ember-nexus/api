<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\SchemaFileRuleService;
use App\Service\Schema\SchemaRuleService;
use App\Service\Schema\SchemaService;
use App\Type\ElementKind;
use App\Type\NodeElement;
use App\Type\RelationElement;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SchemaFileRuleService::class)]
class SchemaFileRuleServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @param array<string, mixed>|null $files
     */
    private function createService(?array $files, bool $hasSchema = true): SchemaFileRuleService
    {
        $schemaService = $this->prophesize(SchemaService::class);
        $schemaService->getEffective(Argument::any())->willReturn(
            $hasSchema ? new SchemaDefinition(ElementKind::NODE, 'Doc', SchemaMode::AUTO, [], $files) : null
        );
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new SchemaFileRuleService($schemaService->reveal(), $this->prophesize(SchemaRuleService::class)->reveal(), new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    private function node(): NodeElement
    {
        return (new NodeElement())->setLabel('Doc');
    }

    public function testNothingIsRestrictedWithoutFileSettingsOrSchema(): void
    {
        $this->expectNotToPerformAssertions();
        foreach ([$this->createService(null), $this->createService(null, false)] as $service) {
            $service->assertFilesEnabled($this->node());
            $service->assertSizeAllowed($this->node(), PHP_INT_MAX);
            $service->assertMimeTypeAllowed($this->node(), 'anything/else');
        }
    }

    public function testDisabledFilesAreRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService(['enabled' => false])->assertFilesEnabled($this->node());
    }

    public function testEnabledFilesPass(): void
    {
        $this->expectNotToPerformAssertions();
        $this->createService(['enabled' => true])->assertFilesEnabled($this->node());
    }

    public function testSizeLimit(): void
    {
        $service = $this->createService(['maxSize' => 10]);
        $service->assertSizeAllowed($this->node(), 10);
        $this->expectException(Client400BadContentException::class);
        $service->assertSizeAllowed($this->node(), 11);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mimeTypes(): iterable
    {
        yield 'exact' => ['application/pdf', true];
        yield 'group' => ['image/png', true];
        yield 'case insensitive' => ['IMAGE/JPEG', true];
        yield 'other group' => ['text/plain', false];
        yield 'prefix only' => ['imagex/png', false];
        yield 'other pdf' => ['application/zip', false];
    }

    #[DataProvider('mimeTypes')]
    public function testMimeTypes(string $mimeType, bool $allowed): void
    {
        $service = $this->createService(['mimeTypes' => ['application/pdf', 'image/*']]);
        if (!$allowed) {
            $this->expectException(Client400BadContentException::class);
        }
        $service->assertMimeTypeAllowed($this->node(), $mimeType);
        $this->addToAssertionCount(1);
    }

    public function testRelationsAreCovered(): void
    {
        $relation = (new RelationElement())->setType('HAS_DOC');
        $this->expectException(Client400BadContentException::class);
        $this->createService(['enabled' => false])->assertFilesEnabled($relation);
    }
}
