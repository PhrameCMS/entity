<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Operation;

use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Internal\EntityFieldCodec;
use PhrameCms\Entity\Internal\EntityFieldValidator;
use PhrameCms\Entity\Storage\DatabaseEntityRepository;

/**
 * Validates, normalizes, and denormalizes entity field payloads for dry-run previews without mutating storage.
 *
 * @internal
 */
final readonly class EntityFieldPreviewer
{
    private EntityFieldValidator $fieldValidator;

    private EntityFieldCodec $fieldCodec;

    public function __construct(
        EntitySchemaRegistryInterface $schemaRegistry,
        FieldTypeRegistryInterface $fieldTypeRegistry,
        BundleSchemaCompilerInterface $schemaCompiler,
        SchemaValidatorInterface $schemaValidator,
        private EntityRepositoryInterface $repository,
        ?EntityFieldValidator $fieldValidator = null,
        ?EntityFieldCodec $fieldCodec = null,
    ) {
        $this->fieldValidator = $fieldValidator ?? new EntityFieldValidator(
            $schemaRegistry,
            $fieldTypeRegistry,
            $schemaCompiler,
            $schemaValidator,
        );
        $this->fieldCodec = $fieldCodec ?? new EntityFieldCodec(
            $schemaRegistry,
            $fieldTypeRegistry,
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException|ValidationException
     */
    public function previewCreateFields(string $entityType, string $bundle, array $fields): array
    {
        $resolved = $this->fieldValidator->applyDefaultValues($entityType, $bundle, $fields);
        $normalized = $this->fieldValidator->validateAndNormalize(
            $entityType,
            $bundle,
            $resolved,
            $this->repository->findById(...),
        );

        if ($this->repository instanceof DatabaseEntityRepository) {
            $this->repository->assertUniqueConstraints($entityType, $bundle, $normalized);
        }

        return $this->fieldCodec->roundTripAndDenormalize($entityType, $normalized);
    }

    /**
     * @param array<string, mixed> $existingFields
     * @param array<string, mixed> $patchFields
     *
     * @return array<string, mixed>
     *
     * @throws EntityException|ValidationException
     */
    public function previewUpdateFields(
        string $entityType,
        string $bundle,
        array $existingFields,
        array $patchFields,
        ?string $entityId = null,
    ): array {
        $merged = $this->fieldValidator->mergeUpdateFields(
            $entityType,
            $bundle,
            $existingFields,
            $patchFields,
        );
        $normalized = $this->fieldValidator->validateAndNormalize(
            $entityType,
            $bundle,
            $merged,
            $this->repository->findById(...),
        );

        if ($this->repository instanceof DatabaseEntityRepository) {
            $this->repository->assertUniqueConstraints($entityType, $bundle, $normalized, $entityId);
        }

        return $this->fieldCodec->roundTripAndDenormalize($entityType, $normalized);
    }
}
