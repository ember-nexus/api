<?php

declare(strict_types=1);

namespace App\Tests\MetaTests\Repository;

use App\Type\ExternalId;
use App\Type\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Uploads get a longer timeout than other requests, whichever id of the element their URL contains.
 */
class CaddyfileUploadMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function caddyfiles(): iterable
    {
        yield 'production' => ['docker/api/Caddyfile'];
        yield 'development' => ['docker/api/Caddyfile.dev'];
    }

    #[DataProvider('caddyfiles')]
    public function testFileUploadsAreMatchedForAllForms(string $file): void
    {
        $content = \Safe\file_get_contents(__DIR__.'/../../../'.$file);
        $this->assertSame(1, \Safe\preg_match('/@uploadFile \{[^}]*path_regexp (\S+)/', $content, $matches));
        $pattern = '#'.$matches[1].'#';
        $id = Uuid::generate();

        foreach ([$id->toString(), ExternalId::fromKey($id, ['42'])->toString()] as $reference) {
            $this->assertSame(1, \Safe\preg_match($pattern, '/'.$reference.'/file'), $reference);
        }
    }
}
