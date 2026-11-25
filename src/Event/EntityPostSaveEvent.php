<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Event;

use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Model\EntityRecord;

final readonly class EntityPostSaveEvent
{
    public function __construct(
        public EntityRecord $record,
        public bool $isNew,
        public ?EntityRecord $previousRecord,
        public string $actorId,
        public ActorType $actorType,
    ) {}
}
