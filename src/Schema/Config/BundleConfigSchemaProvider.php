<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Schema\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Entity\Schema\BundleSchemaCompiler;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class BundleConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string PREFIX = 'entity.bundle.';

    public function prefix(): string
    {
        return self::PREFIX;
    }

    public function schema(): array
    {
        return [
            '$schema' => BundleSchemaCompiler::JSON_SCHEMA_DRAFT,
            'title' => 'Entity Bundle Definition',
            'type' => 'object',
            'required' => ['entity_type', 'id', 'label'],
            'properties' => [
                'entity_type' => [
                    'type' => 'string',
                    'pattern' => '^[a-z][a-z0-9_]*$',
                ],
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
                'default_state' => [
                    'type' => 'string',
                    'enum' => WorkflowState::values(),
                ],
                'label_template' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 255,
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
