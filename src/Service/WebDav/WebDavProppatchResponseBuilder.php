<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Type\WebDav\WebDavPropertyName;
use App\Type\WebDav\WebDavProppatchRequest;
use XMLWriter;

/**
 * Decides the outcome of a PROPPATCH request and writes its `207 Multi-Status` body, RFC 4918 section 9.2.
 *
 * The server has no dead properties, and its live properties (everything in the namespace `DAV:`: the dates, the
 * name, the size, the type, ...) are derived from the element, which the API alone manages. So nothing can be changed:
 *
 * - setting a property in the namespace `DAV:` is `403` with the precondition `cannot-modify-protected-property`,
 * - setting any other property is `403` as well, as the server refuses to store it,
 * - removing a property which is not a live property is a success, as it does not exist (section 9.2.1),
 * - the request is atomic: if anything fails, every instruction which would have worked is `424 Failed Dependency`.
 */
class WebDavProppatchResponseBuilder
{
    private const string DAV = WebDavXmlBodyReader::NAMESPACE_DAV;
    private const string STATUS_OK = 'HTTP/1.1 200 OK';
    private const string STATUS_FORBIDDEN = 'HTTP/1.1 403 Forbidden';
    private const string STATUS_FAILED_DEPENDENCY = 'HTTP/1.1 424 Failed Dependency';
    private const string PRECONDITION_PROTECTED = 'cannot-modify-protected-property';

    /**
     * @param string $href the canonical, URL encoded path of the resource
     */
    public function build(WebDavProppatchRequest $request, string $href): string
    {
        $groups = $this->group($request);

        $writer = new XMLWriter();
        $writer->openMemory();
        // indented, as the answer is meant to be read by humans as well (and shown in the documentation)
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNs('D', 'multistatus', self::DAV);
        $writer->startElementNs('D', 'response', null);
        // the path is URL encoded, so it only has characters which XML can carry
        $writer->writeElementNs('D', 'href', null, $href);
        foreach ($groups as $group) {
            $writer->startElementNs('D', 'propstat', null);
            $writer->startElementNs('D', 'prop', null);
            foreach ($group['properties'] as $property) {
                $this->writeProperty($writer, $property);
            }
            $writer->endElement();
            $writer->writeElementNs('D', 'status', null, $group['status']);
            if (null !== $group['precondition']) {
                $writer->startElementNs('D', 'error', null);
                $writer->writeElementNs('D', $group['precondition'], null);
                $writer->endElement();
            }
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * @return list<array{status: string, precondition: string|null, properties: list<WebDavPropertyName>}>
     */
    private function group(WebDavProppatchRequest $request): array
    {
        $outcomes = [];
        $failed = false;
        foreach ($request->updates as $update) {
            if (self::DAV === $update->property->namespace) {
                $outcomes[] = [self::STATUS_FORBIDDEN, self::PRECONDITION_PROTECTED, $update->property];
                $failed = true;
            } elseif ($update->isSet) {
                $outcomes[] = [self::STATUS_FORBIDDEN, null, $update->property];
                $failed = true;
            } else {
                $outcomes[] = [self::STATUS_OK, null, $update->property];
            }
        }

        $groups = [];
        foreach ($outcomes as [$status, $precondition, $property]) {
            if ($failed && self::STATUS_OK === $status) {
                $status = self::STATUS_FAILED_DEPENDENCY;
            }
            $key = $status.'|'.($precondition ?? '');
            $groups[$key] ??= ['status' => $status, 'precondition' => $precondition, 'properties' => []];
            $alreadyListed = false;
            foreach ($groups[$key]['properties'] as $listed) {
                $alreadyListed = $alreadyListed || $listed->equals($property);
            }
            if (!$alreadyListed) {
                $groups[$key]['properties'][] = $property;
            }
        }

        return array_values($groups);
    }

    private function writeProperty(XMLWriter $writer, WebDavPropertyName $property): void
    {
        // the name comes from the request: it is a valid XML name there, and the writer rejects invalid ones
        if (self::DAV === $property->namespace) {
            $writer->startElementNs('D', $property->name, null);
        } elseif ('' === $property->namespace) {
            $writer->startElement($property->name);
            $writer->writeAttribute('xmlns', '');
        } else {
            $writer->startElementNs(null, $property->name, $property->namespace);
        }
        $writer->endElement();
    }
}
