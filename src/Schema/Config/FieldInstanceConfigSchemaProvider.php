<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;

final readonly class FieldInstanceConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string PREFIX = 'field.instance.';

    public function prefix(): string
    {
        return self::PREFIX;
    }

    public function schema(): array
    {
        return [
            '$schema' => BundleSchemaCompiler::JSON_SCHEMA_DRAFT,
            'title' => 'Field Instance Definition',
            'type' => 'object',
            'required' => ['entity_type', 'bundle', 'field_name', 'label'],
            'properties' => [
                'entity_type' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'bundle' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'field_name' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'label' => [
                    'type' => 'string',
                ],
                'description' => [
                    'type' => 'string',
                ],
                'required' => [
                    'type' => 'boolean',
                ],
                'default_value' => [
                    'type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
                ],
                'constraints' => [
                    'type' => 'object',
                    'properties' => [
                        'unique' => [
                            'type' => 'boolean',
                        ],
                    ],
                ],
                'api_visible' => [
                    'type' => 'boolean',
                ],
                'weight' => [
                    'type' => 'integer',
                    'default' => 0,
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
