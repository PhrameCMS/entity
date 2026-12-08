<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Url;

use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\Model\EntityRecord;

final readonly class EntityUrlResolver
{
    /** @var list<EntityUrlProviderInterface> */
    private array $providers;

    /**
     * @param iterable<EntityUrlProviderInterface> $providers
     */
    public function __construct(iterable $providers = [])
    {
        $list = [];
        foreach ($providers as $provider) {
            $list[] = $provider;
        }

        $this->providers = $list;
    }

    /**
     * Iterates registered providers in registration/priority order and returns
     * the first non-null, non-empty (trimmed) URL string, or null.
     *
     * @param array<string, mixed> $fields
     */
    public function resolve(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string {
        foreach ($this->providers as $provider) {
            $url = $provider->resolveUrl($entityType, $bundle, $id, $fields, $state);
            if ($url === null) {
                continue;
            }

            $trimmed = trim($url);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    public function resolveForRecord(EntityRecord $record): ?string
    {
        return $this->resolve(
            entityType: $record->entityType,
            bundle: $record->bundle,
            id: $record->id,
            fields: $record->fields,
            state: $record->state->value,
        );
    }
}
