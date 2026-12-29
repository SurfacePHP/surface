<?php

declare(strict_types=1);

namespace Surface\TreeView;

use InvalidArgumentException;

final class TreeView
{
    private array $nodes = [];
    private array $children = [];

    /** Flat data with non-empty string ids. Use null or omit parent for root items. */
    public function __construct(iterable $rows)
    {
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $parent = $row['parent'] ?? null;
            if (!is_string($id) || $id === '' || isset($this->nodes[$id])
                || ($parent !== null && (!is_string($parent) || $parent === ''))) {
                throw new InvalidArgumentException('Invalid parent or duplicate id');
            }
            $this->nodes[$id] = $row;
            $this->children[$parent ?? ''][] = $id;
        }
        $seen = ['' => true];
        foreach ($this->nodes as $row) {
            $id = $row['id'];
            $path = [];
            while (!isset($seen[$id])) {
                if (!isset($this->nodes[$id]) || isset($path[$id])) {
                    throw new InvalidArgumentException('Orphan or cycle');
                }
                $path[$id] = true;
                $id = $this->nodes[$id]['parent'] ?? '';
            }
            $seen += $path;
        }
    }

    public function visible(array $expanded = []): array
    {
        $open = array_fill_keys($expanded, true);
        $out = [];
        $stack = [['', -1]];
        while ($stack) {
            [$id, $depth] = array_pop($stack);
            if ($id !== '') {
                $out[] = ['row' => $this->nodes[$id], 'depth' => $depth, 'branch' => isset($this->children[$id])];
                if (!isset($open[$id])) {
                    continue;
                }
            }
            foreach (array_reverse($this->children[$id] ?? []) as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
        return $out;
    }
}
