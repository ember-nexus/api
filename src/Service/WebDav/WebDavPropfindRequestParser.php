<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Exception\Client400BadContentException;
use App\Factory\Exception\Client400BadContentExceptionFactory;
use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropfindMode;
use App\Type\WebDav\WebDavPropfindRequest;
use DOMDocument;
use DOMElement;
use DOMNode;

use function Safe\preg_match;

/**
 * Parses the body of a PROPFIND request. The body is untrusted XML: it is rejected if it is too large or contains a
 * document type declaration (no entities, no external resources, no entity expansion attacks), and the parser never
 * loads anything from the network or the file system.
 */
class WebDavPropfindRequestParser
{
    public const string NAMESPACE_DAV = 'DAV:';
    public const int MAX_BODY_BYTES = 65536;
    public const int MAX_PROPERTIES = 100;

    public function __construct(
        private Client400BadContentExceptionFactory $client400BadContentExceptionFactory,
    ) {
    }

    /**
     * @throws Client400BadContentException
     */
    public function parse(string $body): WebDavPropfindRequest
    {
        // a client which does not send a body asks for all properties
        if ('' === trim($body)) {
            return new WebDavPropfindRequest(WebDavPropfindMode::ALL_PROPERTIES);
        }
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw $this->createBodyTooLargeException();
        }
        // checked on the raw bytes as well, the encoding of the document could hide it from the check below
        if (1 === preg_match('/<!(DOCTYPE|ENTITY)/i', $body) || str_contains($body, "\0")) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The body of a PROPFIND request must not contain a document type declaration.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            // no LIBXML_NOENT, LIBXML_DTDLOAD or LIBXML_DTDATTR: entities are neither substituted nor loaded
            /** @psalm-suppress ArgumentTypeCoercion the body is not empty, see above */
            $loaded = $document->loadXML($body, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || null !== $document->doctype || !$document->documentElement instanceof DOMElement) {
            throw $this->client400BadContentExceptionFactory->createFromDetail('The body of a PROPFIND request is not valid XML.');
        }
        $root = $document->documentElement;
        if (!$this->isDav($root, 'propfind')) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("The root element of a PROPFIND request must be 'DAV:propfind'.");
        }

        return $this->parseRoot($root);
    }

    public function createBodyTooLargeException(): Client400BadContentException
    {
        return $this->client400BadContentExceptionFactory->createFromDetail(sprintf('The body of a PROPFIND request is limited to %d bytes.', self::MAX_BODY_BYTES));
    }

    private function parseRoot(DOMElement $root): WebDavPropfindRequest
    {
        $mode = null;
        $properties = [];
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($this->isDav($child, 'allprop') && null === $mode) {
                $mode = WebDavPropfindMode::ALL_PROPERTIES;
            } elseif ($this->isDav($child, 'propname') && null === $mode) {
                $mode = WebDavPropfindMode::PROPERTY_NAMES;
            } elseif ($this->isDav($child, 'prop') && null === $mode) {
                $mode = WebDavPropfindMode::SELECTED_PROPERTIES;
                $properties = $this->parsePropertyList($child);
            } elseif ($this->isDav($child, 'include') && WebDavPropfindMode::ALL_PROPERTIES === $mode) {
                $properties = $this->parsePropertyList($child);
            } else {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf("Unexpected element '%s' in a PROPFIND request.", $child->nodeName));
            }
        }
        if (null === $mode) {
            throw $this->client400BadContentExceptionFactory->createFromDetail("A PROPFIND request needs one of 'allprop', 'propname' or 'prop'.");
        }

        return new WebDavPropfindRequest($mode, $properties);
    }

    /**
     * @return list<WebDavPropertyName>
     */
    private function parsePropertyList(DOMNode $node): array
    {
        $properties = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if (count($properties) >= self::MAX_PROPERTIES) {
                throw $this->client400BadContentExceptionFactory->createFromDetail(sprintf('A PROPFIND request may ask for at most %d properties.', self::MAX_PROPERTIES));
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

    private function isDav(DOMElement $element, string $name): bool
    {
        return self::NAMESPACE_DAV === $element->namespaceURI && $name === $element->localName;
    }
}
