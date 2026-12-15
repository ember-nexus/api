<?php

declare(strict_types=1);

namespace App\Type\WebDav;

use function Safe\preg_match;

/**
 * The qualified name of a WebDAV property: an XML namespace, which is empty for names without one, and a local name.
 */
final readonly class WebDavPropertyName
{
    public const int MAX_LENGTH = 256;

    /**
     * Namespaces which XML reserves for itself; elements in them can't be written by a response.
     *
     * @var list<string>
     */
    private const array RESERVED_NAMESPACES = [
        'http://www.w3.org/XML/1998/namespace',
        'http://www.w3.org/2000/xmlns/',
    ];

    public function __construct(
        public string $namespace,
        public string $name,
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->namespace === $other->namespace && $this->name === $other->name;
    }

    /**
     * Checks a name independently of any XML library: a local name has to be an NCName (XML Namespaces 1.0), i.e. no
     * colon, starting with a letter or underscore, and a namespace has to be free of control characters and must not be
     * one of the namespaces which XML reserves. An empty namespace is valid, it means "no namespace".
     */
    public static function isValid(string $namespace, string $name): bool
    {
        if ('' === $name || strlen($name) > self::MAX_LENGTH || strlen($namespace) > self::MAX_LENGTH) {
            return false;
        }
        if (1 !== preg_match('/^[\p{L}_][\p{L}\p{N}_.\-\x{B7}\x{300}-\x{36F}\x{203F}\x{2040}]*$/u', $name)) {
            return false;
        }
        if (1 === preg_match('/^xml/i', $name)) {
            // names starting with "xml" are reserved by the XML specification
            return false;
        }

        return 1 !== preg_match('/[\x00-\x1F\x7F\s<>"\\^`{|}]/u', $namespace)
            && !in_array($namespace, self::RESERVED_NAMESPACES, true);
    }
}
