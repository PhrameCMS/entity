<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Event;

use PhrameCms\Entity\Model\EntityRecord;

final readonly class EntityPostDeleteEvent
{
    public function __construct(
        public EntityRecord $record,
    ) {}
}
