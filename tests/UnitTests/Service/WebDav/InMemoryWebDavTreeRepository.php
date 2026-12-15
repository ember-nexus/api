<?php

declare(strict_types=1);

namespace App\Tests\UnitTests\Service\WebDav;

use App\Contract\WebDav\WebDavTreeRepositoryInterface;
use App\Type\Uuid;
use App\Type\WebDav\WebDavNode;

/**
 * A small graph in memory with the same semantics as the Neo4j backed repository.
 */
final class InMemoryWebDavTreeRepository implements WebDavTreeRepositoryInterface
{
    /**
     * @var array<string, array{id: Uuid, name: mixed, labels: list<string>, hasFile: bool}>
     */
    private array $nodes = [];

    /**
     * @var array<string, list<string>>
     */
    private array $children = [];

    /**
     * @param list<string> $labels
     */
    public function add(?Uuid $parent, mixed $name, array $labels = [], bool $hasFile = false, ?Uuid $id = null): Uuid
    {
        $id ??= Uuid::generate();
        $this->nodes[$id->toString()] = ['id' => $id, 'name' => $name, 'labels' => $labels, 'hasFile' => $hasFile];
        if (null !== $parent) {
            $this->own($parent, $id);
        }

        return $id;
    }

    public function own(Uuid $parent, Uuid $child): void
    {
        $this->children[$parent->toString()][] = $child->toString();
    }

    public function setHasFile(Uuid $id, bool $hasFile): void
    {
        $this->nodes[$id->toString()]['hasFile'] = $hasFile;
    }

    public function remove(Uuid $id): void
    {
        unset($this->nodes[$id->toString()]);
        foreach ($this->children as $parent => $ids) {
            $this->children[$parent] = array_values(array_diff($ids, [$id->toString()]));
        }
    }

    public function getNode(Uuid $id): ?WebDavNode
    {
        return isset($this->nodes[$id->toString()]) ? $this->toNode($this->nodes[$id->toString()]) : null;
    }

    public function getChildren(Uuid $parentId, ?int $limit = null): array
    {
        $result = [];
        foreach ($this->children[$parentId->toString()] ?? [] as $childId) {
            $result[] = $this->toNode($this->nodes[$childId]);
        }

        return null === $limit ? $result : array_slice($result, 0, $limit);
    }

    public function findChildren(Uuid $parentId, array $names, array $idTails): array
    {
        return array_values(array_filter(
            $this->getChildren($parentId),
            static function (WebDavNode $node) use ($names, $idTails): bool {
                if (is_string($node->name) && in_array($node->name, $names, true)) {
                    return true;
                }
                foreach ($idTails as $tail) {
                    if (str_ends_with($node->id->toString(), $tail)) {
                        return true;
                    }
                }

                return false;
            }
        ));
    }

    /**
     * @param array{id: Uuid, name: mixed, labels: list<string>, hasFile: bool} $node
     */
    private function toNode(array $node): WebDavNode
    {
        $ownsFileLike = false;
        foreach ($this->children[$node['id']->toString()] ?? [] as $childId) {
            $child = $this->nodes[$childId] ?? null;
            if (null !== $child && (in_array('File', $child['labels'], true) || $child['hasFile'])) {
                $ownsFileLike = true;
            }
        }

        return new WebDavNode(
            $node['id'],
            $node['name'],
            in_array('Folder', $node['labels'], true),
            in_array('File', $node['labels'], true),
            $ownsFileLike,
            $node['hasFile'],
        );
    }
}
