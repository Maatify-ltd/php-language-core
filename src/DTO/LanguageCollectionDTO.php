<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;
use ArrayIterator;
use IteratorAggregate;

/**
 * An ordered collection holding the full result list as {@see LanguageDTO} items.
 *
 * Items are stored and kept in insertion order; the collection is a carrier and performs no filtering, validation or
 * re-ordering. An empty collection is valid. Iteration and {@see jsonSerialize()} cover the same `$items` list; the
 * JSON object has the single key `items`.
 *
 * @implements IteratorAggregate<int, LanguageDTO>
 */
final readonly class LanguageCollectionDTO implements IteratorAggregate, JsonSerializable
{
    /**
     * @param list<LanguageDTO> $items
     */
    public function __construct(
        public array $items,
    ) {}

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * @return ArrayIterator<int, LanguageDTO>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['items' => $this->items];
    }
}
