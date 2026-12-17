<?php

declare(strict_types=1);

namespace App\Command;

use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use Exception;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\MountManager;
use League\Flysystem\Visibility;
use League\Flysystem\ZipArchive\FilesystemZipArchiveProvider;
use League\Flysystem\ZipArchive\ZipArchiveAdapter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filesize;
use function Safe\hash_file;
use function Safe\unlink;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'backup:fetch', description: 'Downloads backup from remote source to local storage.')]
class BackupFetchCommand extends Command
{
    use CommandInputTrait;

    private EmberNexusStyle $io;

    public function __construct(
        #[Target('backup.storage')]
        private FilesystemOperator $backupStorage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'Name of the backup');
        $this->addArgument('source', InputArgument::REQUIRED, 'URL to the remote backup, HTTP(S) protocol, must be ZIP archive');
        $this->addOption('force', 'f', InputOption::VALUE_NEGATABLE, 'If active, will overwrite existing backups with the same name', false);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('Backup Fetch');

        $this->checkBackupNameIsAvailable($this->getStringArgument($input, 'name'), $this->isOptionActive($input, 'force'));
        $source = $this->checkSourceIsHttpOrHttps($this->getStringArgument($input, 'source'));

        $this->io->startSection('Downloading and inspecting archive');
        $tempFilePath = sprintf(
            '%s/%s.zip',
            sys_get_temp_dir(),
            uniqid()
        );
        file_put_contents($tempFilePath, file_get_contents($source));
        $fileSize = filesize($tempFilePath);
        if (!$fileSize) {
            $fileSize = 0;
        }
        $this->io->writeln(sprintf(
            'Loaded archive is <info>%s</info> big.',
            $this->formatBytes($fileSize)
        ));
        $this->io->writeln(sprintf(
            'SHA-256 sum of file is <info>%s</info>.',
            hash_file('sha256', $tempFilePath)
        ));
        $provider = new FilesystemZipArchiveProvider($tempFilePath);
        $adapter = new ZipArchiveAdapter($provider);
        $filesystem = new Filesystem($adapter);
        $backupName = $this->getStringArgument($input, 'name');
        $backupLocation = $this->findBackupRootFolder($filesystem);
        if (null === $backupLocation) {
            throw new Exception('Unable to find the file summary.json in backup archive.');
        }
        $this->io->writeln(sprintf('Found backup inside ZIP in folder <info>%s</info>.', '' === $backupLocation ? '/' : $backupLocation));
        if (!$filesystem->directoryExists(sprintf('%s/node', $backupLocation))) {
            throw new Exception('ZIP archive does not contain required node folder.');
        }
        if (!$filesystem->directoryExists(sprintf('%s/relation', $backupLocation))) {
            throw new Exception('ZIP archive does not contain required relation folder.');
        }
        if (!$filesystem->directoryExists(sprintf('%s/file', $backupLocation))) {
            throw new Exception('ZIP archive does not contain required file folder.');
        }
        $this->io->writeln('Required folders exist.');
        $this->io->stopSection('Download complete.');

        $this->extractSchemas($filesystem, $backupLocation, $backupName);
        $this->extractNodes($filesystem, $backupLocation, $backupName);
        $this->extractRelations($filesystem, $backupLocation, $backupName);
        $this->extractFiles($filesystem, $backupLocation, $backupName);
        $this->extractSummaryJson($filesystem, $backupLocation, $backupName);

        $this->io->startSection('Cleaning up temporary files');
        unset($filesystem, $adapter, $provider);
        unlink($tempFilePath);
        $this->io->stopSection('Cleanup complete.');

        $this->io->finalMessage('Fetched backup successfully.');

        return Command::SUCCESS;
    }

    /**
     * @see https://stackoverflow.com/a/22514334/4417327
     */
    public function formatBytes(int $bytes, int $precision = 2): string
    {
        $unit = ['B', 'KB', 'MB', 'GB'];
        $exp = (int) floor(log($bytes, 1024)) | 0;

        return sprintf('%.2f %s', round((float) $bytes / (float) pow(1024, $exp), $precision), $unit[$exp]);
    }

    /**
     * The folder `schema` is optional, older backups have none.
     */
    public function extractSchemas(Filesystem $filesystem, string $backupLocation, string $backupName): void
    {
        if (!$filesystem->directoryExists($backupLocation.'/schema')) {
            return;
        }
        $this->io->startSection('Extracting schemas');
        $this->copyFolder(
            $filesystem,
            $backupLocation.'/schema',
            $this->backupStorage,
            sprintf('%s/schema', $backupName)
        );
        $this->io->stopSection('All schemas extracted.');
    }

    public function extractNodes(Filesystem $filesystem, string $backupLocation, string $backupName): void
    {
        $this->io->startSection('Extracting nodes');
        $this->copyFolder(
            $filesystem,
            $backupLocation.'/node',
            $this->backupStorage,
            sprintf('%s/node', $backupName)
        );
        $this->io->stopSection('All nodes extracted.');
    }

    public function extractRelations(Filesystem $filesystem, string $backupLocation, string $backupName): void
    {
        $this->io->startSection('Extracting relations');
        $this->copyFolder(
            $filesystem,
            $backupLocation.'/relation',
            $this->backupStorage,
            sprintf('%s/relation', $backupName)
        );
        $this->io->stopSection('All relations extracted.');
    }

    public function extractFiles(Filesystem $filesystem, string $backupLocation, string $backupName): void
    {
        $this->io->startSection('Extracting files');
        $this->copyFolder(
            $filesystem,
            $backupLocation.'/file',
            $this->backupStorage,
            sprintf('%s/file', $backupName)
        );
        $this->io->stopSection('All files extracted.');
    }

    public function extractSummaryJson(Filesystem $filesystem, string $backupLocation, string $backupName): void
    {
        $this->io->startSection('Extracting summary.json');
        $this->copyFile(
            $filesystem,
            $backupLocation.'/summary.json',
            $this->backupStorage,
            sprintf('%s/summary.json', $backupName)
        );
        $this->io->stopSection('summary.json extracted.');
    }

    public function copyFolder(FilesystemOperator $source, string $sourcePath, FilesystemOperator $destination, string $destinationPath): void
    {
        $manager = new MountManager([
            'source' => $source,
            'dest' => $destination,
        ]);
        $manager->createDirectory(sprintf('dest://%s', $destinationPath));
        // Flysystem returns paths without leading slashes, so the source path has to match that form
        $normalizedSourcePath = trim($sourcePath, '/');
        $listing = $manager->listContents(sprintf('source://%s', $normalizedSourcePath), true);
        $progressBar = $this->io->createProgressBarInInteractiveTerminal();
        $progressBar?->start();
        /** @var \League\Flysystem\StorageAttributes $item */
        foreach ($listing as $item) {
            $itemPath = $item->path();
            $itemName = basename($itemPath);
            $normalizedItemDir = ltrim(str_replace('source://', '', dirname($itemPath)), '/');
            $itemDir = substr($normalizedItemDir, strlen($normalizedSourcePath));

            if ($item->isFile()) {
                $manager->copy(
                    $itemPath,
                    sprintf('dest://%s%s/%s', $destinationPath, $itemDir, $itemName),
                    [
                        'visibility' => Visibility::PUBLIC,
                    ]
                );
            }
            $progressBar?->advance();

            if ($item->isDir()) {
                $manager->createDirectory(sprintf('dest://%s%s/%s', $destinationPath, $itemDir, $itemName));
            }
        }
        $progressBar?->finish();
        $progressBar?->clear();
    }

    public function copyFile(FilesystemOperator $source, string $sourcePath, FilesystemOperator $destination, string $destinationPath): void
    {
        $manager = new MountManager([
            'source' => $source,
            'dest' => $destination,
        ]);
        $manager->createDirectory(sprintf('dest://%s', dirname($destinationPath)));
        $manager->copy(
            sprintf('source://%s', $sourcePath),
            sprintf('dest://%s', $destinationPath),
            [
                'visibility' => Visibility::PUBLIC,
            ]
        );
    }

    /**
     * The backup is either located at the archive's root or inside a single top level folder (as in GitHub's
     * release archives). Returns the folder without trailing slash, with the root being an empty string.
     */
    private function findBackupRootFolder(Filesystem $filesystem): ?string
    {
        if ($filesystem->fileExists('summary.json')) {
            return '';
        }

        $topLevelDirectories = [];
        foreach ($filesystem->listContents('', false) as $item) {
            if ($item->isDir()) {
                $topLevelDirectories[] = $item->path();
            }
        }

        if (1 === count($topLevelDirectories) && $filesystem->fileExists(sprintf('%s/summary.json', $topLevelDirectories[0]))) {
            return $topLevelDirectories[0];
        }

        return null;
    }

    private function checkBackupNameIsAvailable(string $name, bool $force): void
    {
        if ($this->backupStorage->directoryExists($name)) {
            if (!$force) {
                throw new Exception(sprintf("Unable to fetch remote backup with name '%s', as another backup with the same name already exists. Delete it or use --force to overwrite existing backup.", $name));
            }
            $this->backupStorage->deleteDirectory($name);
        }
        $this->backupStorage->createDirectory($name);
    }

    private function checkSourceIsHttpOrHttps(string $source): string
    {
        // intentionally uses the non-Safe parse_url(): a malformed/non-HTTP(S) source must fall through to the
        // in_array() check below and produce the descriptive exception message, not Safe's generic one
        $scheme = parse_url($source, PHP_URL_SCHEME); // @phpstan-ignore theCodingMachineSafe.function
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new Exception(sprintf("Source must be a HTTP(S) URL, got '%s'.", $source));
        }

        return $source;
    }
}
