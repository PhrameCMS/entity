<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;

final readonly class EntityTypeConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string PREFIX = 'entity.type.';

    public function prefix(): string
    {
        return self::PREFIX;
    }

    public function schema(): array
    {
        return [
            '$schema' => BundleSchemaCompiler::JSON_SCHEMA_DRAFT,
            'title' => 'Entity Type Definition',
            'type' => 'object',
            'required' => ['id', 'label'],
            'properties' => [
                'id' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
                'label' => [
                    'type' => 'string',
                ],
                'description' => [
                    'type' => 'string',
                ],
                'revisionable' => [
                    'type' => 'boolean',
                ],
                'translatable' => [
                    'type' => 'boolean',
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
