<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;

final readonly class EntityPage implements JsonSerializable
{
    /**
     * @param list<EntityRecord> $items
     *
     * @throws EntityException
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $limit,
        public int $offset,
    ) {
        if ($total < 0) {
            throw new EntityException(sprintf('Total entity count must be non-negative, got %d.', $total));
        }

        if ($limit < 1) {
            throw new EntityException(sprintf('Page limit must be at least 1, got %d.', $limit));
        }

        if ($offset < 0) {
            throw new EntityException(sprintf('Page offset must be non-negative, got %d.', $offset));
        }
    }

    /**
     * @return array{
     *     items: list<array{
     *         id: string,
     *         entity_type: string,
     *         bundle: string,
     *         revision_id: string,
     *         state: string,
     *         display_label: string,
     *         fields: array<string, mixed>,
     *         created_at: string,
     *         updated_at: string,
     *         created_by: string,
     *         updated_by: string,
     *     }>,
     *     total: int,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(
                static fn(EntityRecord $item): array => $item->toArray(),
                $this->items,
            ),
            'total' => $this->total,
            'limit' => $this->limit,
            'offset' => $this->offset,
        ];
    }

    /**
     * @return array{
     *     items: list<array{
     *         id: string,
     *         entity_type: string,
     *         bundle: string,
     *         revision_id: string,
     *         state: string,
     *         display_label: string,
     *         fields: array<string, mixed>,
     *         created_at: string,
     *         updated_at: string,
     *         created_by: string,
     *         updated_by: string,
     *     }>,
     *     total: int,
     *     limit: int,
     *     offset: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
