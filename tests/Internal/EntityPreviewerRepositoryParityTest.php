<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Internal;

use DateTimeZone;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Internal\EntityFieldValidator;
use PhrameCms\Entity\Operation\EntityFieldPreviewer;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Storage\DatabaseEntityFieldIndex;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PHPUnit\Framework\TestCase;

final class EntityPreviewerRepositoryParityTest extends TestCase
{
    public function testPreviewerAndRepositoryProduceIdenticalNormalizedPayloadsAndErrors(): void
    {
        $registry = $this->createSchemaRegistry();
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $schemaValidator = new JsonSchemaValidator();
        $connection = new InMemoryConnection();
        $clock = new SystemClock(new DateTimeZone('UTC'));

        $repository = new DatabaseEntityRepository(
            connection: $connection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            clock: $clock,
            schemaCompiler: $compiler,
            schemaValidator: $schemaValidator,
        );
        $previewer = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: $compiler,
            schemaValidator: $schemaValidator,
            repository: $repository,
        );

        // Seed reference targets.
        $repository->create('node', 'author', ['name' => 'Ada'], 'admin', ActorType::Human, id: 'author_1');
        $repository->create('node', 'author', ['name' => 'Grace'], 'admin', ActorType::Human, id: 'author_2');
        $repository->create('taxonomy', 'term', ['name' => 'PHP'], 'admin', ActorType::Human, id: 'term_1');

        // 1. Create payload parity across defaults, scalars, float, datetime, json, multi-value, entity_reference.
        $createInput = [
            'title' => 'Parity Article',
            'slug' => 'parity-article',
            'rating' => 5,
            'featured' => true,
            'published_at' => '2026-11-28T15:30:00+02:00',
            'meta' => ['nested' => ['a' => 1], 'url' => 'https://example.com/æøå'],
            'tags' => ['cms', 'php'],
            'author_ref' => 'author_1',
            'coauthors' => ['author_1', 'author_2'],
        ];

        $previewCreate = $previewer->previewCreateFields('node', 'article', $createInput);
        $liveCreate = $repository->create('node', 'article', $createInput, 'admin', ActorType::Human, id: 'art_1');

        self::assertSame($previewCreate, $liveCreate->fields);
        self::assertSame(10, $liveCreate->fields['score']);
        self::assertSame(5.0, $liveCreate->fields['rating']);
        self::assertSame('2026-11-28T13:30:00Z', $liveCreate->fields['published_at']);
        self::assertSame(['nested' => ['a' => 1], 'url' => 'https://example.com/æøå'], $liveCreate->fields['meta']);

        // 2. Update payload parity: null clearing of optional field, datetime normalization, json + multi-value updates.
        $updatePatch = [
            'author_ref' => null,
            'published_at' => '2026-12-01T08:00:00-04:00',
            'meta' => ['updated' => true],
            'tags' => ['refactored'],
        ];

        $previewUpdate = $previewer->previewUpdateFields('node', 'article', $liveCreate->fields, $updatePatch);
        $liveUpdate = $repository->update('art_1', $updatePatch, 'admin', ActorType::Human);

        self::assertSame($previewUpdate, $liveUpdate->fields);
        self::assertArrayNotHasKey('author_ref', $liveUpdate->fields);
        self::assertSame('2026-12-01T12:00:00Z', $liveUpdate->fields['published_at']);

        // 3. Exact error-message parity on create edge cases.
        $invalidCreateCases = [
            'missing required field' => [],
            'unknown extra property' => ['title' => 'T', 'extra_unknown' => 'nope'],
            'wrong scalar type' => ['title' => 123],
            'invalid slug' => ['title' => 'T', 'slug' => 'Bad Slug!'],
            'invalid datetime' => ['title' => 'T', 'published_at' => '2026-02-30T10:00:00Z'],
            'nonexistent single ref' => ['title' => 'T', 'author_ref' => 'missing_ref'],
            'nonexistent multi ref' => ['title' => 'T', 'coauthors' => ['author_1', 'missing_ref']],
            'wrong target entity type' => ['title' => 'T', 'author_ref' => 'term_1'],
            'wrong target bundle' => ['title' => 'T', 'author_ref' => 'art_1'],
        ];

        foreach ($invalidCreateCases as $label => $fields) {
            $previewError = $this->captureEntityException(
                static fn(): array => $previewer->previewCreateFields('node', 'article', $fields),
            );
            $liveError = $this->captureEntityException(
                static fn(): mixed => $repository->create('node', 'article', $fields, 'admin', ActorType::Human),
            );

            self::assertSame(
                $liveError->getMessage(),
                $previewError->getMessage(),
                sprintf('Create error mismatch for case "%s".', $label),
            );
        }

        // 4. Exact error-message parity on update edge cases.
        $invalidUpdateCases = [
            'clearing required field' => ['title' => null],
            'unknown property set to null' => ['unknown_field' => null],
            'invalid datetime on update' => ['published_at' => 'not-a-date'],
            'invalid ref on update' => ['author_ref' => 'art_1'],
        ];

        foreach ($invalidUpdateCases as $label => $patch) {
            $previewError = $this->captureEntityException(
                static fn(): array => $previewer->previewUpdateFields('node', 'article', $liveUpdate->fields, $patch),
            );
            $liveError = $this->captureEntityException(
                static fn(): mixed => $repository->update('art_1', $patch, 'admin', ActorType::Human),
            );

            self::assertSame(
                $liveError->getMessage(),
                $previewError->getMessage(),
                sprintf('Update error mismatch for case "%s".', $label),
            );
        }
    }

    public function testPreviewerAndRepositoryWrapCoreExceptionIdentically(): void
    {
        $registry = $this->createSchemaRegistry();
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $crashingSchemaValidator = new class implements SchemaValidatorInterface {
            public function validate(mixed $data, array $schema): ValidationResult
            {
                throw new CoreException('Simulated schema engine crash.');
            }
        };

        $repository = new DatabaseEntityRepository(
            connection: new InMemoryConnection(),
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: $compiler,
            schemaValidator: $crashingSchemaValidator,
        );
        $previewer = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: $compiler,
            schemaValidator: $crashingSchemaValidator,
            repository: $repository,
        );

        $previewError = $this->captureEntityException(
            static fn(): array => $previewer->previewCreateFields('node', 'article', ['title' => 'Crash']),
        );
        $liveError = $this->captureEntityException(
            static fn(): mixed => $repository->create('node', 'article', ['title' => 'Crash'], 'admin', ActorType::Human),
        );

        self::assertSame(
            'Entity fields validation failed for "node.article": Simulated schema engine crash.',
            $previewError->getMessage(),
        );
        self::assertSame($liveError->getMessage(), $previewError->getMessage());
        self::assertInstanceOf(CoreException::class, $previewError->getPrevious());
        self::assertInstanceOf(CoreException::class, $liveError->getPrevious());
    }

    public function testInjectedInternalHelpersAreRespectedByRepositoryPreviewerFieldIndexAndModule(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string', settings: ['indexed' => true]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));

        $builtIns = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $builtIns);
        $jsonValidator = new JsonSchemaValidator();

        // Custom codec whose string field type suffixes denormalized values so we can observe injection is honored.
        $markerStringType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'string';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
            {
                return ValidationResult::valid();
            }

            public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }

            public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return is_string($value) ? $value . '[custom-codec]' : $value;
            }
        };
        $customCodec = new EntityFieldCodec($registry, new FieldTypeRegistry([$markerStringType]));

        // Custom validator whose schema validator always fails with a sentinel error.
        $sentinelValidator = new EntityFieldValidator(
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            schemaCompiler: $compiler,
            schemaValidator: new class implements SchemaValidatorInterface {
                public function validate(mixed $data, array $schema): ValidationResult
                {
                    throw new CoreException('injected-validator-sentinel');
                }
            },
        );

        // 1. DatabaseEntityRepository honors injected fieldCodec & fieldValidator.
        $repoWithCustomCodec = new DatabaseEntityRepository(
            connection: new InMemoryConnection(),
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            fieldCodec: $customCodec,
        );
        $created = $repoWithCustomCodec->create('node', 'article', ['title' => 'Hello'], 'admin', ActorType::Human, id: 'ent_1');
        self::assertSame('Hello[custom-codec]', $created->fields['title']);

        $repoWithCustomValidator = new DatabaseEntityRepository(
            connection: new InMemoryConnection(),
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            fieldValidator: $sentinelValidator,
        );
        $repoValidatorError = $this->captureEntityException(
            static fn(): mixed => $repoWithCustomValidator->create('node', 'article', ['title' => 'Hello'], 'admin', ActorType::Human),
        );
        self::assertStringContainsString('injected-validator-sentinel', $repoValidatorError->getMessage());

        // 2. EntityFieldPreviewer honors injected fieldCodec & fieldValidator.
        $previewerWithCustomCodec = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            schemaCompiler: $compiler,
            schemaValidator: $jsonValidator,
            repository: $repoWithCustomCodec,
            fieldCodec: $customCodec,
        );
        $previewed = $previewerWithCustomCodec->previewCreateFields('node', 'article', ['title' => 'Hello']);
        self::assertSame('Hello[custom-codec]', $previewed['title']);

        $previewerWithCustomValidator = new EntityFieldPreviewer(
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            schemaCompiler: $compiler,
            schemaValidator: $jsonValidator,
            repository: $repoWithCustomCodec,
            fieldValidator: $sentinelValidator,
        );
        $previewValidatorError = $this->captureEntityException(
            static fn(): array => $previewerWithCustomValidator->previewCreateFields('node', 'article', ['title' => 'Hello']),
        );
        self::assertStringContainsString('injected-validator-sentinel', $previewValidatorError->getMessage());

        // 3. DatabaseEntityFieldIndex honors injected fieldCodec during rebuild().
        $indexConnection = new InMemoryConnection();
        $seedRepo = new DatabaseEntityRepository($indexConnection, $registry, $builtIns);
        $seedRepo->create('node', 'article', ['title' => 'Indexed'], 'admin', ActorType::Human, id: 'idx_1');

        $customFieldIndex = new DatabaseEntityFieldIndex(
            connection: $indexConnection,
            schemaRegistry: $registry,
            fieldTypeRegistry: $builtIns,
            fieldCodec: $customCodec,
        );
        self::assertSame(1, $customFieldIndex->rebuild('node', 'title'));

        $indexedRow = $indexConnection->query()
            ->table(EntitySchemaInstaller::FIELD_INDEX_TABLE)
            ->select('value_string')
            ->where('entity_id', '=', 'idx_1')
            ->first();
        self::assertIsArray($indexedRow);
        self::assertSame('Indexed[custom-codec]', $indexedRow['value_string'] ?? null);

        // 4. EntityModule registers EntityFieldCodec and EntityFieldValidator as container singletons.
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
        ]);
        $kernel->boot();
        $container = $kernel->container();

        $codecService = $container->get(EntityFieldCodec::class);
        $validatorService = $container->get(EntityFieldValidator::class);
        self::assertInstanceOf(EntityFieldCodec::class, $codecService);
        self::assertInstanceOf(EntityFieldValidator::class, $validatorService);
        self::assertSame($codecService, $container->get(EntityFieldCodec::class));
        self::assertSame($validatorService, $container->get(EntityFieldValidator::class));
    }

    /**
     * @param callable(): mixed $callback
     */
    private function captureEntityException(callable $callback): EntityException
    {
        try {
            $callback();
        } catch (EntityException $e) {
            return $e;
        }

        self::fail('Expected EntityException to be thrown.');
    }

    private function createSchemaRegistry(): InMemoryEntitySchemaRegistry
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveEntityType(new EntityTypeDefinition('taxonomy', 'Taxonomy'));

        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('node', 'author', 'Author'));
        $registry->saveBundle(new BundleDefinition('taxonomy', 'term', 'Term'));

        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'name', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'score', 'integer'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'rating', 'float'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'featured', 'boolean'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'published_at', 'datetime'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'meta', 'json'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'tags', 'string', cardinality: -1));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'node',
            name: 'author_ref',
            type: 'entity_reference',
            settings: ['target_entity_type' => 'node', 'target_bundles' => ['author']],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'node',
            name: 'coauthors',
            type: 'entity_reference',
            cardinality: -1,
            settings: ['target_entity_type' => 'node', 'target_bundles' => ['author']],
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy', 'name', 'string'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'author', 'name', 'Name', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('taxonomy', 'term', 'name', 'Name', required: true));

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'slug', 'Slug'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'score', 'Score', defaultValue: 10));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'rating', 'Rating'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'featured', 'Featured'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'published_at', 'Published At'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'meta', 'Meta'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'tags', 'Tags'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'author_ref', 'Author'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'coauthors', 'Coauthors'));

        return $registry;
    }
}
