<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Schema\BuiltInSchemaProvider;
use App\Service\Worker\WorkerTypePatternService;
use App\Type\ElementKind;
use App\Type\Schema\SchemaDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;

#[Small]
#[CoversClass(WorkerTypePatternService::class)]
class WorkerTypePatternServiceTest extends TestCase
{
    use ProphecyTrait;

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function matchCases(): array
    {
        return [
            'exact' => ['File', 'File', true],
            'exact is case sensitive' => ['File', 'file', false],
            'exact other' => ['File', 'Folder', false],
            'prefix' => ['Image*', 'ImageJpeg', true],
            'prefix itself' => ['Image*', 'Image', true],
            'prefix other' => ['Image*', 'MyImage', false],
            'suffix' => ['*File', 'ImageFile', true],
            'middle' => ['A*C', 'ABC', true],
            'middle other' => ['A*C', 'ABD', false],
            'all' => ['*', 'Anything', true],
            'all relations' => ['*', 'CONTAINS', true],
            'all excludes users' => ['*', 'User', false],
            'all excludes tokens' => ['*', 'Token', false],
            'all excludes workers' => ['*', 'Worker', false],
            'all excludes the relation of workers' => ['*', 'RUNS_AS', false],
            'all excludes groups' => ['*', 'Group', false],
            'all excludes saved searches' => ['*', 'SavedSearch', false],
            'prefix excludes schemas' => ['Sch*', 'Schema', false],
            'all excludes ownership' => ['*', 'OWNS', false],
            'all excludes group membership' => ['*', 'IS_IN_GROUP', false],
            'all excludes access grants' => ['*', 'HAS_READ_ACCESS', false],
            'prefix excludes access grants' => ['HAS_*', 'HAS_GOVERN_ACCESS', false],
            'access grants match exactly' => ['OWNS', 'OWNS', true],
            'internal types match exactly' => ['User', 'User', true],
            'internal types match exactly, groups' => ['Group', 'Group', true],
        ];
    }

    #[DataProvider('matchCases')]
    public function testMatches(string $pattern, string $type, bool $expected): void
    {
        self::assertSame($expected, $this->createService()->matches($pattern, $type));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function validPatterns(): array
    {
        return [
            'type' => ['File', true],
            'wildcard' => ['*', true],
            'prefix' => ['Image*', true],
            'underscore' => ['My_Type', true],
            'digits' => ['File2', true],
            'empty' => ['', false],
            'space' => ['A B', false],
            'dash' => ['A-B', false],
            'starts with digit' => ['1File', false],
            'regex characters' => ['A.*', false],
            'too long' => [str_repeat('A', 129), false],
        ];
    }

    #[DataProvider('validPatterns')]
    public function testIsValidPattern(string $pattern, bool $expected): void
    {
        self::assertSame($expected, WorkerTypePatternService::isValidPattern($pattern));
    }

    private function createService(): WorkerTypePatternService
    {
        $provider = $this->prophesize(BuiltInSchemaProvider::class);
        $provider->getAll()->willReturn([
            new SchemaDefinition(ElementKind::NODE, 'User'),
            new SchemaDefinition(ElementKind::NODE, 'Token'),
            new SchemaDefinition(ElementKind::NODE, 'Group'),
            new SchemaDefinition(ElementKind::NODE, 'SavedSearch'),
        ]);

        return new WorkerTypePatternService($provider->reveal());
    }
}
