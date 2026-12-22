<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Model;

use JsonSerializable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityQuery implements JsonSerializable
{
    public const int MAX_ANY_OF_BRANCHES = 10;

    /**
     * @param array<string, mixed> $filters
     * @param list<array{field: string, direction: 'asc'|'desc'}> $sort
     * @param list<array<string, mixed>> $anyOf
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
        public array $anyOf = [],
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

        if (count($anyOf) > self::MAX_ANY_OF_BRANCHES) {
            throw new EntityException(sprintf(
                'Query anyOf cannot contain more than %d branches, got %d.',
                self::MAX_ANY_OF_BRANCHES,
                count($anyOf),
            ));
        }

        foreach ($anyOf as $index => $branch) {
            if ($branch === [] || array_is_list($branch)) {
                throw new EntityException(sprintf(
                    'Query anyOf branch at index %d must be a non-empty filter map.',
                    $index,
                ));
            }

            if (array_key_exists('anyOf', $branch) || array_key_exists('any_of', $branch)) {
                throw new EntityException(sprintf(
                    'Query anyOf branch at index %d cannot contain nested "%s" groups.',
                    $index,
                    array_key_exists('anyOf', $branch) ? 'anyOf' : 'any_of',
                ));
            }
        }
    }

    /**
     * @return array{
     *     entity_type: string,
     *     bundle: string,
     *     filters: array<string, mixed>,
     *     any_of: list<array<string, mixed>>,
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
            'any_of' => $this->anyOf,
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
     *     any_of: list<array<string, mixed>>,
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
