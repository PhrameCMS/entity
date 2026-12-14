<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Logging;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Operation\SchemaApplyOperation;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\DatabaseEntitySecondaryIndexSynchronizer;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Throwable;

final class EntityLoggingInstrumentationTest extends TestCase
{
    public function testNormalCrudAndReferenceIndexOperationsEmitZeroLogs(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $tag = $repository->create('taxonomy', 'tag', ['name' => 'PHP'], 'editor', ActorType::Human, id: 'tag_1');
        $article = $repository->create(
            'content',
            'article',
            ['title' => 'Hello', 'slug' => 'hello', 'tag_ref' => $tag->id],
            'editor',
            ActorType::Human,
            id: 'art_1',
        );

        self::assertNotNull($repository->findById($article->id));
        self::assertSame(1, $repository->list(new EntityQuery('content', 'article'))->total);
        self::assertCount(1, $repository->revisions($article->id));
        self::assertSame(1, $repository->countReferencing($tag->id));
        self::assertCount(1, $repository->findReferencing($tag->id));
        self::assertSame(1, $repository->rebuild());

        $repository->update($article->id, ['title' => 'Updated'], 'editor', ActorType::Human);
        $repository->transition($article->id, WorkflowState::InReview, 'editor', ActorType::Human);
        $repository->delete($article->id);

        self::assertSame([], $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL));
    }

    public function testExpectedDomainAndValidationErrorsDoNotLogAtError(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $article = $repository->create(
            'content',
            'article',
            ['title' => 'Existing', 'slug' => 'unique-slug'],
            'editor',
            ActorType::Human,
            id: 'art_existing',
        );

        // EntityNotFoundException
        try {
            $repository->delete('missing_id');
            self::fail('Expected EntityNotFoundException.');
        } catch (EntityNotFoundException) {
        }

        // InvalidWorkflowTransitionException (Draft -> Draft is invalid)
        try {
            $repository->transition($article->id, WorkflowState::Draft, 'editor', ActorType::Human);
            self::fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException) {
        }

        // EntityException from schema validation (missing required title)
        try {
            $repository->create('content', 'article', [], 'editor', ActorType::Human);
            self::fail('Expected EntityException for invalid fields.');
        } catch (EntityException) {
        }

        // ValidationException from pre-check duplicate unique value
        try {
            $repository->create(
                'content',
                'article',
                ['title' => 'Duplicate pre-check', 'slug' => 'unique-slug'],
                'editor',
                ActorType::Human,
            );
            self::fail('Expected ValidationException for duplicate unique value.');
        } catch (ValidationException) {
        }

        // ValidationException from duplicate unique value race inside transaction
        $connection->failOnTableMethod(
            EntitySchemaInstaller::UNIQUE_VALUES_TABLE,
            'insert',
            new UniqueConstraintViolationException('Duplicate unique value'),
        );
        try {
            $repository->create(
                'content',
                'article',
                ['title' => 'Second', 'slug' => 'fresh-slug'],
                'editor',
                ActorType::Human,
            );
            self::fail('Expected ValidationException for unique constraint race.');
        } catch (ValidationException) {
        }

        self::assertSame([], $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL));
    }

    public function testCreateStorageErrorLogsErrorWithoutFieldPayloadsAndRethrows(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);
        $repository->ensureSchema();

        $storageFailure = new QueryException('Simulated disk I/O error on insert.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'insert', $storageFailure);

        $secretPayload = 'SENSITIVE_PAYLOAD_VALUE_DO_NOT_LOG_987654';

        try {
            $repository->create(
                'content',
                'article',
                ['title' => $secretPayload, 'slug' => 'secret-slug'],
                'editor',
                ActorType::Human,
                id: 'art_fail_create',
            );
            self::fail('Expected EntityException.');
        } catch (EntityException $e) {
            self::assertSame($storageFailure, $e->getPrevious());
            self::assertSame('Simulated disk I/O error on insert.', $e->getMessage());
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(1, $records);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('Entity persistence error during create.', $records[0]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle', 'entity_id'], array_keys($records[0]['context']));
        self::assertSame($storageFailure, $records[0]['context']['exception']);
        self::assertSame('content', $records[0]['context']['entity_type']);
        self::assertSame('article', $records[0]['context']['bundle']);
        self::assertSame('art_fail_create', $records[0]['context']['entity_id']);

        $serializedContext = json_encode($records[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretPayload, $serializedContext);
        self::assertStringNotContainsString('secret-slug', $serializedContext);
    }

    public function testCreateDirectEntityExceptionLogsOriginalExceptionWithoutPrevious(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);
        $repository->ensureSchema();

        $directFailure = new EntityException('Direct entity storage invariant failure.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'insert', $directFailure);

        try {
            $repository->create(
                'content',
                'article',
                ['title' => 'Direct failure'],
                'editor',
                ActorType::Human,
                id: 'art_direct_err',
            );
            self::fail('Expected EntityException.');
        } catch (EntityException $e) {
            self::assertSame($directFailure, $e);
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(1, $records);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('Entity persistence error during create.', $records[0]['message']);
        self::assertSame($directFailure, $records[0]['context']['exception']);
        self::assertSame('content', $records[0]['context']['entity_type']);
        self::assertSame('article', $records[0]['context']['bundle']);
        self::assertSame('art_direct_err', $records[0]['context']['entity_id']);
    }

    public function testUpdateAndTransitionStorageErrorsLogErrorWithoutPayloadLeakAndRethrow(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $article = $repository->create(
            'content',
            'article',
            ['title' => 'Initial title'],
            'editor',
            ActorType::Human,
            id: 'art_upd',
        );

        // Update failure
        $updateFailure = new QueryException('Simulated update failure.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'update', $updateFailure);
        $secretUpdate = 'PRIVATE_UPDATE_SECRET_42';

        try {
            $repository->update($article->id, ['title' => $secretUpdate], 'editor', ActorType::Human);
            self::fail('Expected EntityException on update.');
        } catch (EntityException $e) {
            self::assertSame($updateFailure, $e->getPrevious());
        }

        // Transition failure
        $transitionFailure = new QueryException('Simulated revision insert failure.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REVISIONS_TABLE, 'insert', $transitionFailure);

        try {
            $repository->transition($article->id, WorkflowState::InReview, 'editor', ActorType::Human);
            self::fail('Expected EntityException on transition.');
        } catch (EntityException $e) {
            self::assertSame($transitionFailure, $e->getPrevious());
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(2, $records);

        self::assertSame('error', $records[0]['level']);
        self::assertSame('Entity persistence error during update.', $records[0]['message']);
        self::assertSame($updateFailure, $records[0]['context']['exception']);
        self::assertSame('content', $records[0]['context']['entity_type']);
        self::assertSame('article', $records[0]['context']['bundle']);
        self::assertSame('art_upd', $records[0]['context']['entity_id']);
        self::assertStringNotContainsString($secretUpdate, json_encode($records[0], JSON_THROW_ON_ERROR));

        self::assertSame('error', $records[1]['level']);
        self::assertSame('Entity persistence error during transition.', $records[1]['message']);
        self::assertSame($transitionFailure, $records[1]['context']['exception']);
        self::assertSame('content', $records[1]['context']['entity_type']);
        self::assertSame('article', $records[1]['context']['bundle']);
        self::assertSame('art_upd', $records[1]['context']['entity_id']);
    }

    public function testDeleteStorageAndReferenceCleanupErrorsLogErrorAndRethrow(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $article = $repository->create(
            'content',
            'article',
            ['title' => 'To delete'],
            'editor',
            ActorType::Human,
            id: 'art_del',
        );

        $refDeleteFailure = new QueryException('Reference table delete failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'delete', $refDeleteFailure);

        try {
            $repository->delete($article->id);
            self::fail('Expected EntityException on reference cleanup during delete.');
        } catch (EntityException $e) {
            self::assertSame($refDeleteFailure, $e->getPrevious());
        }

        $entityDeleteFailure = new QueryException('Entities table delete failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'delete', $entityDeleteFailure);

        try {
            $repository->delete($article->id);
            self::fail('Expected EntityException on entity row delete.');
        } catch (EntityException $e) {
            self::assertSame($entityDeleteFailure, $e->getPrevious());
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(2, $records);

        self::assertSame('error', $records[0]['level']);
        self::assertSame('Entity persistence error during delete.', $records[0]['message']);
        self::assertSame($refDeleteFailure, $records[0]['context']['exception']);
        self::assertSame('content', $records[0]['context']['entity_type']);
        self::assertSame('article', $records[0]['context']['bundle']);
        self::assertSame('art_del', $records[0]['context']['entity_id']);

        self::assertSame('error', $records[1]['level']);
        self::assertSame('Entity persistence error during delete.', $records[1]['message']);
        self::assertSame($entityDeleteFailure, $records[1]['context']['exception']);
        self::assertSame('content', $records[1]['context']['entity_type']);
        self::assertSame('article', $records[1]['context']['bundle']);
        self::assertSame('art_del', $records[1]['context']['entity_id']);
    }

    public function testReadListRevisionsAndUniqueLookupStorageErrorsLogErrorAndRethrow(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $article = $repository->create(
            'content',
            'article',
            ['title' => 'Readable', 'slug' => 'readable'],
            'editor',
            ActorType::Human,
            id: 'art_read',
        );

        // 1. fetchEntityRow (load)
        $loadFailure = new QueryException('Entity row select failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'first', $loadFailure);
        try {
            $repository->findById($article->id);
            self::fail('Expected EntityException on findById.');
        } catch (EntityException $e) {
            self::assertSame($loadFailure, $e->getPrevious());
        }

        // 2. list (fallback query builder path)
        $listFailure = new QueryException('Entity list query failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'get', $listFailure);
        try {
            $repository->list(new EntityQuery('content', 'article'));
            self::fail('Expected EntityException on list.');
        } catch (EntityException $e) {
            self::assertSame($listFailure, $e->getPrevious());
        }

        // 3. list (indexed SQL path)
        $indexedListFailure = new QueryException('Indexed SQL count query failed.');
        $connection->overrideDriverName('sqlite');
        $connection->failOnRawSelect($indexedListFailure);
        try {
            $repository->list(new EntityQuery('content', 'article'));
            self::fail('Expected EntityException on indexed SQL list.');
        } catch (EntityException $e) {
            self::assertSame($indexedListFailure, $e->getPrevious());
        }
        $connection->overrideDriverName(null);

        // 4. revisions
        $revisionsFailure = new QueryException('Revisions select failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REVISIONS_TABLE, 'get', $revisionsFailure);
        try {
            $repository->revisions($article->id);
            self::fail('Expected EntityException on revisions.');
        } catch (EntityException $e) {
            self::assertSame($revisionsFailure, $e->getPrevious());
        }

        // 5. unique constraint lookup
        $uniqueLookupFailure = new QueryException('Unique index lookup failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::UNIQUE_VALUES_TABLE, 'first', $uniqueLookupFailure);
        try {
            $repository->findEntityIdByUniqueValue('content', 'article', 'slug', 'readable');
            self::fail('Expected EntityException on unique lookup.');
        } catch (EntityException $e) {
            self::assertSame($uniqueLookupFailure, $e->getPrevious());
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(5, $records);

        self::assertSame('Entity persistence error during load.', $records[0]['message']);
        self::assertSame(['exception', 'entity_id'], array_keys($records[0]['context']));
        self::assertSame($loadFailure, $records[0]['context']['exception']);
        self::assertSame('art_read', $records[0]['context']['entity_id']);

        self::assertSame('Entity persistence error during list.', $records[1]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle'], array_keys($records[1]['context']));
        self::assertSame($listFailure, $records[1]['context']['exception']);
        self::assertSame('content', $records[1]['context']['entity_type']);
        self::assertSame('article', $records[1]['context']['bundle']);

        self::assertSame('Entity persistence error during list.', $records[2]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle'], array_keys($records[2]['context']));
        self::assertSame($indexedListFailure, $records[2]['context']['exception']);
        self::assertSame('content', $records[2]['context']['entity_type']);
        self::assertSame('article', $records[2]['context']['bundle']);

        self::assertSame('Entity persistence error during revisions.', $records[3]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle', 'entity_id'], array_keys($records[3]['context']));
        self::assertSame($revisionsFailure, $records[3]['context']['exception']);
        self::assertSame('content', $records[3]['context']['entity_type']);
        self::assertSame('article', $records[3]['context']['bundle']);
        self::assertSame('art_read', $records[3]['context']['entity_id']);

        self::assertSame('Entity persistence error during unique constraint lookup.', $records[4]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle'], array_keys($records[4]['context']));
        self::assertSame($uniqueLookupFailure, $records[4]['context']['exception']);
        self::assertSame('content', $records[4]['context']['entity_type']);
        self::assertSame('article', $records[4]['context']['bundle']);
    }

    public function testReferenceIndexOrchestrationErrorsLogErrorAndRethrow(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InterceptingConnection(new InMemoryConnection());
        $schema = $this->createArticleSchemaRegistry();
        $repository = $this->createRepository($connection, $schema, $loggerFactory);

        $tag = $repository->create('taxonomy', 'tag', ['name' => 'News'], 'editor', ActorType::Human, id: 'tag_ref_1');
        $repository->create(
            'content',
            'article',
            ['title' => 'Linked Article', 'tag_ref' => $tag->id],
            'editor',
            ActorType::Human,
            id: 'art_ref_1',
        );

        // 1. findReferencing failure on references table
        $refQueryFailure = new QueryException('References lookup failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'get', $refQueryFailure);
        try {
            $repository->findReferencing($tag->id);
            self::fail('Expected EntityException on findReferencing (references table).');
        } catch (EntityException $e) {
            self::assertSame($refQueryFailure, $e->getPrevious());
        }

        // 2. findReferencing failure on entities chunk lookup
        $sourceLookupFailure = new QueryException('Referencing source entity lookup failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'get', $sourceLookupFailure);
        try {
            $repository->findReferencing($tag->id);
            self::fail('Expected EntityException on findReferencing (entities table).');
        } catch (EntityException $e) {
            self::assertSame($sourceLookupFailure, $e->getPrevious());
        }

        // 3. countReferencing failure
        $countFailure = new QueryException('References count failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'count', $countFailure);
        try {
            $repository->countReferencing($tag->id);
            self::fail('Expected EntityException on countReferencing.');
        } catch (EntityException $e) {
            self::assertSame($countFailure, $e->getPrevious());
        }

        // 4. rebuild failure before row iteration (no entity context available yet)
        $rebuildDeleteFailure = new QueryException('Reference index clear failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'delete', $rebuildDeleteFailure);
        try {
            $repository->rebuild();
            self::fail('Expected EntityException on rebuild delete.');
        } catch (EntityException $e) {
            self::assertSame($rebuildDeleteFailure, $e->getPrevious());
        }

        // 5. rebuild failure while indexing a specific entity row (includes entity_type, bundle, entity_id)
        $rebuildInsertFailure = new QueryException('Reference index insert failed.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'insert', $rebuildInsertFailure);
        try {
            $repository->rebuild();
            self::fail('Expected EntityException on rebuild insert.');
        } catch (EntityException $e) {
            self::assertSame($rebuildInsertFailure, $e->getPrevious());
        }

        // 6. rebuild direct EntityException without previous exception
        $rebuildDirectFailure = new EntityException('Corrupted reference row.');
        $connection->failOnTableMethod(EntitySchemaInstaller::REFERENCES_TABLE, 'insert', $rebuildDirectFailure);
        try {
            $repository->rebuild();
            self::fail('Expected direct EntityException on rebuild insert.');
        } catch (EntityException $e) {
            self::assertSame($rebuildDirectFailure, $e);
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(6, $records);

        self::assertSame('Entity persistence error during reference index lookup.', $records[0]['message']);
        self::assertSame(['exception', 'entity_id'], array_keys($records[0]['context']));
        self::assertSame($refQueryFailure, $records[0]['context']['exception']);
        self::assertSame('tag_ref_1', $records[0]['context']['entity_id']);

        self::assertSame('Entity persistence error during reference index lookup.', $records[1]['message']);
        self::assertSame(['exception', 'entity_id'], array_keys($records[1]['context']));
        self::assertSame($sourceLookupFailure, $records[1]['context']['exception']);
        self::assertSame('tag_ref_1', $records[1]['context']['entity_id']);

        self::assertSame('Entity persistence error during reference index count.', $records[2]['message']);
        self::assertSame(['exception', 'entity_id'], array_keys($records[2]['context']));
        self::assertSame($countFailure, $records[2]['context']['exception']);
        self::assertSame('tag_ref_1', $records[2]['context']['entity_id']);

        self::assertSame('Entity persistence error during reference index rebuild.', $records[3]['message']);
        self::assertSame(['exception'], array_keys($records[3]['context']));
        self::assertSame($rebuildDeleteFailure, $records[3]['context']['exception']);

        self::assertSame('Entity persistence error during reference index rebuild.', $records[4]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle', 'entity_id'], array_keys($records[4]['context']));
        self::assertSame($rebuildInsertFailure, $records[4]['context']['exception']);
        self::assertSame('content', $records[4]['context']['entity_type']);
        self::assertSame('article', $records[4]['context']['bundle']);
        self::assertSame('art_ref_1', $records[4]['context']['entity_id']);

        self::assertSame('Entity persistence error during reference index rebuild.', $records[5]['message']);
        self::assertSame(['exception', 'entity_type', 'bundle', 'entity_id'], array_keys($records[5]['context']));
        self::assertSame($rebuildDirectFailure, $records[5]['context']['exception']);
        self::assertSame('content', $records[5]['context']['entity_type']);
        self::assertSame('article', $records[5]['context']['bundle']);
        self::assertSame('art_ref_1', $records[5]['context']['entity_id']);
    }

    public function testSchemaApplyLogsSchemaConflictAtNoticeAndBackfillFailuresAtError(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $configManager = new ConfigManager(
            storage: new InMemoryConfigStorage(),
            snapshotStore: new InMemorySnapshotStore(),
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
        );
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $schemaRegistry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);
        $connection = new InMemoryConnection();
        $synchronizer = new DatabaseEntitySecondaryIndexSynchronizer($connection, $schemaRegistry, $fieldTypes);
        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $schemaRegistry,
            fieldTypeRegistry: $fieldTypes,
            clock: new SystemClock(new DateTimeZone('UTC')),
        );
        $operation = new SchemaApplyOperation($schemaRegistry, $synchronizer, $loggerFactory);
        $actor = $this->actor('architect', ['schema.modify']);

        // 1. Duplicate entity type in batch (entity_types only)
        try {
            $operation->execute([
                'entity_types' => [
                    ['id' => 'content', 'label' => 'Content'],
                    ['id' => 'content', 'label' => 'Duplicate Content'],
                ],
            ], new ExecutionContext($actor, 'c-1'));
            self::fail('Expected SchemaConflictException for duplicate entity type.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Duplicate entity type "content"', $e->getMessage());
        }

        // 2. Missing parent entity type via bundles only (dryRun: true)
        try {
            $operation->execute([
                'bundles' => [
                    ['entity_type' => 'missing_et', 'id' => 'article', 'label' => 'Article'],
                ],
            ], new ExecutionContext($actor, 'c-2', dryRun: true));
            self::fail('Expected SchemaConflictException for missing entity type.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('parent entity type "missing_et" does not exist', $e->getMessage());
        }

        // 3. Multi-entity-type batch conflict
        try {
            $operation->execute([
                'entity_types' => [
                    ['id' => 'content', 'label' => 'Content'],
                    ['id' => 'taxonomy', 'label' => 'Taxonomy'],
                ],
                'bundles' => [
                    ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'],
                    ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Duplicate Tag'],
                ],
            ], new ExecutionContext($actor, 'c-3'));
            self::fail('Expected SchemaConflictException for duplicate bundle in multi-type batch.');
        } catch (SchemaConflictException) {
        }

        // Setup valid content.article with non-unique slug first (should NOT log anything)
        $operation->execute([
            'entity_types' => [['id' => 'content', 'label' => 'Content']],
            'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
            'fields' => [
                [
                    'entity_type' => 'content',
                    'name' => 'slug',
                    'type' => 'slug',
                    'instances' => [
                        ['bundle' => 'article', 'label' => 'Slug'],
                    ],
                ],
            ],
        ], new ExecutionContext($actor, 'setup-ok'));

        // 4. Field storage type change conflict via fields only
        try {
            $operation->execute([
                'fields' => [
                    ['entity_type' => 'content', 'name' => 'slug', 'type' => 'integer'],
                ],
            ], new ExecutionContext($actor, 'c-4'));
            self::fail('Expected SchemaConflictException for attached field type change.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Cannot change field storage "content.slug" type', $e->getMessage());
        }

        // 5a. Unique constraint on ineligible field type rejected during dryValidation (uniqueEnabled !== [], live request)
        try {
            $operation->execute([
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'body',
                        'type' => 'text',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Body', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ], new ExecutionContext($actor, 'c-5a', dryRun: false));
            self::fail('Expected SchemaConflictException for ineligible unique field type.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('not eligible for unique constraints', $e->getMessage());
        }

        // 5b. Unique constraint enablement rejected by pre-existing duplicate entities (assertNoUniqueDuplicates)
        $repository->create('content', 'article', ['slug' => 'dup-slug'], 'editor', ActorType::Human, id: 'art_1');
        $repository->create('content', 'article', ['slug' => 'dup-slug'], 'editor', ActorType::Human, id: 'art_2');

        try {
            $operation->execute([
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ], new ExecutionContext($actor, 'c-5', dryRun: true));
            self::fail('Expected SchemaConflictException for duplicate unique values.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Cannot enable unique constraint on "content.article.slug"', $e->getMessage());
        }

        // 6. Concurrent SchemaConflictException during backfillUniqueFieldInstance
        $backfillConflict = new SchemaConflictException(
            'Cannot enable unique constraint on "content.article.slug": duplicate value detected while indexing entity "art_2".',
        );
        $conflictBackfillOperation = new SchemaApplyOperation(
            schemaRegistry: $schemaRegistry,
            indexSynchronizer: new StubSecondaryIndexSynchronizer(backfillThrowable: $backfillConflict),
            loggerFactory: $loggerFactory,
        );

        try {
            $conflictBackfillOperation->execute([
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ], new ExecutionContext($actor, 'c-6'));
            self::fail('Expected SchemaConflictException during backfill.');
        } catch (SchemaConflictException $e) {
            self::assertSame($backfillConflict, $e);
        }

        // 7. Unexpected non-conflict Throwable during backfillUniqueFieldInstance logs at error
        $backfillStorageFailure = new RuntimeException('Unique index storage write failed.');
        $errorBackfillOperation = new SchemaApplyOperation(
            schemaRegistry: $schemaRegistry,
            indexSynchronizer: new StubSecondaryIndexSynchronizer(backfillThrowable: $backfillStorageFailure),
            loggerFactory: $loggerFactory,
        );

        try {
            $errorBackfillOperation->execute([
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'slug',
                        'type' => 'slug',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Slug', 'constraints' => ['unique' => true]],
                        ],
                    ],
                ],
            ], new ExecutionContext($actor, 'c-7'));
            self::fail('Expected RuntimeException during backfill.');
        } catch (RuntimeException $e) {
            self::assertSame($backfillStorageFailure, $e);
        }

        $records = $loggerFactory->recordsFor(SchemaApplyOperation::LOG_CHANNEL);
        self::assertCount(8, $records);

        // Record 0: duplicate entity type
        self::assertSame('notice', $records[0]['level']);
        self::assertSame('Schema apply rejected due to schema conflict.', $records[0]['message']);
        self::assertSame([
            'entity_type' => 'content',
            'conflict' => 'Duplicate entity type "content" in schema.apply batch.',
            'dry_run' => false,
        ], $records[0]['context']);

        // Record 1: missing parent entity type (bundles only, dry_run = true)
        self::assertSame('notice', $records[1]['level']);
        self::assertSame('Schema apply rejected due to schema conflict.', $records[1]['message']);
        self::assertSame([
            'entity_type' => 'missing_et',
            'conflict' => 'Cannot save bundle "missing_et.article": parent entity type "missing_et" does not exist.',
            'dry_run' => true,
        ], $records[1]['context']);

        // Record 2: multi-entity-type batch conflict
        self::assertSame('notice', $records[2]['level']);
        self::assertSame('content, taxonomy', $records[2]['context']['entity_type']);
        self::assertSame('Duplicate bundle "taxonomy.tag" in schema.apply batch.', $records[2]['context']['conflict']);
        self::assertFalse($records[2]['context']['dry_run']);

        // Record 3: attached field storage type change (fields only)
        self::assertSame('notice', $records[3]['level']);
        self::assertSame('content', $records[3]['context']['entity_type']);
        self::assertSame(
            'Cannot change field storage "content.slug" type from "slug" to "integer" while attached to bundles (article).',
            $records[3]['context']['conflict'],
        );
        self::assertFalse($records[3]['context']['dry_run']);

        // Record 4: ineligible unique field type rejected during dryValidation on live request
        self::assertSame('notice', $records[4]['level']);
        self::assertSame('content', $records[4]['context']['entity_type']);
        self::assertIsString($records[4]['context']['conflict']);
        self::assertStringContainsString('not eligible for unique constraints', $records[4]['context']['conflict']);
        self::assertFalse($records[4]['context']['dry_run']);

        // Record 5: duplicate unique values during assertNoUniqueDuplicates
        self::assertSame('notice', $records[5]['level']);
        self::assertSame('content', $records[5]['context']['entity_type']);
        self::assertSame(
            'Cannot enable unique constraint on "content.article.slug": duplicate value exists across entities "art_1" and "art_2".',
            $records[5]['context']['conflict'],
        );
        self::assertTrue($records[5]['context']['dry_run']);

        // Record 6: SchemaConflictException during backfillUniqueFieldInstance
        self::assertSame('notice', $records[6]['level']);
        self::assertSame('content', $records[6]['context']['entity_type']);
        self::assertSame($backfillConflict->getMessage(), $records[6]['context']['conflict']);
        self::assertFalse($records[6]['context']['dry_run']);

        // Record 7: unexpected RuntimeException during backfillUniqueFieldInstance
        self::assertSame('error', $records[7]['level']);
        self::assertSame('Schema apply failed during unique-index backfill.', $records[7]['message']);
        self::assertSame([
            'exception' => $backfillStorageFailure,
            'entity_type' => 'content',
            'bundle' => 'article',
        ], $records[7]['context']);
    }

    public function testEntityModuleWiresLoggerFactoryAndSupportsNullLoggerBackwardsCompatibility(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $failingConnection = new InterceptingConnection(new InMemoryConnection());

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
            new TestLoggingOverrideModule($loggerFactory, $failingConnection),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $actor = $this->actor('admin', ['*']);

        // Trigger SchemaConflictException through OperationBus -> wired SchemaApplyOperation logs to 'entity' channel
        try {
            $bus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: [
                    'bundles' => [
                        ['entity_type' => 'ghost', 'id' => 'post', 'label' => 'Post'],
                    ],
                ],
                context: new ExecutionContext($actor, 'wired-conflict'),
            ));
            self::fail('Expected SchemaConflictException via OperationBus.');
        } catch (SchemaConflictException) {
        }

        // Trigger persistence failure through container-wired DatabaseEntityRepository
        $repository = $kernel->container()->get(EntityRepositoryInterface::class);
        self::assertInstanceOf(DatabaseEntityRepository::class, $repository);
        $loadFailure = new QueryException('Container-wired load failure.');
        $failingConnection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'first', $loadFailure);

        try {
            $repository->findById('ent_wired_1');
            self::fail('Expected EntityException via container-wired repository.');
        } catch (EntityException $e) {
            self::assertSame($loadFailure, $e->getPrevious());
        }

        $records = $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL);
        self::assertCount(2, $records);
        self::assertSame('notice', $records[0]['level']);
        self::assertSame('ghost', $records[0]['context']['entity_type']);
        self::assertSame('error', $records[1]['level']);
        self::assertSame($loadFailure, $records[1]['context']['exception']);
        self::assertSame('ent_wired_1', $records[1]['context']['entity_id']);

        // Backwards compatibility: bare ContainerBuilder without LoggerChannelFactoryInterface registered
        $builder = new ContainerBuilder();
        $builder->singleton(ClockInterface::class, static fn(): ClockInterface => new SystemClock(
            new DateTimeZone('UTC'),
        ));
        $builder->singleton(SchemaValidatorInterface::class, JsonSchemaValidator::class);
        (new DatabaseModule('memory'))->register($builder);
        (new ConfigModule())->register($builder);
        (new EntityModule())->register($builder);
        $bareContainer = $builder->build();

        self::assertFalse($bareContainer->has(LoggerChannelFactoryInterface::class));
        $bareRepository = $bareContainer->get(DatabaseEntityRepository::class);
        $bareSchemaApply = $bareContainer->get(SchemaApplyOperation::class);
        self::assertInstanceOf(DatabaseEntityRepository::class, $bareRepository);
        self::assertInstanceOf(SchemaApplyOperation::class, $bareSchemaApply);

        // Null-logger direct construction still rethrows cleanly without errors
        $nullConnection = new InterceptingConnection(new InMemoryConnection());
        $nullRepo = new DatabaseEntityRepository(
            connection: $nullConnection,
            schemaRegistry: $this->createArticleSchemaRegistry(),
            fieldTypeRegistry: FieldTypeRegistry::withBuiltInTypes(),
        );
        $nullRepo->ensureSchema();
        $nullConnection->failOnTableMethod(EntitySchemaInstaller::ENTITIES_TABLE, 'first', new QueryException('No logger'));
        try {
            $nullRepo->findById('ent_null');
            self::fail('Expected EntityException without logger.');
        } catch (EntityException $e) {
            self::assertSame('No logger', $e->getMessage());
        }

        try {
            $bareSchemaApply->execute([
                'bundles' => [['entity_type' => 'missing', 'id' => 'b', 'label' => 'B']],
            ], new ExecutionContext($actor, 'null-conflict'));
            self::fail('Expected SchemaConflictException without logger.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('parent entity type "missing" does not exist', $e->getMessage());
        }
    }

    public function testOperationBusLogsEntityNotFoundAtDebugRatherThanError(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $connection = new InMemoryConnection();

        $policyEnforcer = new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $scopes = $actor->scopes();
                if (in_array('*', $scopes, true)) {
                    return;
                }

                foreach ($requiredPermissions as $permission) {
                    if (!in_array($permission, $scopes, true)) {
                        throw AuthorizationException::denied(
                            actorId: $actor->id(),
                            operation: $operation,
                            requiredPermissions: $requiredPermissions,
                        );
                    }
                }
            }
        };

        $policyModule = new readonly class ($policyEnforcer) implements ModuleInterface {
            public function __construct(
                private PolicyEnforcerInterface $enforcer,
            ) {}

            public function name(): string
            {
                return 'test.scope_policy';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $enforcer = $this->enforcer;
                $builder->singleton(
                    PolicyEnforcerInterface::class,
                    static fn(): PolicyEnforcerInterface => $enforcer,
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            $policyModule,
            new TestLoggingOverrideModule($loggerFactory, $connection),
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $admin = $this->actor('admin', ['*']);
        $anonymous = $this->actor('anonymous', ['entity.content.article.read_published']);

        $bus->execute(new OperationRequest(
            operation: 'schema.apply',
            input: [
                'entity_types' => [['id' => 'content', 'label' => 'Content']],
                'bundles' => [['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
                'fields' => [
                    [
                        'entity_type' => 'content',
                        'name' => 'title',
                        'type' => 'string',
                        'instances' => [
                            ['bundle' => 'article', 'label' => 'Title', 'required' => true],
                        ],
                    ],
                ],
            ],
            context: new ExecutionContext($admin, 'setup-schema'),
        ));

        $created = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => ['title' => 'Unpublished Draft'],
            ],
            context: new ExecutionContext($admin, 'create-draft'),
        ));
        self::assertIsArray($created->data['entity']);
        self::assertIsString($created->data['entity']['id']);
        $draftId = $created->data['entity']['id'];

        // 1. Non-existent entity via entity.get
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => 'ent_does_not_exist'],
                context: new ExecutionContext($anonymous, 'get-missing'),
            ));
            self::fail('Expected EntityNotFoundException for non-existent entity.');
        } catch (EntityNotFoundException) {
        }

        // 2. Draft entity via entity.get for anonymous actor with only read_published
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => $draftId],
                context: new ExecutionContext($anonymous, 'get-draft-as-anon'),
            ));
            self::fail('Expected EntityNotFoundException for draft entity with read_published only.');
        } catch (EntityNotFoundException) {
        }

        $coreRecords = $loggerFactory->recordsFor(OperationBus::LOG_CHANNEL);
        self::assertCount(2, $coreRecords);

        foreach ($coreRecords as $record) {
            self::assertSame('debug', $record['level']);
            self::assertSame('Operation "{operation}" rejected during execution.', $record['message']);
            self::assertSame('entity.get', $record['context']['operation']);
            self::assertSame(EntityNotFoundException::class, $record['context']['exception']);
            self::assertSame(DomainErrorCategory::NotFound->value, $record['context']['error_category']);
            self::assertFalse($record['context']['dry_run']);
        }

        self::assertSame([], $loggerFactory->recordsFor(DatabaseEntityRepository::LOG_CHANNEL));
    }

    private function createArticleSchemaRegistry(): InMemoryEntitySchemaRegistry
    {
        $schema = new InMemoryEntitySchemaRegistry();
        $schema->saveEntityType(new EntityTypeDefinition('taxonomy', 'Taxonomy'));
        $schema->saveBundle(new BundleDefinition('taxonomy', 'tag', 'Tag'));
        $schema->saveFieldStorage(new FieldStorageDefinition('taxonomy', 'name', 'string'));
        $schema->saveFieldInstance(new FieldInstanceDefinition('taxonomy', 'tag', 'name', 'Name', required: true));

        $schema->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $schema->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $schema->saveFieldInstance(new FieldInstanceDefinition(
            'content',
            'article',
            'slug',
            'Slug',
            constraints: ['unique' => true],
        ));
        $schema->saveFieldStorage(new FieldStorageDefinition(
            'content',
            'tag_ref',
            'entity_reference',
            settings: ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
        ));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'tag_ref', 'Tag'));

        return $schema;
    }

    private function createRepository(
        ConnectionInterface $connection,
        InMemoryEntitySchemaRegistry $schema,
        ?LoggerChannelFactoryInterface $loggerFactory = null,
    ): DatabaseEntityRepository {
        return new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $schema,
            fieldTypeRegistry: FieldTypeRegistry::withBuiltInTypes(),
            clock: new SystemClock(new DateTimeZone('UTC')),
            loggerFactory: $loggerFactory,
        );
    }

    /**
     * @param list<string> $permissions
     */
    private function actor(string $id, array $permissions): ActorInterface
    {
        return new readonly class ($id, $permissions) implements ActorInterface {
            /**
             * @param list<string> $permissions
             */
            public function __construct(
                private string $id,
                private array $permissions,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            /**
             * @return list<string>
             */
            public function roles(): array
            {
                return ['admin'];
            }

            /**
             * @return list<string>
             */
            public function permissions(): array
            {
                return $this->permissions;
            }

            /**
             * @return list<string>
             */
            public function scopes(): array
            {
                return $this->permissions;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : get_debug_type($level),
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final class RecordingLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    /** @var array<string, RecordingLogger> */
    private array $channels = [];

    public function channel(string $channel): LoggerInterface
    {
        return $this->channels[$channel] ??= new RecordingLogger();
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    public function recordsFor(string $channel): array
    {
        return $this->channels[$channel]->records ?? [];
    }
}

final class InterceptingConnection implements ConnectionInterface
{
    /** @var array<string, Throwable> */
    private array $tableMethodFailures = [];

    private ?Throwable $rawSelectFailure = null;

    private ?string $driverNameOverride = null;

    public function __construct(
        private readonly ConnectionInterface $inner,
    ) {}

    public function failOnTableMethod(string $table, string $method, Throwable $throwable): void
    {
        $this->tableMethodFailures[$table . '::' . $method] = $throwable;
    }

    public function failOnRawSelect(Throwable $throwable): void
    {
        $this->rawSelectFailure = $throwable;
    }

    public function overrideDriverName(?string $driverName): void
    {
        $this->driverNameOverride = $driverName;
    }

    public function consumeFailure(string $table, string $method): ?Throwable
    {
        $key = $table . '::' . $method;
        if (!isset($this->tableMethodFailures[$key])) {
            return null;
        }

        $throwable = $this->tableMethodFailures[$key];
        unset($this->tableMethodFailures[$key]);

        return $throwable;
    }

    public function driverName(): string
    {
        return $this->driverNameOverride ?? $this->inner->driverName();
    }

    public function select(string $sql, array $params = []): array
    {
        if ($this->rawSelectFailure !== null) {
            $throwable = $this->rawSelectFailure;
            $this->rawSelectFailure = null;

            throw $throwable;
        }

        return $this->inner->select($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function lastInsertId(?string $name = null): string
    {
        return $this->inner->lastInsertId($name);
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollback(): void
    {
        $this->inner->rollback();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function transactional(callable $callback): mixed
    {
        return $this->inner->transactional(fn(): mixed => $callback($this));
    }

    public function afterCommit(callable $callback): void
    {
        $this->inner->afterCommit($callback);
    }

    public function query(): QueryBuilderInterface
    {
        return new InterceptingQueryBuilder($this->inner->query(), $this);
    }

    public function schema(): SchemaBuilderInterface
    {
        return $this->inner->schema();
    }
}

final class InterceptingQueryBuilder implements QueryBuilderInterface
{
    private string $table = '';

    public function __construct(
        private readonly QueryBuilderInterface $inner,
        private readonly InterceptingConnection $connection,
    ) {}

    public function table(string $table): self
    {
        $this->table = $table;
        $this->inner->table($table);

        return $this;
    }

    public function select(string ...$columns): self
    {
        $this->inner->select(...$columns);

        return $this;
    }

    public function where(string $column, string $operator, mixed $value = null): self
    {
        $this->inner->where($column, $operator, $value);

        return $this;
    }

    public function andWhere(string $column, string $operator, mixed $value = null): self
    {
        $this->inner->andWhere($column, $operator, $value);

        return $this;
    }

    public function orWhere(string $column, string $operator, mixed $value = null): self
    {
        $this->inner->orWhere($column, $operator, $value);

        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $this->inner->orderBy($column, $direction);

        return $this;
    }

    public function limit(?int $limit): self
    {
        $this->inner->limit($limit);

        return $this;
    }

    public function offset(?int $offset): self
    {
        $this->inner->offset($offset);

        return $this;
    }

    public function get(): array
    {
        $this->maybeFail('get');

        return $this->inner->get();
    }

    public function first(): ?array
    {
        $this->maybeFail('first');

        return $this->inner->first();
    }

    public function count(): int
    {
        $this->maybeFail('count');

        return $this->inner->count();
    }

    public function insert(array $values): int
    {
        $this->maybeFail('insert');

        return $this->inner->insert($values);
    }

    public function update(array $values): int
    {
        $this->maybeFail('update');

        return $this->inner->update($values);
    }

    public function delete(): int
    {
        $this->maybeFail('delete');

        return $this->inner->delete();
    }

    private function maybeFail(string $method): void
    {
        $failure = $this->connection->consumeFailure($this->table, $method);
        if ($failure !== null) {
            throw $failure;
        }
    }
}

final readonly class StubSecondaryIndexSynchronizer implements EntitySecondaryIndexSynchronizerInterface
{
    public function __construct(
        private ?Throwable $backfillThrowable = null,
    ) {}

    public function purgeFieldInstance(string $entityType, string $bundle, string $fieldName): void {}

    public function assertNoUniqueDuplicates(string $entityType, string $bundle, string $fieldName): void {}

    public function backfillUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): int
    {
        if ($this->backfillThrowable !== null) {
            throw $this->backfillThrowable;
        }

        return 0;
    }

    public function purgeUniqueFieldInstance(string $entityType, string $bundle, string $fieldName): void {}
}

final readonly class TestLoggingOverrideModule implements ModuleInterface
{
    public function __construct(
        private LoggerChannelFactoryInterface $loggerFactory,
        private ConnectionInterface $connection,
    ) {}

    public function name(): string
    {
        return 'test.logging_override';
    }

    public function dependencies(): array
    {
        return [EntityModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $loggerFactory = $this->loggerFactory;
        $connection = $this->connection;

        $builder->singleton(
            LoggerChannelFactoryInterface::class,
            static fn(): LoggerChannelFactoryInterface => $loggerFactory,
        );
        $builder->singleton(
            ConnectionInterface::class,
            static fn(): ConnectionInterface => $connection,
        );
    }

    public function boot(ContainerInterface $container): void {}
}
