<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityQuery implements JsonSerializable
{
    /**
     * @param array<string, mixed> $filters
     * @param list<array{field: string, direction: 'asc'|'desc'}> $sort
     *
     * @throws EntityException
     */
    public function __construct(
        public string $entityType,
        public string $bundle,
        public array $filters = [],
        public array $sort = [],
        public int $limit = 50,
        public int $offset = 0,
        public ?WorkflowState $state = null,
    ) {
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');

        if ($limit < 1) {
            throw new EntityException(sprintf('Query limit must be at least 1, got %d.', $limit));
        }

        if ($offset < 0) {
            throw new EntityException(sprintf('Query offset must be non-negative, got %d.', $offset));
        }

        foreach ($sort as $index => $clause) {
            if (trim($clause['field']) === '') {
                throw new EntityException(sprintf('Sort clause at index %d must specify a non-empty field.', $index));
            }
        }
    }

    /**
     * @return array{
     *     entity_type: string,
     *     bundle: string,
     *     filters: array<string, mixed>,
     *     sort: list<array{field: string, direction: 'asc'|'desc'}>,
     *     limit: int,
     *     offset: int,
     *     state: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'entity_type' => $this->entityType,
            'bundle' => $this->bundle,
            'filters' => $this->filters,
            'sort' => $this->sort,
            'limit' => $this->limit,
            'offset' => $this->offset,
            'state' => $this->state?->value,
        ];
    }

    /**
     * @return array{
     *     entity_type: string,
     *     bundle: string,
     *     filters: array<string, mixed>,
     *     sort: list<array{field: string, direction: 'asc'|'desc'}>,
     *     limit: int,
     *     offset: int,
     *     state: string|null,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
