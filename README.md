<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Entity & Fields (`phramecms/entity`)

Dynamic Entity and Drupal-inspired Field module for **PhrameCMS**.

## Responsibilities

- **Config-Driven Entity Types & Bundles**: Define entity types (e.g., `content`, `media`, `taxonomy_term`) and bundles (e.g., `article`, `page`, `product`) as validated configuration objects in `phramecms/config`.
- **Drupal-Inspired Field Architecture**:
  - **`FieldStorage`**: Reusable field definition (field type, storage settings, cardinality `1`, `N`, or unlimited) shared across bundles of an entity type.
  - **`FieldInstance`**: Bundle-specific attachment with label, description, required flag, default value, validation constraints, and API exposure metadata.
- **Pluggable Field Types** (via `phrame.field_type` service tag):
  - Built-in types: `string`, `text` (formatted/markdown), `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, and `entity_reference`.
  - Each field type declares its own storage column schema, normalization/denormalization logic, validation rules, and **JSON Schema fragment**.
- **Revisions & Editorial Workflow**:
  - Immutable revision history for every entity change with author/agent attribution and revision log message.
  - Built-in workflow states (`draft`, `in_review`, `published`, `archived`) so AI agents can be constrained to drafting without auto-publishing.
- **Registered Operations**: Schema operations (`entity_type.*`, `bundle.*`, `field_storage.*`, `field_instance.*`) and content operations (`entity.list`, `entity.get`, `entity.create`, `entity.update`, `entity.delete`, `entity.revisions`, `entity.transition`) — all supporting validation and `dry_run`.

## AI-First Design Role

Every bundle dynamically compiles a complete JSON Schema from its attached `FieldInstance` definitions. When an AI agent (or human) adds a field to a bundle, the REST API, OpenAPI 3.1 spec, MCP tools/resources, and CLI immediately reflect the updated schema.

## Dependencies

- PHP `^8.5`
- `phramecms/core`
- `phramecms/database`
- `phramecms/config`

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
