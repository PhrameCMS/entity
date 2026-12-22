<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Tests\Operation;

use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Operation\EntityOperationSchemas;
use PhrameCms\Entity\Operation\FieldStorageCreateOperation;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Tests\Schema\InMemoryEntitySchemaRegistry;
use PhrameCms\Entity\Tests\Support\AllowAllPolicyTestModule;
use PHPUnit\Framework\TestCase;

final class OperationMetadataAndSchemaTest extends TestCase
{
    private OperationRegistry $registry;

    private OperationBus $bus;

    private SchemaValidatorInterface $validator;

    private ActorInterface $actor;

    protected function setUp(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new EntityModule(),
            new AllowAllPolicyTestModule(),
        ]);
        $kernel->boot();

        $registry = $kernel->container()->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        $this->registry = $registry;

        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $this->bus = $bus;

        $validator = $kernel->container()->get(SchemaValidatorInterface::class);
        self::assertInstanceOf(SchemaValidatorInterface::class, $validator);
        $this->validator = $validator;

        $this->actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'meta_tester';
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return [];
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

    public function testAllSixteenOperationsDeclareExpectedMetadataFlagsAndOutputSchemas(): void
    {
        $expected = [
            'entity.schema' => ['perms' => ['schema.read'], 'discovery' => [], 'mutates' => false, 'dryRun' => false],
            'entity_type.create' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'entity_type.delete' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'bundle.create' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'bundle.delete' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'field_storage.create' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'field_storage.delete' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'field_instance.attach' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'field_instance.detach' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'schema.apply' => ['perms' => ['schema.modify'], 'discovery' => [], 'mutates' => true, 'dryRun' => true],
            'entity.list' => ['perms' => [], 'discovery' => ['entity.*.*.read', 'entity.*.*.read_published'], 'mutates' => false, 'dryRun' => false],
            'entity.get' => ['perms' => [], 'discovery' => ['entity.*.*.read', 'entity.*.*.read_published'], 'mutates' => false, 'dryRun' => false],
            'entity.create' => ['perms' => [], 'discovery' => ['entity.*.*.create'], 'mutates' => true, 'dryRun' => true],
            'entity.update' => ['perms' => [], 'discovery' => ['entity.*.*.update'], 'mutates' => true, 'dryRun' => true],
            'entity.delete' => ['perms' => [], 'discovery' => ['entity.*.*.delete'], 'mutates' => true, 'dryRun' => true],
            'entity.references' => ['perms' => [], 'discovery' => ['entity.*.*.read'], 'mutates' => false, 'dryRun' => false],
            'entity.revisions' => ['perms' => [], 'discovery' => ['entity.*.*.read'], 'mutates' => false, 'dryRun' => false],
            'entity.transition' => ['perms' => [], 'discovery' => ['entity.*.*.update', 'entity.*.*.publish'], 'mutates' => true, 'dryRun' => true],
            'entity.upsert' => ['perms' => [], 'discovery' => ['entity.*.*.create', 'entity.*.*.update'], 'mutates' => true, 'dryRun' => true],
            'entity.batch_create' => ['perms' => [], 'discovery' => ['entity.*.*.create'], 'mutates' => true, 'dryRun' => true],
        ];

        foreach ($expected as $name => $spec) {
            $op = $this->registry->get($name);
            $meta = $op->metadata();
            self::assertSame($name, $meta->name);
            self::assertNotSame('', $meta->description);
            self::assertSame($spec['perms'], $meta->requiredPermissions, $name);
            self::assertSame($spec['discovery'], $meta->discoveryPermissionPatterns, $name . ' discoveryPermissionPatterns');
            self::assertSame($spec['mutates'], $meta->mutatesState, $name);
            self::assertSame($spec['dryRun'], $meta->supportsDryRun, $name);
            self::assertFalse($meta->inputSchema['additionalProperties'] ?? true, $name . ' inputSchema');
            self::assertFalse($meta->outputSchema['additionalProperties'] ?? true, $name . ' outputSchema');
        }
    }

    public function testSchemaAndEntityOperationsExposeDescriptiveMetadataAndPropertyHints(): void
    {
        $expectedPropertyTypes = [
            'entity_type.create' => [
                'id' => 'string',
                'label' => 'string',
                'description' => 'string',
                'revisionable' => 'boolean',
                'translatable' => 'boolean',
            ],
            'entity_type.delete' => [
                'id' => 'string',
            ],
            'bundle.create' => [
                'entity_type' => 'string',
                'id' => 'string',
                'label' => 'string',
                'description' => 'string',
                'default_state' => 'string',
                'label_template' => ['string', 'null'],
            ],
            'bundle.delete' => [
                'entity_type' => 'string',
                'id' => 'string',
            ],
            'field_storage.create' => [
                'entity_type' => 'string',
                'name' => 'string',
                'cardinality' => 'integer',
                'settings' => 'object',
            ],
            'field_storage.delete' => [
                'entity_type' => 'string',
                'name' => 'string',
            ],
            'field_instance.attach' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'field_name' => 'string',
                'label' => 'string',
                'description' => 'string',
                'required' => 'boolean',
                'default_value' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
                'constraints' => 'object',
                'api_visible' => 'boolean',
                'weight' => 'integer',
            ],
            'field_instance.detach' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'field_name' => 'string',
            ],
            'schema.apply' => [
                'entity_types' => 'array',
                'bundles' => 'array',
                'fields' => 'array',
            ],
            'entity.schema' => [
                'entity_type' => 'string',
                'bundle' => 'string',
            ],
            'entity.list' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'state' => 'string',
                'filters' => 'object',
                'any_of' => 'array',
                'sort' => 'array',
                'limit' => 'integer',
                'offset' => 'integer',
            ],
            'entity.create' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'fields' => 'object',
                'state' => 'string',
                'log_message' => 'string',
                'id' => 'string',
            ],
            'entity.update' => [
                'id' => 'string',
                'entity_type' => 'string',
                'bundle' => 'string',
                'fields' => 'object',
                'log_message' => 'string',
            ],
            'entity.delete' => [
                'id' => 'string',
                'entity_type' => 'string',
                'bundle' => 'string',
                'force' => 'boolean',
            ],
            'entity.transition' => [
                'id' => 'string',
                'entity_type' => 'string',
                'bundle' => 'string',
                'state' => 'string',
                'log_message' => 'string',
            ],
            'entity.upsert' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'id' => 'string',
                'match_by' => 'string',
                'fields' => 'object',
                'state' => 'string',
                'log_message' => 'string',
            ],
            'entity.batch_create' => [
                'entity_type' => 'string',
                'bundle' => 'string',
                'items' => 'array',
            ],
        ];

        foreach ($expectedPropertyTypes as $operationName => $propertyTypes) {
            $meta = $this->registry->get($operationName)->metadata();
            self::assertSame('object', $meta->inputSchema['type'] ?? null, $operationName . ' inputSchema must declare type=object.');
            $properties = $meta->inputSchema['properties'] ?? null;
            self::assertIsArray($properties, $operationName . ' must define inputSchema properties.');

            foreach ($propertyTypes as $propertyName => $expectedType) {
                $prop = $properties[$propertyName] ?? null;
                self::assertIsArray($prop, sprintf('%s.%s must be an array schema.', $operationName, $propertyName));
                self::assertSame($expectedType, $prop['type'] ?? null, sprintf('%s.%s must declare expected JSON Schema type.', $operationName, $propertyName));
                $description = $prop['description'] ?? null;
                self::assertIsString($description, sprintf('%s.%s must declare a description.', $operationName, $propertyName));
                self::assertNotSame('', trim($description), sprintf('%s.%s description must be non-empty.', $operationName, $propertyName));
            }
        }

        // Schema creation tools must guide callers to inspect entity.schema first.
        foreach (['entity_type.create', 'bundle.create', 'field_storage.create', 'schema.apply'] as $schemaOp) {
            self::assertStringContainsString(
                'entity.schema',
                $this->registry->get($schemaOp)->metadata()->description,
                sprintf('%s description should mention entity.schema.', $schemaOp),
            );
        }

        // Key non-obvious behaviors are documented accurately.
        $bundleProps = $this->registry->get('bundle.create')->metadata()->inputSchema['properties'];
        self::assertIsArray($bundleProps);
        self::assertIsArray($bundleProps['label_template']);
        self::assertIsString($bundleProps['label_template']['description']);
        self::assertStringContainsString('{title}', $bundleProps['label_template']['description']);

        $storageProps = $this->registry->get('field_storage.create')->metadata()->inputSchema['properties'];
        self::assertIsArray($storageProps);
        self::assertIsArray($storageProps['cardinality']);
        self::assertIsString($storageProps['cardinality']['description']);
        self::assertStringContainsString('-1', $storageProps['cardinality']['description']);
        self::assertIsArray($storageProps['settings']);
        self::assertIsString($storageProps['settings']['description']);
        self::assertStringContainsString('target_entity_type', $storageProps['settings']['description']);

        $attachProps = $this->registry->get('field_instance.attach')->metadata()->inputSchema['properties'];
        self::assertIsArray($attachProps);
        self::assertIsArray($attachProps['weight']);
        self::assertSame(0, $attachProps['weight']['default'] ?? null);

        $schemaApplyProps = $this->registry->get('schema.apply')->metadata()->inputSchema['properties'];
        self::assertIsArray($schemaApplyProps);
        self::assertIsArray($schemaApplyProps['fields']);
        self::assertIsArray($schemaApplyProps['fields']['items']);
        self::assertIsArray($schemaApplyProps['fields']['items']['properties']);
        self::assertIsArray($schemaApplyProps['fields']['items']['properties']['type']);
        $schemaApplyTypeDescription = $schemaApplyProps['fields']['items']['properties']['type']['description'] ?? null;
        self::assertIsString($schemaApplyTypeDescription);
        self::assertStringContainsString('url', $schemaApplyTypeDescription);
        self::assertStringContainsString('email', $schemaApplyTypeDescription);
        self::assertStringContainsString('color', $schemaApplyTypeDescription);

        self::assertIsArray($schemaApplyProps['fields']['items']['properties']['instances']);
        self::assertIsArray($schemaApplyProps['fields']['items']['properties']['instances']['items']);
        self::assertIsArray($schemaApplyProps['fields']['items']['properties']['instances']['items']['properties']);
        $schemaApplyInstanceWeight = $schemaApplyProps['fields']['items']['properties']['instances']['items']['properties']['weight'] ?? null;
        self::assertIsArray($schemaApplyInstanceWeight);
        self::assertSame('integer', $schemaApplyInstanceWeight['type'] ?? null);
        self::assertIsString($schemaApplyInstanceWeight['description'] ?? null);
        self::assertNotSame('', trim($schemaApplyInstanceWeight['description']));

        // entity.update, entity.delete, and entity.transition keep entity_type and bundle optional with machine-name pattern.
        $expectedRequired = [
            'entity.update' => ['id', 'fields'],
            'entity.delete' => ['id'],
            'entity.transition' => ['id', 'state'],
        ];
        foreach ($expectedRequired as $scopedOp => $requiredFields) {
            $meta = $this->registry->get($scopedOp)->metadata();
            self::assertSame($requiredFields, $meta->inputSchema['required'] ?? null, $scopedOp . ' required properties must not require entity_type or bundle.');
            $props = $meta->inputSchema['properties'] ?? null;
            self::assertIsArray($props);
            foreach (['entity_type', 'bundle'] as $scopeProp) {
                self::assertIsArray($props[$scopeProp]);
                self::assertSame(
                    EntityOperationSchemas::MACHINE_NAME_PATTERN,
                    $props[$scopeProp]['pattern'] ?? null,
                    sprintf('%s.%s must declare MACHINE_NAME_PATTERN.', $scopedOp, $scopeProp),
                );
            }
        }
    }

    public function testAllOperationResultsMatchOutputSchemasAndRejectInvalidOutputs(): void
    {
        $r1 = $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], new ExecutionContext($this->actor, 'o-1')));
        $this->assertValidOutput('entity_type.create', $r1->data);

        $r2 = $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], new ExecutionContext($this->actor, 'o-2')));
        $this->assertValidOutput('bundle.create', $r2->data);

        $r3 = $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'o-3')));
        $this->assertValidOutput('field_storage.create', $r3->data);

        $r4 = $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], new ExecutionContext($this->actor, 'o-4')));
        $this->assertValidOutput('field_instance.attach', $r4->data);

        $r4b = $this->bus->execute(new OperationRequest(
            'schema.apply',
            [
                'entity_types' => [['id' => 'taxonomy', 'label' => 'Taxonomy']],
                'bundles' => [['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag']],
                'fields' => [
                    [
                        'entity_type' => 'taxonomy',
                        'name' => 'name',
                        'type' => 'string',
                        'instances' => [['bundle' => 'tag', 'label' => 'Name', 'required' => true]],
                    ],
                ],
            ],
            new ExecutionContext($this->actor, 'o-4b'),
        ));
        $this->assertValidOutput('schema.apply', $r4b->data);

        $r5 = $this->bus->execute(new OperationRequest('entity.schema', ['entity_type' => 'node', 'bundle' => 'article'], new ExecutionContext($this->actor, 'o-5')));
        $this->assertValidOutput('entity.schema', $r5->data);
        $r5All = $this->bus->execute(new OperationRequest('entity.schema', [], new ExecutionContext($this->actor, 'o-5b')));
        $this->assertValidOutput('entity.schema', $r5All->data);

        $r6 = $this->bus->execute(new OperationRequest('entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'One']], new ExecutionContext($this->actor, 'o-6')));
        $this->assertValidOutput('entity.create', $r6->data);
        $id = (string) $r6->target;

        $r7 = $this->bus->execute(new OperationRequest('entity.get', ['id' => $id], new ExecutionContext($this->actor, 'o-7')));
        self::assertFalse($r7->dryRun);
        $this->assertValidOutput('entity.get', $r7->data);

        $r8 = $this->bus->execute(new OperationRequest('entity.list', ['entity_type' => 'node', 'bundle' => 'article'], new ExecutionContext($this->actor, 'o-8')));
        self::assertFalse($r8->dryRun);
        $this->assertValidOutput('entity.list', $r8->data);

        $r9 = $this->bus->execute(new OperationRequest('entity.update', ['id' => $id, 'fields' => ['title' => 'Two']], new ExecutionContext($this->actor, 'o-9')));
        $this->assertValidOutput('entity.update', $r9->data);

        $r10 = $this->bus->execute(new OperationRequest('entity.transition', ['id' => $id, 'state' => 'published'], new ExecutionContext($this->actor, 'o-10')));
        self::assertFalse($r10->dryRun);
        $this->assertValidOutput('entity.transition', $r10->data);

        $r11 = $this->bus->execute(new OperationRequest('entity.revisions', ['id' => $id], new ExecutionContext($this->actor, 'o-11')));
        self::assertFalse($r11->dryRun);
        $this->assertValidOutput('entity.revisions', $r11->data);

        $r11b = $this->bus->execute(new OperationRequest('entity.references', ['id' => $id], new ExecutionContext($this->actor, 'o-11b')));
        self::assertFalse($r11b->dryRun);
        $this->assertValidOutput('entity.references', $r11b->data);

        $r12 = $this->bus->execute(new OperationRequest('entity.delete', ['id' => $id], new ExecutionContext($this->actor, 'o-12')));
        $this->assertValidOutput('entity.delete', $r12->data);

        $r13 = $this->bus->execute(new OperationRequest(
            'entity.upsert',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'upsert_meta_1', 'fields' => ['title' => 'Upserted']],
            new ExecutionContext($this->actor, 'o-13'),
        ));
        $this->assertValidOutput('entity.upsert', $r13->data);

        $r14 = $this->bus->execute(new OperationRequest(
            'entity.upsert',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'upsert_meta_1', 'fields' => ['title' => 'Upserted']],
            new ExecutionContext($this->actor, 'o-14'),
        ));
        $this->assertValidOutput('entity.upsert', $r14->data);

        $r15 = $this->bus->execute(new OperationRequest(
            'entity.batch_create',
            [
                'entity_type' => 'node',
                'bundle' => 'article',
                'items' => [
                    ['fields' => ['title' => 'Batch One']],
                    ['fields' => ['title' => 'Batch Two']],
                ],
            ],
            new ExecutionContext($this->actor, 'o-15'),
        ));
        $this->assertValidOutput('entity.batch_create', $r15->data);

        $r16 = $this->bus->execute(new OperationRequest(
            'field_instance.detach',
            ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'name'],
            new ExecutionContext($this->actor, 'o-16'),
        ));
        $this->assertValidOutput('field_instance.detach', $r16->data);

        $r17 = $this->bus->execute(new OperationRequest(
            'field_storage.delete',
            ['entity_type' => 'taxonomy', 'name' => 'name'],
            new ExecutionContext($this->actor, 'o-17'),
        ));
        $this->assertValidOutput('field_storage.delete', $r17->data);

        $r18 = $this->bus->execute(new OperationRequest(
            'bundle.delete',
            ['entity_type' => 'taxonomy', 'id' => 'tag'],
            new ExecutionContext($this->actor, 'o-18'),
        ));
        $this->assertValidOutput('bundle.delete', $r18->data);

        $r19 = $this->bus->execute(new OperationRequest(
            'entity_type.delete',
            ['id' => 'taxonomy'],
            new ExecutionContext($this->actor, 'o-19'),
        ));
        $this->assertValidOutput('entity_type.delete', $r19->data);
    }

    public function testInputSchemaValidationRejectsMissingBadTypesBoundariesAndExtraKeys(): void
    {
        $invalidCases = [
            // entity.schema
            ['entity.schema', ['entity_type' => 'BadName']],
            ['entity.schema', ['bundle' => 'BadName']],
            ['entity.schema', ['extra' => 1]],

            // entity_type.create
            ['entity_type.create', ['label' => 'No ID']],
            ['entity_type.create', ['id' => 'node']],
            ['entity_type.create', ['id' => 'Bad', 'label' => 'X']],
            ['entity_type.create', ['id' => 'node', 'label' => '']],
            ['entity_type.create', ['id' => 'node', 'label' => 'X', 'description' => 123]],
            ['entity_type.create', ['id' => 'node', 'label' => 'X', 'revisionable' => 'yes']],
            ['entity_type.create', ['id' => 'node', 'label' => 'X', 'translatable' => 'no']],
            ['entity_type.create', ['id' => 'node', 'label' => 'X', 'extra' => true]],

            // bundle.create
            ['bundle.create', ['id' => 'article', 'label' => 'Article']],
            ['bundle.create', ['entity_type' => 'node', 'label' => 'Article']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article']],
            ['bundle.create', ['entity_type' => 'Bad', 'id' => 'article', 'label' => 'Article']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'Bad', 'label' => 'Article']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => '']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'description' => 9]],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'default_state' => 'invalid']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'label_template' => 123]],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'label_template' => str_repeat('a', 256)]],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'extra' => 1]],

            // field_storage.create
            ['field_storage.create', ['name' => 'title', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title']],
            ['field_storage.create', ['entity_type' => 'Bad', 'name' => 'title', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'Bad', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'Bad']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'cardinality' => -2]],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'settings' => 'bad']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'extra' => 1]],

            // field_instance.attach
            ['field_instance.attach', ['bundle' => 'article', 'field_name' => 'title', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'field_name' => 'title', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title']],
            ['field_instance.attach', ['entity_type' => 'Bad', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'Bad', 'field_name' => 'title', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'Bad', 'label' => 'Title']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => '']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'description' => 1]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'required' => 'yes']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'constraints' => 'bad']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'api_visible' => 'yes']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'weight' => '10']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'weight' => 1.5]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'weight' => null]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'weight' => true]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'extra' => 1]],

            // entity_type.delete
            ['entity_type.delete', []],
            ['entity_type.delete', ['id' => 'Bad']],
            ['entity_type.delete', ['id' => 'node', 'extra' => 1]],

            // bundle.delete
            ['bundle.delete', ['id' => 'article']],
            ['bundle.delete', ['entity_type' => 'node']],
            ['bundle.delete', ['entity_type' => 'Bad', 'id' => 'article']],
            ['bundle.delete', ['entity_type' => 'node', 'id' => 'Bad']],
            ['bundle.delete', ['entity_type' => 'node', 'id' => 'article', 'extra' => 1]],

            // field_storage.delete
            ['field_storage.delete', ['name' => 'title']],
            ['field_storage.delete', ['entity_type' => 'node']],
            ['field_storage.delete', ['entity_type' => 'Bad', 'name' => 'title']],
            ['field_storage.delete', ['entity_type' => 'node', 'name' => 'Bad']],
            ['field_storage.delete', ['entity_type' => 'node', 'name' => 'title', 'extra' => 1]],

            // field_instance.detach
            ['field_instance.detach', ['bundle' => 'article', 'field_name' => 'title']],
            ['field_instance.detach', ['entity_type' => 'node', 'field_name' => 'title']],
            ['field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article']],
            ['field_instance.detach', ['entity_type' => 'Bad', 'bundle' => 'article', 'field_name' => 'title']],
            ['field_instance.detach', ['entity_type' => 'node', 'bundle' => 'Bad', 'field_name' => 'title']],
            ['field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'Bad']],
            ['field_instance.detach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'extra' => 1]],

            // schema.apply
            ['schema.apply', ['extra' => true]],
            ['schema.apply', ['entity_types' => 'bad']],
            ['schema.apply', ['entity_types' => [['id' => 'node']]]],
            ['schema.apply', ['entity_types' => [['id' => 'Bad', 'label' => 'Node']]]],
            ['schema.apply', ['entity_types' => [['id' => 'node', 'label' => '']]]],
            ['schema.apply', ['entity_types' => [['id' => 'node', 'label' => 'Node', 'extra' => 1]]]],
            ['schema.apply', ['bundles' => 'bad']],
            ['schema.apply', ['bundles' => [['entity_type' => 'node', 'id' => 'article']]]],
            ['schema.apply', ['bundles' => [['entity_type' => 'Bad', 'id' => 'article', 'label' => 'A']]]],
            ['schema.apply', ['bundles' => [['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'default_state' => 'invalid']]]],
            ['schema.apply', ['bundles' => [['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'label_template' => str_repeat('a', 256)]]]],
            ['schema.apply', ['bundles' => [['entity_type' => 'node', 'id' => 'article', 'label' => 'A', 'extra' => 1]]]],
            ['schema.apply', ['fields' => 'bad']],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title']]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'Bad', 'type' => 'string']]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => '']]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'cardinality' => -2]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'settings' => 'bad']]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'extra' => 1]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article']]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'Bad', 'label' => 'T']]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'extra' => 1]]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'constraints' => ['unique' => 'yes']]]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'weight' => '10']]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'weight' => 1.5]]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'weight' => null]]]]]],
            ['schema.apply', ['fields' => [['entity_type' => 'node', 'name' => 'title', 'type' => 'string', 'instances' => [['bundle' => 'article', 'label' => 'T', 'weight' => true]]]]]],

            // entity.list
            ['entity.list', ['bundle' => 'article']],
            ['entity.list', ['entity_type' => 'node']],
            ['entity.list', ['entity_type' => 'Bad', 'bundle' => 'article']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'Bad']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'state' => 'bogus']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'filters' => 'bad']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'any_of' => 'bad']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'any_of' => []]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'any_of' => ['not-an-object']]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'any_of' => array_fill(0, 11, ['title' => 'x'])]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'sort' => 'bad']],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'sort' => [['direction' => 'asc']]]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'sort' => [['field' => '']]]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'sort' => [['field' => 'title', 'direction' => 'up']]]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'sort' => [['field' => 'title', 'extra' => 1]]]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'limit' => 0]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'limit' => 501]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'offset' => -1]],
            ['entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'extra' => 1]],

            // entity.get
            ['entity.get', []],
            ['entity.get', ['id' => '']],
            ['entity.get', ['id' => str_repeat('a', 65)]],
            ['entity.get', ['id' => 'ent_1', 'extra' => 1]],

            // entity.create
            ['entity.create', ['bundle' => 'article', 'fields' => []]],
            ['entity.create', ['entity_type' => 'node', 'fields' => []]],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article']],
            ['entity.create', ['entity_type' => 'Bad', 'bundle' => 'article', 'fields' => []]],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'Bad', 'fields' => []]],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => 'bad']],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => [], 'state' => 'bogus']],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => [], 'log_message' => 9]],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => [], 'id' => '']],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => [], 'id' => str_repeat('a', 65)]],
            ['entity.create', ['entity_type' => 'node', 'bundle' => 'article', 'fields' => [], 'extra' => 1]],

            // entity.update
            ['entity.update', ['fields' => []]],
            ['entity.update', ['id' => 'ent_1']],
            ['entity.update', ['id' => '', 'fields' => []]],
            ['entity.update', ['id' => str_repeat('a', 65), 'fields' => []]],
            ['entity.update', ['id' => 'ent_1', 'fields' => 'bad']],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'log_message' => 5]],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'entity_type' => 'Bad']],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'entity_type' => '']],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'entity_type' => 123]],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'entity_type' => null]],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'bundle' => 'Bad']],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'bundle' => '']],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'bundle' => 123]],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'bundle' => null]],
            ['entity.update', ['id' => 'ent_1', 'fields' => [], 'extra' => 1]],

            // entity.delete
            ['entity.delete', []],
            ['entity.delete', ['id' => '']],
            ['entity.delete', ['id' => str_repeat('a', 65)]],
            ['entity.delete', ['id' => 'ent_1', 'force' => 'yes']],
            ['entity.delete', ['id' => 'ent_1', 'entity_type' => 'Bad']],
            ['entity.delete', ['id' => 'ent_1', 'entity_type' => '']],
            ['entity.delete', ['id' => 'ent_1', 'entity_type' => 123]],
            ['entity.delete', ['id' => 'ent_1', 'entity_type' => null]],
            ['entity.delete', ['id' => 'ent_1', 'bundle' => 'Bad']],
            ['entity.delete', ['id' => 'ent_1', 'bundle' => '']],
            ['entity.delete', ['id' => 'ent_1', 'bundle' => 123]],
            ['entity.delete', ['id' => 'ent_1', 'bundle' => null]],
            ['entity.delete', ['id' => 'ent_1', 'extra' => 1]],

            // entity.references
            ['entity.references', []],
            ['entity.references', ['id' => '']],
            ['entity.references', ['id' => str_repeat('a', 65)]],
            ['entity.references', ['id' => 'ent_1', 'limit' => 0]],
            ['entity.references', ['id' => 'ent_1', 'limit' => 501]],
            ['entity.references', ['id' => 'ent_1', 'limit' => '10']],
            ['entity.references', ['id' => 'ent_1', 'extra' => 1]],

            // entity.revisions
            ['entity.revisions', []],
            ['entity.revisions', ['id' => '']],
            ['entity.revisions', ['id' => str_repeat('a', 65)]],
            ['entity.revisions', ['id' => 'ent_1', 'extra' => 1]],

            // entity.transition
            ['entity.transition', ['state' => 'published']],
            ['entity.transition', ['id' => 'ent_1']],
            ['entity.transition', ['id' => '', 'state' => 'published']],
            ['entity.transition', ['id' => str_repeat('a', 65), 'state' => 'published']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'bogus']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'log_message' => 7]],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'entity_type' => 'Bad']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'entity_type' => '']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'entity_type' => 123]],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'entity_type' => null]],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'bundle' => 'Bad']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'bundle' => '']],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'bundle' => 123]],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'bundle' => null]],
            ['entity.transition', ['id' => 'ent_1', 'state' => 'published', 'extra' => 1]],

            // entity.upsert
            ['entity.upsert', ['bundle' => 'article', 'id' => 'ent_1', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'id' => 'ent_1', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'ent_1']],
            ['entity.upsert', ['entity_type' => 'Bad', 'bundle' => 'article', 'id' => 'ent_1', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'Bad', 'id' => 'ent_1', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => '', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => str_repeat('a', 65), 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'match_by' => 'Bad', 'fields' => []]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'ent_1', 'fields' => 'bad']],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'ent_1', 'fields' => [], 'state' => 'bogus']],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'ent_1', 'fields' => [], 'log_message' => 9]],
            ['entity.upsert', ['entity_type' => 'node', 'bundle' => 'article', 'id' => 'ent_1', 'fields' => [], 'extra' => 1]],

            // entity.batch_create
            ['entity.batch_create', ['bundle' => 'article', 'items' => [['fields' => []]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'items' => [['fields' => []]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article']],
            ['entity.batch_create', ['entity_type' => 'Bad', 'bundle' => 'article', 'items' => [['fields' => []]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'Bad', 'items' => [['fields' => []]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => []]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => array_fill(0, 101, ['fields' => []])]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => 'bad']],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['id' => 'only_id']]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => 'bad']]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => [], 'id' => '']]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => [], 'id' => str_repeat('a', 65)]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => [], 'state' => 'bogus']]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => [], 'log_message' => 9]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => [], 'extra' => 1]]]],
            ['entity.batch_create', ['entity_type' => 'node', 'bundle' => 'article', 'items' => [['fields' => []]], 'extra' => 1]],
        ];

        foreach ($invalidCases as $idx => [$operation, $input]) {
            $caught = false;
            try {
                $this->bus->execute(new OperationRequest($operation, $input, new ExecutionContext($this->actor, 'inv-' . $idx)));
            } catch (ValidationException) {
                $caught = true;
            }
            self::assertTrue($caught, sprintf('Case #%d (%s) should fail JSON Schema validation.', $idx, $operation));
        }

        // Exact boundary checks that MUST pass schema validation (64-char ID, limit=500, limit=1, offset=0).
        $this->bus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'N'], new ExecutionContext($this->actor, 'b-1')));
        $this->bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'A'], new ExecutionContext($this->actor, 'b-2')));
        $this->bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], new ExecutionContext($this->actor, 'b-3')));
        $this->bus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'T', 'required' => true], new ExecutionContext($this->actor, 'b-4')));

        $id64 = str_repeat('a', 64);
        $created64 = $this->bus->execute(new OperationRequest(
            'entity.create',
            ['entity_type' => 'node', 'bundle' => 'article', 'id' => $id64, 'fields' => ['title' => 'Boundary']],
            new ExecutionContext($this->actor, 'b-5'),
        ));
        self::assertSame($id64, $created64->target);
        $this->bus->execute(new OperationRequest('entity.get', ['id' => $id64], new ExecutionContext($this->actor, 'b-6')));
        $this->bus->execute(new OperationRequest('entity.update', ['id' => $id64, 'fields' => ['title' => 'Boundary2']], new ExecutionContext($this->actor, 'b-7')));
        $this->bus->execute(new OperationRequest('entity.update', ['id' => $id64, 'entity_type' => 'node', 'bundle' => 'article', 'fields' => ['title' => 'Boundary3']], new ExecutionContext($this->actor, 'b-7b')));
        $this->bus->execute(new OperationRequest('entity.revisions', ['id' => $id64], new ExecutionContext($this->actor, 'b-8')));
        $this->bus->execute(new OperationRequest('entity.references', ['id' => $id64, 'limit' => 1], new ExecutionContext($this->actor, 'b-8b')));
        $this->bus->execute(new OperationRequest('entity.references', ['id' => $id64, 'limit' => 500], new ExecutionContext($this->actor, 'b-8c')));
        $this->bus->execute(new OperationRequest('entity.transition', ['id' => $id64, 'state' => 'in_review'], new ExecutionContext($this->actor, 'b-9')));
        $this->bus->execute(new OperationRequest('entity.transition', ['id' => $id64, 'entity_type' => 'node', 'bundle' => 'article', 'state' => 'published'], new ExecutionContext($this->actor, 'b-9b')));
        $this->bus->execute(new OperationRequest('entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'limit' => 500, 'offset' => 0], new ExecutionContext($this->actor, 'b-10')));
        $this->bus->execute(new OperationRequest('entity.list', ['entity_type' => 'node', 'bundle' => 'article', 'limit' => 1, 'offset' => 0], new ExecutionContext($this->actor, 'b-11')));
        $this->bus->execute(new OperationRequest('entity.delete', ['id' => $id64, 'entity_type' => 'node', 'bundle' => 'article', 'force' => true], new ExecutionContext($this->actor, 'b-12')));
    }

    public function testFieldStorageCreateMetadataExposesSortedRegisteredFieldTypeEnum(): void
    {
        $op = $this->registry->get('field_storage.create');
        $meta = $op->metadata();
        $properties = $meta->inputSchema['properties'] ?? null;
        self::assertIsArray($properties);
        $typeSchema = $properties['type'] ?? null;
        self::assertIsArray($typeSchema);

        self::assertSame([
            'boolean',
            'color',
            'datetime',
            'email',
            'entity_reference',
            'float',
            'integer',
            'json',
            'slug',
            'string',
            'text',
            'url',
        ], $typeSchema['enum'] ?? null);
        self::assertIsString($typeSchema['description'] ?? null);
        self::assertStringContainsString('string', $typeSchema['description']);
        self::assertStringContainsString('text', $typeSchema['description']);
        self::assertStringContainsString('url', $typeSchema['description']);
        self::assertStringContainsString('email', $typeSchema['description']);
        self::assertStringContainsString('color', $typeSchema['description']);

        // Custom registered field types are dynamically included in sorted order.
        $customRegistry = FieldTypeRegistry::withBuiltInTypes();
        $customRegistry->register(new class implements FieldTypeInterface {
            public function type(): string
            {
                return 'custom_badge';
            }

            public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
            {
                return ['type' => 'string'];
            }

            public function validate(
                mixed $value,
                FieldStorageDefinition $storage,
                FieldInstanceDefinition $instance,
            ): ValidationResult {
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
        $customOp = new FieldStorageCreateOperation(new InMemoryEntitySchemaRegistry(), $customRegistry);
        $customProps = $customOp->metadata()->inputSchema['properties'] ?? null;
        self::assertIsArray($customProps);
        $customTypeSchema = $customProps['type'] ?? null;
        self::assertIsArray($customTypeSchema);
        self::assertSame([
            'boolean',
            'color',
            'custom_badge',
            'datetime',
            'email',
            'entity_reference',
            'float',
            'integer',
            'json',
            'slug',
            'string',
            'text',
            'url',
        ], $customTypeSchema['enum'] ?? null);

        // Empty registry omits enum so schema remains valid JSON Schema.
        $emptyOp = new FieldStorageCreateOperation(new InMemoryEntitySchemaRegistry(), new FieldTypeRegistry());
        $emptyProps = $emptyOp->metadata()->inputSchema['properties'] ?? null;
        self::assertIsArray($emptyProps);
        $emptyTypeSchema = $emptyProps['type'] ?? null;
        self::assertIsArray($emptyTypeSchema);
        self::assertArrayNotHasKey('enum', $emptyTypeSchema);
    }

    public function testOperationVisibilityEnforcerDiscoversOnlyListAndGetForReadPublishedActor(): void
    {
        $visibilityEnforcer = new class implements OperationVisibilityEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}

            public function canDiscover(ActorInterface $actor, OperationMetadata $metadata): bool
            {
                $scopes = $actor->scopes();

                foreach ($metadata->requiredPermissions as $required) {
                    if (!in_array($required, $scopes, true)) {
                        return false;
                    }
                }

                if ($metadata->discoveryPermissionPatterns === []) {
                    return true;
                }

                foreach ($metadata->discoveryPermissionPatterns as $pattern) {
                    $regex = '/^' . str_replace('\*', '[^.]+', preg_quote($pattern, '/')) . '$/';
                    foreach ($scopes as $scope) {
                        if (preg_match($regex, $scope) === 1) {
                            return true;
                        }
                    }
                }

                return false;
            }
        };

        $readPublishedActor = new class implements ActorInterface {
            public function id(): string
            {
                return 'public_reader';
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return ['entity.node.article.read_published'];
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

        $discoverable = [];
        foreach ($this->registry->all() as $operation) {
            if ($visibilityEnforcer->canDiscover($readPublishedActor, $operation->metadata())) {
                $discoverable[] = $operation->metadata()->name;
            }
        }
        sort($discoverable);

        self::assertSame(['entity.get', 'entity.list'], $discoverable);
    }

    public function testFieldStorageCreateRejectsInvalidUrlAndEmailSettingsInDryRunAndLive(): void
    {
        $this->bus->execute(new OperationRequest(
            'entity_type.create',
            ['id' => 'profile', 'label' => 'Profile'],
            new ExecutionContext($this->actor, 'fs-1'),
        ));

        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                [
                    'entity_type' => 'profile',
                    'name' => 'website',
                    'type' => 'url',
                    'settings' => ['allowed_schemes' => ['javascript']],
                ],
                new ExecutionContext($this->actor, 'fs-2', dryRun: true),
            ));
            self::fail('Expected EntityException for dangerous URL scheme in field_storage.create.');
        } catch (EntityException $e) {
            self::assertStringContainsString('javascript', $e->getMessage());
        }

        try {
            $this->bus->execute(new OperationRequest(
                'field_storage.create',
                [
                    'entity_type' => 'profile',
                    'name' => 'contact_email',
                    'type' => 'email',
                    'settings' => ['minLength' => 50, 'maxLength' => 10],
                ],
                new ExecutionContext($this->actor, 'fs-3', dryRun: true),
            ));
            self::fail('Expected EntityException for inverted email bounds in field_storage.create.');
        } catch (EntityException $e) {
            self::assertStringContainsString('minLength', $e->getMessage());
        }
    }

    public function testAllOperationAndConfigSchemasUseSnakeCasePropertyKeys(): void
    {
        foreach ($this->registry->all() as $operation) {
            $meta = $operation->metadata();
            self::assertSchemaPropertiesAreSnakeCase($meta->inputSchema, $meta->name . '.inputSchema');
            self::assertSchemaPropertiesAreSnakeCase($meta->outputSchema, $meta->name . '.outputSchema');
        }

        foreach (ConfigEntitySchemaRegistry::schemaProviders() as $provider) {
            self::assertSchemaPropertiesAreSnakeCase($provider->schema(), 'config:' . $provider->prefix());
        }

        self::assertSame([
            'type' => 'object',
            'required' => [
                'id',
                'entity_type',
                'bundle',
                'revision_id',
                'state',
                'display_label',
                'fields',
                'created_at',
                'updated_at',
                'created_by',
                'updated_by',
            ],
            'properties' => [
                'id' => ['type' => 'string'],
                'entity_type' => ['type' => 'string'],
                'bundle' => ['type' => 'string'],
                'revision_id' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'display_label' => ['type' => 'string'],
                'fields' => ['type' => 'object'],
                'created_at' => ['type' => 'string'],
                'updated_at' => ['type' => 'string'],
                'created_by' => ['type' => 'string'],
                'updated_by' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ], EntityOperationSchemas::entityRecordSchema());

        self::assertSame([
            'type' => 'object',
            'required' => ['entity_id', 'revisions', 'count'],
            'properties' => [
                'entity_id' => ['type' => 'string'],
                'revisions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => [
                            'revision_id',
                            'entity_id',
                            'entity_type',
                            'bundle',
                            'state',
                            'fields',
                            'log_message',
                            'actor_id',
                            'actor_type',
                            'created_at',
                        ],
                        'properties' => [
                            'revision_id' => ['type' => 'string'],
                            'entity_id' => ['type' => 'string'],
                            'entity_type' => ['type' => 'string'],
                            'bundle' => ['type' => 'string'],
                            'state' => ['type' => 'string'],
                            'fields' => ['type' => 'object'],
                            'log_message' => ['type' => 'string'],
                            'actor_id' => ['type' => 'string'],
                            'actor_type' => ['type' => 'string'],
                            'created_at' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'count' => ['type' => 'integer', 'minimum' => 0],
            ],
            'additionalProperties' => false,
        ], $this->registry->get('entity.revisions')->metadata()->outputSchema);

        self::assertSame([
            'type' => 'object',
            'required' => ['target_id', 'count', 'redacted_count', 'references'],
            'properties' => [
                'target_id' => ['type' => 'string'],
                'count' => ['type' => 'integer', 'minimum' => 0],
                'redacted_count' => ['type' => 'integer', 'minimum' => 0],
                'references' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => [
                            'source_id',
                            'source_entity_type',
                            'source_bundle',
                            'source_display_label',
                            'source_state',
                            'field_name',
                        ],
                        'properties' => [
                            'source_id' => ['type' => 'string'],
                            'source_entity_type' => ['type' => 'string'],
                            'source_bundle' => ['type' => 'string'],
                            'source_display_label' => ['type' => 'string'],
                            'source_state' => [
                                'type' => 'string',
                                'enum' => ['draft', 'in_review', 'published', 'archived'],
                            ],
                            'field_name' => ['type' => 'string'],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'additionalProperties' => false,
        ], $this->registry->get('entity.references')->metadata()->outputSchema);
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function assertSchemaPropertiesAreSnakeCase(array $schema, string $path): void
    {
        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $requiredKey) {
                self::assertIsString($requiredKey, $path . '.required entries must be strings.');
                self::assertMatchesRegularExpression(
                    '/\A[a-z][a-z0-9_]*\z/',
                    $requiredKey,
                    sprintf('%s required key "%s" must be snake_case.', $path, $requiredKey),
                );
            }
        }

        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $propName => $propSchema) {
                self::assertIsString($propName, $path . '.properties keys must be strings.');
                self::assertMatchesRegularExpression(
                    '/\A[a-z][a-z0-9_]*\z/',
                    $propName,
                    sprintf('%s property "%s" must be snake_case.', $path, $propName),
                );

                if (is_array($propSchema)) {
                    self::assertSchemaPropertiesAreSnakeCase($propSchema, $path . '.' . $propName);
                }
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            self::assertSchemaPropertiesAreSnakeCase($schema['items'], $path . '[]');
        }
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function assertValidOutput(string $operationName, array $data): void
    {
        $op = $this->registry->get($operationName);
        self::assertInstanceOf(OperationInterface::class, $op);
        $schema = $op->metadata()->outputSchema;

        $result = $this->validator->validate($data, $schema);
        self::assertTrue($result->isValid(), sprintf('Output of %s did not match its outputSchema.', $operationName));

        // Verify outputSchema enforces required properties & additionalProperties: false.
        $withExtra = $data;
        $withExtra['__unexpected__'] = true;
        self::assertFalse(
            $this->validator->validate($withExtra, $schema)->isValid(),
            sprintf('outputSchema for %s must reject additionalProperties.', $operationName),
        );

        foreach ($data as $key => $_value) {
            $withoutKey = $data;
            unset($withoutKey[$key]);
            self::assertFalse(
                $this->validator->validate($withoutKey, $schema)->isValid(),
                sprintf('outputSchema for %s must require "%s".', $operationName, $key),
            );
        }
    }
}
