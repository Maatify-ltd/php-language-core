<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\DTO;

use JsonSerializable;
use ArrayIterator;
use IteratorAggregate;

/**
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
