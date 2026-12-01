<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Schema;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Service\Schema\SchemaReadOnlyFieldService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use App\Type\Schema\SchemaMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Small]
#[CoversClass(SchemaReadOnlyFieldService::class)]
class SchemaReadOnlyFieldServiceTest extends TestCase
{
    use ProphecyTrait;

    private function createService(): SchemaReadOnlyFieldService
    {
        $urlGenerator = $this->prophesize(UrlGeneratorInterface::class);
        $urlGenerator->generate(Argument::cetera())->willReturn('http://example.com/error');

        return new SchemaReadOnlyFieldService(new Client400BadContentExceptionFactory($urlGenerator->reveal()));
    }

    private function stored(): SchemaDefinition
    {
        return new SchemaDefinition(ElementKind::NODE, 'Book', SchemaMode::PARTIAL, [], version: 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function readFields(): array
    {
        return ['name' => 'Book', 'kind' => 'node', 'builtIn' => false, 'version' => 3, 'createdAt' => '2026-01-01T00:00:00+00:00', 'createdBy' => 'x', 'updatedAt' => '2026-01-02T00:00:00+00:00', 'updatedBy' => 'y'];
    }

    public function testMatchingReadOnlyFieldsAreRemoved(): void
    {
        $body = $this->createService()->withoutReadOnlyFields([...$this->readFields(), 'mode' => 'strict'], 'Book', $this->stored());

        $this->assertSame(['mode' => 'strict'], $body);
    }

    public function testBodiesWithoutReadOnlyFieldsAreKept(): void
    {
        $this->assertSame(['mode' => 'auto'], $this->createService()->withoutReadOnlyFields(['mode' => 'auto'], 'Book', $this->stored()));
    }

    public function testOtherNameIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->withoutReadOnlyFields(['name' => 'Other', 'mode' => 'auto'], 'Book', $this->stored());
    }

    public function testOtherKindIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->withoutReadOnlyFields(['kind' => 'relation', 'mode' => 'auto'], 'Book', $this->stored());
    }

    public function testOtherBuiltInIsRejected(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->withoutReadOnlyFields(['builtIn' => true, 'mode' => 'auto'], 'Book', $this->stored());
    }

    public function testTheVersionIsRemovedAndComparedLaterBySave(): void
    {
        $service = $this->createService();

        // the comparison with the stored version happens while the lock of the type is held, see SchemaService::save()
        $this->assertSame(['mode' => 'auto'], $service->withoutReadOnlyFields(['version' => 2, 'mode' => 'auto'], 'Book', $this->stored()));
        $this->assertSame(2, $service->getExpectedVersion(['version' => 2]));
        $this->assertNull($service->getExpectedVersion(['mode' => 'auto']));
    }

    public function testTheVersionHasToBeAnInteger(): void
    {
        $this->expectException(Client400BadContentException::class);
        $this->createService()->withoutReadOnlyFields(['version' => '2', 'mode' => 'auto'], 'Book', $this->stored());
    }

    public function testTheDefaultSchemaOnlyAcceptsThePlacement(): void
    {
        $service = $this->createService();
        $default = new SchemaDefinition(ElementKind::DEFAULT, 'default', SchemaMode::AUTO, [], version: 1);

        $this->assertSame(['placement' => ['search' => false]], $service->withoutReadOnlyFields(['name' => 'default', 'kind' => 'default', 'version' => 1, 'placement' => ['search' => false]], 'default', $default));
        try {
            $service->withoutReadOnlyFields(['placement' => null, 'properties' => [], 'rules' => []], 'default', $default);
            $this->fail('Expected a bad content exception.');
        } catch (Client400BadContentException $exception) {
            $this->assertStringStartsWith('properties, rules:', $exception->getDetail());
        }
    }

    public function testNewSchemasOnlyCheckNameAndKind(): void
    {
        $service = $this->createService();

        $this->assertSame(['mode' => 'auto'], $service->withoutReadOnlyFields([...$this->readFields(), 'version' => 9, 'builtIn' => true, 'mode' => 'auto'], 'Book', null), 'copied from another instance');
        $this->expectException(Client400BadContentException::class);
        $service->withoutReadOnlyFields(['kind' => 'relation', 'mode' => 'auto'], 'Book', null);
    }
}
