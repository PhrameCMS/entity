<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Event;

use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Model\EntityReferenceUsage;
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

        $unknownTypeWithAvailable = UnknownFieldTypeException::forType(
            'long_text',
            availableTypes: ['text', 'string', 'text'],
        );
        self::assertSame(
            'Field type "long_text" is not registered. Available field types: string, text.',
            $unknownTypeWithAvailable->getMessage(),
        );

        $conflict = new SchemaConflictException('Conflict');
        self::assertInstanceOf(EntityException::class, $conflict);

        $transition = InvalidWorkflowTransitionException::between(WorkflowState::Archived, WorkflowState::Published);
        self::assertInstanceOf(EntityException::class, $transition);
        self::assertSame(
            'Invalid workflow state transition from "archived" to "published".',
            $transition->getMessage(),
        );

        $referencedWithoutSamples = EntityReferencedException::forTarget('ent_term_1', 3);
        self::assertInstanceOf(EntityException::class, $referencedWithoutSamples);
        self::assertSame('ent_term_1', $referencedWithoutSamples->targetId);
        self::assertSame(3, $referencedWithoutSamples->referenceCount);
        self::assertSame([], $referencedWithoutSamples->references);
        self::assertSame(
            'Cannot delete entity "ent_term_1": still referenced by 3 entity(ies).',
            $referencedWithoutSamples->getMessage(),
        );

        $usage = new EntityReferenceUsage(
            sourceId: 'ent_art_1',
            sourceEntityType: 'content',
            sourceBundle: 'article',
            sourceDisplayLabel: 'Release Notes',
            sourceState: WorkflowState::Published,
            fieldName: 'primary_topic',
        );
        $referencedWithSamples = EntityReferencedException::forTarget('ent_term_1', 1, [$usage]);
        self::assertSame([$usage], $referencedWithSamples->references);
        self::assertSame(
            'Cannot delete entity "ent_term_1": still referenced by 1 entity(ies). Referenced by: Release Notes (ent_art_1 via primary_topic).',
            $referencedWithSamples->getMessage(),
        );

        $customMessage = new EntityReferencedException('ent_term_1', 2, [$usage], 'Custom message');
        self::assertSame('Custom message', $customMessage->getMessage());
    }

    public function testExpectedDomainExceptionsImplementClientErrorExceptionInterface(): void
    {
        self::assertFalse(is_subclass_of(EntityException::class, ClientErrorExceptionInterface::class));

        /** @var list<array{EntityException, DomainErrorCategory}> $cases */
        $cases = [
            [EntityNotFoundException::forId('ent_1'), DomainErrorCategory::NotFound],
            [EntityReferencedException::forTarget('ent_1', 2), DomainErrorCategory::Conflict],
            [new SchemaConflictException('Schema conflict'), DomainErrorCategory::Conflict],
            [InvalidWorkflowTransitionException::between(WorkflowState::Archived, WorkflowState::Published), DomainErrorCategory::InvalidState],
            [UnknownFieldTypeException::forType('missing'), DomainErrorCategory::InvalidInput],
        ];

        foreach ($cases as [$exception, $expectedCategory]) {
            self::assertInstanceOf(ClientErrorExceptionInterface::class, $exception);
            self::assertSame($expectedCategory, $exception->errorCategory());
        }
    }
}
