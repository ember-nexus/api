<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Recordings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function Safe\glob;
use function Safe\preg_match;

/**
 * The recorded output of the commands (tests/Recordings/commands) is shown in the documentation. A command which crashed
 * while it was recorded must not end up there: the example generation tests can't notice it, as they compare against the
 * recording which contains the crash.
 */
class CommandRecordingExceptionTest extends TestCase
{
    private const string RECORDINGS = __DIR__.'/../../Recordings/commands/assets/*.html';

    /**
     * How PHP and Symfony print uncaught errors and exceptions.
     */
    private const array MARKERS = [
        '/\btrace:\s*\{/',
        '/#message:/',
        '/(Exception|Error) \{#\d+/',
        '/(Stack|Exception) trace:/',
        '/\bIn \S+\.php line \d+:/',
        '/Fatal error:/',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function recordingProvider(): iterable
    {
        foreach (glob(self::RECORDINGS) as $path) {
            yield basename($path) => [$path];
        }
    }

    #[DataProvider('recordingProvider')]
    public function testRecordingContainsNoException(string $path): void
    {
        $this->assertNull(
            $this->findMarker(file_get_contents($path)),
            sprintf('%s shows an error; fix its cause and record the command again.', basename($path))
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function errorOutputProvider(): iterable
    {
        yield 'dumped error' => ["TypeError {#451\n  #message: &quot;wrong argument&quot;\n  trace: {"];
        yield 'colored dump' => ['<span class="bold">trace</span>: {'];
        yield 'console exception' => ["In Application.php line 12:\n\n  Something failed."];
        yield 'fatal error' => ['PHP Fatal error:  Uncaught Exception'];
        yield 'stack trace' => ['Stack trace:'];
    }

    #[DataProvider('errorOutputProvider')]
    public function testErrorsAreRecognized(string $output): void
    {
        $this->assertNotNull($this->findMarker($output));
    }

    private function findMarker(string $recording): ?string
    {
        $text = html_entity_decode(strip_tags($recording));
        foreach (self::MARKERS as $marker) {
            if (1 === preg_match($marker, $text)) {
                return $marker;
            }
        }

        return null;
    }
}
