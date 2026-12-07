<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Internal;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Internal\EntityFieldValidator;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

final class EntityFieldValidatorTest extends TestCase
{
    public function testApplyDefaultValuesPreservesExplicitAndFalsyValues(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'score', 'integer'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'featured', 'boolean'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'subtitle', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'tags', 'string', cardinality: -1));

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'score', 'Score', defaultValue: 10));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'featured', 'Featured', defaultValue: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'subtitle', 'Subtitle', defaultValue: null));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'tags', 'Tags', defaultValue: ['general']));

        $validator = $this->createValidator($registry);

        // Omitted fields with non-null defaults get populated; null default stays omitted.
        $applied = $validator->applyDefaultValues('node', 'article', ['title' => 'Hello']);
        self::assertSame([
            'title' => 'Hello',
            'score' => 10,
            'featured' => true,
            'tags' => ['general'],
        ], $applied);
        self::assertArrayNotHasKey('subtitle', $applied);

        // Explicit falsy/null keys are never overwritten by defaults (array_key_exists check).
        $preserved = $validator->applyDefaultValues('node', 'article', [
            'title' => 'Hello',
            'score' => 0,
            'featured' => false,
            'tags' => null,
        ]);
        self::assertSame(0, $preserved['score']);
        self::assertFalse($preserved['featured']);
        self::assertNull($preserved['tags']);
    }

    public function testMergeUpdateFieldsHandlesOptionalNullClearingRequiredNullAndUnknownFields(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'subtitle', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'note', 'string'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'subtitle', 'Subtitle', required: false));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'note', 'Note', required: false));

        $validator = $this->createValidator($registry);

        $existing = [
            'title' => 'Original',
            'subtitle' => 'Sub',
            'note' => 'Keep me',
        ];

        // Clearing optional 'subtitle' via null must unset it AND still apply subsequent 'title' update.
        $merged = $validator->mergeUpdateFields('node', 'article', $existing, [
            'subtitle' => null,
            'title' => 'Updated',
        ]);
        self::assertSame(['title' => 'Updated', 'note' => 'Keep me'], $merged);
        self::assertArrayNotHasKey('subtitle', $merged);

        // Setting required field or unknown field to null keeps the null value for downstream validation to reject.
        $keptNulls = $validator->mergeUpdateFields('node', 'article', $existing, [
            'title' => null,
            'unknown_field' => null,
        ]);
        self::assertArrayHasKey('title', $keptNulls);
        self::assertNull($keptNulls['title']);
        self::assertArrayHasKey('unknown_field', $keptNulls);
        self::assertNull($keptNulls['unknown_field']);

        // Existing detached field keys are stripped from $merged while explicit patches for detached fields stay for validation.
        $registry->deleteFieldInstance('node', 'article', 'subtitle');
        $afterDetach = $validator->mergeUpdateFields('node', 'article', $existing, ['title' => 'After Detach']);
        self::assertSame(['title' => 'After Detach', 'note' => 'Keep me'], $afterDetach);
        self::assertArrayNotHasKey('subtitle', $afterDetach);

        $explicitDetachedPatch = $validator->mergeUpdateFields('node', 'article', $existing, ['subtitle' => 'Attempt']);
        self::assertArrayHasKey('subtitle', $explicitDetachedPatch);
        self::assertSame('Attempt', $explicitDetachedPatch['subtitle']);
    }

    public function testValidateAndNormalizeScalarsMultiValueJsonDateTimeAndEntityReferences(): void
    {
        $registry = $this->createRichArticleSchema();
        $validator = $this->createValidator($registry);

        $author1 = $this->makeRecord('author_1', 'node', 'author');
        $author2 = $this->makeRecord('author_2', 'node', 'author');
        $entities = [
            'author_1' => $author1,
            'author_2' => $author2,
        ];
        $lookup = static fn(string $id): ?EntityRecord => $entities[$id] ?? null;

        $normalized = $validator->validateAndNormalize(
            entityType: 'node',
            bundle: 'article',
            fields: [
                'title' => 'Launch',
                'slug' => 'launch-day',
                'views' => 42,
                'rating' => 5,
                'featured' => true,
                'published_at' => '2026-11-28T15:30:00+02:00',
                'meta' => ['k' => 'v', 'n' => 1],
                'tags' => ['cms', 'php'],
                'author_ref' => 'author_1',
                'coauthors' => ['author_1', 'author_2'],
            ],
            findTargetById: $lookup,
        );

        self::assertSame('Launch', $normalized['title']);
        self::assertSame('launch-day', $normalized['slug']);
        self::assertSame(42, $normalized['views']);
        self::assertSame(5.0, $normalized['rating']);
        self::assertTrue($normalized['featured']);
        self::assertSame('2026-11-28T13:30:00Z', $normalized['published_at']);
        self::assertSame('{"k":"v","n":1}', $normalized['meta']);
        self::assertSame(['cms', 'php'], $normalized['tags']);
        self::assertSame('author_1', $normalized['author_ref']);
        self::assertSame(['author_1', 'author_2'], $normalized['coauthors']);

        // Omitting optional fields earlier in instance order must not stop validating/normalizing later fields.
        $partial = $validator->validateAndNormalize(
            entityType: 'node',
            bundle: 'article',
            fields: [
                'title' => 'Minimal',
                'published_at' => '2026-11-28T10:00:00-05:00',
            ],
            findTargetById: $lookup,
        );
        self::assertSame('Minimal', $partial['title']);
        self::assertSame('2026-11-28T15:00:00Z', $partial['published_at']);
        self::assertArrayNotHasKey('slug', $partial);
    }

    public function testValidateEntityReferenceTargetChecksConstraintsAndErrors(): void
    {
        $registry = $this->createRichArticleSchema();
        // Add an instance-level constraint override field for target_entity_type and target_bundles.
        $registry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'node',
            name: 'override_ref',
            type: 'entity_reference',
            settings: ['target_entity_type' => 'taxonomy', 'target_bundles' => ['term']],
        ));
        $registry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'node',
            bundle: 'article',
            fieldName: 'override_ref',
            label: 'Override Ref',
            constraints: ['target_entity_type' => 'node', 'target_bundles' => ['author', 'editor']],
        ));

        $validator = $this->createValidator($registry);

        $entities = [
            'author_1' => $this->makeRecord('author_1', 'node', 'author'),
            'page_1' => $this->makeRecord('page_1', 'node', 'page'),
            'term_1' => $this->makeRecord('term_1', 'taxonomy', 'term'),
        ];
        $lookup = static fn(string $id): ?EntityRecord => $entities[$id] ?? null;

        // Missing single target.
        try {
            $validator->validateAndNormalize('node', 'article', ['title' => 'T', 'author_ref' => 'missing_1'], $lookup);
            self::fail('Expected EntityException for missing reference target.');
        } catch (EntityException $e) {
            self::assertSame('Referenced entity "missing_1" for field "author_ref" does not exist.', $e->getMessage());
        }

        // Missing second item in multi-value reference.
        try {
            $validator->validateAndNormalize(
                'node',
                'article',
                ['title' => 'T', 'coauthors' => ['author_1', 'missing_2']],
                $lookup,
            );
            self::fail('Expected EntityException for missing second multi-value reference.');
        } catch (EntityException $e) {
            self::assertSame('Referenced entity "missing_2" for field "coauthors" does not exist.', $e->getMessage());
        }

        // Wrong target_entity_type.
        try {
            $validator->validateAndNormalize('node', 'article', ['title' => 'T', 'author_ref' => 'term_1'], $lookup);
            self::fail('Expected EntityException for wrong target entity type.');
        } catch (EntityException $e) {
            self::assertSame(
                'Referenced entity "term_1" has type "taxonomy", expected "node" for field "author_ref".',
                $e->getMessage(),
            );
        }

        // Wrong target_bundles (verifies instance constraints override storage settings and non-string entries are filtered).
        try {
            $validator->validateAndNormalize('node', 'article', ['title' => 'T', 'override_ref' => 'page_1'], $lookup);
            self::fail('Expected EntityException for disallowed target bundle.');
        } catch (EntityException $e) {
            self::assertSame(
                'Referenced entity "page_1" has bundle "page", expected one of [author, editor] for field "override_ref".',
                $e->getMessage(),
            );
        }

        // Valid target accepted by instance override.
        $ok = $validator->validateAndNormalize('node', 'article', ['title' => 'T', 'override_ref' => 'author_1'], $lookup);
        self::assertSame('author_1', $ok['override_ref']);
    }

    public function testSchemaValidatorErrorFormattingAndExceptionWrapping(): void
    {
        $registry = $this->createRichArticleSchema();
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $compiler = new BundleSchemaCompiler($registry, $fieldTypes);
        $noopLookup = static fn(string $id): ?EntityRecord => null;

        // 1. Multiple schema errors including empty path -> '/' and non-empty path -> '/title'.
        $multiErrorSchemaValidator = new class implements SchemaValidatorInterface {
            public function validate(mixed $data, array $schema): ValidationResult
            {
                return ValidationResult::invalid([
                    new ValidationError('', 'Root failure', 'type'),
                    new ValidationError('/title', 'Title is required', 'required'),
                ]);
            }
        };

        $validatorWithErrors = new EntityFieldValidator($registry, $fieldTypes, $compiler, $multiErrorSchemaValidator);
        try {
            $validatorWithErrors->validateAndNormalize('node', 'article', [], $noopLookup);
            self::fail('Expected EntityException for schema validation errors.');
        } catch (EntityException $e) {
            self::assertSame(
                'Entity fields validation failed for "node.article": /: Root failure; /title: Title is required',
                $e->getMessage(),
            );
        }

        // 2. CoreException from SchemaValidatorInterface is wrapped in EntityException with previous preserved.
        $coreCrash = new CoreException('Broken regex compiler.');
        $crashingSchemaValidator = new class ($coreCrash) implements SchemaValidatorInterface {
            public function __construct(private CoreException $exception) {}

            public function validate(mixed $data, array $schema): ValidationResult
            {
                throw $this->exception;
            }
        };

        $validatorWithCoreCrash = new EntityFieldValidator($registry, $fieldTypes, $compiler, $crashingSchemaValidator);
        try {
            $validatorWithCoreCrash->validateAndNormalize('node', 'article', ['title' => 'x'], $noopLookup);
            self::fail('Expected wrapped EntityException.');
        } catch (EntityException $e) {
            self::assertSame(
                'Entity fields validation failed for "node.article": Broken regex compiler.',
                $e->getMessage(),
            );
            self::assertSame($coreCrash, $e->getPrevious());
        }

        // 3. EntityException from SchemaValidatorInterface is rethrown unmodified.
        $entityCrash = new EntityException('Direct entity schema error.');
        $entityCrashingSchemaValidator = new class ($entityCrash) implements SchemaValidatorInterface {
            public function __construct(private EntityException $exception) {}

            public function validate(mixed $data, array $schema): ValidationResult
            {
                throw $this->exception;
            }
        };

        $validatorWithEntityCrash = new EntityFieldValidator($registry, $fieldTypes, $compiler, $entityCrashingSchemaValidator);
        try {
            $validatorWithEntityCrash->validateAndNormalize('node', 'article', ['title' => 'x'], $noopLookup);
            self::fail('Expected direct EntityException.');
        } catch (EntityException $e) {
            self::assertSame($entityCrash, $e);
        }
    }

    public function testFieldLevelValidationDefensiveGuardsAndExceptionWrapping(): void
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'tags', 'string', cardinality: -1));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'custom_single', 'custom_test'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'custom_multi', 'custom_test', cardinality: -1));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'ref_field', 'entity_reference'));

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'tags', 'Tags'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'custom_single', 'Custom Single'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'custom_multi', 'Custom Multi'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'ref_field', 'Ref'));

        $permissiveSchemaValidator = new class implements SchemaValidatorInterface {
            public function validate(mixed $data, array $schema): ValidationResult
            {
                return ValidationResult::valid();
            }
        };

        $stubCompiler = new class implements BundleSchemaCompilerInterface {
            public function compile(string $entityType, string $bundle): array
            {
                return ['type' => 'object'];
            }

            public function compileAll(?string $entityType = null): array
            {
                return [];
            }
        };

        $customFieldType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'custom_test';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
            {
                if ($value === 'core_crash') {
                    throw new CoreException('Core field crash.');
                }

                if ($value === 'entity_crash') {
                    throw new EntityException('Direct field entity crash.');
                }

                if ($value === 'invalid_two') {
                    return ValidationResult::invalid([
                        new ValidationError('/f', 'Error one', 'custom'),
                        new ValidationError('/f', 'Error two', 'custom'),
                    ]);
                }

                return ValidationResult::valid();
            }

            public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }

            public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
            {
                return $value;
            }
        };

        $nullableRefFieldType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'entity_reference';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => ['string', 'null']];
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
                return $value;
            }
        };

        $baseTypes = array_values(array_filter(
            FieldTypeRegistry::withBuiltInTypes()->all(),
            static fn(FieldTypeInterface $type): bool => $type->type() !== 'entity_reference',
        ));
        $fieldTypes = new FieldTypeRegistry([
            ...$baseTypes,
            $customFieldType,
            $nullableRefFieldType,
        ]);

        $validator = new EntityFieldValidator($registry, $fieldTypes, $stubCompiler, $permissiveSchemaValidator);
        $lookupCalled = 0;
        $countingLookup = static function (string $id) use (&$lookupCalled): ?EntityRecord {
            $lookupCalled++;

            return null;
        };

        // 1. Multi-value field receiving non-array or associative array throws exact error.
        try {
            $validator->validateAndNormalize('node', 'article', ['tags' => 'not-an-array'], $countingLookup);
            self::fail('Expected EntityException for non-array multi-value field.');
        } catch (EntityException $e) {
            self::assertSame('Multi-value field "tags" expects a list array, got string.', $e->getMessage());
        }

        try {
            $validator->validateAndNormalize('node', 'article', ['tags' => ['a' => 'b']], $countingLookup);
            self::fail('Expected EntityException for associative multi-value field.');
        } catch (EntityException $e) {
            self::assertSame('Multi-value field "tags" expects a list array, got array.', $e->getMessage());
        }

        // 2. Single and multi-value field validation errors join multiple messages with '; '.
        try {
            $validator->validateAndNormalize('node', 'article', ['custom_single' => 'invalid_two'], $countingLookup);
            self::fail('Expected EntityException for invalid single field.');
        } catch (EntityException $e) {
            self::assertSame('Field "custom_single" validation failed: Error one; Error two', $e->getMessage());
        }

        try {
            $validator->validateAndNormalize('node', 'article', ['custom_multi' => ['ok', 'invalid_two']], $countingLookup);
            self::fail('Expected EntityException for invalid multi-value field item.');
        } catch (EntityException $e) {
            self::assertSame('Field "custom_multi[1]" validation failed: Error one; Error two', $e->getMessage());
        }

        // 3. FieldType throwing CoreException wraps in EntityException; EntityException is rethrown directly.
        try {
            $validator->validateAndNormalize('node', 'article', ['custom_single' => 'core_crash'], $countingLookup);
            self::fail('Expected wrapped EntityException for CoreException.');
        } catch (EntityException $e) {
            self::assertSame('Field "custom_single" validation failed: Core field crash.', $e->getMessage());
            self::assertInstanceOf(CoreException::class, $e->getPrevious());
        }

        try {
            $validator->validateAndNormalize('node', 'article', ['custom_single' => 'entity_crash'], $countingLookup);
            self::fail('Expected direct EntityException.');
        } catch (EntityException $e) {
            self::assertSame('Direct field entity crash.', $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        // 4. Null entity_reference target skips target lookup; blank/non-string target throws exact error.
        $nullRef = $validator->validateAndNormalize('node', 'article', ['ref_field' => null], $countingLookup);
        self::assertNull($nullRef['ref_field']);
        self::assertSame(0, $lookupCalled);

        foreach (['   ', 123] as $badRefTarget) {
            try {
                $validator->validateAndNormalize('node', 'article', ['ref_field' => $badRefTarget], $countingLookup);
                self::fail('Expected EntityException for invalid entity reference target.');
            } catch (EntityException $e) {
                self::assertSame('Entity reference field "ref_field" expects a non-empty target entity ID.', $e->getMessage());
            }
        }

        // 5. Missing field storage throws exact error.
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'orphan', 'Orphan'));
        try {
            $validator->validateAndNormalize('node', 'article', ['orphan' => 'val'], $countingLookup);
            self::fail('Expected EntityException for missing storage.');
        } catch (EntityException $e) {
            self::assertSame(
                'Field storage "node.orphan" referenced by bundle "article" was not found.',
                $e->getMessage(),
            );
        }
    }

    private function createValidator(InMemoryEntitySchemaRegistry $registry): EntityFieldValidator
    {
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();

        return new EntityFieldValidator(
            schemaRegistry: $registry,
            fieldTypeRegistry: $fieldTypes,
            schemaCompiler: new BundleSchemaCompiler($registry, $fieldTypes),
            schemaValidator: new JsonSchemaValidator(),
        );
    }

    private function createRichArticleSchema(): InMemoryEntitySchemaRegistry
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('node', 'author', 'Author'));

        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'views', 'integer'));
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

        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'slug', 'Slug'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'views', 'Views'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'rating', 'Rating'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'featured', 'Featured'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'published_at', 'Published At'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'meta', 'Meta'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'tags', 'Tags'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'author_ref', 'Author'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'coauthors', 'Coauthors'));

        return $registry;
    }

    private function makeRecord(string $id, string $entityType, string $bundle): EntityRecord
    {
        $now = new DateTimeImmutable('2026-11-28T12:00:00Z', new DateTimeZone('UTC'));

        return new EntityRecord(
            id: $id,
            entityType: $entityType,
            bundle: $bundle,
            revisionId: 'rev_1',
            state: WorkflowState::Draft,
            fields: [],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'tester',
            updatedBy: 'tester',
            displayLabel: $id,
        );
    }
}
