<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Entity & Fields (`phramecms/entity`)

Dynamic Entity and Drupal-inspired Field module for **PhrameCMS**.

## Installation

```bash
composer require phramecms/entity
```

## Responsibilities

- **Config-Driven Entity Types & Bundles**: Define entity types (e.g., `content`, `media`, `taxonomy_term`) and bundles (e.g., `article`, `page`, `product`) as validated configuration objects in `phramecms/config`.
- **Drupal-Inspired Field Architecture**:
  - **`FieldStorage`**: Reusable field definition (field type, storage settings, cardinality `1`, `N`, or `-1` unlimited) shared across bundles of an entity type.
  - **`FieldInstance`**: Bundle-specific attachment with label, description, required flag, default value, validation constraints (including per-bundle `unique`), weight ordering, and API exposure metadata.
- **Pluggable Field Types** (via `phrame.field_type` service tag):
  - 12 built-in types: `string`, `text` (formatted/markdown), `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, `url`, `email`, `color`, and `entity_reference`.
  - Entity field values are stored as normalized JSON (`phrame_entities.fields`) with a materialized typed index (`phrame_entity_field_index`) for indexed fields, plus dedicated reference (`phrame_entity_references`) and uniqueness (`phrame_entity_unique_values`) indexes. Each field type declares its normalization/denormalization logic, validation rules, and **JSON Schema fragment**.
- **Revisions & Editorial Workflow**:
  - Immutable revision history for every entity change with author/agent attribution and revision log message.
  - Built-in workflow states (`draft`, `in_review`, `published`, `archived`) so AI agents can be constrained to drafting without auto-publishing.
- **Registered Operations (20 total)**:
  - **Read-only (`supportsDryRun: false`, 5)**: `entity.schema`, `entity.list`, `entity.get`, `entity.references`, `entity.revisions`.
  - **Mutating (`supportsDryRun: true`, 15)**:
    - Schema (9): `entity_type.create`, `entity_type.delete`, `bundle.create`, `bundle.delete`, `field_storage.create`, `field_storage.delete`, `field_instance.attach`, `field_instance.detach`, `schema.apply`.
    - Content (6): `entity.create`, `entity.update`, `entity.delete`, `entity.transition`, `entity.upsert`, `entity.batch_create`.

## AI-First Design Role

Every bundle dynamically compiles a complete JSON Schema from its attached `FieldInstance` definitions. When an AI agent (or human) adds a field to a bundle, the REST API, OpenAPI 3.1 spec, MCP tools/resources, and CLI immediately reflect the updated schema.

## Dependencies

- PHP `^8.5`
- `phramecms/core` (`^0.2`)
- `phramecms/database` (`^0.2`)
- `phramecms/config` (`^0.2`)

## Local Verification

```bash
composer check
```

Runs PHP syntax linting (`@lint`), PHPStan (`max`, `@stan`), PHP-CS-Fixer (`--dry-run`, `@cs:check`), and the PHPUnit test suite (`@test`).

To run the external database integration test suite against PostgreSQL or MariaDB:

```bash
PHRAME_TEST_DSN="pgsql://phrame:phrame_test@127.0.0.1:5432/phrame_test" vendor/bin/phpunit --testsuite external-db --fail-on-skipped
```

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
