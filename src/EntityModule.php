<?php

declare(strict_types=1);

namespace PhrameCms\Entity;

use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityFieldIndexInterface;
use PhrameCms\Entity\Contract\EntityReferenceIndexInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\EntitySecondaryIndexSynchronizerInterface;
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Field\FieldTypeRegistry;
use PhrameCms\Entity\Field\Type\BooleanFieldType;
use PhrameCms\Entity\Field\Type\ColorFieldType;
use PhrameCms\Entity\Field\Type\DateTimeFieldType;
use PhrameCms\Entity\Field\Type\EmailFieldType;
use PhrameCms\Entity\Field\Type\EntityReferenceFieldType;
use PhrameCms\Entity\Field\Type\FloatFieldType;
use PhrameCms\Entity\Field\Type\IntegerFieldType;
use PhrameCms\Entity\Field\Type\JsonFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\StringFieldType;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Field\Type\UrlFieldType;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Internal\EntityFieldValidator;
use PhrameCms\Entity\Operation\BundleCreateOperation;
use PhrameCms\Entity\Operation\BundleDeleteOperation;
use PhrameCms\Entity\Operation\EntityBatchCreateOperation;
use PhrameCms\Entity\Operation\EntityCreateOperation;
use PhrameCms\Entity\Operation\EntityDeleteOperation;
use PhrameCms\Entity\Operation\EntityFieldPreviewer;
use PhrameCms\Entity\Operation\EntityGetOperation;
use PhrameCms\Entity\Operation\EntityListOperation;
use PhrameCms\Entity\Operation\EntityReferencesOperation;
use PhrameCms\Entity\Operation\EntityRevisionsOperation;
use PhrameCms\Entity\Operation\EntitySchemaOperation;
use PhrameCms\Entity\Operation\EntityTransitionOperation;
use PhrameCms\Entity\Operation\EntityTypeCreateOperation;
use PhrameCms\Entity\Operation\EntityTypeDeleteOperation;
use PhrameCms\Entity\Operation\EntityUpdateOperation;
use PhrameCms\Entity\Operation\EntityUpsertOperation;
use PhrameCms\Entity\Operation\FieldInstanceAttachOperation;
use PhrameCms\Entity\Operation\FieldInstanceDetachOperation;
use PhrameCms\Entity\Operation\FieldStorageCreateOperation;
use PhrameCms\Entity\Operation\FieldStorageDeleteOperation;
use PhrameCms\Entity\Operation\SchemaApplyOperation;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\Config\BundleConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\EntityTypeConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldInstanceConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldStorageConfigSchemaProvider;
use PhrameCms\Entity\Schema\ConfigEntitySchemaRegistry;
use PhrameCms\Entity\Storage\DatabaseEntityFieldIndex;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;
use PhrameCms\Entity\Storage\DatabaseEntitySecondaryIndexSynchronizer;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Entity\Url\EntityUrlResolver;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final class EntityModule implements ModuleInterface
{
    public const string NAME = 'phrame.entity';

    public function __construct(
        private readonly string $entitiesTable = EntitySchemaInstaller::ENTITIES_TABLE,
        private readonly string $revisionsTable = EntitySchemaInstaller::REVISIONS_TABLE,
        private readonly string $referencesTable = EntitySchemaInstaller::REFERENCES_TABLE,
        private readonly string $fieldIndexTable = EntitySchemaInstaller::FIELD_INDEX_TABLE,
        private readonly string $uniqueValuesTable = EntitySchemaInstaller::UNIQUE_VALUES_TABLE,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [
            DatabaseModule::NAME,
            ConfigModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $fieldTypeClasses = [
            StringFieldType::class,
            TextFieldType::class,
            IntegerFieldType::class,
            FloatFieldType::class,
            BooleanFieldType::class,
            DateTimeFieldType::class,
            JsonFieldType::class,
            SlugFieldType::class,
            UrlFieldType::class,
            EmailFieldType::class,
            ColorFieldType::class,
            EntityReferenceFieldType::class,
        ];

        foreach ($fieldTypeClasses as $fieldTypeClass) {
            $builder->singleton(
                $fieldTypeClass,
                $fieldTypeClass,
                [FieldTypeInterface::SERVICE_TAG],
            );
        }

        $builder->singleton(
            FieldTypeRegistry::class,
            static function (ContainerInterface $container): FieldTypeRegistry {
                $fieldTypes = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(FieldTypeInterface::SERVICE_TAG) as $fieldType) {
                        if (!$fieldType instanceof FieldTypeInterface) {
                            throw new EntityException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                FieldTypeInterface::SERVICE_TAG,
                                FieldTypeInterface::class,
                                get_debug_type($fieldType),
                            ));
                        }

                        $fieldTypes[] = $fieldType;
                    }
                }

                return new FieldTypeRegistry($fieldTypes);
            },
        );
        $builder->alias(FieldTypeRegistryInterface::class, FieldTypeRegistry::class);

        $builder->singleton(
            EntityUrlResolver::class,
            static function (ContainerInterface $container): EntityUrlResolver {
                $providers = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(EntityUrlProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof EntityUrlProviderInterface) {
                            throw new EntityException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                EntityUrlProviderInterface::SERVICE_TAG,
                                EntityUrlProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $providers[] = $provider;
                    }
                }

                return new EntityUrlResolver($providers);
            },
        );

        $configSchemaClasses = [
            EntityTypeConfigSchemaProvider::class,
            BundleConfigSchemaProvider::class,
            FieldStorageConfigSchemaProvider::class,
            FieldInstanceConfigSchemaProvider::class,
        ];

        foreach ($configSchemaClasses as $schemaClass) {
            $builder->singleton(
                $schemaClass,
                $schemaClass,
                [ConfigSchemaProviderInterface::SERVICE_TAG],
            );
        }

        $builder->singleton(
            ConfigEntitySchemaRegistry::class,
            static fn(ContainerInterface $container): ConfigEntitySchemaRegistry => new ConfigEntitySchemaRegistry(
                configManager: self::resolveTyped($container, ConfigManager::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
            ),
        );
        $builder->alias(EntitySchemaRegistryInterface::class, ConfigEntitySchemaRegistry::class);

        $builder->singleton(
            BundleSchemaCompiler::class,
            static function (ContainerInterface $container): BundleSchemaCompiler {
                $eventDispatcher = $container->has(EventDispatcherInterface::class)
                    ? self::resolveTyped($container, EventDispatcherInterface::class)
                    : null;

                return new BundleSchemaCompiler(
                    schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                    fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                    eventDispatcher: $eventDispatcher,
                );
            },
        );
        $builder->alias(BundleSchemaCompilerInterface::class, BundleSchemaCompiler::class);

        $entitiesTable = $this->entitiesTable;
        $revisionsTable = $this->revisionsTable;
        $referencesTable = $this->referencesTable;
        $fieldIndexTable = $this->fieldIndexTable;
        $uniqueValuesTable = $this->uniqueValuesTable;

        $builder->singleton(
            EntitySchemaInstaller::class,
            static fn(ContainerInterface $container): EntitySchemaInstaller => new EntitySchemaInstaller(
                connection: self::resolveTyped($container, ConnectionInterface::class),
                entitiesTable: $entitiesTable,
                revisionsTable: $revisionsTable,
                referencesTable: $referencesTable,
                fieldIndexTable: $fieldIndexTable,
                uniqueValuesTable: $uniqueValuesTable,
            ),
            [SchemaInstallerInterface::SERVICE_TAG],
        );

        $builder->singleton(
            EntityFieldCodec::class,
            static fn(ContainerInterface $container): EntityFieldCodec => new EntityFieldCodec(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
            ),
        );

        $builder->singleton(
            EntityFieldValidator::class,
            static fn(ContainerInterface $container): EntityFieldValidator => new EntityFieldValidator(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                schemaValidator: self::resolveTyped($container, SchemaValidatorInterface::class),
            ),
        );

        $builder->singleton(
            DatabaseEntityFieldIndex::class,
            static fn(ContainerInterface $container): DatabaseEntityFieldIndex => new DatabaseEntityFieldIndex(
                connection: self::resolveTyped($container, ConnectionInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                schemaInstaller: self::resolveTyped($container, EntitySchemaInstaller::class),
                fieldCodec: self::resolveTyped($container, EntityFieldCodec::class),
            ),
        );
        $builder->alias(EntityFieldIndexInterface::class, DatabaseEntityFieldIndex::class);

        $builder->singleton(
            DatabaseEntitySecondaryIndexSynchronizer::class,
            static fn(ContainerInterface $container): DatabaseEntitySecondaryIndexSynchronizer => new DatabaseEntitySecondaryIndexSynchronizer(
                connection: self::resolveTyped($container, ConnectionInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                schemaInstaller: self::resolveTyped($container, EntitySchemaInstaller::class),
                fieldCodec: self::resolveTyped($container, EntityFieldCodec::class),
            ),
        );
        $builder->alias(EntitySecondaryIndexSynchronizerInterface::class, DatabaseEntitySecondaryIndexSynchronizer::class);

        $builder->singleton(
            DatabaseEntityRepository::class,
            static function (ContainerInterface $container) use (
                $entitiesTable,
                $revisionsTable,
                $referencesTable,
                $fieldIndexTable,
                $uniqueValuesTable,
            ): DatabaseEntityRepository {
                $eventDispatcher = $container->has(EventDispatcherInterface::class)
                    ? self::resolveTyped($container, EventDispatcherInterface::class)
                    : null;
                $loggerFactory = $container->has(LoggerChannelFactoryInterface::class)
                    ? self::resolveTyped($container, LoggerChannelFactoryInterface::class)
                    : null;

                return new DatabaseEntityRepository(
                    connection: self::resolveTyped($container, ConnectionInterface::class),
                    schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                    fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                    clock: self::resolveTyped($container, ClockInterface::class),
                    schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                    schemaValidator: self::resolveTyped($container, SchemaValidatorInterface::class),
                    schemaInstaller: self::resolveTyped($container, EntitySchemaInstaller::class),
                    entitiesTable: $entitiesTable,
                    revisionsTable: $revisionsTable,
                    referencesTable: $referencesTable,
                    fieldIndexTable: $fieldIndexTable,
                    fieldIndex: self::resolveTyped($container, DatabaseEntityFieldIndex::class),
                    eventDispatcher: $eventDispatcher,
                    fieldValidator: self::resolveTyped($container, EntityFieldValidator::class),
                    fieldCodec: self::resolveTyped($container, EntityFieldCodec::class),
                    uniqueValuesTable: $uniqueValuesTable,
                    loggerFactory: $loggerFactory,
                );
            },
        );
        $builder->alias(EntityRepositoryInterface::class, DatabaseEntityRepository::class);
        $builder->alias(EntityReferenceIndexInterface::class, DatabaseEntityRepository::class);

        $builder->singleton(
            EntityFieldPreviewer::class,
            static fn(ContainerInterface $container): EntityFieldPreviewer => new EntityFieldPreviewer(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                schemaValidator: self::resolveTyped($container, SchemaValidatorInterface::class),
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                fieldValidator: self::resolveTyped($container, EntityFieldValidator::class),
                fieldCodec: self::resolveTyped($container, EntityFieldCodec::class),
            ),
        );

        // Schema Operations
        $builder->singleton(
            EntitySchemaOperation::class,
            static fn(ContainerInterface $container): EntitySchemaOperation => new EntitySchemaOperation(
                schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityTypeCreateOperation::class,
            static fn(ContainerInterface $container): EntityTypeCreateOperation => new EntityTypeCreateOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityTypeDeleteOperation::class,
            static fn(ContainerInterface $container): EntityTypeDeleteOperation => new EntityTypeDeleteOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            BundleCreateOperation::class,
            static fn(ContainerInterface $container): BundleCreateOperation => new BundleCreateOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            BundleDeleteOperation::class,
            static fn(ContainerInterface $container): BundleDeleteOperation => new BundleDeleteOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            FieldStorageCreateOperation::class,
            static fn(ContainerInterface $container): FieldStorageCreateOperation => new FieldStorageCreateOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            FieldStorageDeleteOperation::class,
            static fn(ContainerInterface $container): FieldStorageDeleteOperation => new FieldStorageDeleteOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            FieldInstanceAttachOperation::class,
            static fn(ContainerInterface $container): FieldInstanceAttachOperation => new FieldInstanceAttachOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                indexSynchronizer: self::resolveTyped($container, EntitySecondaryIndexSynchronizerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            FieldInstanceDetachOperation::class,
            static fn(ContainerInterface $container): FieldInstanceDetachOperation => new FieldInstanceDetachOperation(
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                indexSynchronizer: self::resolveTyped($container, EntitySecondaryIndexSynchronizerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            SchemaApplyOperation::class,
            static function (ContainerInterface $container): SchemaApplyOperation {
                $loggerFactory = $container->has(LoggerChannelFactoryInterface::class)
                    ? self::resolveTyped($container, LoggerChannelFactoryInterface::class)
                    : null;

                return new SchemaApplyOperation(
                    schemaRegistry: self::resolveTyped($container, ConfigEntitySchemaRegistry::class),
                    indexSynchronizer: self::resolveTyped($container, EntitySecondaryIndexSynchronizerInterface::class),
                    loggerFactory: $loggerFactory,
                );
            },
            [OperationRegistry::OPERATION_TAG],
        );

        // Content Operations
        $builder->singleton(
            EntityListOperation::class,
            static fn(ContainerInterface $container): EntityListOperation => new EntityListOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityGetOperation::class,
            static fn(ContainerInterface $container): EntityGetOperation => new EntityGetOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityCreateOperation::class,
            static fn(ContainerInterface $container): EntityCreateOperation => new EntityCreateOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                fieldPreviewer: self::resolveTyped($container, EntityFieldPreviewer::class),
                clock: self::resolveTyped($container, ClockInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityUpdateOperation::class,
            static fn(ContainerInterface $container): EntityUpdateOperation => new EntityUpdateOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                fieldPreviewer: self::resolveTyped($container, EntityFieldPreviewer::class),
                clock: self::resolveTyped($container, ClockInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityDeleteOperation::class,
            static fn(ContainerInterface $container): EntityDeleteOperation => new EntityDeleteOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                referenceIndex: self::resolveTyped($container, EntityReferenceIndexInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityReferencesOperation::class,
            static fn(ContainerInterface $container): EntityReferencesOperation => new EntityReferencesOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                referenceIndex: self::resolveTyped($container, EntityReferenceIndexInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityRevisionsOperation::class,
            static fn(ContainerInterface $container): EntityRevisionsOperation => new EntityRevisionsOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityTransitionOperation::class,
            static fn(ContainerInterface $container): EntityTransitionOperation => new EntityTransitionOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                clock: self::resolveTyped($container, ClockInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityUpsertOperation::class,
            static fn(ContainerInterface $container): EntityUpsertOperation => new EntityUpsertOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                fieldPreviewer: self::resolveTyped($container, EntityFieldPreviewer::class),
                connection: self::resolveTyped($container, ConnectionInterface::class),
                clock: self::resolveTyped($container, ClockInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );

        $builder->singleton(
            EntityBatchCreateOperation::class,
            static fn(ContainerInterface $container): EntityBatchCreateOperation => new EntityBatchCreateOperation(
                repository: self::resolveTyped($container, EntityRepositoryInterface::class),
                schemaRegistry: self::resolveTyped($container, EntitySchemaRegistryInterface::class),
                policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                fieldPreviewer: self::resolveTyped($container, EntityFieldPreviewer::class),
                connection: self::resolveTyped($container, ConnectionInterface::class),
                clock: self::resolveTyped($container, ClockInterface::class),
            ),
            [OperationRegistry::OPERATION_TAG],
        );
    }

    public function boot(ContainerInterface $container): void
    {
        self::resolveTyped($container, EntitySchemaInstaller::class)->ensureSchema();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTyped(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new EntityException(sprintf(
                'Service "%s" must implement %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
