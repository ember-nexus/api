<?php

declare(strict_types=1);

namespace App\Service\WebDav;

use App\Service\FileNameService;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;
use Normalizer;
use Psr\Log\LoggerInterface;

use function Safe\preg_match;

/**
 * Pure name logic of the WebDAV tree: validation, base names, extension splitting and the generation of unique path
 * segments for the children of one parent.
 */
class WebDavNameService
{
    public const int FRAGMENT_LENGTH = 8;

    private const string SUFFIX_PATTERN = '/^(?<base>.*?) ?\((?<frag>[0-9A-Za-z]{37}|[0-9A-Za-z]{8})\)(?<ext>\..+)?$/su';

    public function __construct(
        private LoggerInterface $logger,
        private MultiPartExtensionRegistry $multiPartExtensionRegistry,
    ) {
    }

    public function normalize(string $name): ?string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : null;
    }

    /**
     * Valid as a path segment (after normalization): not empty, not a dot segment, no forbidden characters.
     */
    public function isValidSegment(string $segment): bool
    {
        if ('' === $segment || '.' === $segment || '..' === $segment) {
            return false;
        }
        foreach (FileNameService::RESERVED_FILE_NAME_CHARACTERS as $character) {
            if (str_contains($segment, $character)) {
                return false;
            }
        }

        return !str_contains($segment, "\0");
    }

    /**
     * Whether the name ends with a complete base62 UUID in parentheses, `(<uuid>)`, which is the full form which the
     * tree itself generates for conflicting names. A name which is a UUID (or contains one elsewhere) is fine.
     */
    public function endsWithFullUuidSuffix(string $name): bool
    {
        $matches = [];
        if (1 !== preg_match('/\(([0-9A-Za-z]{37})\)$/', $name, $matches)) {
            return false;
        }

        /** @psalm-suppress RedundantCondition, TypeDoesNotContainType */
        return Uuid::isValid($matches[1] ?? '');
    }

    public function getFragment(Uuid $id): string
    {
        return substr($id->toString(), -self::FRAGMENT_LENGTH);
    }

    /**
     * The name the element is displayed with: its NFC normalized `name`, or the fragment of its id if the name is
     * missing, empty or invalid.
     */
    public function getDisplayName(WebDavNode $node): string
    {
        if (is_string($node->name)) {
            $name = $this->normalize($node->name);
            if (null !== $name && '' !== trim($name) && $this->isValidSegment($name) && !$this->endsWithFullUuidSuffix($name)) {
                return $name;
            }
        }

        return $this->getFragment($node->id);
    }

    /**
     * @return array{0: string, 1: string|null} base and extension (without the dot)
     */
    public function splitName(string $name): array
    {
        $multiPartExtension = $this->multiPartExtensionRegistry->findExtension($name);
        if (null !== $multiPartExtension) {
            return [substr($name, 0, -strlen($multiPartExtension) - 1), $multiPartExtension];
        }
        $position = strrpos($name, '.');
        if (false !== $position) {
            $extension = substr($name, $position + 1);
            if (1 === preg_match('/^[A-Za-z0-9]{1,10}$/', $extension)) {
                return [substr($name, 0, $position), $extension];
            }
        }

        return [$name, null];
    }

    public function buildSuffixedName(string $displayName, string $fragment): string
    {
        [$base, $extension] = $this->splitName($displayName);
        // only an empty base has no space in front of the suffix; whitespace in names is kept, as it is part of the name
        $name = '' === $base ? sprintf('(%s)', $fragment) : sprintf('%s (%s)', $base, $fragment);

        return null === $extension ? $name : $name.'.'.$extension;
    }

    /**
     * Generates the path segments of all given children of one parent; the children have to be all WebDAV visible
     * children of the parent, regardless of permissions and of the current path.
     *
     * @param list<WebDavNode> $nodes
     *
     * @return array<string, string> segment by base62 id; elements which can not be reached are missing
     */
    public function generateSegments(array $nodes): array
    {
        /** @var array<int|string, list<WebDavNode>> $groups numeric names become integer keys */
        $groups = [];
        foreach ($nodes as $node) {
            $groups[$this->getDisplayName($node)][] = $node;
        }
        $segments = [];
        $singleSegments = [];
        foreach ($groups as $name => $members) {
            if (1 === count($members)) {
                $name = (string) $name;
                $segments[$members[0]->id->toString()] = $name;
                $singleSegments[$name] = true;
            }
        }
        foreach ($groups as $name => $members) {
            if (count($members) < 2) {
                continue;
            }
            $name = (string) $name;
            $shortForms = [];
            foreach ($members as $member) {
                $shortForms[$member->id->toString()] = $this->buildSuffixedName($name, $this->getFragment($member->id));
            }
            $shortFormCounts = array_count_values($shortForms);
            foreach ($members as $member) {
                $id = $member->id->toString();
                $segment = $shortForms[$id];
                if ($shortFormCounts[$segment] > 1 || isset($singleSegments[$segment])) {
                    $segment = $this->buildSuffixedName($name, $id);
                    if (isset($singleSegments[$segment])) {
                        $this->logger->warning('WebDAV: the full suffixed name of an element equals the name of another element, the element is unreachable.', [
                            'elementId' => $id,
                            'segment' => $segment,
                        ]);
                        continue;
                    }
                }
                $segments[$id] = $segment;
            }
        }

        return $segments;
    }

    /**
     * The name which a segment stands for, if it is used for the given element: segments which the tree generated for it,
     * e.g. `report (1a2b3c4d).txt`, do not become its name.
     */
    public function removeGeneratedSuffix(string $segment, Uuid $elementId): string
    {
        $suffixed = $this->parseSuffixedSegment($segment);
        if (null === $suffixed) {
            return $segment;
        }
        $id = $elementId->toString();
        $belongsToElement = $suffixed['full'] ? $suffixed['fragment'] === $id : str_ends_with($id, $suffixed['fragment']);

        return $belongsToElement ? $suffixed['name'] : $segment;
    }

    /**
     * Interprets a segment as suffixed name.
     *
     * @return array{name: string, fragment: string, full: bool}|null the rebuilt original name and the id fragment; both
     *                                                                extension placements (`a (x).tar.gz`, `a.tar (x).gz`) rebuild to the same name
     */
    public function parseSuffixedSegment(string $segment): ?array
    {
        $matches = [];
        if (1 !== preg_match(self::SUFFIX_PATTERN, $segment, $matches)) {
            return null;
        }
        /** @var array{base: string, frag: string, ext?: string} $matches */

        return [
            'name' => $matches['base'].($matches['ext'] ?? ''),
            'fragment' => $matches['frag'],
            'full' => 37 === strlen($matches['frag']),
        ];
    }
}
