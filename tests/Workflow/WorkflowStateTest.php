<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Workflow;

use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowStateTest extends TestCase
{
    public function testBackedValuesAndList(): void
    {
        self::assertSame('draft', WorkflowState::Draft->value);
        self::assertSame('in_review', WorkflowState::InReview->value);
        self::assertSame('published', WorkflowState::Published->value);
        self::assertSame('archived', WorkflowState::Archived->value);

        self::assertSame(
            ['draft', 'in_review', 'published', 'archived'],
            WorkflowState::values(),
        );
        self::assertSame(WorkflowState::Published, WorkflowState::from('published'));
    }

    #[DataProvider('transitionMatrixProvider')]
    public function testWorkflowTransitionMatrix(WorkflowState $from, WorkflowState $to, bool $expected): void
    {
        self::assertSame($expected, $from->canTransitionTo($to));
    }

    /**
     * @return iterable<string, array{WorkflowState, WorkflowState, bool}>
     */
    public static function transitionMatrixProvider(): iterable
    {
        yield 'draft -> draft' => [WorkflowState::Draft, WorkflowState::Draft, false];
        yield 'draft -> in_review' => [WorkflowState::Draft, WorkflowState::InReview, true];
        yield 'draft -> published' => [WorkflowState::Draft, WorkflowState::Published, true];
        yield 'draft -> archived' => [WorkflowState::Draft, WorkflowState::Archived, true];

        yield 'in_review -> draft' => [WorkflowState::InReview, WorkflowState::Draft, true];
        yield 'in_review -> in_review' => [WorkflowState::InReview, WorkflowState::InReview, false];
        yield 'in_review -> published' => [WorkflowState::InReview, WorkflowState::Published, true];
        yield 'in_review -> archived' => [WorkflowState::InReview, WorkflowState::Archived, true];

        yield 'published -> draft' => [WorkflowState::Published, WorkflowState::Draft, true];
        yield 'published -> in_review' => [WorkflowState::Published, WorkflowState::InReview, false];
        yield 'published -> published' => [WorkflowState::Published, WorkflowState::Published, false];
        yield 'published -> archived' => [WorkflowState::Published, WorkflowState::Archived, true];

        yield 'archived -> draft' => [WorkflowState::Archived, WorkflowState::Draft, true];
        yield 'archived -> in_review' => [WorkflowState::Archived, WorkflowState::InReview, false];
        yield 'archived -> published' => [WorkflowState::Archived, WorkflowState::Published, false];
        yield 'archived -> archived' => [WorkflowState::Archived, WorkflowState::Archived, false];
    }
}
