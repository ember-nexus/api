<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Security;

use App\Security\AuthorizationHeaderParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
#[CoversClass(AuthorizationHeaderParser::class)]
class AuthorizationHeaderParserTest extends TestCase
{
    private const string TOKEN = 'secret-token:M3WHIDj4q62EY0XiZFMLnv';

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function extractTokenProvider(): array
    {
        return [
            'bearer' => ['Bearer '.self::TOKEN, self::TOKEN],
            'bearer, lower case scheme' => ['bearer '.self::TOKEN, self::TOKEN],
            'basic' => ['Basic '.base64_encode('user:'.self::TOKEN), self::TOKEN],
            'basic, upper case scheme' => ['BASIC '.base64_encode('user:'.self::TOKEN), self::TOKEN],
            'basic, empty username' => ['Basic '.base64_encode(':'.self::TOKEN), self::TOKEN],
            'basic, username with special characters' => ['Basic '.base64_encode('ü ser@example.com:'.self::TOKEN), self::TOKEN],
            'basic, only the first colon splits' => ['Basic '.base64_encode('secret-token:'.self::TOKEN), self::TOKEN],
            'bearer, no token' => ['Bearer ', null],
            'bearer, no secret-token prefix' => ['Bearer M3WHIDj4q62EY0XiZFMLnv', null],
            'bearer, token with space' => ['Bearer '.self::TOKEN.' x', null],
            'basic, password without prefix' => ['Basic '.base64_encode('user:M3WHIDj4q62EY0XiZFMLnv'), null],
            'basic, no colon' => ['Basic '.base64_encode('user'.self::TOKEN), null],
            'basic, token as username' => ['Basic '.base64_encode(self::TOKEN), null],
            'basic, empty password' => ['Basic '.base64_encode('user:'), null],
            'basic, invalid base64' => ['Basic !!!', null],
            'basic, nothing' => ['Basic ', null],
            'unknown scheme' => ['Digest '.self::TOKEN, null],
            'no scheme' => [self::TOKEN, null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('extractTokenProvider')]
    public function testExtractToken(string $header, ?string $expectedToken): void
    {
        $this->assertSame($expectedToken, (new AuthorizationHeaderParser())->extractToken($header));
    }

    public function testBearerCredentialsAreReturnedForEverySecretOnlyForBearer(): void
    {
        $parser = new AuthorizationHeaderParser();

        self::assertSame('a.b.c', $parser->extractBearerCredentials('Bearer a.b.c'));
        self::assertSame('secret-token:x', $parser->extractBearerCredentials('bearer secret-token:x'));
        self::assertNull($parser->extractBearerCredentials('Basic dXNlcjpwYXNz'));
        self::assertNull($parser->extractBearerCredentials('Bearer'));
        self::assertNull($parser->extractBearerCredentials('Bearer a b'));
        self::assertNull($parser->extractBearerCredentials(''));
    }
}
