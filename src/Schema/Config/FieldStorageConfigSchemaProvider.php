<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class FieldStorageConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string PREFIX = 'field.storage.';

    public function prefix(): string
    {
        return self::PREFIX;
    }

    public function schema(): array
    {
        return [
            '$schema' => BundleSchemaCompiler::JSON_SCHEMA_DRAFT,
            'title' => 'Field Storage Definition',
            'type' => 'object',
            'required' => ['entity_type', 'name', 'type'],
            'properties' => [
                'entity_type' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'name' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                    'if' => [
                        'enum' => FieldStorageDefinition::RESERVED_FIELD_NAMES,
                    ],
                    'then' => false,
                ],
                'type' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'cardinality' => [
                    'type' => 'integer',
                    'minimum' => FieldStorageDefinition::UNLIMITED_CARDINALITY,
                    'if' => [
                        'const' => 0,
                    ],
                    'then' => false,
                ],
                'settings' => [
                    'type' => 'object',
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
