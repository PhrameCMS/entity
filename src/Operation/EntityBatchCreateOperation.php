<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\EntityLabelResolver;
use PhrameCms\Entity\Schema\MachineNameValidator;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Clock\ClockInterface;

final readonly class EntityBatchCreateOperation implements OperationInterface
{
    public const int MIN_ITEMS = 1;

    public const int MAX_ITEMS = 100;

    private const string UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private EntityRepositoryInterface $repository,
        private EntitySchemaRegistryInterface $schemaRegistry,
        private PolicyEnforcerInterface $policyEnforcer,
        private EntityFieldPreviewer $fieldPreviewer,
        private ConnectionInterface $connection,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.batch_create',
            description: 'Atomically create between 1 and 100 entities of a single bundle in one transaction with bundle-scoped RBAC, intra-batch uniqueness checks, deferred post-commit events, and dry-run support. Inspect required fields via entity.schema first.',
            inputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'items'],
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Entity type machine name.',
                    ],
                    'bundle' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Bundle machine name.',
                    ],
                    'items' => [
                        'type' => 'array',
                        'minItems' => self::MIN_ITEMS,
                        'maxItems' => self::MAX_ITEMS,
                        'description' => 'List of 1 to 100 entity payloads to create atomically.',
                        'items' => [
                            'type' => 'object',
                            'required' => ['fields'],
                            'properties' => [
                                'fields' => [
                                    'type' => 'object',
                                    'description' => 'Map of attached bundle field names to values matching the compiled schema from entity.schema.',
                                ],
                                'id' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => 64,
                                    'description' => 'Optional custom entity ID (auto-generated when omitted).',
                                ],
                                'state' => [
                                    'type' => 'string',
                                    'enum' => WorkflowState::values(),
                                    'description' => 'Optional initial workflow state (defaults to bundle default_state; "published" requires publish permission).',
                                ],
                                'log_message' => [
                                    'type' => 'string',
                                    'description' => 'Optional revision log message describing the initial creation.',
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
                'required' => ['count', 'ids', 'items', 'diff'],
                'properties' => [
                    'count' => [
                        'type' => 'integer',
                        'minimum' => self::MIN_ITEMS,
                    ],
                    'ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'items' => [
                        'type' => 'array',
                        'items' => EntityOperationSchemas::entityRecordSchema(),
                    ],
                    'diff' => EntityOperationSchemas::diffSchema(),
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: ['entity.*.*.create'],
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $entityType = EntityOperationSchemas::requireString($input, 'entity_type');
        $bundle = EntityOperationSchemas::requireString($input, 'bundle');
        MachineNameValidator::assertValid($entityType, 'entity type');
        MachineNameValidator::assertValid($bundle, 'bundle');

        $parsedItems = $this->parseItems($input);

        $createPermission = sprintf('entity.%s.%s.create', $entityType, $bundle);
        $publishPermission = sprintf('entity.%s.%s.publish', $entityType, $bundle);

        $hasExplicitPublish = false;
        $hasOmittedState = false;
        foreach ($parsedItems as $item) {
            if ($item['state'] === WorkflowState::Published) {
                $hasExplicitPublish = true;
            } elseif ($item['state'] === null) {
                $hasOmittedState = true;
            }
        }

        $policyContext = [
            'input' => $input,
            'dryRun' => $context->dryRun,
            'correlationId' => $context->correlationId,
            'entity_type' => $entityType,
            'bundle' => $bundle,
        ];

        $initialPermissions = $hasExplicitPublish
            ? [$createPermission, $publishPermission]
            : [$createPermission];

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $this->metadata()->name,
            requiredPermissions: $initialPermissions,
            context: $policyContext,
        );

        $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);
        if (
            !$hasExplicitPublish
            && $hasOmittedState
            && $bundleDefinition !== null
            && $bundleDefinition->defaultState === WorkflowState::Published
        ) {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $this->metadata()->name,
                requiredPermissions: [$createPermission, $publishPermission],
                context: $policyContext,
            );
        }

        $actorId = $context->actor->id();
        if (trim($actorId) === '') {
            throw new EntityException('Actor ID must be a non-empty string.');
        }

        if ($this->schemaRegistry->getEntityType($entityType) === null) {
            throw EntityNotFoundException::forId($entityType, 'entity_type');
        }

        if ($bundleDefinition === null) {
            throw EntityNotFoundException::forId($bundle, $entityType);
        }

        if ($context->dryRun) {
            return $this->executeDryRun(
                entityType: $entityType,
                bundle: $bundle,
                defaultState: $bundleDefinition->defaultState,
                labelTemplate: $bundleDefinition->labelTemplate,
                items: $parsedItems,
                actorId: $actorId,
            );
        }

        /** @var list<EntityRecord> $createdRecords */
        $createdRecords = $this->connection->transactional(function () use (
            $entityType,
            $bundle,
            $parsedItems,
            $actorId,
            $context,
        ): array {
            $records = [];

            foreach ($parsedItems as $index => $item) {
                try {
                    $records[] = $this->repository->create(
                        entityType: $entityType,
                        bundle: $bundle,
                        fields: $item['fields'],
                        actorId: $actorId,
                        actorType: $context->actor->type(),
                        state: $item['state'],
                        logMessage: $item['log_message'],
                        id: $item['id'],
                    );
                } catch (ValidationException $e) {
                    throw self::wrapValidationException($index, $e);
                } catch (EntityException $e) {
                    throw self::wrapEntityException($index, $e);
                }
            }

            return $records;
        });

        $ids = [];
        $serializedItems = [];
        foreach ($createdRecords as $record) {
            $ids[] = $record->id;
            $serializedItems[] = $record->toArray();
        }

        $afterPayload = [
            'count' => count($serializedItems),
            'ids' => $ids,
            'items' => $serializedItems,
        ];
        $diff = EntityOperationSchemas::buildDiff(null, $afterPayload);

        return new OperationResult(
            data: [
                'count' => count($serializedItems),
                'ids' => $ids,
                'items' => $serializedItems,
                'diff' => $diff,
            ],
            dryRun: false,
            diff: $diff,
            target: sprintf('%s.%s', $entityType, $bundle),
            beforeHash: null,
            afterHash: EntityOperationSchemas::hashArray($afterPayload),
        );
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{fields: array<string, mixed>, id: ?string, state: ?WorkflowState, log_message: string}>
     *
     * @throws ValidationException
     */
    private function parseItems(array $input): array
    {
        $rawItems = $input['items'] ?? null;
        if (!is_array($rawItems) || !array_is_list($rawItems)) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/items',
                    message: 'Input "items" must be a list of entity payloads.',
                    keyword: 'type',
                ),
            ]));
        }

        $count = count($rawItems);
        if ($count < self::MIN_ITEMS) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/items',
                    message: sprintf('Array must contain at least %d item(s).', self::MIN_ITEMS),
                    keyword: 'minItems',
                ),
            ]));
        }

        if ($count > self::MAX_ITEMS) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError(
                    path: '/items',
                    message: sprintf('Array must contain at most %d item(s).', self::MAX_ITEMS),
                    keyword: 'maxItems',
                ),
            ]));
        }

        $parsed = [];
        foreach ($rawItems as $index => $rawItem) {
            if (!is_array($rawItem) || ($rawItem !== [] && array_is_list($rawItem))) {
                throw ValidationException::fromResult(ValidationResult::invalid([
                    new ValidationError(
                        path: sprintf('/items/%d', $index),
                        message: 'Each batch item must be an object.',
                        keyword: 'type',
                    ),
                ]));
            }

            $item = EntityOperationSchemas::normalizeObject($rawItem);

            $rawFields = $item['fields'] ?? null;
            if (!is_array($rawFields) || ($rawFields !== [] && array_is_list($rawFields))) {
                throw ValidationException::fromResult(ValidationResult::invalid([
                    new ValidationError(
                        path: sprintf('/items/%d/fields', $index),
                        message: 'Item "fields" must be an object.',
                        keyword: 'type',
                    ),
                ]));
            }

            $id = null;
            if (array_key_exists('id', $item)) {
                if (!is_string($item['id']) || trim($item['id']) === '' || strlen($item['id']) > 64) {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError(
                            path: sprintf('/items/%d/id', $index),
                            message: 'Entity ID must be a non-empty string up to 64 characters.',
                            keyword: 'minLength',
                        ),
                    ]));
                }
                $id = $item['id'];
            }

            $state = null;
            if (array_key_exists('state', $item)) {
                if (!is_string($item['state'])) {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError(
                            path: sprintf('/items/%d/state', $index),
                            message: 'Item "state" must be a valid workflow state string.',
                            keyword: 'type',
                        ),
                    ]));
                }

                $state = WorkflowState::tryFrom($item['state']);
                if ($state === null) {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError(
                            path: sprintf('/items/%d/state', $index),
                            message: sprintf('Invalid workflow state "%s".', $item['state']),
                            keyword: 'enum',
                        ),
                    ]));
                }
            }

            $logMessage = '';
            if (array_key_exists('log_message', $item)) {
                if (!is_string($item['log_message'])) {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError(
                            path: sprintf('/items/%d/log_message', $index),
                            message: 'Item "log_message" must be a string.',
                            keyword: 'type',
                        ),
                    ]));
                }
                $logMessage = $item['log_message'];
            }

            $parsed[] = [
                'fields' => EntityOperationSchemas::normalizeObject($rawFields),
                'id' => $id,
                'state' => $state,
                'log_message' => $logMessage,
            ];
        }

        return $parsed;
    }

    /**
     * @param list<array{fields: array<string, mixed>, id: ?string, state: ?WorkflowState, log_message: string}> $items
     *
     * @throws EntityException|ValidationException
     */
    private function executeDryRun(
        string $entityType,
        string $bundle,
        WorkflowState $defaultState,
        ?string $labelTemplate,
        array $items,
        string $actorId,
    ): OperationResult {
        $uniqueFieldNames = [];
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if ($instance->isUnique()) {
                $uniqueFieldNames[] = $instance->fieldName;
            }
        }

        $nowFormatted = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
        $persistedNow = new DateTimeImmutable($nowFormatted);

        /** @var array<string, int> $seenIds */
        $seenIds = [];
        /** @var array<string, array<string, int>> $seenUniqueValues */
        $seenUniqueValues = [];
        /** @var list<ValidationError> $errors */
        $errors = [];
        /** @var list<string> $previewIds */
        $previewIds = [];
        /** @var list<array<string, mixed>> $previewItems */
        $previewItems = [];

        foreach ($items as $index => $item) {
            $itemId = $item['id'];
            if ($itemId !== null) {
                if (isset($seenIds[$itemId])) {
                    $errors[] = new ValidationError(
                        path: sprintf('/items/%d/id', $index),
                        message: sprintf('Duplicate entity ID "%s" within batch (conflicts with item %d).', $itemId, $seenIds[$itemId]),
                        keyword: 'unique',
                    );
                } elseif ($this->repository->findById($itemId) !== null) {
                    $errors[] = new ValidationError(
                        path: sprintf('/items/%d/id', $index),
                        message: sprintf('Entity "%s" already exists.', $itemId),
                        keyword: 'unique',
                    );
                } else {
                    $seenIds[$itemId] = $index;
                }
            }

            try {
                $previewFields = $this->fieldPreviewer->previewCreateFields($entityType, $bundle, $item['fields']);
            } catch (ValidationException $e) {
                foreach (self::prefixValidationErrors($index, $e) as $error) {
                    $errors[] = $error;
                }
                continue;
            } catch (EntityException $e) {
                $errors[] = self::entityExceptionToValidationError($index, $e);
                continue;
            }

            foreach ($uniqueFieldNames as $fieldName) {
                if (!array_key_exists($fieldName, $previewFields) || $previewFields[$fieldName] === null) {
                    continue;
                }

                $valueHash = self::hashUniqueValue($previewFields[$fieldName]);
                if (isset($seenUniqueValues[$fieldName][$valueHash])) {
                    $errors[] = new ValidationError(
                        path: sprintf('/items/%d/%s', $index, $fieldName),
                        message: sprintf(
                            'Duplicate value for unique field "%s" within batch (conflicts with item %d).',
                            $fieldName,
                            $seenUniqueValues[$fieldName][$valueHash],
                        ),
                        keyword: 'unique',
                    );
                } else {
                    $seenUniqueValues[$fieldName][$valueHash] = $index;
                }
            }

            $resolvedState = $item['state'] ?? $defaultState;
            $previewId = $itemId ?? sprintf('ent_dry_run_preview_%d', $index);
            $previewRecord = new EntityRecord(
                id: $previewId,
                entityType: $entityType,
                bundle: $bundle,
                revisionId: sprintf('rev_dry_run_preview_%d', $index),
                state: $resolvedState,
                fields: $previewFields,
                createdAt: $persistedNow,
                updatedAt: $persistedNow,
                createdBy: $actorId,
                updatedBy: $actorId,
                displayLabel: EntityLabelResolver::resolve(
                    labelTemplate: $labelTemplate,
                    fields: $previewFields,
                    id: $previewId,
                    entityType: $entityType,
                    bundle: $bundle,
                    state: $resolvedState->value,
                ),
            );

            $previewIds[] = $previewId;
            $previewItems[] = $previewRecord->toArray();
        }

        if ($errors !== []) {
            throw ValidationException::fromResult(ValidationResult::invalid($errors));
        }

        $afterPayload = [
            'count' => count($previewItems),
            'ids' => $previewIds,
            'items' => $previewItems,
        ];
        $diff = EntityOperationSchemas::buildDiff(null, $afterPayload);

        return new OperationResult(
            data: [
                'count' => count($previewItems),
                'ids' => $previewIds,
                'items' => $previewItems,
                'diff' => $diff,
            ],
            dryRun: true,
            diff: $diff,
            target: sprintf('%s.%s', $entityType, $bundle),
            beforeHash: null,
            afterHash: EntityOperationSchemas::hashArray($afterPayload),
        );
    }

    /**
     * @throws EntityException
     */
    private static function hashUniqueValue(mixed $value): string
    {
        try {
            $canonical = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EntityException(
                sprintf('Failed to encode unique field value: %s', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        return hash('sha256', $canonical);
    }

    private static function wrapValidationException(int $index, ValidationException $exception): ValidationException
    {
        return ValidationException::fromResult(
            ValidationResult::invalid(self::prefixValidationErrors($index, $exception)),
            previous: $exception,
        );
    }

    /**
     * @return list<ValidationError>
     */
    private static function prefixValidationErrors(int $index, ValidationException $exception): array
    {
        $sourceErrors = $exception->errors();
        if ($sourceErrors === []) {
            return [
                new ValidationError(
                    path: sprintf('/items/%d', $index),
                    message: $exception->getMessage(),
                ),
            ];
        }

        $prefixed = [];
        foreach ($sourceErrors as $error) {
            $prefixed[] = new ValidationError(
                path: self::prefixItemPath($index, $error->path),
                message: $error->message,
                keyword: $error->keyword,
            );
        }

        return $prefixed;
    }

    private static function wrapEntityException(int $index, EntityException $exception): ValidationException
    {
        return ValidationException::fromResult(
            ValidationResult::invalid([self::entityExceptionToValidationError($index, $exception)]),
            previous: $exception,
        );
    }

    private static function entityExceptionToValidationError(int $index, EntityException $exception): ValidationError
    {
        $message = $exception->getMessage();

        if (preg_match('/^Entity "[^"]+" already exists\.$/', $message) === 1) {
            return new ValidationError(
                path: sprintf('/items/%d/id', $index),
                message: $message,
                keyword: 'unique',
            );
        }

        if (preg_match('/^Entity fields validation failed for "[^"]+": (\/[^\s:]+):/', $message, $matches) === 1) {
            return new ValidationError(
                path: self::prefixItemPath($index, $matches[1]),
                message: $message,
            );
        }

        if (preg_match('/^Field "([a-z][a-z0-9_]*)(?:\[\d+\])?" validation failed:/', $message, $matches) === 1) {
            return new ValidationError(
                path: sprintf('/items/%d/%s', $index, $matches[1]),
                message: $message,
            );
        }

        if (preg_match('/for field "([a-z][a-z0-9_]*)"/', $message, $matches) === 1) {
            return new ValidationError(
                path: sprintf('/items/%d/%s', $index, $matches[1]),
                message: $message,
            );
        }

        return new ValidationError(
            path: sprintf('/items/%d/fields', $index),
            message: $message,
        );
    }

    private static function prefixItemPath(int $index, string $path): string
    {
        if ($path === '' || $path === '/') {
            return sprintf('/items/%d', $index);
        }

        if (str_starts_with($path, '/')) {
            return sprintf('/items/%d%s', $index, $path);
        }

        return sprintf('/items/%d/%s', $index, $path);
    }
}
