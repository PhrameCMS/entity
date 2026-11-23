<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Exception;

use PhrameCms\Entity\Workflow\WorkflowState;
use Throwable;

class InvalidWorkflowTransitionException extends EntityException
{
    public static function between(
        WorkflowState $from,
        WorkflowState $to,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        return new self(
            sprintf('Invalid workflow state transition from "%s" to "%s".', $from->value, $to->value),
            $code,
            $previous,
        );
    }
}
