<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Schema;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Config\ConfigDiffer;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\Config\BundleConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\EntityTypeConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldInstanceConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldStorageConfigSchemaProvider;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;

final class ConfigEntitySchemaRegistryTest extends TestCase
{
    public function testFullContentModelLifecycleAndReusableFieldStorageAcrossTwoBundles(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        // 1. Create Entity Type
        $contentType = new EntityTypeDefinition(
            id: 'content',
            label: 'Content',
            description: 'Editorial content items',
            revisionable: true,
            translatable: false,
        );
        $registry->saveEntityType($contentType);

        $loadedType = $registry->getEntityType('content');
        self::assertNotNull($loadedType);
        self::assertSame($contentType->toArray(), $loadedType->toArray());
        self::assertCount(1, $registry->listEntityTypes());
        self::assertTrue($storage->exists('entity.type.content'));

        // 2. Create two Bundles under the same Entity Type
        $articleBundle = new BundleDefinition('content', 'article', 'Article', 'Long-form news', WorkflowState::Draft);
        $pageBundle = new BundleDefinition('content', 'page', 'Page', 'Static pages', WorkflowState::InReview);
        $registry->saveBundle($articleBundle);
        $registry->saveBundle($pageBundle);

        self::assertSame($articleBundle->toArray(), $registry->getBundle('content', 'article')?->toArray());
        self::assertSame($pageBundle->toArray(), $registry->getBundle('content', 'page')?->toArray());
        self::assertCount(2, $registry->listBundles('content'));
        self::assertCount(2, $registry->listBundles());

        // 3. Create reusable Field Storage on entity type 'content'
        $summaryStorage = new FieldStorageDefinition(
            entityType: 'content',
            name: 'summary',
            type: 'text',
            cardinality: 1,
            settings: ['format' => 'markdown', 'maxLength' => 500],
        );
        $tagsStorage = new FieldStorageDefinition(
            entityType: 'content',
            name: 'tags',
            type: 'string',
            cardinality: 3,
            settings: ['maxLength' => 40],
        );
        $registry->saveFieldStorage($summaryStorage);
        $registry->saveFieldStorage($tagsStorage);

        self::assertSame($summaryStorage->toArray(), $registry->getFieldStorage('content', 'summary')?->toArray());
        self::assertCount(2, $registry->listFieldStorages('content'));
        self::assertCount(2, $registry->listFieldStorages());

        // 4. Attach 'summary' FieldStorage to BOTH 'article' and 'page' with independent instance overrides
        $articleSummary = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'summary',
            label: 'Article Summary',
            description: 'Required teaser for article feeds',
            required: true,
            defaultValue: null,
            constraints: ['maxLength' => 200],
            apiVisible: true,
        );
        $pageSummary = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'page',
            fieldName: 'summary',
            label: 'Meta Summary',
            description: 'Optional SEO summary',
            required: false,
            defaultValue: 'Default page summary',
            constraints: ['maxLength' => 160],
            apiVisible: false,
        );
        $articleTags = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'tags',
            label: 'Article Tags',
            defaultValue: ['general'],
        );

        $registry->saveFieldInstance($articleSummary);
        $registry->saveFieldInstance($pageSummary);
        $registry->saveFieldInstance($articleTags);

        self::assertSame($articleSummary->toArray(), $registry->getFieldInstance('content', 'article', 'summary')?->toArray());
        self::assertSame($pageSummary->toArray(), $registry->getFieldInstance('content', 'page', 'summary')?->toArray());
        self::assertCount(2, $registry->listFieldInstances('content', 'article'));
        self::assertCount(1, $registry->listFieldInstances('content', 'page'));

        // 5. Verify BundleSchemaCompiler compiles distinct schemas reusing the same FieldStorage
        $compiler = new BundleSchemaCompiler($registry, FieldTypeRegistry::withBuiltInTypes());
        $articleSchema = $compiler->compile('content', 'article');
        $pageSchema = $compiler->compile('content', 'page');

        self::assertSame(['summary'], $articleSchema['required']);
        self::assertArrayNotHasKey('required', $pageSchema);
        /** @var array<string, array<string, mixed>> $articleProps */
        $articleProps = $articleSchema['properties'];
        /** @var array<string, array<string, mixed>> $pageProps */
        $pageProps = $pageSchema['properties'];
        self::assertSame(200, $articleProps['summary']['maxLength']);
        self::assertSame(160, $pageProps['summary']['maxLength']);
        self::assertSame('Default page summary', $pageProps['summary']['default']);

        // 6. Verify deleting attached FieldStorage is rejected until all instances are detached
        try {
            $registry->deleteFieldStorage('content', 'summary');
            self::fail('Expected SchemaConflictException when deleting attached field storage.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('article', $e->getMessage());
            self::assertStringContainsString('page', $e->getMessage());
        }

        $registry->deleteFieldInstance('content', 'article', 'summary');
        // Still attached to 'page'
        try {
            $registry->deleteFieldStorage('content', 'summary');
            self::fail('Expected SchemaConflictException while still attached to page.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('page', $e->getMessage());
        }

        // Detach from 'page', then deletion succeeds
        $registry->deleteFieldInstance('content', 'page', 'summary');
        $registry->deleteFieldStorage('content', 'summary');
        self::assertNull($registry->getFieldStorage('content', 'summary'));
        self::assertFalse($storage->exists('field.storage.content.summary'));

        // Clean up remaining definitions in reverse dependency order
        $registry->deleteFieldInstance('content', 'article', 'tags');
        $registry->deleteFieldStorage('content', 'tags');
        $registry->deleteBundle('content', 'article');
        $registry->deleteBundle('content', 'page');
        $registry->deleteEntityType('content');

        self::assertSame([], $registry->listEntityTypes());
        self::assertSame([], $registry->listBundles());
        self::assertSame([], $registry->listFieldStorages());
    }

    public function testAllFourConfigSchemaProvidersValidateViaConfigManagerImport(): void
    {
        $providers = ConfigEntitySchemaRegistry::schemaProviders();
        self::assertCount(4, $providers);
        self::assertInstanceOf(EntityTypeConfigSchemaProvider::class, $providers[0]);
        self::assertInstanceOf(BundleConfigSchemaProvider::class, $providers[1]);
        self::assertInstanceOf(FieldStorageConfigSchemaProvider::class, $providers[2]);
        self::assertInstanceOf(FieldInstanceConfigSchemaProvider::class, $providers[3]);

        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);

        $result = $configManager->import([
            'entity.type.content' => [
                'id' => 'content',
                'label' => 'Content',
                'description' => 'All editorial content',
                'revisionable' => true,
                'translatable' => false,
            ],
            'entity.bundle.content.article' => [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
                'description' => 'News articles',
                'default_state' => 'draft',
            ],
            'field.storage.content.title' => [
                'entity_type' => 'content',
                'name' => 'title',
                'type' => 'string',
                'cardinality' => 1,
                'settings' => ['maxLength' => 255],
            ],
            'field.instance.content.article.title' => [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'description' => 'Article headline',
                'required' => true,
                'default_value' => null,
                'constraints' => ['minLength' => 3],
                'api_visible' => true,
            ],
        ]);

        self::assertFalse($result->dryRun);
        self::assertCount(4, $result->diff->created);

        $registry = new ConfigEntitySchemaRegistry($configManager);
        self::assertSame('Article', $registry->getBundle('content', 'article')?->label);
        self::assertSame(255, $registry->getFieldStorage('content', 'title')?->settings['maxLength']);
        self::assertTrue($registry->getFieldInstance('content', 'article', 'title')?->required);

        // Lock exact snake_case property definitions on the config schema providers
        $bundleSchema = $providers[1]->schema();
        self::assertSame(['entity_type', 'id', 'label'], $bundleSchema['required']);
        /** @var array<string, array<string, mixed>> $bundleProps */
        $bundleProps = $bundleSchema['properties'];
        self::assertSame(['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'], $bundleProps['entity_type']);
        self::assertSame(['type' => 'string', 'enum' => WorkflowState::values()], $bundleProps['default_state']);
        self::assertSame(['type' => ['string', 'null'], 'maxLength' => 255], $bundleProps['label_template']);

        $storageSchema = $providers[2]->schema();
        self::assertSame(['entity_type', 'name', 'type'], $storageSchema['required']);
        /** @var array<string, array<string, mixed>> $storageProps */
        $storageProps = $storageSchema['properties'];
        self::assertSame(['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'], $storageProps['entity_type']);

        $instanceSchema = $providers[3]->schema();
        self::assertSame(['entity_type', 'bundle', 'field_name', 'label'], $instanceSchema['required']);
        /** @var array<string, array<string, mixed>> $instanceProps */
        $instanceProps = $instanceSchema['properties'];
        self::assertSame(['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'], $instanceProps['entity_type']);
        self::assertSame(['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]*$'], $instanceProps['field_name']);
        self::assertSame(
            ['type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']],
            $instanceProps['default_value'],
        );
        self::assertSame(['type' => 'boolean'], $instanceProps['api_visible']);
    }

    public function testConfigManagerRejectsInvalidPayloadsAcrossAllFourPrefixes(): void
    {
        $providers = ConfigEntitySchemaRegistry::schemaProviders();
        $expectedPrefixes = ['entity.type.', 'entity.bundle.', 'field.storage.', 'field.instance.'];
        foreach ($providers as $index => $provider) {
            $schema = $provider->schema();
            self::assertSame($expectedPrefixes[$index], $provider->prefix());
            self::assertSame(BundleSchemaCompiler::JSON_SCHEMA_DRAFT, $schema['$schema']);
            self::assertFalse($schema['additionalProperties']);
        }

        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);

        $invalidConfigs = [
            // entity.type.*
            'entity.type missing id' => ['entity.type.a' => ['label' => 'A']],
            'entity.type missing label' => ['entity.type.a' => ['id' => 'a']],
            'entity.type bad id pattern' => ['entity.type.a' => ['id' => 'BadType', 'label' => 'Bad']],
            'entity.type bad id type' => ['entity.type.a' => ['id' => 123, 'label' => 'Bad']],
            'entity.type bad label type' => ['entity.type.a' => ['id' => 'a', 'label' => 123]],
            'entity.type bad description type' => ['entity.type.a' => ['id' => 'a', 'label' => 'A', 'description' => 123]],
            'entity.type bad revisionable type' => ['entity.type.a' => ['id' => 'a', 'label' => 'A', 'revisionable' => 'yes']],
            'entity.type bad translatable type' => ['entity.type.a' => ['id' => 'a', 'label' => 'A', 'translatable' => 'no']],
            'entity.type extra prop' => ['entity.type.a' => ['id' => 'a', 'label' => 'A', 'extra' => 1]],
            // entity.bundle.*
            'entity.bundle missing entity_type' => ['entity.bundle.c.b' => ['id' => 'b', 'label' => 'B']],
            'entity.bundle missing id' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'label' => 'B']],
            'entity.bundle missing label' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b']],
            'entity.bundle bad entity_type type' => ['entity.bundle.c.b' => ['entity_type' => 1, 'id' => 'b', 'label' => 'B']],
            'entity.bundle bad id type' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 1, 'label' => 'B']],
            'entity.bundle bad label type' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 1]],
            'entity.bundle bad description type' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'description' => 1]],
            'entity.bundle bad default_state enum' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'default_state' => 'invalid_state']],
            'entity.bundle bad default_state type' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'default_state' => 1]],
            'entity.bundle bad label_template type' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'label_template' => 123]],
            'entity.bundle label_template too long' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'label_template' => str_repeat('a', 256)]],
            'entity.bundle extra prop' => ['entity.bundle.c.b' => ['entity_type' => 'c', 'id' => 'b', 'label' => 'B', 'extra' => true]],
            // field.storage.*
            'field.storage missing entity_type' => ['field.storage.c.f' => ['name' => 'f', 'type' => 'string']],
            'field.storage bad entity_type type' => ['field.storage.c.f' => ['entity_type' => 1, 'name' => 'f', 'type' => 'string']],
            'field.storage bad name type' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 1, 'type' => 'string']],
            'field.storage bad type type' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 'f', 'type' => 1]],
            'field.storage bad cardinality min' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 'f', 'type' => 'string', 'cardinality' => -5]],
            'field.storage bad cardinality type' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 'f', 'type' => 'string', 'cardinality' => 'many']],
            'field.storage bad settings type' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 'f', 'type' => 'string', 'settings' => ['list']]],
            'field.storage extra prop' => ['field.storage.c.f' => ['entity_type' => 'c', 'name' => 'f', 'type' => 'string', 'extra' => 1]],
            // field.instance.*
            'field.instance missing entity_type' => ['field.instance.c.b.f' => ['bundle' => 'b', 'field_name' => 'f', 'label' => 'F']],
            'field.instance bad entity_type type' => ['field.instance.c.b.f' => ['entity_type' => 1, 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F']],
            'field.instance bad bundle type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 1, 'field_name' => 'f', 'label' => 'F']],
            'field.instance bad field_name type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 1, 'label' => 'F']],
            'field.instance bad label type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 1]],
            'field.instance bad description type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'description' => 1]],
            'field.instance bad required type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'required' => 'yes']],
            'field.instance bad constraints type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'constraints' => ['list']]],
            'field.instance bad api_visible type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'api_visible' => 'yes']],
            'field.instance bad weight string' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'weight' => '10']],
            'field.instance bad weight float' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'weight' => 1.5]],
            'field.instance bad weight null' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'weight' => null]],
            'field.instance bad constraints.unique type' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'constraints' => ['unique' => 'yes']]],
            'field.instance extra prop' => ['field.instance.c.b.f' => ['entity_type' => 'c', 'bundle' => 'b', 'field_name' => 'f', 'label' => 'F', 'unknownProp' => true]],
            'entity.bundle legacy camelCase keys rejected' => ['entity.bundle.c.b' => ['entityType' => 'c', 'id' => 'b', 'label' => 'B', 'defaultState' => 'draft']],
            'field.storage legacy camelCase key rejected' => ['field.storage.c.f' => ['entityType' => 'c', 'name' => 'f', 'type' => 'string']],
            'field.instance legacy camelCase keys rejected' => ['field.instance.c.b.f' => ['entityType' => 'c', 'bundle' => 'b', 'fieldName' => 'f', 'label' => 'F', 'apiVisible' => true]],
        ];

        foreach ($invalidConfigs as $label => $payload) {
            try {
                $configManager->import($payload);
                self::fail(sprintf('Expected ConfigValidationException for "%s".', $label));
            } catch (ConfigValidationException $e) {
                self::assertNotEmpty($e->validationResult()->errors);
            }
        }

        // Atomic import failure: nothing persisted
        self::assertSame([], $storage->listAll());
    }

    public function testRawConfigSetAndImportRejectReservedFieldStorageNamesAndZeroCardinality(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);

        self::assertCount(9, FieldStorageDefinition::RESERVED_FIELD_NAMES);

        foreach (FieldStorageDefinition::RESERVED_FIELD_NAMES as $reservedName) {
            $configName = 'field.storage.content.' . $reservedName;
            $payload = [
                'entity_type' => 'content',
                'name' => $reservedName,
                'type' => 'string',
                'cardinality' => 1,
            ];

            try {
                $configManager->set($configName, $payload);
                self::fail(sprintf('Expected ConfigValidationException from ConfigManager::set() for reserved name "%s".', $reservedName));
            } catch (ConfigValidationException $e) {
                self::assertArrayHasKey('/name', $e->validationResult()->errorsByPath());
            }

            try {
                $configManager->import([$configName => $payload]);
                self::fail(sprintf('Expected ConfigValidationException from ConfigManager::import() for reserved name "%s".', $reservedName));
            } catch (ConfigValidationException $e) {
                self::assertArrayHasKey('/name', $e->validationResult()->errorsByPath());
            }
        }

        // Reject cardinality === 0 via both set() and import()
        $zeroCardinalityPayload = [
            'entity_type' => 'content',
            'name' => 'tags',
            'type' => 'string',
            'cardinality' => 0,
        ];

        try {
            $configManager->set('field.storage.content.tags', $zeroCardinalityPayload);
            self::fail('Expected ConfigValidationException from ConfigManager::set() for cardinality 0.');
        } catch (ConfigValidationException $e) {
            self::assertArrayHasKey('/cardinality', $e->validationResult()->errorsByPath());
        }

        try {
            $configManager->import(['field.storage.content.tags' => $zeroCardinalityPayload]);
            self::fail('Expected ConfigValidationException from ConfigManager::import() for cardinality 0.');
        } catch (ConfigValidationException $e) {
            self::assertArrayHasKey('/cardinality', $e->validationResult()->errorsByPath());
        }

        // Nothing invalid was persisted
        self::assertSame([], $storage->listAll());

        // Non-reserved lookalike names and valid cardinalities (-1, 1, 3) succeed
        $configManager->set('field.storage.content.id_ref', [
            'entity_type' => 'content',
            'name' => 'id_ref',
            'type' => 'string',
            'cardinality' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
        ]);
        $configManager->import([
            'field.storage.content.state_code' => [
                'entity_type' => 'content',
                'name' => 'state_code',
                'type' => 'string',
                'cardinality' => 1,
            ],
            'field.storage.content.created_at_override' => [
                'entity_type' => 'content',
                'name' => 'created_at_override',
                'type' => 'string',
                'cardinality' => 3,
            ],
        ]);

        self::assertSame([
            'field.storage.content.created_at_override',
            'field.storage.content.id_ref',
            'field.storage.content.state_code',
        ], $storage->listAll());
    }

    public function testIntegrityConflictsThrowSchemaConflictAndUnknownFieldTypeExceptions(): void
    {
        $configManager = $this->createConfigManager(new InMemoryConfigStorage());
        $registry = new ConfigEntitySchemaRegistry($configManager);

        // Save bundle without entity type
        try {
            $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
            self::fail('Expected SchemaConflictException when parent entity type is missing.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('parent entity type', $e->getMessage());
        }

        // Save field storage without entity type
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
            self::fail('Expected SchemaConflictException when parent entity type is missing.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('parent entity type', $e->getMessage());
        }

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));

        // Save field storage with unknown field type
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'unknown_field'));
            self::fail('Expected UnknownFieldTypeException for unknown field type.');
        } catch (UnknownFieldTypeException $e) {
            self::assertStringContainsString('unknown_field', $e->getMessage());
            self::assertStringContainsString(
                'Available field types: boolean, color, datetime, email, entity_reference, float, integer, json, slug, string, text, url.',
                $e->getMessage(),
            );
        }

        // Attach field instance without bundle
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        try {
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));
            self::fail('Expected SchemaConflictException when bundle does not exist.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('bundle', $e->getMessage());
        }

        // Attach field instance without field storage
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        try {
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'missing_field', 'Missing'));
            self::fail('Expected SchemaConflictException when field storage does not exist.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('field storage', $e->getMessage());
        }

        // Attach valid instance, then check conflict rules on type change, deleteBundle, deleteEntityType
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'integer'));
            self::fail('Expected SchemaConflictException when changing type of attached storage.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('Cannot change field storage', $e->getMessage());
        }

        try {
            $registry->deleteBundle('content', 'article');
            self::fail('Expected SchemaConflictException when deleting bundle with attached instances.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('still attached', $e->getMessage());
        }

        try {
            $registry->deleteEntityType('content');
            self::fail('Expected SchemaConflictException when deleting entity type with bundles.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('bundle', $e->getMessage());
        }

        $registry->deleteFieldInstance('content', 'article', 'title');
        $registry->deleteBundle('content', 'article');

        try {
            $registry->deleteEntityType('content');
            self::fail('Expected SchemaConflictException when deleting entity type with field storages.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('field storage', $e->getMessage());
        }
    }

    public function testFilteringByEntityTypeAndCorruptStoredConfigHandling(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('taxonomy_term', 'tag', 'Tag'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));

        self::assertCount(1, $registry->listBundles('content'));
        self::assertSame('article', $registry->listBundles('content')[0]->id);
        self::assertCount(1, $registry->listFieldStorages('taxonomy_term'));
        self::assertSame('name', $registry->listFieldStorages('taxonomy_term')[0]->name);
        self::assertNull($registry->getEntityType('missing'));
        self::assertNull($registry->getBundle('content', 'missing'));
        self::assertNull($registry->getFieldStorage('content', 'missing'));
        self::assertNull($registry->getFieldInstance('content', 'article', 'missing'));

        // Updating storage settings (without changing type) succeeds even while attached
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string', settings: ['maxLength' => 120]));
        self::assertSame(120, $registry->getFieldStorage('content', 'title')?->settings['maxLength']);

        // Mismatched id in raw storage raises EntityException
        $storage->write('entity.type.corrupt', ['id' => 'other', 'label' => 'Corrupt']);
        try {
            $registry->getEntityType('corrupt');
            self::fail('Expected EntityException for mismatched id.');
        } catch (EntityException $e) {
            self::assertStringContainsString('mismatched id', $e->getMessage());
        }

        // Changing storage type succeeds when not attached to any bundle
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'unused', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'unused', 'integer'));
        self::assertSame('integer', $registry->getFieldStorage('content', 'unused')?->type);

        // Minimal config hydration uses defaults
        $storage->write('entity.type.minimal', ['id' => 'minimal', 'label' => 'Minimal']);
        $minimalType = $registry->getEntityType('minimal');
        self::assertNotNull($minimalType);
        self::assertSame('', $minimalType->description);
        self::assertTrue($minimalType->revisionable);
        self::assertFalse($minimalType->translatable);

        $storage->write('entity.bundle.minimal.item', ['entity_type' => 'minimal', 'id' => 'item', 'label' => 'Item']);
        $minimalBundle = $registry->getBundle('minimal', 'item');
        self::assertNotNull($minimalBundle);
        self::assertSame(WorkflowState::Draft, $minimalBundle->defaultState);

        $storage->write('field.storage.minimal.code', ['entity_type' => 'minimal', 'name' => 'code', 'type' => 'string']);
        $minimalStorage = $registry->getFieldStorage('minimal', 'code');
        self::assertNotNull($minimalStorage);
        self::assertSame(1, $minimalStorage->cardinality);
        self::assertSame([], $minimalStorage->settings);

        $storage->write('field.instance.minimal.item.code', [
            'entity_type' => 'minimal',
            'bundle' => 'item',
            'field_name' => 'code',
            'label' => 'Code',
        ]);
        $minimalInstance = $registry->getFieldInstance('minimal', 'item', 'code');
        self::assertNotNull($minimalInstance);
        self::assertFalse($minimalInstance->required);
        self::assertNull($minimalInstance->defaultValue);
        self::assertSame([], $minimalInstance->constraints);
        self::assertTrue($minimalInstance->apiVisible);
        self::assertSame(0, $minimalInstance->weight);

        // Corrupt stored config triggers EntityException
        $storage->write('entity.type.bad_bool', ['id' => 'bad_bool', 'label' => 'Bad', 'revisionable' => 'yes']);
        try {
            $registry->getEntityType('bad_bool');
            self::fail('Expected EntityException for invalid bool.');
        } catch (EntityException $e) {
            self::assertStringContainsString('boolean', $e->getMessage());
        }
        $storage->delete('entity.type.bad_bool');
        $storage->delete('entity.type.corrupt');

        // Multiple entity types & prefix boundary isolation (e.g., 'user' vs 'user_profile')
        $registry->saveEntityType(new EntityTypeDefinition('user', 'User'));
        $registry->saveEntityType(new EntityTypeDefinition('user_profile', 'User Profile'));
        self::assertCount(5, $registry->listEntityTypes());
        $registry->saveBundle(new BundleDefinition('user', 'account', 'Account'));
        $registry->saveBundle(new BundleDefinition('user_profile', 'bio', 'Bio'));
        $registry->saveFieldStorage(new FieldStorageDefinition('user', 'bio_text', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('user_profile', 'bio_text', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('user_profile', 'bio', 'bio_text', 'Bio Text'));
        self::assertCount(1, $registry->listBundles('user'));
        self::assertCount(1, $registry->listFieldStorages('user'));
        // Deleting 'user.bio_text' must NOT conflict with 'user_profile.bio.bio_text'
        $registry->deleteFieldStorage('user', 'bio_text');
        self::assertNull($registry->getFieldStorage('user', 'bio_text'));

        // Sorted conflict bundle names when multiple bundles attach the same storage
        $registry->saveBundle(new BundleDefinition('content', 'zeta', 'Zeta'));
        $registry->saveBundle(new BundleDefinition('content', 'alpha', 'Alpha'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'zeta', 'title', 'Title'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'alpha', 'title', 'Title'));
        try {
            $registry->deleteFieldStorage('content', 'title');
            self::fail('Expected SchemaConflictException listing sorted bundles.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('alpha, article, zeta', $e->getMessage());
        }

        // Prefix boundary on listFieldInstances ('art' vs 'article')
        $registry->saveBundle(new BundleDefinition('content', 'art', 'Art'));
        self::assertSame([], $registry->listFieldInstances('content', 'art'));

        // Custom FieldTypeRegistry injection is respected
        $restrictedRegistry = new ConfigEntitySchemaRegistry($configManager, new FieldTypeRegistry([new StringFieldType()]));
        try {
            $restrictedRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'count', 'integer'));
            self::fail('Expected UnknownFieldTypeException with restricted FieldTypeRegistry.');
        } catch (UnknownFieldTypeException $e) {
            self::assertStringContainsString('integer', $e->getMessage());
            self::assertStringContainsString('Available field types: string.', $e->getMessage());
        }

        // Mismatched bundle / storage / instance identifiers
        $storage->write('entity.bundle.content.mismatch', ['entity_type' => 'content', 'id' => 'other', 'label' => 'M']);
        try {
            $registry->getBundle('content', 'mismatch');
            self::fail('Expected EntityException for bundle mismatch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('mismatched entityType/id', $e->getMessage());
        }

        $storage->write('field.storage.content.mismatch', ['entity_type' => 'content', 'name' => 'other', 'type' => 'string']);
        try {
            $registry->getFieldStorage('content', 'mismatch');
            self::fail('Expected EntityException for storage mismatch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('mismatched entityType/name', $e->getMessage());
        }

        $storage->write('field.instance.content.article.mismatch', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'other',
            'label' => 'M',
        ]);
        try {
            $registry->getFieldInstance('content', 'article', 'mismatch');
            self::fail('Expected EntityException for instance mismatch.');
        } catch (EntityException $e) {
            self::assertStringContainsString('mismatched identifiers', $e->getMessage());
        }

        // Invalid machine names rejected on get/delete/list methods
        $invalidCalls = [
            static fn() => $registry->getEntityType('Bad'),
            static fn() => $registry->deleteEntityType('Bad'),
            static fn() => $registry->getBundle('Bad', 'article'),
            static fn() => $registry->getBundle('content', 'Bad'),
            static fn() => $registry->deleteBundle('Bad', 'article'),
            static fn() => $registry->deleteBundle('content', 'Bad'),
            static fn() => $registry->listBundles('Bad'),
            static fn() => $registry->getFieldStorage('Bad', 'title'),
            static fn() => $registry->getFieldStorage('content', 'Bad'),
            static fn() => $registry->deleteFieldStorage('Bad', 'title'),
            static fn() => $registry->deleteFieldStorage('content', 'Bad'),
            static fn() => $registry->listFieldStorages('Bad'),
            static fn() => $registry->getFieldInstance('Bad', 'article', 'title'),
            static fn() => $registry->getFieldInstance('content', 'Bad', 'title'),
            static fn() => $registry->getFieldInstance('content', 'article', 'Bad'),
            static fn() => $registry->deleteFieldInstance('Bad', 'article', 'title'),
            static fn() => $registry->deleteFieldInstance('content', 'Bad', 'title'),
            static fn() => $registry->deleteFieldInstance('content', 'article', 'Bad'),
            static fn() => $registry->listFieldInstances('Bad', 'article'),
            static fn() => $registry->listFieldInstances('content', 'Bad'),
        ];

        foreach ($invalidCalls as $call) {
            try {
                $call();
                self::fail('Expected EntityException for invalid machine name.');
            } catch (EntityException) {
            }
        }
    }

    public function testBundleLabelTemplateRoundTripUpdateClearAndLegacyCompatibility(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));

        // 1. Save bundle with labelTemplate
        $person = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: '{first_name} {last_name}',
        );
        $registry->saveBundle($person);

        $loaded = $registry->getBundle('content', 'person');
        self::assertNotNull($loaded);
        self::assertSame('{first_name} {last_name}', $loaded->labelTemplate);

        // 2. Update labelTemplate
        $updated = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: '{last_name}, {first_name}',
        );
        $registry->saveBundle($updated);
        self::assertSame('{last_name}, {first_name}', $registry->getBundle('content', 'person')?->labelTemplate);

        // 3. Clear labelTemplate to null
        $cleared = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: null,
        );
        $registry->saveBundle($cleared);
        $reloadedCleared = $registry->getBundle('content', 'person');
        self::assertNotNull($reloadedCleared);
        self::assertNull($reloadedCleared->labelTemplate);
        self::assertArrayNotHasKey('label_template', $storage->read('entity.bundle.content.person') ?? []);

        // 4. Legacy config without label_template and config with explicit null label_template both import & hydrate cleanly
        $configManager->import([
            'entity.type.content' => [
                'id' => 'content',
                'label' => 'Content',
            ],
            'entity.bundle.content.legacy' => [
                'entity_type' => 'content',
                'id' => 'legacy',
                'label' => 'Legacy',
            ],
            'entity.bundle.content.explicit_null' => [
                'entity_type' => 'content',
                'id' => 'explicit_null',
                'label' => 'Explicit Null',
                'label_template' => null,
            ],
            'entity.bundle.content.with_tpl' => [
                'entity_type' => 'content',
                'id' => 'with_tpl',
                'label' => 'With Template',
                'label_template' => '{sku} — {title}',
            ],
        ]);

        self::assertNull($registry->getBundle('content', 'legacy')?->labelTemplate);
        self::assertNull($registry->getBundle('content', 'explicit_null')?->labelTemplate);
        self::assertSame('{sku} — {title}', $registry->getBundle('content', 'with_tpl')?->labelTemplate);

        // 5. Corrupt non-string label_template in raw storage throws EntityException
        $storage->write('entity.bundle.content.corrupt_tpl', [
            'entity_type' => 'content',
            'id' => 'corrupt_tpl',
            'label' => 'Corrupt',
            'label_template' => ['not-a-string'],
        ]);

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('label_template');
        $registry->getBundle('content', 'corrupt_tpl');
    }

    public function testSaveFieldStorageAndFieldInstanceRejectMalformedStringPatternsWithoutPersisting(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));

        // Malformed pattern on new field storage fails without writing config.
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'string', settings: ['pattern' => '[unclosed']));
            self::fail('Expected EntityException for malformed pattern on saveFieldStorage.');
        } catch (EntityException $e) {
            self::assertStringContainsString('[unclosed', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.storage.content.code'));

        // Save valid storage, then verify update with malformed pattern fails without overwriting.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'string', settings: ['pattern' => '^[a-z]+/[0-9]+$']));
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'string', settings: ['pattern' => '*invalid']));
            self::fail('Expected EntityException for malformed pattern on storage update.');
        } catch (EntityException $e) {
            self::assertStringContainsString('*invalid', $e->getMessage());
        }
        self::assertSame('^[a-z]+/[0-9]+$', $registry->getFieldStorage('content', 'code')?->settings['pattern'] ?? null);

        // Malformed pattern on new field instance fails without writing config.
        try {
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'code', 'Code', constraints: ['pattern' => '(abc']));
            self::fail('Expected EntityException for malformed pattern on saveFieldInstance.');
        } catch (EntityException $e) {
            self::assertStringContainsString('(abc', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.instance.content.article.code'));

        // Save valid instance, then verify update with malformed pattern fails without overwriting.
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'code', 'Code', constraints: ['pattern' => '^[a-z]+#[0-9]+$']));
        try {
            $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'code', 'Code', constraints: ['pattern' => 'abc\\']));
            self::fail('Expected EntityException for malformed pattern on instance update.');
        } catch (EntityException $e) {
            self::assertStringContainsString('abc\\', $e->getMessage());
        }
        self::assertSame('^[a-z]+#[0-9]+$', $registry->getFieldInstance('content', 'article', 'code')?->constraints['pattern'] ?? null);
    }

    public function testFieldInstanceWeightSchemaPersistenceSortingAndLegacyCompatibility(): void
    {
        // Schema provider declares weight as integer with default 0.
        $providerSchema = (new FieldInstanceConfigSchemaProvider())->schema();
        /** @var array<string, array<string, mixed>> $providerProps */
        $providerProps = $providerSchema['properties'];
        self::assertSame(['type' => 'integer', 'default' => 0], $providerProps['weight']);

        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        // Existing field.instance.* config without weight imports and loads cleanly with weight === 0.
        $configManager->import([
            'entity.type.content' => ['id' => 'content', 'label' => 'Content'],
            'entity.bundle.content.article' => ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            'field.storage.content.body' => ['entity_type' => 'content', 'name' => 'body', 'type' => 'text'],
            'field.storage.content.alpha' => ['entity_type' => 'content', 'name' => 'alpha', 'type' => 'string'],
            'field.storage.content.zeta' => ['entity_type' => 'content', 'name' => 'zeta', 'type' => 'string'],
            'field.storage.content.title' => ['entity_type' => 'content', 'name' => 'title', 'type' => 'string'],
            'field.storage.content.slug' => ['entity_type' => 'content', 'name' => 'slug', 'type' => 'slug'],
            'field.instance.content.article.zeta' => [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'zeta',
                'label' => 'Zeta',
            ],
        ]);

        $legacyZeta = $registry->getFieldInstance('content', 'article', 'zeta');
        self::assertNotNull($legacyZeta);
        self::assertSame(0, $legacyZeta->weight);

        // Save negative, zero, and positive weights and verify round-trip + deterministic ordering.
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'body', 'Body', weight: 25));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'alpha', 'Alpha', weight: 0));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', weight: -10));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', weight: -5));

        self::assertSame(-10, $registry->getFieldInstance('content', 'article', 'title')?->weight);
        self::assertSame(-5, $registry->getFieldInstance('content', 'article', 'slug')?->weight);
        self::assertSame(0, $registry->getFieldInstance('content', 'article', 'alpha')?->weight);
        self::assertSame(25, $registry->getFieldInstance('content', 'article', 'body')?->weight);
        self::assertSame(-10, ($storage->read('field.instance.content.article.title') ?? [])['weight'] ?? null);
        self::assertSame(25, ($storage->read('field.instance.content.article.body') ?? [])['weight'] ?? null);

        $listed = $registry->listFieldInstances('content', 'article');
        self::assertSame(
            ['title', 'slug', 'alpha', 'zeta', 'body'],
            array_map(static fn(FieldInstanceDefinition $d): string => $d->fieldName, $listed),
        );
        self::assertSame(
            [-10, -5, 0, 0, 25],
            array_map(static fn(FieldInstanceDefinition $d): int => $d->weight, $listed),
        );

        // Tie-breaking by fieldName ASC is enforced even when underlying storage returns keys unsorted.
        $unsortedStorage = new class implements ConfigStorageInterface {
            /** @var array<string, array<string, mixed>> */
            private array $items = [
                'field.instance.content.article.zeta' => [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => 'zeta',
                    'label' => 'Zeta',
                    'weight' => 0,
                ],
                'field.instance.content.article.alpha' => [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'field_name' => 'alpha',
                    'label' => 'Alpha',
                    'weight' => 0,
                ],
            ];

            public function exists(string $name): bool
            {
                return array_key_exists($name, $this->items);
            }

            public function read(string $name): ?array
            {
                return $this->items[$name] ?? null;
            }

            public function write(string $name, array $data): void
            {
                $this->items[$name] = $data;
            }

            public function delete(string $name): void
            {
                unset($this->items[$name]);
            }

            public function listAll(string $prefix = ''): array
            {
                return array_keys($this->readAll($prefix));
            }

            public function readAll(string $prefix = ''): array
            {
                $result = [];
                foreach ($this->items as $name => $data) {
                    if ($prefix === '' || str_starts_with($name, $prefix)) {
                        $result[$name] = $data;
                    }
                }

                return $result;
            }
        };

        $unsortedRegistry = new ConfigEntitySchemaRegistry($this->createConfigManager($unsortedStorage));
        self::assertSame(
            ['alpha', 'zeta'],
            array_map(
                static fn(FieldInstanceDefinition $d): string => $d->fieldName,
                $unsortedRegistry->listFieldInstances('content', 'article'),
            ),
        );

        // Corrupt non-integer weight in raw storage throws EntityException.
        $storage->write('field.instance.content.article.bad_weight', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'bad_weight',
            'label' => 'Bad Weight',
            'weight' => 'not_an_int',
        ]);
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('weight');
        $registry->getFieldInstance('content', 'article', 'bad_weight');
    }

    public function testUniqueConstraintSchemaValidationEligibilityAndStorageMutationGuards(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();

        // Register an ineligible custom type to verify allowlist behavior alongside built-in scalar types.
        $fieldTypes->register(new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'custom_blob';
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
                return $value;
            }
        });

        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('content', 'page', 'Page'));

        // 1. All allowlisted single-value scalar types accept unique: true and round-trip cleanly.
        foreach (['slug', 'string', 'integer', 'entity_reference', 'url', 'email', 'color'] as $eligibleType) {
            $fieldName = 'u_' . $eligibleType;
            $settings = $eligibleType === 'entity_reference' ? ['target_entity_type' => 'content'] : [];
            $registry->saveFieldStorage(new FieldStorageDefinition('content', $fieldName, $eligibleType, cardinality: 1, settings: $settings));
            $registry->saveFieldInstance(new FieldInstanceDefinition(
                entityType: 'content',
                bundle: 'article',
                fieldName: $fieldName,
                label: ucfirst($eligibleType),
                constraints: ['unique' => true],
            ));

            $loaded = $registry->getFieldInstance('content', 'article', $fieldName);
            self::assertNotNull($loaded);
            self::assertTrue($loaded->isUnique());
        }

        // 2. All ineligible built-in and custom field types are rejected with SchemaConflictException.
        foreach (['text', 'json', 'boolean', 'float', 'datetime', 'custom_blob'] as $ineligibleType) {
            $fieldName = 'bad_' . $ineligibleType;
            $registry->saveFieldStorage(new FieldStorageDefinition('content', $fieldName, $ineligibleType, cardinality: 1));

            try {
                $registry->saveFieldInstance(new FieldInstanceDefinition(
                    entityType: 'content',
                    bundle: 'article',
                    fieldName: $fieldName,
                    label: ucfirst($ineligibleType),
                    constraints: ['unique' => true],
                ));
                self::fail(sprintf('Expected SchemaConflictException for unique "%s" field.', $ineligibleType));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString($ineligibleType, $e->getMessage());
                self::assertStringContainsString('not eligible for unique constraints', $e->getMessage());
            }

            self::assertFalse($storage->exists('field.instance.content.article.' . $fieldName));

            // Non-unique attachment on the same ineligible type succeeds.
            $registry->saveFieldInstance(new FieldInstanceDefinition(
                entityType: 'content',
                bundle: 'article',
                fieldName: $fieldName,
                label: ucfirst($ineligibleType),
                constraints: ['unique' => false],
            ));
            self::assertFalse($registry->getFieldInstance('content', 'article', $fieldName)?->isUnique());
        }

        // 3. Multi-value storages (cardinality: 2 and cardinality: -1) reject unique: true.
        foreach ([2 => 'multi_two', FieldStorageDefinition::UNLIMITED_CARDINALITY => 'multi_unlimited'] as $cardinality => $fieldName) {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', $fieldName, 'string', cardinality: $cardinality));

            try {
                $registry->saveFieldInstance(new FieldInstanceDefinition(
                    entityType: 'content',
                    bundle: 'article',
                    fieldName: $fieldName,
                    label: 'Multi',
                    constraints: ['unique' => true],
                ));
                self::fail(sprintf('Expected SchemaConflictException for unique field with cardinality %d.', $cardinality));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString((string) $cardinality, $e->getMessage());
                self::assertStringContainsString('cardinality 1', $e->getMessage());
            }

            self::assertFalse($storage->exists('field.instance.content.article.' . $fieldName));
        }

        // 4. Mutating an existing storage's cardinality to 2 or -1 while a unique instance is attached is rejected.
        $registry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'page',
            fieldName: 'u_string',
            label: 'Page String',
            constraints: ['unique' => false],
        ));

        foreach ([2, FieldStorageDefinition::UNLIMITED_CARDINALITY] as $newCardinality) {
            try {
                $registry->saveFieldStorage(new FieldStorageDefinition('content', 'u_string', 'string', cardinality: $newCardinality));
                self::fail(sprintf('Expected SchemaConflictException when changing cardinality to %d with unique instance attached.', $newCardinality));
            } catch (SchemaConflictException $e) {
                self::assertStringContainsString('article', $e->getMessage());
                self::assertStringNotContainsString('page', $e->getMessage());
                self::assertStringContainsString((string) $newCardinality, $e->getMessage());
            }

            self::assertSame(1, $registry->getFieldStorage('content', 'u_string')?->cardinality);
        }

        // Changing storage type from string to text while unique instance is attached is also rejected.
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'u_string', 'text', cardinality: 1));
            self::fail('Expected SchemaConflictException when changing type while unique instance is attached.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('article', $e->getMessage());
        }

        // If raw config already has an ineligible type + unique instance, updating storage settings still blocks.
        $storage->write('field.storage.content.legacy_text', [
            'entity_type' => 'content',
            'name' => 'legacy_text',
            'type' => 'text',
            'cardinality' => 1,
            'settings' => [],
        ]);
        $storage->write('field.instance.content.article.legacy_text', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'legacy_text',
            'label' => 'Legacy Text',
            'constraints' => ['unique' => true],
        ]);
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'legacy_text', 'text', cardinality: 1, settings: ['maxLength' => 500]));
            self::fail('Expected SchemaConflictException when saving ineligible storage type while unique instance is attached.');
        } catch (SchemaConflictException $e) {
            self::assertStringContainsString('article', $e->getMessage());
            self::assertStringContainsString('legacy_text', $e->getMessage());
        }

        // Updating cardinality succeeds when ONLY non-unique instances are attached.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'non_unique_code', 'string', cardinality: 1));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'non_unique_code', 'Code'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'non_unique_code', 'string', cardinality: 3));
        self::assertSame(3, $registry->getFieldStorage('content', 'non_unique_code')?->cardinality);

        // Updating settings (keeping cardinality 1 and eligible type) succeeds even when unique instance is attached.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'u_string', 'string', cardinality: 1, settings: ['maxLength' => 120]));
        self::assertSame(120, $registry->getFieldStorage('content', 'u_string')?->settings['maxLength']);

        // ConfigManager import accepts boolean unique: true/false.
        $configManager->import([
            'entity.type.content' => ['id' => 'content', 'label' => 'Content'],
            'entity.bundle.content.article' => ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            'field.storage.content.imported_slug' => ['entity_type' => 'content', 'name' => 'imported_slug', 'type' => 'slug'],
            'field.instance.content.article.imported_slug' => [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'imported_slug',
                'label' => 'Imported Slug',
                'constraints' => ['unique' => true, 'maxLength' => 64],
            ],
        ]);
        self::assertTrue($registry->getFieldInstance('content', 'article', 'imported_slug')?->isUnique());
    }

    public function testSaveFieldStorageRejectsInvalidUrlAndEmailSettingsEarly(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition(
                entityType: 'content',
                name: 'website',
                type: 'url',
                settings: ['allowed_schemes' => ['javascript']],
            ));
            self::fail('Expected EntityException for dangerous URL scheme on saveFieldStorage.');
        } catch (EntityException $e) {
            self::assertStringContainsString('javascript', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.storage.content.website'));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition(
                entityType: 'content',
                name: 'contact_email',
                type: 'email',
                settings: ['minLength' => 30, 'maxLength' => 10],
            ));
            self::fail('Expected EntityException for inverted email length bounds on saveFieldStorage.');
        } catch (EntityException $e) {
            self::assertStringContainsString('minLength', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.storage.content.contact_email'));
    }

    public function testIndexedStringMappedFieldsEnforceVarchar255MaxLengthInvariant(): void
    {
        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $registry = new ConfigEntitySchemaRegistry($configManager);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('content', 'page', 'Page'));

        // 1. Indexed url without maxLength is rejected fail-fast (url remains unbounded by default).
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition(
                entityType: 'content',
                name: 'unbounded_url',
                type: 'url',
                settings: ['indexed' => true],
            ));
            self::fail('Expected EntityException for unbounded indexed url field.');
        } catch (EntityException $e) {
            self::assertStringContainsString('maxLength', $e->getMessage());
            self::assertStringContainsString('255', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.storage.content.unbounded_url'));

        // 2. Indexed string, url, slug, and email with maxLength > 255 are rejected fail-fast.
        foreach (['string', 'url', 'slug', 'email'] as $type) {
            $name = 'over255_' . $type;
            try {
                $registry->saveFieldStorage(new FieldStorageDefinition(
                    entityType: 'content',
                    name: $name,
                    type: $type,
                    settings: ['indexed' => true, 'maxLength' => 256],
                ));
                self::fail(sprintf('Expected EntityException for indexed %s with maxLength=256.', $type));
            } catch (EntityException $e) {
                self::assertStringContainsString('256', $e->getMessage());
                self::assertStringContainsString('255', $e->getMessage());
            }
            self::assertFalse($storage->exists('field.storage.content.' . $name));
        }

        // 3. Indexed string (255), slug (255), and email (254) succeed with omitted maxLength, and explicit <= 255 succeeds for all bounded types.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_string_default', 'string', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_slug_default', 'slug', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_email_default', 'email', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_string_255', 'string', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_slug_255', 'slug', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_url_255', 'url', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_email_255', 'email', settings: ['indexed' => true, 'maxLength' => 255]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_color', 'color', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_datetime', 'datetime', settings: ['indexed' => true]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'idx_views', 'integer', settings: ['indexed' => true]));

        // 4. Unindexed fields may omit maxLength or exceed 255 freely.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'plain_string_500', 'string', settings: ['indexed' => false, 'maxLength' => 500]));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'plain_url', 'url'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'plain_slug', 'slug'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'plain_email', 'email'));

        // 5. FieldInstanceDefinition overrides exceeding 255 on indexed storages are rejected; clearing maxLength to null is rejected on unbounded url.
        foreach (['idx_string_default', 'idx_slug_default', 'idx_slug_255', 'idx_url_255', 'idx_email_default', 'idx_email_255'] as $fieldName) {
            try {
                $registry->saveFieldInstance(new FieldInstanceDefinition(
                    entityType: 'content',
                    bundle: 'article',
                    fieldName: $fieldName,
                    label: 'Overbound',
                    constraints: ['maxLength' => 256],
                ));
                self::fail(sprintf('Expected EntityException for instance maxLength=256 on indexed %s.', $fieldName));
            } catch (EntityException $e) {
                self::assertStringContainsString('256', $e->getMessage());
            }
            self::assertFalse($storage->exists('field.instance.content.article.' . $fieldName));
        }

        // Clearing storage maxLength with explicit null on instance for unbounded url is rejected.
        try {
            $registry->saveFieldInstance(new FieldInstanceDefinition(
                entityType: 'content',
                bundle: 'article',
                fieldName: 'idx_url_255',
                label: 'Unbounded Override',
                constraints: ['maxLength' => null],
            ));
            self::fail('Expected EntityException for instance maxLength=null on indexed idx_url_255.');
        } catch (EntityException $e) {
            self::assertStringContainsString('maxLength', $e->getMessage());
        }

        // Valid default and <= 255 instance attachments succeed.
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'idx_string_default', 'Title', constraints: ['maxLength' => 255]));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'idx_slug_default', 'Slug'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'idx_email_default', 'Email'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'idx_url_255', 'URL', constraints: ['maxLength' => 200]));

        // 6. Toggling an existing unindexed storage to indexed=true fails if an attached instance has maxLength > 255.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'later_indexed', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'later_indexed',
            label: 'Long Summary',
            constraints: ['maxLength' => 300],
        ));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition(
                entityType: 'content',
                name: 'later_indexed',
                type: 'string',
                settings: ['indexed' => true],
            ));
            self::fail('Expected EntityException when enabling indexed=true while an attached instance has maxLength=300.');
        } catch (EntityException $e) {
            self::assertStringContainsString('300', $e->getMessage());
            self::assertStringContainsString('content.article.later_indexed', $e->getMessage());
        }
        self::assertFalse($registry->getFieldStorage('content', 'later_indexed')?->isIndexed());

        // 7. applySchemaBatch enforces the same invariant on dry-run and live for storages, incoming instances, and existing instances.
        foreach ([true, false] as $dryRun) {
            try {
                $registry->applySchemaBatch(
                    fieldStorages: [new FieldStorageDefinition('content', 'batch_bad_url', 'url', settings: ['indexed' => true])],
                    dryRun: $dryRun,
                );
                self::fail('Expected EntityException in applySchemaBatch for unbounded indexed url.');
            } catch (EntityException $e) {
                self::assertStringContainsString('maxLength', $e->getMessage());
            }

            try {
                $registry->applySchemaBatch(
                    fieldInstances: [new FieldInstanceDefinition('content', 'page', 'idx_url_255', 'Bad Page URL', constraints: ['maxLength' => 300])],
                    dryRun: $dryRun,
                );
                self::fail('Expected EntityException in applySchemaBatch for indexed instance maxLength=300.');
            } catch (EntityException $e) {
                self::assertStringContainsString('300', $e->getMessage());
            }

            try {
                $registry->applySchemaBatch(
                    fieldStorages: [new FieldStorageDefinition('content', 'later_indexed', 'string', settings: ['indexed' => true])],
                    dryRun: $dryRun,
                );
                self::fail('Expected EntityException in applySchemaBatch when enabling indexed=true on storage with maxLength=300 instance.');
            } catch (EntityException $e) {
                self::assertStringContainsString('300', $e->getMessage());
            }
        }
    }

    public function testSaveFieldStorageValidatesAllBuiltInCustomTypesAndAttachedInstancesOnUpdate(): void
    {
        $customFieldType = new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'custom_code';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                $prefix = $instance->constraints['prefix'] ?? $storage->settings['prefix'] ?? null;
                if ($prefix !== null && (!is_string($prefix) || $prefix === '')) {
                    throw new EntityException('Setting "prefix" must be a non-empty string.');
                }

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
                return $value;
            }
        };

        $storage = new InMemoryConfigStorage();
        $configManager = $this->createConfigManager($storage);
        $fieldTypes = FieldTypeRegistry::withBuiltInTypes();
        $fieldTypes->register($customFieldType);
        $registry = new ConfigEntitySchemaRegistry($configManager, $fieldTypes);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));

        // 1. Custom FieldTypeInterface storage settings validated on saveFieldStorage().
        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'custom_code', settings: ['prefix' => '']));
            self::fail('Expected EntityException for invalid custom field storage settings.');
        } catch (EntityException $e) {
            self::assertStringContainsString('prefix', $e->getMessage());
        }
        self::assertFalse($storage->exists('field.storage.content.code'));

        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'custom_code', settings: ['prefix' => 'SKU-']));
        self::assertTrue($storage->exists('field.storage.content.code'));

        // 2. Re-validating attached instances on unindexed storage updates prevents breaking existing bundles.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'score', 'integer'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'score', 'Score', constraints: ['minimum' => 10]));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'score', 'integer', settings: ['maximum' => 5]));
            self::fail('Expected EntityException when updating integer storage conflicts with attached instance minimum=10.');
        } catch (EntityException $e) {
            self::assertStringContainsString('minimum', $e->getMessage());
        }
        self::assertSame([], $registry->getFieldStorage('content', 'score')?->settings);

        // 3. Updating entity_reference storage to remove target_entity_type fails if an attached instance relies on it.
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'author_ref', 'entity_reference', settings: ['target_entity_type' => 'content']));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'author_ref', 'Author'));

        try {
            $registry->saveFieldStorage(new FieldStorageDefinition('content', 'author_ref', 'entity_reference', settings: []));
            self::fail('Expected EntityException when clearing storage target_entity_type breaks attached instance.');
        } catch (EntityException $e) {
            self::assertStringContainsString('target_entity_type', $e->getMessage());
        }
        self::assertSame('content', $registry->getFieldStorage('content', 'author_ref')?->settings['target_entity_type'] ?? null);
    }

    private function createConfigManager(ConfigStorageInterface $storage): ConfigManager
    {
        $clock = new SystemClock(new DateTimeZone('UTC'));
        $snapshotStore = new InMemorySnapshotStore($clock);

        return new ConfigManager(
            storage: $storage,
            snapshotStore: $snapshotStore,
            schemaValidator: new JsonSchemaValidator(),
            schemaProviders: ConfigEntitySchemaRegistry::schemaProviders(),
            differ: new ConfigDiffer(),
            eventDispatcher: new EventDispatcher(new ListenerProvider()),
            clock: $clock,
        );
    }
}
