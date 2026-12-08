<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Contract;

interface EntityUrlProviderInterface
{
    public const string SERVICE_TAG = 'phrame.entity_url_provider';

    /**
     * Resolves a canonical public URL for the given entity, or returns null when
     * this provider does not apply or no public URL is available.
     *
     * @param array<string, mixed> $fields
     */
    public function resolveUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string;
}
