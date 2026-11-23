# AGENTS.md — `phramecms/entity`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/entity` implements dynamic Entity Types, Bundles, Drupal-inspired reusable Field Storage & Field Instances, pluggable Field Types, Revisions, and Editorial Workflow States (`draft`, `in_review`, `published`, `archived`).

## Strict Boundaries (Non-Goals)
- No HTTP routing or JSON:API serialization (`phramecms/api`)
- No MCP protocol handling (`phramecms/mcp`)
- No user credential storage (`phramecms/user`) — only reference actor IDs

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core`, `phramecms/database`, `phramecms/config` via `https://git.itsup.dk/PhrameCMS/*.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Entity\` -> `src/`, tests: `PhrameCms\Entity\Tests\` -> `tests/`.
- Every `FieldTypeInterface` MUST emit a valid JSON Schema fragment and enforce strict value validation.
- All state-changing mutations MUST be registered as Core `OperationInterface` implementations supporting `dry_run`.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
