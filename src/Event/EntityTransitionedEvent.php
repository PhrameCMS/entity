<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Event;

use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EntityTransitionedEvent
{
    public function __construct(
        public EntityRecord $record,
        public WorkflowState $fromState,
        public WorkflowState $toState,
        public string $actorId,
        public ActorType $actorType,
    ) {}
}
