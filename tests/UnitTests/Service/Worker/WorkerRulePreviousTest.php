<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Worker;

use App\Service\Worker\WorkerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(WorkerService::class)]
class WorkerRulePreviousTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function rules(): array
    {
        return [
            'field access' => ['previous.name != document.name', true],
            'call' => ['len(previous) > 0', true],
            'at the start' => ['previous == nil', true],
            'document only' => ['document.name == "x"', false],
            'word inside of a name' => ['document.previousName == "x"', false],
            'field called previous' => ['document.previous == 1', false],
            'string literal' => ['document.name == "previous"', false],
            'single quoted literal' => ["document.name == 'previous.x'", false],
            'escaped quote in literal' => ['document.name == "a\\"previous"', false],
            'identifier after literal' => ['document.name == "a" && previous != nil', true],
            'prefix of an identifier' => ['previously == 1', false],
        ];
    }

    #[DataProvider('rules')]
    public function testRuleReferencesPrevious(string $rule, bool $expected): void
    {
        self::assertSame($expected, WorkerService::ruleReferencesPrevious($rule));
    }
}
