<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Model;

use DateTimeImmutable;
use DateTimeInterface;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Model\EntityRevision;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

final class ModelSerializationAndInvariantsTest extends TestCase
{
    public function testEntityRecordAndEntityPageSerialization(): void
    {
        $createdAt = new DateTimeImmutable('2026-11-23T10:00:00+00:00');
        $updatedAt = new DateTimeImmutable('2026-11-23T11:30:00+00:00');

        $record = new EntityRecord(
            id: 'ent_01',
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_02',
            state: WorkflowState::Published,
            fields: [
                'title' => 'Hello PhrameCMS',
                'tags' => ['cms', 'ai'],
            ],
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: 'usr_1',
            updatedBy: 'agt_1',
        );

        $expectedRecord = [
            'id' => 'ent_01',
            'entity_type' => 'content',
            'bundle' => 'article',
            'revision_id' => 'rev_02',
            'state' => 'published',
            'display_label' => 'Hello PhrameCMS',
            'fields' => [
                'title' => 'Hello PhrameCMS',
                'tags' => ['cms', 'ai'],
            ],
            'created_at' => $createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $updatedAt->format(DateTimeInterface::ATOM),
            'created_by' => 'usr_1',
            'updated_by' => 'agt_1',
        ];

        self::assertInstanceOf(DisplayableInterface::class, $record);
        self::assertSame('Hello PhrameCMS', $record->displayLabel());
        self::assertSame($expectedRecord, $record->toArray());
        self::assertSame($expectedRecord, $record->jsonSerialize());
        self::assertSame(
            json_encode($expectedRecord, JSON_THROW_ON_ERROR),
            json_encode($record, JSON_THROW_ON_ERROR),
        );

        $page = new EntityPage(
            items: [$record],
            total: 10,
            limit: 1,
            offset: 0,
        );

        $expectedPage = [
            'items' => [$expectedRecord],
            'total' => 10,
            'limit' => 1,
            'offset' => 0,
        ];

        self::assertSame($expectedPage, $page->toArray());
        self::assertSame($expectedPage, $page->jsonSerialize());
        self::assertSame(
            json_encode($expectedPage, JSON_THROW_ON_ERROR),
            json_encode($page, JSON_THROW_ON_ERROR),
        );
    }

    public function testEntityRecordDisplayLabelExplicitAndFallbacks(): void
    {
        $now = new DateTimeImmutable('2026-11-23T10:00:00+00:00');

        $explicit = new EntityRecord(
            id: 'ent_1',
            entityType: 'content',
            bundle: 'person',
            revisionId: 'rev_1',
            state: WorkflowState::Draft,
            fields: ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'u1',
            updatedBy: 'u1',
            displayLabel: 'Ada Lovelace',
        );
        self::assertSame('Ada Lovelace', $explicit->displayLabel());
        self::assertSame('Ada Lovelace', $explicit->toArray()['display_label']);

        $emptyExplicit = new EntityRecord(
            id: 'ent_2',
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_1',
            state: WorkflowState::Draft,
            fields: ['name' => 'Fallback Name'],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'u1',
            updatedBy: 'u1',
            displayLabel: '',
        );
        self::assertSame('Fallback Name', $emptyExplicit->displayLabel());

        $whitespaceExplicit = new EntityRecord(
            id: 'ent_3',
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_1',
            state: WorkflowState::Draft,
            fields: [],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'u1',
            updatedBy: 'u1',
            displayLabel: '   ',
        );
        self::assertSame('ent_3', $whitespaceExplicit->displayLabel());
    }

    public function testEntityRecordRejectsInvalidEntityTypeAndBundle(): void
    {
        $now = new DateTimeImmutable('2026-11-23T10:00:00+00:00');

        try {
            new EntityRecord('ent_1', 'Invalid', 'article', 'rev_1', WorkflowState::Draft, [], $now, $now, 'u1', 'u1');
            self::fail('Expected EntityException for invalid entityType.');
        } catch (EntityException $e) {
            self::assertStringContainsString('entity type', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('bundle');
        new EntityRecord('ent_1', 'content', 'Bad-Bundle', 'rev_1', WorkflowState::Draft, [], $now, $now, 'u1', 'u1');
    }

    public function testEntityRevisionSerializationAndValidation(): void
    {
        $createdAt = new DateTimeImmutable('2026-11-23T12:00:00+00:00');

        $revision = new EntityRevision(
            revisionId: 'rev_01',
            entityId: 'ent_01',
            entityType: 'content',
            bundle: 'article',
            state: WorkflowState::InReview,
            fields: ['title' => 'Draft v1'],
            logMessage: 'Submitted for review',
            actorId: 'agt_1',
            actorType: ActorType::Agent,
            createdAt: $createdAt,
        );

        $expected = [
            'revision_id' => 'rev_01',
            'entity_id' => 'ent_01',
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'in_review',
            'fields' => ['title' => 'Draft v1'],
            'log_message' => 'Submitted for review',
            'actor_id' => 'agt_1',
            'actor_type' => 'agent',
            'created_at' => $createdAt->format(DateTimeInterface::ATOM),
        ];

        self::assertSame($expected, $revision->toArray());
        self::assertSame($expected, $revision->jsonSerialize());

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('bundle');
        new EntityRevision(
            'rev_01',
            'ent_01',
            'content',
            'InvalidBundle',
            WorkflowState::Draft,
            [],
            '',
            'usr_1',
            ActorType::Human,
            $createdAt,
        );
    }

    public function testEntityRevisionRejectsInvalidEntityType(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('entity type');
        new EntityRevision(
            'rev_01',
            'ent_01',
            'InvalidType',
            'article',
            WorkflowState::Draft,
            [],
            '',
            'usr_1',
            ActorType::Human,
            new DateTimeImmutable('2026-11-23T12:00:00+00:00'),
        );
    }

    public function testEntityQuerySerializationAndInvariants(): void
    {
        $defaults = new EntityQuery(entityType: 'content', bundle: 'article');
        self::assertSame([
            'entity_type' => 'content',
            'bundle' => 'article',
            'filters' => [],
            'any_of' => [],
            'sort' => [],
            'limit' => 50,
            'offset' => 0,
            'state' => null,
        ], $defaults->toArray());

        $anyOf = [
            ['common_name' => ['contains' => 'oak']],
            ['scientific_name' => ['contains' => 'oak']],
        ];
        $query = new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['title' => 'Hello'],
            sort: [['field' => 'created_at', 'direction' => 'desc']],
            limit: 1,
            offset: 40,
            state: WorkflowState::Published,
            anyOf: $anyOf,
        );

        $expected = [
            'entity_type' => 'content',
            'bundle' => 'article',
            'filters' => ['title' => 'Hello'],
            'any_of' => $anyOf,
            'sort' => [['field' => 'created_at', 'direction' => 'desc']],
            'limit' => 1,
            'offset' => 40,
            'state' => 'published',
        ];
        self::assertSame($expected, $query->toArray());
        self::assertSame($expected, $query->jsonSerialize());
    }

    public function testEntityQueryRejectsInvalidLimitOffsetAndSort(): void
    {
        try {
            new EntityQuery('content', 'article', limit: 0);
            self::fail('Expected EntityException for limit 0.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Query limit', $e->getMessage());
        }

        try {
            new EntityQuery('content', 'article', offset: -1);
            self::fail('Expected EntityException for negative offset.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Query offset', $e->getMessage());
        }

        try {
            new EntityQuery('Bad', 'article');
            self::fail('Expected EntityException for invalid entityType.');
        } catch (EntityException $e) {
            self::assertStringContainsString('entity type', $e->getMessage());
        }

        try {
            new EntityQuery('content', 'Bad');
            self::fail('Expected EntityException for invalid bundle.');
        } catch (EntityException $e) {
            self::assertStringContainsString('bundle', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Sort clause at index 0');
        new EntityQuery('content', 'article', sort: [['field' => '   ', 'direction' => 'asc']]);
    }

    public function testEntityQueryValidatesAnyOfBoundsAndStructure(): void
    {
        self::assertSame(10, EntityQuery::MAX_ANY_OF_BRANCHES);

        // Exactly 10 non-empty branches succeeds.
        $maxBranches = [];
        for ($i = 0; $i < EntityQuery::MAX_ANY_OF_BRANCHES; ++$i) {
            $maxBranches[] = ['title' => 'Item ' . $i];
        }
        $maxQuery = new EntityQuery('content', 'article', anyOf: $maxBranches);
        self::assertCount(10, $maxQuery->anyOf);

        // 11 branches throws EntityException.
        $tooMany = [...$maxBranches, ['title' => 'Item 10']];
        try {
            new EntityQuery('content', 'article', anyOf: $tooMany);
            self::fail('Expected EntityException for 11 anyOf branches.');
        } catch (EntityException $e) {
            self::assertStringContainsString('10', $e->getMessage());
            self::assertStringContainsString('11', $e->getMessage());
        }

        // Empty branch throws EntityException.
        try {
            new EntityQuery('content', 'article', anyOf: [['title' => 'A'], []]);
            self::fail('Expected EntityException for empty anyOf branch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('index 1', $e->getMessage());
            self::assertStringContainsString('non-empty filter map', $e->getMessage());
        }

        // List-shaped branch throws EntityException.
        try {
            /** @phpstan-ignore argument.type */
            new EntityQuery('content', 'article', anyOf: [['not-a-map']]);
            self::fail('Expected EntityException for list-shaped anyOf branch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('index 0', $e->getMessage());
            self::assertStringContainsString('non-empty filter map', $e->getMessage());
        }

        // Nested anyOf inside a branch is rejected.
        try {
            new EntityQuery('content', 'article', anyOf: [['anyOf' => [['title' => 'A']]]]);
            self::fail('Expected EntityException for nested anyOf.');
        } catch (EntityException $e) {
            self::assertStringContainsString('index 0', $e->getMessage());
            self::assertStringContainsString('nested "anyOf"', $e->getMessage());
        }

        // Nested any_of inside a branch is rejected.
        try {
            new EntityQuery('content', 'article', anyOf: [['title' => 'A'], ['any_of' => [['title' => 'B']]]]);
            self::fail('Expected EntityException for nested any_of.');
        } catch (EntityException $e) {
            self::assertStringContainsString('index 1', $e->getMessage());
            self::assertStringContainsString('nested "any_of"', $e->getMessage());
        }
    }

    public function testEntityPageBoundaryAndInvalidInvariants(): void
    {
        $zeroPage = new EntityPage(items: [], total: 0, limit: 1, offset: 0);
        self::assertSame([
            'items' => [],
            'total' => 0,
            'limit' => 1,
            'offset' => 0,
        ], $zeroPage->toArray());

        try {
            new EntityPage(items: [], total: -1, limit: 10, offset: 0);
            self::fail('Expected EntityException for negative total.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Total entity count', $e->getMessage());
        }

        try {
            new EntityPage(items: [], total: 0, limit: 0, offset: 0);
            self::fail('Expected EntityException for limit 0.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Page limit', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Page offset');
        new EntityPage(items: [], total: 0, limit: 10, offset: -1);
    }

    public function testEntityReferenceUsageSerializationAndInvariants(): void
    {
        $usage = new EntityReferenceUsage(
            sourceId: 'ent_article_1',
            sourceEntityType: 'content',
            sourceBundle: 'article',
            sourceDisplayLabel: 'Welcome Post',
            sourceState: WorkflowState::Published,
            fieldName: 'author_ref',
        );

        $expected = [
            'source_id' => 'ent_article_1',
            'source_entity_type' => 'content',
            'source_bundle' => 'article',
            'source_display_label' => 'Welcome Post',
            'source_state' => 'published',
            'field_name' => 'author_ref',
        ];

        self::assertSame($expected, $usage->toArray());
        self::assertSame($expected, $usage->jsonSerialize());
        self::assertSame(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($usage, JSON_THROW_ON_ERROR),
        );

        try {
            new EntityReferenceUsage('   ', 'content', 'article', 'Label', WorkflowState::Draft, 'author_ref');
            self::fail('Expected EntityException for blank sourceId.');
        } catch (EntityException $e) {
            self::assertStringContainsString('Source entity ID', $e->getMessage());
        }

        try {
            new EntityReferenceUsage('ent_1', 'BadType', 'article', 'Label', WorkflowState::Draft, 'author_ref');
            self::fail('Expected EntityException for invalid sourceEntityType.');
        } catch (EntityException $e) {
            self::assertStringContainsString('entity type', $e->getMessage());
        }

        try {
            new EntityReferenceUsage('ent_1', 'content', 'BadBundle', 'Label', WorkflowState::Draft, 'author_ref');
            self::fail('Expected EntityException for invalid sourceBundle.');
        } catch (EntityException $e) {
            self::assertStringContainsString('bundle', $e->getMessage());
        }

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('field name');
        new EntityReferenceUsage('ent_1', 'content', 'article', 'Label', WorkflowState::Draft, 'BadField');
    }
}
