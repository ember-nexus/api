<?php

declare(strict_types=1);

namespace App\Service\Jwt;

use App\Exception\InvalidJwtException;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Throwable;

use function Safe\base64_decode;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

/**
 * Signs and verifies JWTs. Shared by everything which issues tokens (the jobs of workers, later actions).
 *
 * Only one algorithm is accepted: Ed25519, written `Ed25519` in the JOSE header (RFC 9864). Everything else is
 * rejected before the signature is looked at, including `EdDSA`, `none`, `HS*`, `RS*` and `ES*`, so that a token which
 * was signed with a public key as a HMAC secret never reaches a verifier. The kid has to name a key of the key folder.
 *
 * Verification checks the format, the header, the signature, the issuer, the times (`iat`, `exp`) and the presence of
 * `sub`, then the kill switches, also for the keys of the claim `kids`. What the claims of a specific kind of JWT mean, e.g. `job`, is up to the caller.
 */
class JwtService
{
    public const string ALGORITHM = 'Ed25519';
    public const string TYPE = 'JWT';
    public const int MAX_LENGTH = 8192;
    /** tolerated difference between the clocks of API containers, for `iat` */
    public const int LEEWAY_IN_SECONDS = 60;

    private const string FORMAT = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D';

    public function __construct(
        private JwtKeyService $jwtKeyService,
        private JwtKillSwitchService $jwtKillSwitchService,
        private EmberNexusConfiguration $emberNexusConfiguration,
    ) {
    }

    /**
     * Whether the credential has the shape of a JWT, i.e. three base64url segments, in contrast to the tokens in the
     * format `secret-token:...`.
     */
    public static function looksLikeJwt(string $credential): bool
    {
        return strlen($credential) <= self::MAX_LENGTH && 1 === preg_match(self::FORMAT, $credential);
    }

    public function canSign(): bool
    {
        $kid = $this->emberNexusConfiguration->getJwt()->signingKid;

        return null !== $kid && null !== $this->jwtKeyService->getKey($kid)?->secretKey && !$this->jwtKillSwitchService->isEverythingKilled() && !$this->jwtKillSwitchService->isKidKilled($kid);
    }

    /**
     * Signs the claims, `iss`, `iat` and `exp` are set by this method.
     *
     * @param array<string, mixed> $claims  claims besides the registered ones
     * @param int                  $expires absolute time (unix timestamp) at which the token expires
     *
     * @throws InvalidJwtException if no JWT may be issued: no signing kid, an unusable key or an active kill switch
     */
    public function sign(array $claims, int $expires, ?int $issuedAt = null): string
    {
        $kid = $this->emberNexusConfiguration->getJwt()->signingKid;
        if (null === $kid) {
            throw new InvalidJwtException('No signing key is configured, set jwt.signingKid.');
        }
        if ($this->jwtKillSwitchService->isEverythingKilled() || $this->jwtKillSwitchService->isKidKilled($kid)) {
            throw new InvalidJwtException('JWTs can not be issued, a kill switch is active.');
        }
        $key = $this->jwtKeyService->getSigningKey($kid);
        $header = ['alg' => self::ALGORITHM, 'typ' => self::TYPE, 'kid' => $kid];
        $payload = [
            'iss' => $this->emberNexusConfiguration->getJwt()->issuer,
            ...array_diff_key($claims, ['iss' => null]),
            'iat' => $issuedAt ?? time(),
            'exp' => $expires,
        ];
        $signingInput = self::encodeSegment($header).'.'.self::encodeSegment($payload);
        $signature = sodium_crypto_sign_detached($signingInput, $this->nonEmpty((string) $key->secretKey));

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    /**
     * @return array{header: array<string, mixed>, claims: array<string, mixed>}
     *
     * @throws InvalidJwtException
     */
    public function verify(string $jwt, ?int $now = null): array
    {
        if (!self::looksLikeJwt($jwt)) {
            throw new InvalidJwtException('The token is not a JWT.');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = explode('.', $jwt);
        $header = $this->decodeSegment($encodedHeader, 'header');
        if (self::ALGORITHM !== ($header['alg'] ?? null)) {
            throw new InvalidJwtException('The algorithm of the JWT is not accepted, only Ed25519 is.');
        }
        if (self::TYPE !== ($header['typ'] ?? null) || array_key_exists('crit', $header)) {
            throw new InvalidJwtException('The header of the JWT is not accepted.');
        }
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || !JwtKeyService::isValidKid($kid)) {
            throw new InvalidJwtException('The JWT has no valid kid.');
        }
        $key = $this->jwtKeyService->getKey($kid);
        if (null === $key) {
            throw new InvalidJwtException('The kid of the JWT is unknown.');
        }
        $signature = self::base64UrlDecode($encodedSignature);
        if (SODIUM_CRYPTO_SIGN_BYTES !== strlen($signature) || !sodium_crypto_sign_verify_detached($signature, $encodedHeader.'.'.$encodedPayload, $this->nonEmpty($key->publicKey))) {
            throw new InvalidJwtException('The signature of the JWT is invalid.');
        }
        $claims = $this->decodeSegment($encodedPayload, 'payload');
        $this->assertClaims($claims, $now ?? time());
        if ($this->jwtKillSwitchService->isEverythingKilled()) {
            throw new InvalidJwtException('All JWTs are rejected, a kill switch is active.');
        }
        foreach ([$kid, ...$this->getOriginKids($claims)] as $usedKid) {
            if ($this->jwtKillSwitchService->isKidKilled($usedKid)) {
                throw new InvalidJwtException('JWTs of this key are rejected, a kill switch is active.');
            }
        }

        return ['header' => $header, 'claims' => $claims];
    }

    /**
     * The claim `kids` of a token which was issued in exchange for another one: the keys which signed its
     * predecessors. Killing one of them rejects the token too.
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     *
     * @throws InvalidJwtException
     */
    public function getOriginKids(array $claims): array
    {
        $kids = $claims['kids'] ?? [];
        if (!is_array($kids) || !array_is_list($kids)) {
            throw new InvalidJwtException('The kids of the JWT are invalid.');
        }
        foreach ($kids as $kid) {
            if (!is_string($kid) || !JwtKeyService::isValidKid($kid)) {
                throw new InvalidJwtException('The kids of the JWT are invalid.');
            }
        }

        /** @var list<string> $kids */
        return $kids;
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @throws InvalidJwtException
     */
    private function assertClaims(array $claims, int $now): void
    {
        if (($claims['iss'] ?? null) !== $this->emberNexusConfiguration->getJwt()->issuer) {
            throw new InvalidJwtException('The issuer of the JWT is not accepted.');
        }
        $expires = $claims['exp'] ?? null;
        $issuedAt = $claims['iat'] ?? null;
        if (!is_int($expires) || !is_int($issuedAt)) {
            throw new InvalidJwtException('The JWT has no valid exp and iat.');
        }
        if ($expires <= $now) {
            throw new InvalidJwtException('The JWT is expired.');
        }
        if ($issuedAt > $now + self::LEEWAY_IN_SECONDS || $issuedAt >= $expires) {
            throw new InvalidJwtException('The iat of the JWT is invalid.');
        }
        if (!is_string($claims['sub'] ?? null) || '' === $claims['sub']) {
            throw new InvalidJwtException('The JWT has no sub.');
        }
    }

    /**
     * The public keys of the key folder, without the ones of an active kill switch, as JWK set (RFC 7517, RFC 8037).
     *
     * @return array{keys: list<array<string, string>>}
     */
    public function getJwks(): array
    {
        $keys = [];
        $everythingKilled = $this->jwtKillSwitchService->isEverythingKilled();
        foreach ($this->jwtKeyService->getKeys() as $key) {
            if ($everythingKilled || $this->jwtKillSwitchService->isKidKilled($key->kid)) {
                continue;
            }
            $keys[] = [
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'alg' => self::ALGORITHM,
                'use' => 'sig',
                'kid' => $key->kid,
                'x' => self::base64UrlEncode($key->publicKey),
            ];
        }

        return ['keys' => $keys];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeSegment(array $data): string
    {
        return self::base64UrlEncode(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidJwtException
     */
    private function decodeSegment(string $segment, string $name): array
    {
        try {
            $decoded = json_decode(self::base64UrlDecode($segment), true, 16);
        } catch (Throwable) {
            throw new InvalidJwtException(sprintf('The %s of the JWT is not valid JSON.', $name));
        }
        if (!is_array($decoded) || array_is_list($decoded) && [] !== $decoded) {
            throw new InvalidJwtException(sprintf('The %s of the JWT is not a JSON object.', $name));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return non-empty-string
     */
    private function nonEmpty(string $value): string
    {
        if ('' === $value) {
            throw new InvalidJwtException('The key is empty.');
        }

        return $value;
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        try {
            return base64_decode(strtr($value, '-_', '+/'), true);
        } catch (Throwable) {
            return '';
        }
    }
}
