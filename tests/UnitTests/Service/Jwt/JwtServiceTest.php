<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\Jwt;

use App\Exception\InvalidJwtException;
use App\Service\Jwt\JwtKeyService;
use App\Service\Jwt\JwtKillSwitchService;
use App\Service\Jwt\JwtService;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use EmberNexusBundle\Service\JwtConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\NullLogger;

#[Small]
#[CoversClass(JwtService::class)]
#[CoversClass(JwtKeyService::class)]
class JwtServiceTest extends TestCase
{
    use ProphecyTrait;

    private string $folder;
    private bool $allKilled = false;
    /** @var list<string> */
    private array $killedKids = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/jwt-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->allKilled = false;
        $this->killedKids = [];
        // A signs, B only verifies
        $this->writeKey('2026-12-a', true);
        $this->writeKey('2026-12-b', false);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
    }

    public function testSignedJwtIsVerified(): void
    {
        $service = $this->createService('2026-12-a');
        $jwt = $service->sign(['sub' => 'user', 'job' => 'j1', 'attempt' => 1], time() + 60);

        $result = $service->verify($jwt);

        self::assertSame('j1', $result['claims']['job']);
        self::assertSame('ember-nexus', $result['claims']['iss']);
        self::assertSame(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a'], $result['header']);
    }

    public function testVerifyOnlyKeyVerifiesButCanNotSign(): void
    {
        $other = $this->createService('2026-12-b');
        self::assertFalse($other->canSign());
        $this->expectException(InvalidJwtException::class);
        $other->sign(['sub' => 'user'], time() + 60);
    }

    public function testTokenSignedByVerifyOnlyKeyIsAccepted(): void
    {
        $jwt = $this->handSigned(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-b'], $this->claims(), '2026-12-b');

        self::assertSame('user', $this->createService('2026-12-a')->verify($jwt)['claims']['sub']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rejectedHeaders(): array
    {
        return [
            'none' => [['alg' => 'none', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'None' => [['alg' => 'None', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'NONE' => [['alg' => 'NONE', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'lower case' => [['alg' => 'ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'missing alg' => [['typ' => 'JWT', 'kid' => '2026-12-a']],
            'alg null' => [['alg' => null, 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'alg as array' => [['alg' => ['Ed25519'], 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'EdDSA' => [['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'HS256' => [['alg' => 'HS256', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'RS256' => [['alg' => 'RS256', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'ES256' => [['alg' => 'ES256', 'typ' => 'JWT', 'kid' => '2026-12-a']],
            'unknown kid' => [['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => 'unknown']],
            'missing kid' => [['alg' => 'Ed25519', 'typ' => 'JWT']],
            'kid with path' => [['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '../etc/passwd']],
            'wrong typ' => [['alg' => 'Ed25519', 'typ' => 'JWS', 'kid' => '2026-12-a']],
            'crit' => [['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a', 'crit' => ['x']]],
        ];
    }

    /**
     * @param array<string, mixed> $header
     */
    #[DataProvider('rejectedHeaders')]
    public function testRejectedHeaders(array $header): void
    {
        $jwt = $this->handSigned($header, $this->claims(), '2026-12-a');
        $reason = match (true) {
            'Ed25519' !== ($header['alg'] ?? null) => 'algorithm',
            'JWT' !== $header['typ'] || isset($header['crit']) => 'header',
            default => 'kid',
        };

        $this->expectException(InvalidJwtException::class);
        $this->expectExceptionMessage($reason);
        $this->createService('2026-12-a')->verify($jwt);
    }

    public function testHs256SignedWithPublicKeyIsRejected(): void
    {
        $key = $this->createKeyService()->getKey('2026-12-a');
        $header = JwtService::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT', 'kid' => '2026-12-a'], JSON_THROW_ON_ERROR));
        $payload = JwtService::base64UrlEncode(json_encode($this->claims(), JSON_THROW_ON_ERROR));
        $signature = JwtService::base64UrlEncode(hash_hmac('sha256', $header.'.'.$payload, (string) $key?->publicKey, true));

        $this->expectException(InvalidJwtException::class);
        $this->expectExceptionMessage('algorithm');
        $this->createService('2026-12-a')->verify($header.'.'.$payload.'.'.$signature);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rejectedClaims(): array
    {
        return [
            'expired' => [['exp' => time() - 10]],
            'issued in the future' => [['iat' => time() + 3600, 'exp' => time() + 7200]],
            'wrong issuer' => [['iss' => 'someone-else']],
            'missing issuer' => [['iss' => null]],
            'missing sub' => [['sub' => null]],
            'missing exp' => [['exp' => null]],
            'missing iat' => [['iat' => null]],
            'exp as string' => [['exp' => (string) (time() + 100)]],
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('rejectedClaims')]
    public function testRejectedClaims(array $override): void
    {
        $claims = array_filter([...$this->claims(), ...$override], static fn (mixed $value): bool => null !== $value);
        $jwt = $this->handSigned(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a'], $claims, '2026-12-a');

        $this->expectException(InvalidJwtException::class);
        $this->createService('2026-12-a')->verify($jwt);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        $service = $this->createService('2026-12-a');
        [$header, , $signature] = explode('.', $service->sign(['sub' => 'user'], time() + 60));
        $forged = JwtService::base64UrlEncode(json_encode([...$this->claims(), 'sub' => 'admin'], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidJwtException::class);
        $service->verify($header.'.'.$forged.'.'.$signature);
    }

    public function testSignatureOfOtherKeyIsRejected(): void
    {
        $jwt = $this->handSigned(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a'], $this->claims(), '2026-12-b');

        $this->expectException(InvalidJwtException::class);
        $this->createService('2026-12-a')->verify($jwt);
    }

    public function testKillSwitchOfAllRejectsAndPreventsSigning(): void
    {
        $service = $this->createService('2026-12-a');
        $jwt = $service->sign(['sub' => 'user'], time() + 60);
        $this->allKilled = true;

        self::assertFalse($service->canSign());
        $verified = true;
        try {
            $service->verify($jwt);
        } catch (InvalidJwtException) {
            $verified = false;
        }
        self::assertFalse($verified);
        $this->expectException(InvalidJwtException::class);
        $service->sign(['sub' => 'user'], time() + 60);
    }

    public function testKillSwitchOfKidOnlyRejectsThatKid(): void
    {
        $service = $this->createService('2026-12-a');
        $jwtA = $service->sign(['sub' => 'user'], time() + 60);
        $jwtB = $this->handSigned(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-b'], $this->claims(), '2026-12-b');
        $this->killedKids = ['2026-12-a'];

        self::assertSame('user', $service->verify($jwtB)['claims']['sub']);
        $this->expectException(InvalidJwtException::class);
        $service->verify($jwtA);
    }

    public function testSigningWithoutConfiguredKidFails(): void
    {
        $this->expectException(InvalidJwtException::class);
        $this->createService(null)->sign(['sub' => 'user'], time() + 60);
    }

    public function testLooksLikeJwt(): void
    {
        self::assertTrue(JwtService::looksLikeJwt('aaa.bbb.ccc'));
        self::assertFalse(JwtService::looksLikeJwt('secret-token:abc'));
        self::assertFalse(JwtService::looksLikeJwt('aaa.bbb'));
        self::assertFalse(JwtService::looksLikeJwt('aaa.bbb.ccc.ddd'));
        self::assertFalse(JwtService::looksLikeJwt('aaa.bb b.ccc'));
        self::assertFalse(JwtService::looksLikeJwt(str_repeat('a', JwtService::MAX_LENGTH).'.b.c'));
    }

    public function testJwksListsAllPublicKeys(): void
    {
        $jwks = $this->createService('2026-12-a')->getJwks();

        self::assertSame(['2026-12-a', '2026-12-b'], array_column($jwks['keys'], 'kid'));
        foreach ($jwks['keys'] as $key) {
            self::assertSame('OKP', $key['kty']);
            self::assertSame('Ed25519', $key['crv']);
            self::assertSame('Ed25519', $key['alg']);
            self::assertSame('sig', $key['use']);
            self::assertArrayNotHasKey('d', $key);
            self::assertSame(32, strlen((string) base64_decode(strtr($key['x'], '-_', '+/'))));
        }
    }

    public function testJwksLeavesOutKilledKeys(): void
    {
        $service = $this->createService('2026-12-a');
        $this->killedKids = ['2026-12-b'];
        self::assertSame(['2026-12-a'], array_column($service->getJwks()['keys'], 'kid'));

        $this->allKilled = true;
        self::assertSame([], $service->getJwks()['keys']);
    }

    public function testTheIssuerCanNotBeOverridden(): void
    {
        $service = $this->createService('2026-12-a');

        $jwt = $service->sign(['sub' => 'user', 'iss' => 'someone-else'], time() + 60);

        self::assertSame('ember-nexus', $service->verify($jwt)['claims']['iss']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function embeddedKeyHeaders(): array
    {
        return ['jwk' => ['jwk'], 'jku' => ['jku']];
    }

    #[DataProvider('embeddedKeyHeaders')]
    public function testKeysOfTheHeaderAreNotUsed(string $name): void
    {
        // signed with B, claiming A and bringing B along
        $jwt = $this->handSigned(['alg' => 'Ed25519', 'typ' => 'JWT', 'kid' => '2026-12-a', $name => 'https://example.com/key-b'], $this->claims(), '2026-12-b');

        $this->expectException(InvalidJwtException::class);
        $this->expectExceptionMessage('signature');
        $this->createService('2026-12-a')->verify($jwt);
    }

    public function testAKilledKeyOfAnEarlierTokenRejectsTheNewOne(): void
    {
        $service = $this->createService('2026-12-a');
        $jwt = $service->sign(['sub' => 'user', 'kids' => ['2026-12-b']], time() + 60);
        self::assertSame(['2026-12-b'], $service->getOriginKids($service->verify($jwt)['claims']));

        $this->killedKids = ['2026-12-b'];

        $this->expectExceptionMessage('kill switch');
        $service->verify($jwt);
    }

    public function testInvalidKidsAreRejected(): void
    {
        $service = $this->createService('2026-12-a');
        $jwt = $service->sign(['sub' => 'user', 'kids' => 'a'], time() + 60);

        $this->expectExceptionMessage('kids');
        $service->verify($jwt);
    }

    public function testKeyPairsWhichDoNotMatchAndOtherKeyTypesAreIgnored(): void
    {
        $this->writeKey('mismatch', true);
        copy($this->folder.'/2026-12-a.public.pem', $this->folder.'/mismatch.public.pem');
        // an RSA-like key: the PEM is fine, the content is not Ed25519
        file_put_contents($this->folder.'/other.public.pem', $this->pem('PUBLIC KEY', random_bytes(90)));

        self::assertSame(['2026-12-a', '2026-12-b'], array_keys($this->createKeyService()->getKeys()));
    }

    public function testBrokenKeyFilesAreIgnored(): void
    {
        file_put_contents($this->folder.'/broken.public.pem', 'not a pem');
        file_put_contents($this->folder.'/bad kid.public.pem', 'x');

        self::assertSame(['2026-12-a', '2026-12-b'], array_keys($this->createKeyService()->getKeys()));
    }

    public function isAllKilled(): bool
    {
        return $this->allKilled;
    }

    public function isKidKilledByTest(string $kid): bool
    {
        return in_array($kid, $this->killedKids, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(): array
    {
        return ['iss' => 'ember-nexus', 'sub' => 'user', 'iat' => time(), 'exp' => time() + 60];
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    private function handSigned(array $header, array $claims, string $signWithKid): string
    {
        $key = $this->createKeyService()->getKey($signWithKid);
        $privateFile = sprintf('%s/%s.private.pem', $this->folder, $signWithKid);
        if (!is_file($privateFile)) {
            // verify-only keys have no private key on disk in the real folder; the test keeps the seed to forge tokens
            $seed = (string) file_get_contents($this->folder.'/'.$signWithKid.'.seed');
            $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        } else {
            $secret = (string) $key?->secretKey;
        }
        $signingInput = JwtService::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)).'.'.JwtService::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));

        return $signingInput.'.'.JwtService::base64UrlEncode(sodium_crypto_sign_detached($signingInput, $secret));
    }

    private function writeKey(string $kid, bool $withPrivateKey): void
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $keyPair = sodium_crypto_sign_seed_keypair($seed);
        $public = sodium_crypto_sign_publickey($keyPair);
        file_put_contents($this->folder.'/'.$kid.'.public.pem', $this->pem('PUBLIC KEY', (string) hex2bin('302a300506032b6570032100').$public));
        if ($withPrivateKey) {
            file_put_contents($this->folder.'/'.$kid.'.private.pem', $this->pem('PRIVATE KEY', (string) hex2bin('302e020100300506032b657004220420').$seed));
        } else {
            file_put_contents($this->folder.'/'.$kid.'.seed', $seed);
        }
    }

    private function pem(string $label, string $der): string
    {
        return sprintf("-----BEGIN %1\$s-----\n%2\$s-----END %1\$s-----\n", $label, chunk_split(base64_encode($der), 64, "\n"));
    }

    private function createKeyService(): JwtKeyService
    {
        return new JwtKeyService(new NullLogger(), $this->folder);
    }

    private function createService(?string $signingKid): JwtService
    {
        $configuration = new EmberNexusConfiguration();
        $configuration->setJwt(new JwtConfiguration($signingKid));
        $test = $this;
        $killSwitch = new class($test) extends JwtKillSwitchService {
            public function __construct(private JwtServiceTest $test)
            {
            }

            public function isEverythingKilled(): bool
            {
                return $this->test->isAllKilled();
            }

            public function isKidKilled(string $kid): bool
            {
                return $this->test->isKidKilledByTest($kid);
            }
        };

        return new JwtService($this->createKeyService(), $killSwitch, $configuration);
    }
}
