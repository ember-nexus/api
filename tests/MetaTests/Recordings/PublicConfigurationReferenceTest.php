<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Recordings;

use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;

/**
 * The documentation offers the reference of the configuration for download (`docs/public/ember_nexus.yaml`). It is a
 * copy of the recording of `config:dump-reference ember_nexus`, which the command example generation keeps up to date:
 * run it with `FIX_COMMAND_OUTPUT=true` and both files are written, see ConfigDumpReferenceEmberNexusTest.
 *
 * This is a meta test: it makes no HTTP request and needs no running services.
 */
#[Small]
class PublicConfigurationReferenceTest extends TestCase
{
    public const string RECORDING = 'tests/Recordings/example/default-parameters.yaml';
    public const string PUBLIC_COPY = 'docs/public/ember_nexus.yaml';
    private const string PATH_TO_ROOT = __DIR__.'/../../../';

    public function testThePublicCopyIsIdenticalToTheRecording(): void
    {
        $this->assertSame(
            file_get_contents(self::PATH_TO_ROOT.self::RECORDING),
            file_get_contents(self::PATH_TO_ROOT.self::PUBLIC_COPY),
            sprintf('%s is outdated, run the command example generation with FIX_COMMAND_OUTPUT=true or copy %s.', self::PUBLIC_COPY, self::RECORDING)
        );
    }
}
