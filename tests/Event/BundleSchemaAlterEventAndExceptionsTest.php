<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Event;

use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

final class BundleSchemaAlterEventAndExceptionsTest extends TestCase
{
    public function testBundleSchemaAlterEventExtendsAlterEventAndAllowsMutation(): void
    {
        $bundle = new BundleDefinition('content', 'article', 'Article');
        $event = new BundleSchemaAlterEvent($bundle, [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
        ]);

        self::assertInstanceOf(AlterEvent::class, $event);
        self::assertSame($bundle, $event->bundle);
        self::assertFalse($event->isPropagationStopped());

        $event->schema['additionalProperties'] = false;
        $event->stopPropagation();

        self::assertFalse($event->schema['additionalProperties']);
        self::assertTrue($event->isPropagationStopped());
    }

    public function testContractAndExceptionHierarchy(): void
    {
        self::assertSame('phrame.field_type', FieldTypeInterface::SERVICE_TAG);

        $notFound = EntityNotFoundException::forId('ent_1');
        self::assertInstanceOf(EntityException::class, $notFound);
        self::assertSame('Entity "ent_1" was not found.', $notFound->getMessage());

        $notFoundWithType = EntityNotFoundException::forId('ent_1', 'content');
        self::assertSame('Entity "ent_1" of type "content" was not found.', $notFoundWithType->getMessage());

        $unknownType = UnknownFieldTypeException::forType('custom_type');
        self::assertInstanceOf(EntityException::class, $unknownType);
        self::assertSame('Field type "custom_type" is not registered.', $unknownType->getMessage());

        $conflict = new SchemaConflictException('Conflict');
        self::assertInstanceOf(EntityException::class, $conflict);

        $transition = InvalidWorkflowTransitionException::between(WorkflowState::Archived, WorkflowState::Published);
        self::assertInstanceOf(EntityException::class, $transition);
        self::assertSame(
            'Invalid workflow state transition from "archived" to "published".',
            $transition->getMessage(),
        );
    }
}
