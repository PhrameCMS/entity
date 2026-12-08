<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Workflow;

enum WorkflowState: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Published = 'published';
    case Archived = 'archived';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::InReview, self::Published, self::Archived],
            self::InReview => [self::Draft, self::Published, self::Archived],
            self::Published => [self::Draft, self::Archived],
            self::Archived => [self::Draft],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::InReview => 'In Review',
            self::Published => 'Published',
            self::Archived => 'Archived',
        };
    }

    public function transitionVerb(): string
    {
        return match ($this) {
            self::Published => 'Publish',
            self::InReview => 'Submit for Review',
            self::Draft => 'Move to Draft',
            self::Archived => 'Archive',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $state): string => $state->value,
            self::cases(),
        );
    }
}
