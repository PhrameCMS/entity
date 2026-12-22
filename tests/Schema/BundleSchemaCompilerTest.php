<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Schema;

use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PHPUnit\Framework\TestCase;

final class BundleSchemaCompilerTest extends TestCase
{
    public function testCompileProducesValidSchemaWithRequiredDefaultsAndAdditionalPropertiesFalse(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'status_note', 'string'));

        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'title',
            label: 'Title',
            description: 'Headline for the article',
            required: true,
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'URL Slug',
            required: true,
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'status_note',
            label: 'Status Note',
            required: false,
            defaultValue: 'Pending review',
        ));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $compiler);

        $compiled = $compiler->compile('content', 'article');

        self::assertSame(BundleSchemaCompiler::JSON_SCHEMA_DRAFT, $compiled['$schema']);
        self::assertSame('Article', $compiled['title']);
        self::assertSame('Editorial articles', $compiled['description']);
        self::assertSame('object', $compiled['type']);
        self::assertFalse($compiled['additionalProperties']);
        self::assertSame(['slug', 'title'], $compiled['required']);
        self::assertArrayNotHasKey('x-phrame-label-template', $compiled);

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $compiled['properties'];
        self::assertSame(['slug', 'status_note', 'title'], array_keys($properties));
        self::assertSame('Title', $properties['title']['title']);
        self::assertSame('Headline for the article', $properties['title']['description']);
        self::assertSame(0, $properties['title']['x-phrame-weight']);
        self::assertSame(0, $properties['slug']['x-phrame-weight']);
        self::assertSame(0, $properties['status_note']['x-phrame-weight']);
        self::assertArrayNotHasKey('default', $properties['title']);
        self::assertSame('Pending review', $properties['status_note']['default']);

        $validator = new JsonSchemaValidator();
        self::assertTrue($validator->validate(['title' => 'Hello', 'slug' => 'hello'], $compiled)->isValid());

        $missingRequired = $validator->validate(['title' => 'Hello'], $compiled);
        self::assertFalse($missingRequired->isValid());
        self::assertSame('required', $missingRequired->errors[0]->keyword);

        $extraField = $validator->validate([
            'title' => 'Hello',
            'slug' => 'hello',
            'unknown' => 'nope',
        ], $compiled);
        self::assertFalse($extraField->isValid());
        self::assertSame('additionalProperties', $extraField->errors[0]->keyword);
    }

    public function testCardinalityOneVsBoundedVsUnlimited(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'subtitle',
            type: 'string',
            cardinality: 1,
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'tags',
            type: 'entity_reference',
            cardinality: 3,
            settings: ['target_entity_type' => 'taxonomy_term'],
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'links',
            type: 'slug',
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        ));

        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'subtitle',
            label: 'Subtitle',
            required: true,
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'tags',
            label: 'Tags',
            required: true,
            defaultValue: ['news'],
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'links',
            label: 'Links',
            required: false,
        ));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        $compiled = $compiler->compile('content', 'article');

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $compiled['properties'];
        self::assertSame('string', $properties['subtitle']['type']);
        self::assertSame('array', $properties['tags']['type']);
        self::assertSame(1, $properties['tags']['minItems']);
        self::assertSame(3, $properties['tags']['maxItems']);
        self::assertSame(['news'], $properties['tags']['default']);

        self::assertSame('array', $properties['links']['type']);
        self::assertArrayNotHasKey('minItems', $properties['links']);
        self::assertArrayNotHasKey('maxItems', $properties['links']);

        $validator = new JsonSchemaValidator();

        self::assertTrue($validator->validate([
            'subtitle' => 'Sub',
            'tags' => ['t1', 't2', 't3'],
            'links' => ['a', 'b', 'c', 'd', 'e'],
        ], $compiled)->isValid());

        self::assertTrue($validator->validate([
            'subtitle' => 'Sub',
            'tags' => ['t1'],
            'links' => [],
        ], $compiled)->isValid());

        $singlePassedArray = $validator->validate([
            'subtitle' => ['Sub'],
            'tags' => ['t1'],
        ], $compiled);
        self::assertFalse($singlePassedArray->isValid());

        $tooManyTags = $validator->validate([
            'subtitle' => 'Sub',
            'tags' => ['t1', 't2', 't3', 't4'],
        ], $compiled);
        self::assertFalse($tooManyTags->isValid());
        self::assertSame('maxItems', $tooManyTags->errors[0]->keyword);

        $emptyRequiredTags = $validator->validate([
            'subtitle' => 'Sub',
            'tags' => [],
        ], $compiled);
        self::assertFalse($emptyRequiredTags->isValid());
        self::assertSame('minItems', $emptyRequiredTags->errors[0]->keyword);

        $invalidItemInArray = $validator->validate([
            'subtitle' => 'Sub',
            'tags' => ['t1'],
            'links' => ['valid-slug', 'Invalid/Slug'],
        ], $compiled);
        self::assertFalse($invalidItemInArray->isValid());
        self::assertSame('/links/1', $invalidItemInArray->errors[0]->path);
    }

    public function testBundleSchemaAlterEventAllowsListenersToExtendAndStopPropagation(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));

        $listenerProvider = new ListenerProvider();
        $secondListenerCalled = false;

        $listenerProvider->addListener(
            BundleSchemaAlterEvent::class,
            static function (BundleSchemaAlterEvent $event): void {
                $event->schema['x-bundle-state'] = $event->bundle->defaultState->value;
                /** @var array<string, mixed> $properties */
                $properties = $event->schema['properties'];
                $properties['computed_tag'] = ['type' => 'string'];
                $event->schema['properties'] = $properties;
                $event->stopPropagation();
            },
            priority: 10,
        );

        $listenerProvider->addListener(
            BundleSchemaAlterEvent::class,
            static function (BundleSchemaAlterEvent $event) use (&$secondListenerCalled): void {
                $secondListenerCalled = true;
                $event->schema['x-should-not-run'] = true;
            },
            priority: 0,
        );

        $compiler = new BundleSchemaCompiler(
            $schemaRegistry,
            FieldTypeRegistry::withBuiltInTypes(),
            new EventDispatcher($listenerProvider),
        );

        $compiled = $compiler->compile('content', 'article');

        self::assertFalse($secondListenerCalled);
        self::assertSame('draft', $compiled['x-bundle-state']);
        self::assertArrayNotHasKey('x-should-not-run', $compiled);

        /** @var array<string, mixed> $properties */
        $properties = $compiled['properties'];
        self::assertArrayHasKey('computed_tag', $properties);
    }

    public function testCompileAllReturnsNestedMapByEntityTypeAndBundle(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveEntityType(new EntityTypeDefinition('taxonomy_term', 'Taxonomy Term'));
        $schemaRegistry->saveBundle(new BundleDefinition('taxonomy_term', 'topic', ''));

        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('taxonomy_term', 'name', 'string'));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('taxonomy_term', 'topic', 'name', ''));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        $all = $compiler->compileAll();

        self::assertArrayHasKey('content', $all);
        self::assertArrayHasKey('article', $all['content']);
        self::assertArrayHasKey('taxonomy_term', $all);
        self::assertArrayHasKey('topic', $all['taxonomy_term']);
        self::assertSame('topic', $all['taxonomy_term']['topic']['title']);
        self::assertArrayNotHasKey('description', $all['taxonomy_term']['topic']);
        self::assertArrayNotHasKey('required', $all['taxonomy_term']['topic']);

        /** @var array<string, array<string, mixed>> $topicProperties */
        $topicProperties = $all['taxonomy_term']['topic']['properties'];
        self::assertArrayNotHasKey('title', $topicProperties['name']);
    }

    public function testCompileThrowsWhenBundleDoesNotExist(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());

        $this->expectException(EntityNotFoundException::class);
        $compiler->compile('content', 'missing');
    }

    public function testCompileThrowsWhenFieldStorageIsMissing(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'orphan', 'Orphan'));
        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Field storage "content.orphan" referenced by bundle "article" was not found.');
        $compiler->compile('content', 'article');
    }

    public function testCompileThrowsWhenFieldTypeIsNotRegistered(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'custom', 'unregistered_type'));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'custom', 'Custom'));
        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());

        $this->expectException(UnknownFieldTypeException::class);
        $compiler->compile('content', 'article');
    }

    public function testCompileEmitsLabelTemplateExtensionWhenConfiguredAndOmitsWhenNull(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveBundle(new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: '{first_name} {last_name}',
        ));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());

        $personSchema = $compiler->compile('content', 'person');
        self::assertSame('{first_name} {last_name}', $personSchema['x-phrame-label-template']);

        $articleSchema = $compiler->compile('content', 'article');
        self::assertArrayNotHasKey('x-phrame-label-template', $articleSchema);
    }

    public function testCompileOrdersPropertiesByWeightAndFieldNameAndEmitsWeightExtension(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'body', 'text'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'zeta', 'string'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'alpha', 'string'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'tags', 'string', cardinality: -1));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));

        // Attach in scrambled order to verify sorting by (weight ASC, fieldName ASC).
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'body', 'Body', required: true, weight: 10));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'zeta', 'Zeta', weight: 0));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'alpha', 'Alpha', weight: 0));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'tags', 'Tags', weight: 5));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true, weight: -5));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true, weight: -10));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        $compiled = $compiler->compile('content', 'article');

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $compiled['properties'];
        self::assertSame(['title', 'slug', 'alpha', 'zeta', 'tags', 'body'], array_keys($properties));
        self::assertSame(['title', 'slug', 'body'], $compiled['required']);

        self::assertSame(-10, $properties['title']['x-phrame-weight']);
        self::assertSame(-5, $properties['slug']['x-phrame-weight']);
        self::assertSame(0, $properties['alpha']['x-phrame-weight']);
        self::assertSame(0, $properties['zeta']['x-phrame-weight']);
        self::assertSame(5, $properties['tags']['x-phrame-weight']);
        self::assertSame(10, $properties['body']['x-phrame-weight']);

        // Compiled schema with x-phrame-weight remains valid for JsonSchemaValidator.
        $validator = new JsonSchemaValidator();
        self::assertTrue($validator->validate([
            'title' => 'Hello',
            'slug' => 'hello',
            'body' => 'World',
            'tags' => ['news'],
        ], $compiled)->isValid());
    }

    public function testCompileEmitsUniqueExtensionOnlyWhenEnabled(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition('content', 'code', 'string'));

        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'Slug',
            required: true,
            constraints: ['unique' => true],
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'title',
            label: 'Title',
            constraints: ['unique' => false],
        ));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'code',
            label: 'Code',
        ));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        $compiled = $compiler->compile('content', 'article');

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $compiled['properties'];
        self::assertTrue($properties['slug']['x-phrame-unique'] ?? null);
        self::assertArrayNotHasKey('x-phrame-unique', $properties['title']);
        self::assertArrayNotHasKey('x-phrame-unique', $properties['code']);
    }

    public function testCompileEmitsValidSchemasForUrlEmailAndColorSingleAndMultiValue(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'website',
            type: 'url',
            settings: ['minLength' => 10, 'maxLength' => 200],
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'social_links',
            type: 'url',
            cardinality: 5,
            settings: ['allowed_schemes' => ['https']],
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'contact_email',
            type: 'email',
            settings: ['maxLength' => 120],
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'cc_emails',
            type: 'email',
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'accent_color',
            type: 'color',
        ));
        $schemaRegistry->saveFieldStorage(new FieldStorageDefinition(
            entityType: 'content',
            name: 'palette',
            type: 'color',
            cardinality: 3,
        ));

        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'website', 'Website', required: true));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'social_links', 'Social Links', required: true));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'contact_email', 'Contact Email', required: true));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'cc_emails', 'CC Emails'));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'accent_color', 'Accent Color', required: true));
        $schemaRegistry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'palette', 'Palette'));

        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());
        $compiled = $compiler->compile('content', 'article');

        self::assertSame(BundleSchemaCompiler::JSON_SCHEMA_DRAFT, $compiled['$schema']);

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $compiled['properties'];

        self::assertSame([
            'type' => 'string',
            'format' => 'uri',
            'minLength' => 10,
            'maxLength' => 200,
            'title' => 'Website',
            'x-phrame-weight' => 0,
        ], $properties['website']);

        self::assertSame([
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'format' => 'uri',
            ],
            'minItems' => 1,
            'maxItems' => 5,
            'title' => 'Social Links',
            'x-phrame-weight' => 0,
        ], $properties['social_links']);

        self::assertSame([
            'type' => 'string',
            'format' => 'email',
            'maxLength' => 120,
            'title' => 'Contact Email',
            'x-phrame-weight' => 0,
        ], $properties['contact_email']);

        self::assertSame([
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'format' => 'email',
                'maxLength' => 254,
            ],
            'title' => 'CC Emails',
            'x-phrame-weight' => 0,
        ], $properties['cc_emails']);

        self::assertSame([
            'type' => 'string',
            'pattern' => '^#[0-9a-fA-F]{6}$',
            'title' => 'Accent Color',
            'x-phrame-weight' => 0,
        ], $properties['accent_color']);

        self::assertSame([
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'pattern' => '^#[0-9a-fA-F]{6}$',
            ],
            'maxItems' => 3,
            'title' => 'Palette',
            'x-phrame-weight' => 0,
        ], $properties['palette']);

        $validator = new JsonSchemaValidator();
        self::assertTrue($validator->validate([
            'website' => 'https://phramecms.dev',
            'social_links' => ['https://github.com/PhrameCMS'],
            'contact_email' => 'team@phramecms.dev',
            'cc_emails' => ['ops@phramecms.dev'],
            'accent_color' => '#00ff88',
            'palette' => ['#112233', '#AABBCC'],
        ], $compiled)->isValid());

        $badColor = $validator->validate([
            'website' => 'https://phramecms.dev',
            'social_links' => ['https://github.com/PhrameCMS'],
            'contact_email' => 'team@phramecms.dev',
            'accent_color' => '#fff',
        ], $compiled);
        self::assertFalse($badColor->isValid());
        self::assertSame('/accent_color', $badColor->errors[0]->path);
        self::assertSame('pattern', $badColor->errors[0]->keyword);

        $badPaletteItem = $validator->validate([
            'website' => 'https://phramecms.dev',
            'social_links' => ['https://github.com/PhrameCMS'],
            'contact_email' => 'team@phramecms.dev',
            'accent_color' => '#00ff88',
            'palette' => ['#112233', 'not-a-color'],
        ], $compiled);
        self::assertFalse($badPaletteItem->isValid());
        self::assertSame('/palette/1', $badPaletteItem->errors[0]->path);
    }

    public function testCompileThrowsOnInvalidMachineNames(): void
    {
        $schemaRegistry = $this->createBaseRegistry();
        $compiler = new BundleSchemaCompiler($schemaRegistry, FieldTypeRegistry::withBuiltInTypes());

        $this->expectException(EntityException::class);
        $compiler->compile('BadType', 'article');
    }

    private function createBaseRegistry(): InMemoryEntitySchemaRegistry
    {
        $registry = new InMemoryEntitySchemaRegistry();
        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article', 'Editorial articles'));

        return $registry;
    }
}
