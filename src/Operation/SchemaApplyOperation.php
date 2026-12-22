<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\ConfigChange;
use PhrameCms\Config\SchemaRegistry;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Schema\SchemaApplyResult;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

final readonly class SchemaApplyOperation implements OperationInterface
{
    public const string LOG_CHANNEL = 'entity';

    private SchemaRegistry $configSchemaRegistry;

    public function __construct(
        private ConfigEntitySchemaRegistry $schemaRegistry,
        private ?EntitySecondaryIndexSynchronizerInterface $indexSynchronizer = null,
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
    ) {
        $this->configSchemaRegistry = new SchemaRegistry(ConfigEntitySchemaRegistry::schemaProviders());
    }

    public function metadata(): OperationMetadata
    {
        $changeSchema = [
            'type' => 'object',
            'required' => ['name', 'before', 'after'],
            'properties' => [
                'name' => ['type' => 'string'],
                'before' => ['type' => ['object', 'null']],
                'after' => ['type' => ['object', 'null']],
            ],
            'additionalProperties' => false,
        ];

        return new OperationMetadata(
            name: 'schema.apply',
            description: 'Atomically create or update multiple entity types, bundles, field storages, and field instances in one additive batch with dry-run diff support and a single rollback snapshot. Never deletes omitted definitions. Inspect existing schemas via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'entity_types' => [
                        'type' => 'array',
                        'description' => 'Optional list of entity type definitions to create or update.',
                        'items' => [
                            'type' => 'object',
                            'required' => ['id', 'label'],
                            'properties' => [
                                'id' => [
                                    'type' => 'string',
                                    'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                    'description' => 'Machine name of the entity type (e.g. "content", "taxonomy").',
                                ],
                                'label' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'description' => 'Human-readable display name for the entity type.',
                                ],
                                'description' => [
                                    'type' => 'string',
                                    'description' => 'Optional description of the entity type purpose.',
                                ],
                                'revisionable' => [
                                    'type' => 'boolean',
                                    'description' => 'Whether entities of this type keep immutable revision history (default: true).',
                                ],
                                'translatable' => [
                                    'type' => 'boolean',
                                    'description' => 'Whether entities of this type support translations (default: false).',
                                ],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'bundles' => [
                        'type' => 'array',
                        'description' => 'Optional list of bundle definitions to create or update.',
                        'items' => [
                            'type' => 'object',
                            'required' => ['entity_type', 'id', 'label'],
                            'properties' => [
                                'entity_type' => [
                                    'type' => 'string',
                                    'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                    'description' => 'Parent entity type machine name (existing or declared in entity_types).',
                                ],
                                'id' => [
                                    'type' => 'string',
                                    'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                    'description' => 'Machine name of the bundle (e.g. "article", "category").',
                                ],
                                'label' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'description' => 'Human-readable display name for the bundle.',
                                ],
                                'description' => [
                                    'type' => 'string',
                                    'description' => 'Optional description of the bundle.',
                                ],
                                'default_state' => [
                                    'type' => 'string',
                                    'enum' => WorkflowState::values(),
                                    'description' => 'Default workflow state for newly created entities (default: "draft").',
                                ],
                                'label_template' => [
                                    'type' => ['string', 'null'],
                                    'maxLength' => BundleDefinition::MAX_LABEL_TEMPLATE_LENGTH,
                                    'description' => 'Optional display-label template using {field_name} or metadata placeholders (e.g. "{title}"). Pass null to clear.',
                                ],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                    'fields' => [
                        'type' => 'array',
                        'description' => 'Optional list of reusable field storage definitions with optional bundle instance attachments.',
                        'items' => [
                            'type' => 'object',
                            'required' => ['entity_type', 'name', 'type'],
                            'properties' => [
                                'entity_type' => [
                                    'type' => 'string',
                                    'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                    'description' => 'Parent entity type machine name (existing or declared in entity_types).',
                                ],
                                'name' => [
                                    'type' => 'string',
                                    'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                    'description' => 'Field machine name shared across bundles of this entity type. Reserved base column names (id, entity_type, bundle, revision_id, state, created_at, updated_at, created_by, updated_by) are not allowed.',
                                ],
                                'type' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'description' => 'Registered field type machine name (e.g. "string", "text", "integer", "float", "boolean", "datetime", "json", "slug", "url", "email", "color", "entity_reference").',
                                ],
                                'cardinality' => [
                                    'type' => 'integer',
                                    'minimum' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
                                    'description' => 'Max values per entity: 1 for single value (default), -1 for unlimited array, or >1 for a fixed-size array (0 is invalid).',
                                ],
                                'settings' => [
                                    'type' => 'object',
                                    'description' => 'Optional field-type settings (e.g. {"target_entity_type": "taxonomy", "target_bundles": ["category"]} for entity_reference).',
                                ],
                                'instances' => [
                                    'type' => 'array',
                                    'description' => 'Optional list of bundle attachments for this field storage.',
                                    'items' => [
                                        'type' => 'object',
                                        'required' => ['bundle', 'label'],
                                        'properties' => [
                                            'bundle' => [
                                                'type' => 'string',
                                                'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                                                'description' => 'Target bundle machine name (existing or declared in bundles).',
                                            ],
                                            'label' => [
                                                'type' => 'string',
                                                'minLength' => 1,
                                                'description' => 'Human-readable field label shown in forms and schemas.',
                                            ],
                                            'description' => [
                                                'type' => 'string',
                                                'description' => 'Optional help text describing the field.',
                                            ],
                                            'required' => [
                                                'type' => 'boolean',
                                                'description' => 'Whether a non-null value is required on entity creation/update (default: false).',
                                            ],
                                            'default_value' => [
                                                'type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
                                                'description' => 'Optional default value matching the field type schema.',
                                            ],
                                            'constraints' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'unique' => [
                                                        'type' => 'boolean',
                                                        'description' => 'Whether field values must be unique within this bundle across all workflow states (single-value scalar fields only).',
                                                    ],
                                                ],
                                                'description' => 'Optional per-bundle validation overrides (e.g. unique, minLength, maxLength, pattern, enum, minimum, maximum, target_bundles).',
                                            ],
                                            'api_visible' => [
                                                'type' => 'boolean',
                                                'description' => 'Whether this field is exposed in public API schemas and responses (default: true).',
                                            ],
                                            'weight' => [
                                                'type' => 'integer',
                                                'description' => 'Optional display ordering weight for forms and compiled schemas (lower weights appear first; default: 0 on new instances, preserved if omitted when updating).',
                                            ],
                                        ],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['changed', 'snapshot_id', 'summary', 'diff'],
                'properties' => [
                    'changed' => ['type' => 'boolean'],
                    'snapshot_id' => ['type' => ['string', 'null']],
                    'summary' => [
                        'type' => 'object',
                        'required' => [
                            'entity_types',
                            'bundles',
                            'field_storages',
                            'field_instances',
                            'created',
                            'updated',
                            'unchanged',
                        ],
                        'properties' => [
                            'entity_types' => ['type' => 'integer', 'minimum' => 0],
                            'bundles' => ['type' => 'integer', 'minimum' => 0],
                            'field_storages' => ['type' => 'integer', 'minimum' => 0],
                            'field_instances' => ['type' => 'integer', 'minimum' => 0],
                            'created' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'updated' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'unchanged' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'additionalProperties' => false,
                    ],
                    'diff' => [
                        'type' => 'object',
                        'required' => ['added', 'modified', 'removed'],
                        'properties' => [
                            'added' => [
                                'type' => 'array',
                                'items' => $changeSchema,
                            ],
                            'modified' => [
                                'type' => 'array',
                                'items' => $changeSchema,
                            ],
                            'removed' => [
                                'type' => 'array',
                                'items' => $changeSchema,
                            ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['schema.modify'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $rawEntityTypes = self::optionalListOfObjects($input, 'entity_types');
        $rawBundles = self::optionalListOfObjects($input, 'bundles');
        $rawFields = self::optionalListOfObjects($input, 'fields');

        $entityTypes = [];
        foreach ($rawEntityTypes as $item) {
            $id = EntityOperationSchemas::requireString($item, 'id');
            $label = EntityOperationSchemas::requireString($item, 'label');
            $existing = $this->schemaRegistry->getEntityType($id);

            $description = array_key_exists('description', $item)
                ? EntityOperationSchemas::requireString($item, 'description')
                : ($existing !== null ? $existing->description : '');
            $revisionable = array_key_exists('revisionable', $item)
                ? EntityOperationSchemas::requireBool($item, 'revisionable')
                : ($existing !== null ? $existing->revisionable : true);
            $translatable = array_key_exists('translatable', $item)
                ? EntityOperationSchemas::requireBool($item, 'translatable')
                : ($existing !== null ? $existing->translatable : false);

            $entityTypes[] = new EntityTypeDefinition(
                id: $id,
                label: $label,
                description: $description,
                revisionable: $revisionable,
                translatable: $translatable,
            );
        }

        $bundles = [];
        foreach ($rawBundles as $item) {
            $entityType = EntityOperationSchemas::requireString($item, 'entity_type');
            $id = EntityOperationSchemas::requireString($item, 'id');
            $label = EntityOperationSchemas::requireString($item, 'label');
            $existing = $this->schemaRegistry->getBundle($entityType, $id);

            $description = array_key_exists('description', $item)
                ? EntityOperationSchemas::requireString($item, 'description')
                : ($existing !== null ? $existing->description : '');

            if (array_key_exists('default_state', $item)) {
                $defaultStateRaw = EntityOperationSchemas::requireString($item, 'default_state');
                $defaultState = WorkflowState::tryFrom($defaultStateRaw);
                if ($defaultState === null) {
                    throw new EntityException(sprintf('Invalid default_state "%s".', $defaultStateRaw));
                }
            } else {
                $defaultState = $existing !== null ? $existing->defaultState : WorkflowState::Draft;
            }

            $labelTemplate = array_key_exists('label_template', $item)
                ? EntityOperationSchemas::optionalNullableString($item, 'label_template')
                : ($existing !== null ? $existing->labelTemplate : null);

            $bundles[] = new BundleDefinition(
                entityType: $entityType,
                id: $id,
                label: $label,
                description: $description,
                defaultState: $defaultState,
                labelTemplate: $labelTemplate,
            );
        }

        $fieldStorages = [];
        $fieldInstances = [];
        /** @var list<array{string, string, string}> $uniqueEnabled */
        $uniqueEnabled = [];
        /** @var list<array{string, string, string}> $uniqueDisabled */
        $uniqueDisabled = [];
        foreach ($rawFields as $item) {
            $entityType = EntityOperationSchemas::requireString($item, 'entity_type');
            $name = EntityOperationSchemas::requireString($item, 'name');
            $type = EntityOperationSchemas::requireString($item, 'type');
            $existingStorage = $this->schemaRegistry->getFieldStorage($entityType, $name);

            if (array_key_exists('cardinality', $item)) {
                if (!is_int($item['cardinality'])) {
                    throw new EntityException('Input "cardinality" must be an integer.');
                }
                $cardinality = $item['cardinality'];
            } else {
                $cardinality = $existingStorage !== null ? $existingStorage->cardinality : 1;
            }

            $settings = array_key_exists('settings', $item)
                ? EntityOperationSchemas::requireObject($item, 'settings')
                : ($existingStorage !== null && $existingStorage->type === $type ? $existingStorage->settings : []);

            $fieldStorages[] = new FieldStorageDefinition(
                entityType: $entityType,
                name: $name,
                type: $type,
                cardinality: $cardinality,
                settings: $settings,
            );

            $rawInstances = self::optionalListOfObjects($item, 'instances');
            foreach ($rawInstances as $instanceItem) {
                $bundle = EntityOperationSchemas::requireString($instanceItem, 'bundle');
                $label = EntityOperationSchemas::requireString($instanceItem, 'label');
                $existingInstance = $this->schemaRegistry->getFieldInstance($entityType, $bundle, $name);

                $description = array_key_exists('description', $instanceItem)
                    ? EntityOperationSchemas::requireString($instanceItem, 'description')
                    : ($existingInstance !== null ? $existingInstance->description : '');
                $required = array_key_exists('required', $instanceItem)
                    ? EntityOperationSchemas::requireBool($instanceItem, 'required')
                    : ($existingInstance !== null ? $existingInstance->required : false);
                $defaultValue = array_key_exists('default_value', $instanceItem)
                    ? $instanceItem['default_value']
                    : ($existingInstance !== null ? $existingInstance->defaultValue : null);
                $constraints = array_key_exists('constraints', $instanceItem)
                    ? EntityOperationSchemas::requireObject($instanceItem, 'constraints')
                    : ($existingInstance !== null ? $existingInstance->constraints : []);
                $apiVisible = array_key_exists('api_visible', $instanceItem)
                    ? EntityOperationSchemas::requireBool($instanceItem, 'api_visible')
                    : ($existingInstance !== null ? $existingInstance->apiVisible : true);
                $requestedWeight = EntityOperationSchemas::optionalPresentInt($instanceItem, 'weight');
                $weight = $requestedWeight ?? ($existingInstance !== null ? $existingInstance->weight : 0);

                $newInstance = new FieldInstanceDefinition(
                    entityType: $entityType,
                    bundle: $bundle,
                    fieldName: $name,
                    label: $label,
                    description: $description,
                    required: $required,
                    defaultValue: $defaultValue,
                    constraints: $constraints,
                    apiVisible: $apiVisible,
                    weight: $weight,
                );
                $fieldInstances[] = $newInstance;

                $wasUnique = $existingInstance !== null && $existingInstance->isUnique();
                $isUnique = $newInstance->isUnique();
                if (!$wasUnique && $isUnique) {
                    $uniqueEnabled[] = [$entityType, $bundle, $name];
                } elseif ($wasUnique && !$isUnique) {
                    $uniqueDisabled[] = [$entityType, $bundle, $name];
                }
            }
        }

        $batchEntityTypes = self::collectBatchEntityTypes($entityTypes, $bundles, $fieldStorages);

        if ($this->indexSynchronizer !== null && $uniqueEnabled !== []) {
            $dryValidation = $this->applyBatchOrLogConflict(
                entityTypes: $entityTypes,
                bundles: $bundles,
                fieldStorages: $fieldStorages,
                fieldInstances: $fieldInstances,
                actorId: $context->actor->id(),
                batchDryRun: true,
                requestDryRun: $context->dryRun,
                batchEntityTypes: $batchEntityTypes,
            );

            foreach ($uniqueEnabled as [$et, $b, $fn]) {
                try {
                    $this->indexSynchronizer->assertNoUniqueDuplicates($et, $b, $fn);
                } catch (SchemaConflictException $e) {
                    $this->logSchemaConflict($e, $context->dryRun, $batchEntityTypes, $et);

                    throw $e;
                }
            }

            if ($context->dryRun) {
                $applyResult = $dryValidation;
            } else {
                $applyResult = $this->applyBatchOrLogConflict(
                    entityTypes: $entityTypes,
                    bundles: $bundles,
                    fieldStorages: $fieldStorages,
                    fieldInstances: $fieldInstances,
                    actorId: $context->actor->id(),
                    batchDryRun: false,
                    requestDryRun: $context->dryRun,
                    batchEntityTypes: $batchEntityTypes,
                );
            }
        } else {
            $applyResult = $this->applyBatchOrLogConflict(
                entityTypes: $entityTypes,
                bundles: $bundles,
                fieldStorages: $fieldStorages,
                fieldInstances: $fieldInstances,
                actorId: $context->actor->id(),
                batchDryRun: $context->dryRun,
                requestDryRun: $context->dryRun,
                batchEntityTypes: $batchEntityTypes,
            );
        }

        if (!$context->dryRun && $this->indexSynchronizer !== null) {
            /** @var list<array{0: string, 1: string, 2: string}> $backfilled */
            $backfilled = [];
            $currentEntityType = '';
            $currentBundle = '';

            try {
                foreach ($uniqueEnabled as [$et, $b, $fn]) {
                    $currentEntityType = $et;
                    $currentBundle = $b;
                    $this->indexSynchronizer->backfillUniqueFieldInstance($et, $b, $fn);
                    $backfilled[] = [$et, $b, $fn];
                }
            } catch (Throwable $e) {
                if ($e instanceof SchemaConflictException) {
                    $this->logSchemaConflict($e, false, $batchEntityTypes, $currentEntityType);
                } else {
                    $this->logger()?->error('Schema apply failed during unique-index backfill.', [
                        'exception' => $e,
                        'entity_type' => $currentEntityType,
                        'bundle' => $currentBundle,
                    ]);
                }

                $snapshotId = $applyResult->mutation->snapshotId;
                $rolledBack = $snapshotId === null;

                if ($snapshotId !== null) {
                    try {
                        $this->schemaRegistry->rollbackSchemaSnapshot(
                            snapshotId: $snapshotId,
                            actorId: $context->actor->id(),
                            reason: 'Rollback schema.apply after unique-index backfill failure',
                        );
                        $rolledBack = true;
                    } catch (Throwable) {
                        // Preserve the original backfill failure if compensating rollback fails.
                    }
                }

                if ($rolledBack) {
                    foreach (array_reverse($backfilled) as [$bEt, $bB, $bFn]) {
                        try {
                            $this->indexSynchronizer->purgeUniqueFieldInstance($bEt, $bB, $bFn);
                        } catch (Throwable) {
                            // Best-effort cleanup of partially backfilled unique indexes.
                        }
                    }
                }

                throw $e;
            }

            foreach ($uniqueDisabled as [$et, $b, $fn]) {
                $this->indexSynchronizer->purgeUniqueFieldInstance($et, $b, $fn);
            }
        }

        $serialize = $this->serializeChange(...);
        $diff = [
            'added' => array_map($serialize, $applyResult->mutation->diff->created),
            'modified' => array_map($serialize, $applyResult->mutation->diff->updated),
            'removed' => array_map($serialize, $applyResult->mutation->diff->deleted),
        ];

        return new OperationResult(
            data: [
                'changed' => $applyResult->changed(),
                'snapshot_id' => $applyResult->mutation->snapshotId,
                'summary' => [
                    'entity_types' => $applyResult->entityTypeCount,
                    'bundles' => $applyResult->bundleCount,
                    'field_storages' => $applyResult->fieldStorageCount,
                    'field_instances' => $applyResult->fieldInstanceCount,
                    'created' => $applyResult->created,
                    'updated' => $applyResult->updated,
                    'unchanged' => $applyResult->unchanged,
                ],
                'diff' => $diff,
            ],
            dryRun: $applyResult->mutation->dryRun,
            diff: $diff,
            target: 'schema',
            beforeHash: $applyResult->mutation->beforeHash,
            afterHash: $applyResult->mutation->afterHash,
        );
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array<string, mixed>>
     *
     * @throws EntityException
     */
    private static function optionalListOfObjects(array $input, string $key): array
    {
        if (!array_key_exists($key, $input)) {
            return [];
        }

        $raw = $input[$key];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new EntityException(sprintf('Input "%s" must be an array.', $key));
        }

        $items = [];
        foreach ($raw as $index => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw new EntityException(sprintf('Input "%s[%d]" must be an object/associative array.', $key, $index));
            }
            $items[] = EntityOperationSchemas::normalizeObject($item);
        }

        return $items;
    }

    /**
     * @param list<EntityTypeDefinition>    $entityTypes
     * @param list<BundleDefinition>        $bundles
     * @param list<FieldStorageDefinition>  $fieldStorages
     * @param list<FieldInstanceDefinition> $fieldInstances
     * @param list<string>                  $batchEntityTypes
     *
     * @throws EntityException|SchemaConflictException
     */
    private function applyBatchOrLogConflict(
        array $entityTypes,
        array $bundles,
        array $fieldStorages,
        array $fieldInstances,
        string $actorId,
        bool $batchDryRun,
        bool $requestDryRun,
        array $batchEntityTypes,
    ): SchemaApplyResult {
        try {
            return $this->schemaRegistry->applySchemaBatch(
                entityTypes: $entityTypes,
                bundles: $bundles,
                fieldStorages: $fieldStorages,
                fieldInstances: $fieldInstances,
                actorId: $actorId,
                dryRun: $batchDryRun,
            );
        } catch (SchemaConflictException $e) {
            $this->logSchemaConflict($e, $requestDryRun, $batchEntityTypes);

            throw $e;
        }
    }

    private function logger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
    }

    /**
     * @param list<string> $batchEntityTypes
     */
    private function logSchemaConflict(
        SchemaConflictException $exception,
        bool $dryRun,
        array $batchEntityTypes,
        ?string $entityType = null,
    ): void {
        $logger = $this->logger();
        if ($logger === null) {
            return;
        }

        $logger->notice('Schema apply rejected due to schema conflict.', [
            'entity_type' => $entityType ?? implode(', ', $batchEntityTypes),
            'conflict' => $exception->getMessage(),
            'dry_run' => $dryRun,
        ]);
    }

    /**
     * @param list<EntityTypeDefinition>   $entityTypes
     * @param list<BundleDefinition>       $bundles
     * @param list<FieldStorageDefinition> $fieldStorages
     *
     * @return list<string>
     */
    private static function collectBatchEntityTypes(
        array $entityTypes,
        array $bundles,
        array $fieldStorages,
    ): array {
        /** @var array<string, true> $names */
        $names = [];

        foreach ($entityTypes as $entityType) {
            $names[$entityType->id] = true;
        }

        foreach ($bundles as $bundle) {
            $names[$bundle->entityType] = true;
        }

        foreach ($fieldStorages as $storage) {
            $names[$storage->entityType] = true;
        }

        return array_keys($names);
    }

    /**
     * @return array{
     *     name: string,
     *     before: array<string, mixed>|null,
     *     after: array<string, mixed>|null,
     * }
     */
    private function serializeChange(ConfigChange $change): array
    {
        $schemas = $this->configSchemaRegistry->schemasFor($change->name);

        return [
            'name' => $change->name,
            'before' => $change->before !== null
                ? self::normalizeConfigPayload($change->before, $schemas)
                : null,
            'after' => $change->after !== null
                ? self::normalizeConfigPayload($change->after, $schemas)
                : null,
        ];
    }

    /**
     * Normalizes a configuration payload through schema-aware Canonicalizer encoding so empty
     * object-typed maps (such as `settings` and `constraints`) serialize as JSON objects (`{}`)
     * while preserving PHP associative array access for non-empty maps.
     *
     * @param array<string, mixed>       $payload
     * @param list<array<string, mixed>> $schemas
     *
     * @return array<string, mixed>
     */
    private static function normalizeConfigPayload(array $payload, array $schemas): array
    {
        $encoded = Canonicalizer::encodeWithSchemas($payload, $schemas);
        $decoded = json_decode($encoded, associative: false, flags: JSON_THROW_ON_ERROR);
        assert($decoded instanceof stdClass);

        return self::decodeObjectNode($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeObjectNode(stdClass $object): array
    {
        /** @var array<string, mixed> $result */
        $result = array_map(self::decodeValue(...), get_object_vars($object));

        return $result;
    }

    private static function decodeValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $normalized = self::decodeObjectNode($value);

            return array_is_list($normalized) ? (object) $normalized : $normalized;
        }

        if (is_array($value)) {
            return array_map(self::decodeValue(...), $value);
        }

        return $value;
    }
}
