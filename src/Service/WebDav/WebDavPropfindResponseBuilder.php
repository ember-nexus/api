<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavPropfindMode;
use App\Type\WebDav\WebDavPropfindRequest;
use App\Type\WebDav\WebDavResource;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use XMLWriter;

use function Safe\preg_replace;

/**
 * Writes the `207 Multi-Status` body of a PROPFIND request, RFC 4918 section 9.1. Supported are the live properties
 * which every WebDAV client needs; the server has no dead properties, so every other requested property is
 * answered with 404 in its own `propstat`.
 */
class WebDavPropfindResponseBuilder
{
    private const string DAV = WebDavXmlBodyReader::NAMESPACE_DAV;
    // RFC 3339 for `creationdate`, the HTTP date of RFC 9110 for `getlastmodified`; both always in UTC
    private const string FORMAT_CREATION_DATE = 'Y-m-d\TH:i:s\Z';
    private const string FORMAT_HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    /**
     * @var list<string> the properties in the order in which they are written
     */
    private const array PROPERTIES = [
        'creationdate',
        'displayname',
        'getcontentlength',
        'getcontenttype',
        'getetag',
        'getlastmodified',
        'lockdiscovery',
        'resourcetype',
        'supportedlock',
    ];

    public function __construct(
        private WebDavLockXmlWriter $webDavLockXmlWriter = new WebDavLockXmlWriter(),
    ) {
    }

    /**
     * @param list<WebDavResource> $resources
     */
    public function build(WebDavPropfindRequest $request, array $resources): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        // indented, as the answer is meant to be read by humans as well (and shown in the documentation)
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNs('D', 'multistatus', self::DAV);
        foreach ($resources as $resource) {
            $this->writeResponse($writer, $request, $resource);
        }
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * The body of a failed precondition, RFC 4918 section 16.
     */
    public function buildError(string $precondition): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNs('D', 'error', self::DAV);
        $writer->startElementNs('D', $precondition, null);
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    private function writeResponse(XMLWriter $writer, WebDavPropfindRequest $request, WebDavResource $resource): void
    {
        $writer->startElementNs('D', 'response', null);
        $writer->writeElementNs('D', 'href', null, $this->sanitize($resource->href));

        $available = $this->getAvailableProperties($resource);
        [$found, $missing] = $this->selectProperties($request, $available);
        $namesOnly = WebDavPropfindMode::PROPERTY_NAMES === $request->mode;
        if ([] !== $found || [] === $missing) {
            $this->writePropstat($writer, $found, $namesOnly ? null : $resource, 'HTTP/1.1 200 OK');
        }
        if ([] !== $missing) {
            $this->writePropstat($writer, $missing, null, 'HTTP/1.1 404 Not Found');
        }
        $writer->endElement();
    }

    /**
     * @return list<string> names of the properties in the namespace `DAV:` which the resource has
     */
    private function getAvailableProperties(WebDavResource $resource): array
    {
        $available = ['displayname', 'lockdiscovery', 'resourcetype', 'supportedlock'];
        if (null !== $resource->createdAt) {
            $available[] = 'creationdate';
        }
        if (null !== $resource->lastModified) {
            $available[] = 'getlastmodified';
        }
        if (null !== $resource->contentLength) {
            $available[] = 'getcontentlength';
        }
        if (null !== $resource->contentType) {
            $available[] = 'getcontenttype';
        }
        if (null !== $resource->etag) {
            $available[] = 'getetag';
        }

        return array_values(array_filter(self::PROPERTIES, static fn (string $name): bool => in_array($name, $available, true)));
    }

    /**
     * @param list<string> $available
     *
     * @return array{0: list<WebDavPropertyName>, 1: list<WebDavPropertyName>} found and missing properties
     */
    private function selectProperties(WebDavPropfindRequest $request, array $available): array
    {
        if (WebDavPropfindMode::SELECTED_PROPERTIES !== $request->mode) {
            // `include` only names properties which allprop would leave out, there are none here
            return [array_map(static fn (string $name): WebDavPropertyName => new WebDavPropertyName(self::DAV, $name), $available), []];
        }
        $found = [];
        $missing = [];
        foreach ($request->properties as $property) {
            foreach ([...$found, ...$missing] as $known) {
                if ($known->equals($property)) {
                    continue 2;
                }
            }
            if (self::DAV === $property->namespace && in_array($property->name, $available, true)) {
                $found[] = $property;
            } else {
                $missing[] = $property;
            }
        }

        return [$found, $missing];
    }

    /**
     * @param list<WebDavPropertyName> $properties
     * @param WebDavResource|null      $resource   null writes empty elements (propname, missing properties)
     */
    private function writePropstat(XMLWriter $writer, array $properties, ?WebDavResource $resource, string $status): void
    {
        $writer->startElementNs('D', 'propstat', null);
        $writer->startElementNs('D', 'prop', null);
        foreach ($properties as $property) {
            $this->writeProperty($writer, $property->namespace, $property->name, $resource);
        }
        $writer->endElement();
        $writer->writeElementNs('D', 'status', null, $status);
        $writer->endElement();
    }

    private function writeProperty(XMLWriter $writer, string $namespace, string $name, ?WebDavResource $resource): void
    {
        // the name comes from the request: it is a valid XML name there, and the writer rejects invalid ones
        if (self::DAV === $namespace) {
            $writer->startElementNs('D', $name, null);
        } elseif ('' === $namespace) {
            $writer->startElement($name);
            $writer->writeAttribute('xmlns', '');
        } else {
            $writer->startElementNs(null, $name, $namespace);
        }
        if (null !== $resource) {
            $this->writeValue($writer, $name, $resource);
        }
        $writer->endElement();
    }

    private function writeValue(XMLWriter $writer, string $name, WebDavResource $resource): void
    {
        match ($name) {
            'creationdate' => $writer->text(self::formatDate($resource->createdAt, self::FORMAT_CREATION_DATE)),
            'displayname' => $writer->text($this->sanitize($resource->displayName)),
            'getcontentlength' => $writer->text((string) $resource->contentLength),
            'getcontenttype' => $writer->text($this->sanitize((string) $resource->contentType)),
            'getetag' => $writer->text($this->sanitize((string) $resource->etag)),
            'getlastmodified' => $writer->text(self::formatDate($resource->lastModified, self::FORMAT_HTTP_DATE)),
            'resourcetype' => $resource->isCollection ? $writer->writeElementNs('D', 'collection', null) : null,
            'supportedlock' => $this->webDavLockXmlWriter->writeSupportedLock($writer),
            'lockdiscovery' => $this->webDavLockXmlWriter->writeLockDiscovery($writer, $resource->locks, $resource->visibleLockTokens, $resource->href),
            default => null,
        };
    }

    private static function formatDate(?DateTimeInterface $date, string $format): string
    {
        if (null === $date) {
            return '';
        }

        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format($format);
    }

    /**
     * Removes the characters which XML 1.0 can't carry.
     */
    private function sanitize(string $text): string
    {
        /** @var string $clean */
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return $clean;
    }
}
