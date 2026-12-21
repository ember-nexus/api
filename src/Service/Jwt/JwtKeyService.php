<?php

declare(strict_types=1);

namespace App\Service\Jwt;

use App\Exception\InvalidJwtException;
use App\Type\Jwt\JwtKey;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function Safe\base64_decode;
use function Safe\glob;
use function Safe\hex2bin;
use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Loads the Ed25519 keys of the key folder.
 *
 * The folder is fixed, it is mapped into the container with a Docker volume. Per kid it holds `<kid>.public.pem` (an
 * `SubjectPublicKeyInfo`) and, for keys which may sign, `<kid>.private.pem` (a PKCS#8 private key); both are what
 * `openssl genpkey -algorithm ed25519` and `openssl pkey -pubout` write. Only the key of the configuration key
 * `jwt.signingKid` signs, every key verifies. The private key alone is enough to publish a key, the public key is
 * derived from it if its file is missing.
 */
class JwtKeyService implements ResetInterface
{
    public const string KEY_FOLDER = '/etc/ember-nexus/jwt';
    public const string KID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D';

    private const string PKCS8_PREFIX = '302e020100300506032b657004220420';
    private const string SPKI_PREFIX = '302a300506032b6570032100';

    /** @var array<string, JwtKey>|null */
    private ?array $keys = null;

    public function __construct(
        private LoggerInterface $logger,
        private string $keyFolder = self::KEY_FOLDER,
    ) {
    }

    public function reset(): void
    {
        $this->keys = null;
    }

    public static function isValidKid(string $kid): bool
    {
        return 1 === preg_match(self::KID_PATTERN, $kid);
    }

    /**
     * @return array<string, JwtKey> by kid, sorted by kid
     */
    public function getKeys(): array
    {
        if (null !== $this->keys) {
            return $this->keys;
        }
        $keys = [];
        $files = is_dir($this->keyFolder) ? glob($this->keyFolder.'/*.pem') : [];
        $kids = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($files as $file) {
            $name = basename((string) $file);
            foreach (['.public.pem', '.private.pem'] as $suffix) {
                if (str_ends_with($name, $suffix)) {
                    $kids[substr($name, 0, -strlen($suffix))] = true;
                }
            }
        }
        $kidNames = array_map(strval(...), array_keys($kids));
        sort($kidNames);
        foreach ($kidNames as $kid) {
            if (!self::isValidKid($kid)) {
                $this->logger->warning(sprintf("Ignoring JWT key with the invalid kid '%s'.", $kid));
                continue;
            }
            try {
                $keys[$kid] = $this->loadKey($kid);
            } catch (Throwable $throwable) {
                $this->logger->error(sprintf("The JWT key '%s' could not be loaded and is ignored: %s", $kid, $throwable->getMessage()));
            }
        }

        return $this->keys = $keys;
    }

    public function getKey(string $kid): ?JwtKey
    {
        return $this->getKeys()[$kid] ?? null;
    }

    /**
     * @throws InvalidJwtException if the key is unknown or can not sign
     */
    public function getSigningKey(string $kid): JwtKey
    {
        $key = $this->getKey($kid);
        if (null === $key) {
            throw new InvalidJwtException(sprintf("The signing key '%s' does not exist in the key folder.", $kid));
        }
        if (!$key->canSign()) {
            throw new InvalidJwtException(sprintf("The key '%s' has no private key and can not sign.", $kid));
        }

        return $key;
    }

    private function loadKey(string $kid): JwtKey
    {
        $secretKey = null;
        $publicKey = null;
        $privateFile = sprintf('%s/%s.private.pem', $this->keyFolder, $kid);
        if (is_file($privateFile)) {
            $seed = $this->decodePem(\Safe\file_get_contents($privateFile), self::PKCS8_PREFIX, 48, 'PRIVATE KEY');
            if (SODIUM_CRYPTO_SIGN_SEEDBYTES !== strlen($seed)) {
                throw new InvalidJwtException('The private key has an invalid length.');
            }
            $keyPair = sodium_crypto_sign_seed_keypair($seed);
            $secretKey = sodium_crypto_sign_secretkey($keyPair);
            $publicKey = sodium_crypto_sign_publickey($keyPair);
        }
        $publicFile = sprintf('%s/%s.public.pem', $this->keyFolder, $kid);
        if (is_file($publicFile)) {
            $filePublicKey = $this->decodePem(\Safe\file_get_contents($publicFile), self::SPKI_PREFIX, 44, 'PUBLIC KEY');
            if (null !== $publicKey && !hash_equals($publicKey, $filePublicKey)) {
                throw new InvalidJwtException('The public key does not belong to the private key.');
            }
            $publicKey = $filePublicKey;
        }
        if (null === $publicKey) {
            throw new InvalidJwtException('The key has neither a public nor a private key.');
        }

        return new JwtKey($kid, $publicKey, $secretKey);
    }

    /**
     * @return string the 32 raw bytes after the fixed DER prefix of Ed25519 keys
     */
    private function decodePem(string $pem, string $hexPrefix, int $derLength, string $label): string
    {
        if (1 !== preg_match(sprintf('/-----BEGIN %1$s-----(.+?)-----END %1$s-----/s', $label), $pem, $matches)) {
            throw new InvalidJwtException(sprintf('The file is not a PEM encoded %s.', strtolower($label)));
        }
        $der = base64_decode(preg_replace('/\s+/', '', $matches[1] ?? ''), true);
        $prefix = hex2bin($hexPrefix);
        if (strlen($der) !== $derLength || !str_starts_with($der, $prefix)) {
            throw new InvalidJwtException('The PEM file does not contain an Ed25519 key.');
        }

        return substr($der, strlen($prefix));
    }
}
