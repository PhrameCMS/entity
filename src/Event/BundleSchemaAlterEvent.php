<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Event;

use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Entity\Schema\BundleDefinition;

final class BundleSchemaAlterEvent extends AlterEvent
{
    /**
     * @param array<string, mixed> $schema
     */
    public function __construct(
        public readonly BundleDefinition $bundle,
        public array $schema,
    ) {}
}
