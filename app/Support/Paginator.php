<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A page of results plus the metadata the API envelope needs.
 */
final readonly class Paginator implements \JsonSerializable
{
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {}

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** Apply a transformer to each row — used by API Resources. */
    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->items), $this->total, $this->page, $this->perPage);
    }

    public function meta(): array
    {
        return [
            'page'      => $this->page,
            'per_page'  => $this->perPage,
            'total'     => $this->total,
            'last_page' => $this->lastPage(),
        ];
    }

    public function jsonSerialize(): array
    {
        return ['data' => $this->items, 'meta' => $this->meta()];
    }
}
