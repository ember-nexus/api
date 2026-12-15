<?php

declare(strict_types=1);

namespace App\Tests\ExampleGenerationCommand;

use App\Factory\S3ClientFactory;
use AsyncAws\S3\S3Client;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Dotenv\Dotenv;

abstract class BaseCommandTestCase extends TestCase
{
    private const string FALLBACK_REFERENCE_DATASET_VERSION = '0.3.3';

    /**
     * A relation of the reference dataset which has a file. `database:drop` empties the storage bucket as well, so
     * finding its file there means that the reference dataset, or a backup made from it, is loaded.
     */
    public const string REFERENCE_DATASET_RELATION_WITH_FILE_ID = '02IiNr0GOoKiPMLr84HizN5swhk7q0WNFmwfq';

    /**
     * Runs the command and returns its stdout. Stderr is captured as well: it contains e.g. progress bars, which would
     * otherwise end up in the test log without any context. It is only shown if the command fails.
     *
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    public function runCommand(string $command): string
    {
        if (!str_contains($command, 'DISABLE_CRON=')) {
            // this runs without a tty; a container-wide DISABLE_CRON=true would otherwise make cron commands
            // no-op instead of producing the documented example output
            $command = 'DISABLE_CRON=0 '.$command;
        }

        $output = [];
        $resultCode = 0;
        $stderrFile = \Safe\tempnam(sys_get_temp_dir(), 'ember-nexus-stderr-');
        try {
            \Safe\exec(sprintf('( %s ) 2>%s', $command, escapeshellarg($stderrFile)), $output, $resultCode);
            if (0 !== $resultCode) {
                throw new Exception(sprintf("Result code of command should be 0, got %d.\nCommand: %s\nStderr: %s", $resultCode, $command, substr(\Safe\file_get_contents($stderrFile), -2000)));
            }
        } finally {
            @unlink($stderrFile);
        }

        return implode("\n", $output);
    }

    /**
     * @param string[] $ignoreLinesContainingString
     */
    public function assertCommandOutputIsIdenticalToDocumentedCommandOutput(
        string $pathToProjectRoot,
        string $pathToDocumentationFile,
        string $commandOutput,
        array $ignoreLinesContainingString = [],
    ): void {
        $documentationCommandOutput = file_get_contents($pathToProjectRoot.$pathToDocumentationFile);
        $filteredDocumentationCommandOutput = [];
        foreach (explode("\n", $documentationCommandOutput) as $line) {
            foreach ($ignoreLinesContainingString as $ignoredLine) {
                if (str_contains($line, $ignoredLine)) {
                    continue 2;
                }
            }
            $filteredDocumentationCommandOutput[] = $line;
        }

        $filteredCommandOutput = [];
        foreach (explode("\n", $commandOutput) as $line) {
            foreach ($ignoreLinesContainingString as $ignoredLine) {
                if (str_contains($line, $ignoredLine)) {
                    continue 2;
                }
            }
            $filteredCommandOutput[] = $line;
        }

        if (array_key_exists('FIX_COMMAND_OUTPUT', $_ENV)) {
            echo sprintf(
                "\nAutomatically updated file %s.\n",
                $pathToDocumentationFile
            );
            \Safe\file_put_contents(
                $pathToProjectRoot.$pathToDocumentationFile,
                $commandOutput
            );
            $this->assertTrue(true);

            return;
        }

        $this->assertSame(
            $filteredDocumentationCommandOutput,
            $filteredCommandOutput,
            sprintf(
                'File %s must be updated, fix it by adding env flag FIX_COMMAND_OUTPUT=true.',
                $pathToProjectRoot.$pathToDocumentationFile
            )
        );
    }

    /**
     * Fetches the reference dataset into `var/backup/reference-dataset`, unless it is there already.
     */
    public function fetchReferenceDatasetIfMissing(): void
    {
        $this->runCommand(sprintf(
            'test -d var/backup/reference-dataset || APP_ENV=prod php bin/console backup:fetch reference-dataset %s',
            $this->getReferenceDatasetUrl()
        ));
    }

    /**
     * Loading the reference dataset takes more than a minute, as it recreates every Elasticsearch index. Tests which
     * only need its data skip the reload when it is loaded already (e.g. by BackupLoadTest), see
     * {@see self::REFERENCE_DATASET_RELATION_WITH_FILE_ID}. Tests which need its exact state, e.g. no tokens created
     * by other tests, have to run before anything changes it; the order is defined in
     * `tests/phpunit.example-generation-command.xml.dist`.
     */
    public function ensureReferenceDatasetIsLoaded(): void
    {
        if ($this->isFileInStorage(self::REFERENCE_DATASET_RELATION_WITH_FILE_ID)) {
            return;
        }
        $this->fetchReferenceDatasetIfMissing();
        $this->runCommand('php bin/console database:drop -f');
        $this->runCommand('php bin/console backup:load reference-dataset');
    }

    public function createS3ClientForAssertions(): S3Client
    {
        return (new S3ClientFactory(
            $_ENV['S3_ENDPOINT'],
            $_ENV['S3_ACCESS_KEY_ID'],
            $_ENV['S3_SECRET_ACCESS_KEY'],
            new NullLogger(),
            (new EmberNexusConfiguration())->setFileS3MaxHostConnections(16),
        ))->createS3Client();
    }

    public function isFileInStorage(string $elementId): bool
    {
        $s3Client = $this->createS3ClientForAssertions();
        foreach ($s3Client->listObjectsV2(['Bucket' => 'api-storage']) as $object) {
            if (str_contains((string) $object->getKey(), $elementId)) {
                return true;
            }
        }

        return false;
    }

    public function getCurrentVersion(): string
    {
        $composerJson = json_decode(\Safe\file_get_contents(__DIR__.'/../../composer.json'), true);

        return $composerJson['version'];
    }

    /**
     * The release asset of the reference dataset, in which nodes and relations are NDJSON files grouped by type.
     */
    public function getReferenceDatasetUrl(): string
    {
        return sprintf(
            'https://github.com/ember-nexus/reference-dataset/releases/download/%s/reference-dataset.zip',
            $this->getReferenceDatasetVersion()
        );
    }

    /**
     * Uses the same reference dataset version as the other tests, so that this test stays up to date automatically.
     * A real environment variable wins over the value in `.env`.
     */
    public function getReferenceDatasetVersion(): string
    {
        $version = getenv('REFERENCE_DATASET_VERSION');
        if (false !== $version && '' !== $version) {
            return $version;
        }
        $envFile = __DIR__.'/../../.env';
        if (is_file($envFile)) {
            $values = (new Dotenv())->parse(\Safe\file_get_contents($envFile));
            if (is_string($values['REFERENCE_DATASET_VERSION'] ?? null) && '' !== $values['REFERENCE_DATASET_VERSION']) {
                return $values['REFERENCE_DATASET_VERSION'];
            }
        }

        return self::FALLBACK_REFERENCE_DATASET_VERSION;
    }
}
