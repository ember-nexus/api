<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\WebDav\WebDavPropertyName;
use DOMDocument;
use DOMElement;
use DOMNode;
use Symfony\Component\HttpFoundation\Request;

use function Safe\preg_match;
use function Safe\stream_get_contents;

/**
 * Reads the XML bodies of WebDAV requests (PROPFIND, PROPPATCH). The body is untrusted XML: it is rejected if it is too
 * large or contains a document type declaration (no entities, no external resources, no entity expansion attacks), and
 * the parser never loads anything from the network or the file system.
 */
class WebDavXmlBodyReader
{
    public const string NAMESPACE_DAV = 'DAV:';
    public const int MAX_BODY_BYTES = 65536;
    public const int MAX_PROPERTIES = 100;

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * Reads at most one byte more than allowed, so that large bodies are rejected without being held in memory.
     *
     * @param string $method name of the WebDAV method, used in error messages
     *
     * @throws Client400BadContentException
     */
    public function readBody(Request $request, string $method): string
    {
        $contentLength = $request->headers->get('Content-Length');
        if (null !== $contentLength && ctype_digit($contentLength) && (int) $contentLength > self::MAX_BODY_BYTES) {
            throw $this->createBodyTooLargeException($method);
        }
        $stream = $request->getContent(true);

        return stream_get_contents($stream, self::MAX_BODY_BYTES + 1);
    }

    public function createBodyTooLargeException(string $method): Client400BadContentException
    {
        return $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The body of a %s request is limited to %d bytes.', $method, self::MAX_BODY_BYTES));
    }

    /**
     * @param non-empty-string $body
     *
     * @throws Client400BadContentException
     */
    public function loadRootElement(string $body, string $method): DOMElement
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw $this->createBodyTooLargeException($method);
        }
        // checked on the raw bytes as well, the encoding of the document could hide it from the check below
        if (1 === preg_match('/<!(DOCTYPE|ENTITY)/i', $body) || str_contains($body, "\0")) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The body of a %s request must not contain a document type declaration.', $method));
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            // no LIBXML_NOENT, LIBXML_DTDLOAD or LIBXML_DTDATTR: entities are neither substituted nor loaded
            $loaded = $document->loadXML($body, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || null !== $document->doctype || !$document->documentElement instanceof DOMElement) {
            throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The body of a %s request is not valid XML.', $method));
        }

        return $document->documentElement;
    }

    public function isDav(DOMElement $element, string $name): bool
    {
        return self::NAMESPACE_DAV === $element->namespaceURI && $name === $element->localName;
    }

    /**
     * @param int $alreadyListed properties which the request has named before this list, they count against the limit
     *
     * @return list<WebDavPropertyName>
     *
     * @throws Client400BadContentException
     */
    public function parsePropertyList(DOMNode $node, string $method, int $alreadyListed = 0): array
    {
        $properties = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($alreadyListed + count($properties) >= self::MAX_PROPERTIES) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('A %s request may name at most %d properties.', $method, self::MAX_PROPERTIES));
            }
            $namespace = $child->namespaceURI ?? '';
            $name = $child->localName ?? $child->nodeName;
            // the names are written back into the response, so they are checked on their own, not only by the XML parser
            if (!WebDavPropertyName::isValid($namespace, $name)) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("The property name '%s' is not supported.", mb_substr($name, 0, 64)));
            }
            $properties[] = new WebDavPropertyName($namespace, $name);
        }

        return $properties;
    }
}
