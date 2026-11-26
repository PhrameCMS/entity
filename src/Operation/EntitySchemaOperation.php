<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Schema\MachineNameValidator;

final readonly class EntitySchemaOperation implements OperationInterface
{
    public function __construct(
        private BundleSchemaCompilerInterface $schemaCompiler,
        private EntitySchemaRegistryInterface $schemaRegistry,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'entity.schema',
            description: 'Compile and return JSON Schema(s) for all entity bundles, an entity type, or a single bundle. Call with no arguments to discover all existing entity types, bundles, and fields.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'entity_type' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Optional entity type machine name to filter schemas (required if bundle is provided).',
                    ],
                    'bundle' => [
                        'type' => 'string',
                        'pattern' => EntityOperationSchemas::MACHINE_NAME_PATTERN,
                        'description' => 'Optional bundle machine name to compile a single bundle schema.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['entity_type', 'bundle', 'schema', 'schemas'],
                'properties' => [
                    'entity_type' => ['type' => ['string', 'null']],
                    'bundle' => ['type' => ['string', 'null']],
                    'schema' => ['type' => ['object', 'null']],
                    'schemas' => ['type' => 'object'],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: ['schema.read'],
            mutatesState: false,
            supportsDryRun: false,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $entityType = array_key_exists('entity_type', $input)
            ? EntityOperationSchemas::requireString($input, 'entity_type')
            : null;
        $bundle = array_key_exists('bundle', $input)
            ? EntityOperationSchemas::requireString($input, 'bundle')
            : null;

        if ($bundle !== null && $entityType === null) {
            throw new EntityException('Input "entity_type" is required when "bundle" is specified.');
        }

        if ($entityType !== null) {
            MachineNameValidator::assertValid($entityType, 'entity type');
        }

        if ($bundle !== null) {
            MachineNameValidator::assertValid($bundle, 'bundle');
        }

        if ($entityType !== null && $bundle !== null) {
            $compiled = $this->schemaCompiler->compile($entityType, $bundle);

            return new OperationResult(
                data: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'schema' => $compiled,
                    'schemas' => [$entityType => [$bundle => $compiled]],
                ],
                dryRun: false,
                target: $entityType . '.' . $bundle,
                afterHash: EntityOperationSchemas::hashArray($compiled),
            );
        }

        if ($entityType !== null) {
            if ($this->schemaRegistry->getEntityType($entityType) === null) {
                throw EntityNotFoundException::forId($entityType, 'entity_type');
            }

            $bundleSchemas = [];
            foreach ($this->schemaRegistry->listBundles($entityType) as $bundleDef) {
                $bundleSchemas[$bundleDef->id] = $this->schemaCompiler->compile($entityType, $bundleDef->id);
            }

            $schemas = [$entityType => $bundleSchemas];

            return new OperationResult(
                data: [
                    'entity_type' => $entityType,
                    'bundle' => null,
                    'schema' => null,
                    'schemas' => $schemas,
                ],
                dryRun: false,
                target: $entityType,
                afterHash: EntityOperationSchemas::hashArray($schemas),
            );
        }

        $schemas = $this->schemaCompiler->compileAll();

        return new OperationResult(
            data: [
                'entity_type' => null,
                'bundle' => null,
                'schema' => null,
                'schemas' => $schemas,
            ],
            dryRun: false,
            afterHash: EntityOperationSchemas::hashArray($schemas),
        );
    }
}
