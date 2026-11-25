<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Event;

use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;

final class EntityPreSaveEvent extends AlterEvent
{
    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(
        public array $fields,
        public readonly bool $isNew,
        public readonly string $entityId,
        public readonly string $entityType,
        public readonly string $bundle,
        public readonly WorkflowState $state,
        public readonly string $actorId,
        public readonly ActorType $actorType,
        public readonly ?EntityRecord $previousRecord = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function setField(string $fieldName, mixed $value): void
    {
        $this->fields[$fieldName] = $value;
    }

    public function removeField(string $fieldName): void
    {
        unset($this->fields[$fieldName]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function setFields(array $fields): void
    {
        $this->fields = $fields;
    }
}
