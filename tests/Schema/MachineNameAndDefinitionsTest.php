<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Schema;

use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MachineNameAndDefinitionsTest extends TestCase
{
    #[DataProvider('validMachineNamesProvider')]
    public function testValidMachineNamesAreAccepted(string $name): void
    {
        self::assertTrue(MachineNameValidator::isValid($name));
        MachineNameValidator::assertValid($name, 'test');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validMachineNamesProvider(): iterable
    {
        yield 'single letter' => ['a'];
        yield 'simple word' => ['node'];
        yield 'snake case with digits' => ['article_v2_body'];
        yield 'trailing underscore' => ['field_'];
    }

    #[DataProvider('invalidMachineNamesProvider')]
    public function testInvalidMachineNamesAreRejected(string $name): void
    {
        self::assertFalse(MachineNameValidator::isValid($name));

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Invalid entity type');
        MachineNameValidator::assertValid($name, 'entity type');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidMachineNamesProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase start' => ['Node'];
        yield 'uppercase middle' => ['myNode'];
        yield 'leading digit' => ['1node'];
        yield 'leading underscore' => ['_node'];
        yield 'hyphen' => ['node-type'];
        yield 'dot' => ['node.type'];
        yield 'space' => ['node type'];
        yield 'trailing newline' => ["node\n"];
        yield 'path traversal' => ['../etc'];
    }

    public function testEntityTypeDefinitionSerializationAndValidation(): void
    {
        $definition = new EntityTypeDefinition(
            id: 'content',
            label: 'Content',
            description: 'Editorial content items',
            revisionable: true,
            translatable: true,
        );

        $expected = [
            'id' => 'content',
            'label' => 'Content',
            'description' => 'Editorial content items',
            'revisionable' => true,
            'translatable' => true,
        ];

        self::assertInstanceOf(DisplayableInterface::class, $definition);
        self::assertSame('Content', $definition->displayLabel());
        self::assertSame($expected, $definition->toArray());
        self::assertSame($expected, $definition->jsonSerialize());
        self::assertSame(json_encode($expected, JSON_THROW_ON_ERROR), json_encode($definition, JSON_THROW_ON_ERROR));

        $defaults = new EntityTypeDefinition(id: 'media', label: 'Media');
        self::assertSame('', $defaults->description);
        self::assertTrue($defaults->revisionable);
        self::assertFalse($defaults->translatable);

        $emptyLabel = new EntityTypeDefinition(id: 'media', label: '');
        self::assertSame('media', $emptyLabel->displayLabel());

        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('entity type');
        new EntityTypeDefinition(id: 'BadType', label: 'Bad');
    }

    public function testBundleDefinitionSerializationAndValidation(): void
    {
        $bundle = new BundleDefinition(
            entityType: 'content',
            id: 'article',
            label: 'Article',
            description: 'News article',
            defaultState: WorkflowState::InReview,
        );

        $expected = [
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
            'description' => 'News article',
            'default_state' => 'in_review',
        ];

        self::assertInstanceOf(DisplayableInterface::class, $bundle);
        self::assertSame('Article', $bundle->displayLabel());
        self::assertNull($bundle->labelTemplate);
        self::assertSame($expected, $bundle->toArray());
        self::assertSame($expected, $bundle->jsonSerialize());

        $defaults = new BundleDefinition(entityType: 'content', id: 'page', label: 'Page');
        self::assertSame('', $defaults->description);
        self::assertSame(WorkflowState::Draft, $defaults->defaultState);
        self::assertNull($defaults->labelTemplate);

        $emptyLabel = new BundleDefinition(entityType: 'content', id: 'page', label: '');
        self::assertSame('page', $emptyLabel->displayLabel());

        // labelTemplate trims whitespace, normalizes blank string to null, and serializes when non-null
        $withTemplate = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: '  {first_name} {last_name}  ',
        );
        self::assertSame('{first_name} {last_name}', $withTemplate->labelTemplate);
        self::assertSame('{first_name} {last_name}', $withTemplate->toArray()['label_template'] ?? null);

        $blankTemplate = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: '   ',
        );
        self::assertNull($blankTemplate->labelTemplate);
        self::assertArrayNotHasKey('label_template', $blankTemplate->toArray());

        // Exact 255-char UTF-8 boundary succeeds
        $maxTemplate = str_repeat('é', 255);
        $atLimit = new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: $maxTemplate,
        );
        self::assertSame($maxTemplate, $atLimit->labelTemplate);
    }

    public function testBundleDefinitionRejectsTooLongLabelTemplate(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('255');
        new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: str_repeat('é', 256),
        );
    }

    #[DataProvider('controlCharLabelTemplatesProvider')]
    public function testBundleDefinitionRejectsControlCharactersInLabelTemplate(string $template): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('control characters');
        new BundleDefinition(
            entityType: 'content',
            id: 'person',
            label: 'Person',
            labelTemplate: $template,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function controlCharLabelTemplatesProvider(): iterable
    {
        yield 'newline' => ["{first_name}\n{last_name}"];
        yield 'carriage return' => ["{first_name}\r{last_name}"];
        yield 'tab' => ["{first_name}\t{last_name}"];
        yield 'null byte' => ["{first_name}\0{last_name}"];
        yield 'del char' => ["{first_name}\x7F"];
    }

    public function testBundleDefinitionRejectsInvalidEntityType(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('entity type');
        new BundleDefinition(entityType: 'Invalid', id: 'article', label: 'Article');
    }

    public function testBundleDefinitionRejectsInvalidBundleId(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('bundle');
        new BundleDefinition(entityType: 'content', id: 'bad-bundle', label: 'Article');
    }

    public function testFieldStorageDefinitionValidCardinalitiesAndSerialization(): void
    {
        $single = new FieldStorageDefinition(
            entityType: 'content',
            name: 'title',
            type: 'string',
        );
        self::assertSame(1, $single->cardinality);
        self::assertFalse($single->isMultiple());
        self::assertFalse($single->isUnlimited());
        self::assertFalse($single->isIndexed());

        $indexed = new FieldStorageDefinition(
            entityType: 'content',
            name: 'views',
            type: 'integer',
            settings: ['indexed' => true],
        );
        self::assertTrue($indexed->isIndexed());

        $explicitlyUnindexed = new FieldStorageDefinition(
            entityType: 'content',
            name: 'summary',
            type: 'string',
            settings: ['indexed' => false],
        );
        self::assertFalse($explicitlyUnindexed->isIndexed());

        $bounded = new FieldStorageDefinition(
            entityType: 'content',
            name: 'tags',
            type: 'entity_reference',
            cardinality: 3,
            settings: ['target_entity_type' => 'taxonomy_term'],
        );
        self::assertTrue($bounded->isMultiple());
        self::assertFalse($bounded->isUnlimited());

        $expected = [
            'entity_type' => 'content',
            'name' => 'tags',
            'type' => 'entity_reference',
            'cardinality' => 3,
            'settings' => ['target_entity_type' => 'taxonomy_term'],
        ];
        self::assertSame($expected, $bounded->toArray());
        self::assertSame($expected, $bounded->jsonSerialize());

        $unlimited = new FieldStorageDefinition(
            entityType: 'content',
            name: 'attachments',
            type: 'json',
            cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
        );
        self::assertSame(-1, $unlimited->cardinality);
        self::assertTrue($unlimited->isMultiple());
        self::assertTrue($unlimited->isUnlimited());
    }

    #[DataProvider('invalidCardinalityProvider')]
    public function testFieldStorageDefinitionRejectsInvalidCardinality(int $cardinality): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Invalid cardinality');
        new FieldStorageDefinition(
            entityType: 'content',
            name: 'title',
            type: 'string',
            cardinality: $cardinality,
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidCardinalityProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'minus two' => [-2];
        yield 'large negative' => [-99];
    }

    public function testFieldStorageDefinitionRejectsEmptyType(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Field type must be a non-empty string.');
        new FieldStorageDefinition(
            entityType: 'content',
            name: 'title',
            type: '   ',
        );
    }

    public function testFieldStorageDefinitionRejectsInvalidEntityType(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('entity type');
        new FieldStorageDefinition(entityType: 'Bad', name: 'title', type: 'string');
    }

    public function testFieldStorageDefinitionRejectsInvalidFieldName(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('field name');
        new FieldStorageDefinition(entityType: 'content', name: '1title', type: 'string');
    }

    public function testFieldStorageDefinitionRejectsNonBooleanIndexedSetting(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Setting "indexed"');
        new FieldStorageDefinition(
            entityType: 'content',
            name: 'title',
            type: 'string',
            settings: ['indexed' => 'yes'],
        );
    }

    public function testFieldInstanceDefinitionSerializationAndValidation(): void
    {
        $instance = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'title',
            label: 'Title',
            description: 'Headline',
            required: true,
            defaultValue: 'Untitled',
            constraints: ['maxLength' => 120],
            apiVisible: false,
            weight: -10,
        );

        $expected = [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Title',
            'description' => 'Headline',
            'required' => true,
            'default_value' => 'Untitled',
            'constraints' => ['maxLength' => 120],
            'api_visible' => false,
            'weight' => -10,
        ];

        self::assertSame(-10, $instance->weight);
        self::assertSame($expected, $instance->toArray());
        self::assertSame($expected, $instance->jsonSerialize());

        $defaults = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'subtitle',
            label: 'Subtitle',
        );
        self::assertSame('', $defaults->description);
        self::assertFalse($defaults->required);
        self::assertNull($defaults->defaultValue);
        self::assertSame([], $defaults->constraints);
        self::assertTrue($defaults->apiVisible);
        self::assertSame(0, $defaults->weight);
        self::assertSame(0, $defaults->toArray()['weight']);
        self::assertFalse($defaults->isUnique());

        $positiveWeight = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'body',
            label: 'Body',
            weight: 25,
        );
        self::assertSame(25, $positiveWeight->weight);
        self::assertSame(25, $positiveWeight->toArray()['weight']);

        $uniqueTrue = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'Slug',
            constraints: ['unique' => true],
        );
        self::assertTrue($uniqueTrue->isUnique());

        $uniqueFalse = new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'Slug',
            constraints: ['unique' => false],
        );
        self::assertFalse($uniqueFalse->isUnique());
    }

    #[DataProvider('invalidUniqueConstraintProvider')]
    public function testFieldInstanceDefinitionRejectsNonBooleanUniqueConstraint(mixed $value): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('Constraint "unique"');
        new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'slug',
            label: 'Slug',
            constraints: ['unique' => $value],
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidUniqueConstraintProvider(): iterable
    {
        yield 'string' => ['true'];
        yield 'integer one' => [1];
        yield 'integer zero' => [0];
        yield 'null' => [null];
        yield 'array' => [['unique']];
    }

    public function testFieldInstanceDefinitionRejectsInvalidNames(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('field name');
        new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'article',
            fieldName: 'bad-field',
            label: 'Bad',
        );
    }

    public function testFieldInstanceDefinitionRejectsInvalidEntityType(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('entity type');
        new FieldInstanceDefinition(
            entityType: 'Bad',
            bundle: 'article',
            fieldName: 'title',
            label: 'Title',
        );
    }

    public function testFieldInstanceDefinitionRejectsInvalidBundle(): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage('bundle');
        new FieldInstanceDefinition(
            entityType: 'content',
            bundle: 'Bad',
            fieldName: 'title',
            label: 'Title',
        );
    }

    public function testReservedFieldNameHelperIdentifiesAllBaseColumnNames(): void
    {
        self::assertSame([
            'id',
            'entity_type',
            'bundle',
            'revision_id',
            'state',
            'created_at',
            'updated_at',
            'created_by',
            'updated_by',
        ], FieldStorageDefinition::RESERVED_FIELD_NAMES);

        foreach (FieldStorageDefinition::RESERVED_FIELD_NAMES as $reserved) {
            self::assertTrue(FieldStorageDefinition::isReservedFieldName($reserved));
        }

        foreach (['title', 'state_code', 'entity_id', 'bundle_name', 'created_on'] as $allowed) {
            self::assertFalse(FieldStorageDefinition::isReservedFieldName($allowed));
        }
    }

    #[DataProvider('reservedFieldNamesProvider')]
    public function testFieldStorageDefinitionRejectsReservedBaseColumnNames(string $reservedName): void
    {
        $this->expectException(EntityException::class);
        $this->expectExceptionMessage(sprintf(
            'Field name "%s" on entity type "content" is reserved for base entity columns',
            $reservedName,
        ));

        new FieldStorageDefinition(
            entityType: 'content',
            name: $reservedName,
            type: 'string',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedFieldNamesProvider(): iterable
    {
        foreach (FieldStorageDefinition::RESERVED_FIELD_NAMES as $reserved) {
            yield $reserved => [$reserved];
        }
    }
}
