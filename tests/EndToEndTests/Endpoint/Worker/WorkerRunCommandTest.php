<?php

declare(strict_types=1);

namespace App\Tests\EndToEndTests\Endpoint\Worker;

use App\Tests\EndToEndTests\BaseRequestTestCase;

/**
 * `worker:run`, the jobs without an event, and the priorities of queues.
 */
class WorkerRunCommandTest extends BaseRequestTestCase
{
    use WorkerTestTrait;

    /**
     * @return array{0: int, 1: string}
     */
    private function runConsole(string $command): array
    {
        $output = [];
        $exitCode = 0;
        \Safe\exec(sprintf('DISABLE_CRON=0 php bin/console %s 2>&1', $command), $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    public function testElementsCanBeEnqueuedWithPriorities(): void
    {
        $type = $this->uniqueType('Run');
        $name = $this->uniqueName('run');
        $high = $this->createTyped($type);
        $normal = $this->createTyped($type);
        $low = $this->createTyped($type);
        $this->defineWorker($name, $type, ['events' => ['delete']]);

        foreach ([[$low, 'low'], [$normal, null], [$high, 'high']] as [$id, $priority]) {
            [$exitCode, $output] = $this->runConsole(sprintf('worker:run %s --element %s%s', $name, $id, null === $priority ? '' : ' --priority '.$priority));
            $this->assertSame(0, $exitCode, $output);
        }
        // merged with the waiting job
        [$exitCode, $output] = $this->runConsole(sprintf('worker:run %s --element %s', $name, $high));
        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('merged', $output);

        // smooth weighted round robin: every queue has jobs, so the first pick is the one with the most weight
        $first = $this->next($name);
        $second = $this->next($name);
        $third = $this->next($name);
        $this->assertSame([$high, $normal, $low], [$first['element']['id'], $second['element']['id'], $third['element']['id']]);
        $this->assertSame(['high', 'normal', 'low'], [$first['priority'], $second['priority'], $third['priority']]);
        $this->assertSame('manual', $first['event']['type']);
        $this->assertNull($this->next($name));
    }

    public function testAllMatchingElementsAreEnqueuedWithLowPriority(): void
    {
        $type = $this->uniqueType('RunAll');
        $name = $this->uniqueName('runall');
        $ids = [];
        foreach ([1, 2, 3, 4] as $number) {
            $ids[] = $this->createTyped($type, ['number' => $number]);
        }
        $this->createTyped($this->uniqueType('RunOther'));
        $this->defineWorker($name, $type, ['rule' => 'document.number % 2 == 0']);

        [$exitCode, $output] = $this->runConsole(sprintf('worker:run %s --all', $name));

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Created 2 job(s)', $output);
        $jobs = [$this->next($name), $this->next($name)];
        $this->assertNull($this->next($name));
        $found = array_map(static fn (array $job): string => $job['element']['id'], $jobs);
        sort($found);
        $expected = [$ids[1], $ids[3]];
        sort($expected);
        $this->assertSame($expected, $found);
        $this->assertSame(['low', 'low'], array_map(static fn (array $job): string => $job['priority'], $jobs));
    }

    public function testRulesWhichLookAtChangesSeeEveryPropertyAsChanged(): void
    {
        $type = $this->uniqueType('RunChanges');
        $name = $this->uniqueName('runchanges');
        $id = $this->createTyped($type, ['number' => 1]);
        $this->createTyped($type);
        $this->defineWorker($name, $type, ['rule' => '"number" in keys(changes)']);

        [$exitCode, $output] = $this->runConsole(sprintf('worker:run %s --all', $name));

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Created 1 job(s)', $output);
        $job = $this->next($name);
        $this->assertSame($id, $job['element']['id'] ?? null);
        $this->assertContains('number', $job['event']['changes']);
    }

    public function testInvalidUseIsReported(): void
    {
        $type = $this->uniqueType('RunInvalid');
        $name = $this->uniqueName('runinvalid');
        $this->defineWorker($name, $type);
        $element = $this->createTyped($this->uniqueType('RunOther'));
        $own = $this->createTyped($type);

        foreach ([
            sprintf('worker:run %s', $name),
            sprintf('worker:run %s --all --element %s', $name, $own),
            sprintf('worker:run %s --element %s --priority urgent', $name, $own),
            sprintf('worker:run %s --element %s', $name, $element),
            sprintf('worker:run %s --element %s', $name, '02IiNr0GPDtGWrHvgiE8vdPpWcd4fF7R80Sqx'),
            sprintf('worker:run %s --all', $this->uniqueName('missing')),
        ] as $command) {
            [$exitCode] = $this->runConsole($command);
            $this->assertNotSame(0, $exitCode, $command);
        }
    }
}
