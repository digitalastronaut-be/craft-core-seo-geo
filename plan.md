# Plan: Managing Structured Data Mappings via Craft's Native MCP Server

## Context

Craft CMS 5.12 ships a native, extensible MCP server (`craft\mcp\*`, backed by `mcp/sdk`).
Plugins register additional **capabilities** - plain PHP classes whose public methods become
MCP tools/resources/prompts - via `craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES`. Craft's
own `craft\mcp\capabilities\*` classes (`Fields`, `Entries`, `ContentModel`, ...) are the
reference implementation for this pattern.

Right now, creating a `StructuredDataMapping` row (the schema.org type/property configuration
for an entry type, see `src/services/StructuredDataMappingService.php` and
`src/records/StructuredDataMapping.php`) requires either clicking through the CP's mapping
editor, or - as we did for Hoevebakkerij's `Product` mapping - writing a one-off content
migration that calls `StructuredDataMappingService::saveMapping()` directly. Both work, but
neither is agent-friendly: the CP requires a human in a browser, and a migration requires
someone to already know the exact property list and Twig template syntax to write.

**Goal:** let an MCP-connected agent (Claude or otherwise) discover an entry type's fields,
discover schema.org's vocabulary, draft and dry-run property templates against real content,
and persist a mapping - all through typed MCP tool calls, with no PHP or migration authoring.

**Non-goals (v1):**
- Replacing migrations as the *deployment* mechanism. `#[RequiresAdminChanges]` tools are gated
  by `allowAdminChanges`, which is normally `false` in production - so this is a dev/staging
  authoring convenience, not a prod content-ops channel. Shipping a mapping to every environment
  reproducibly is still a migration's job once it's been designed this way.
- A public (unauthenticated) MCP surface for mappings. This affects sitewide SEO output; there's
  no reason to expose it to `#[PublicMcp]`.
- Reinventing entry/field discovery. Craft's own MCP capabilities already expose
  `entry_types_get`, `fields_list`, `elements_list`/`elements_get`, etc. - our capability only
  needs to cover what's specific to *this plugin*: the mapping rows and the schema.org registry.

## Why this needs new plugin code, not just configuration

`StructuredDataMapping` is a plain `craft\db\ActiveRecord`, not a Craft element - so it's
invisible to Craft's generic `elements_*` MCP tools and to `craft\mcp\ElementAdapterRegistry`.
There's no way to reach it through configuration or an existing Craft capability; a bespoke
capability class is the only path. (The plugin's *computed* `StructuredData` element, by
contrast, **does** implement `ElementInterface` - see "Future ideas" below for what that opens up.)

## Architecture

### Where the code lives

```
src/mcp/
  capabilities/
    StructuredDataMappings.php   # tools: list, get, create, update, delete, preview, sync
                                  # resources: craft://core-seo-geo/mappings[/{entryTypeHandle}]
    SchemaOrgRegistry.php        # resources: craft://core-seo-geo/schema-types[/{type}]
```

Mirrors Craft core's own `src/mcp/capabilities/` layout, and this plugin's existing `src/`
conventions (compare `src/fieldlayoutelements/`, `src/elements/actions/`).

### Registration

Same `RegisterComponentTypesEvent` pattern `PluginTrait::registerFieldTypes()` and
`registerElementTypes()` already use for `Fields::EVENT_REGISTER_FIELD_TYPES` /
`Elements::EVENT_REGISTER_ELEMENT_TYPES` - add a sibling method and call it from
`registerSharedEvents()` (capability discovery isn't request-type-specific, so it doesn't need
gating on `isCpRequest`/`isSiteRequest` the way `registerEvents()` gates CP/site/console-only
registrations):

```php
use craft\services\Mcp;

protected function registerMcpCapabilities(): void {
    Event::on(
        Mcp::class,
        Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
        function(RegisterComponentTypesEvent $event) {
            $event->types[] = StructuredDataMappings::class;
            $event->types[] = SchemaOrgRegistry::class;
        }
    );
}
```

### Dependency resolution - deliberately *not* constructor-injected

Craft's own capabilities (e.g. `Fields`) take their services as constructor params, resolved by
`craft\mcp\CapabilityContainer`. That container only auto-binds classes already in
`Yii::$container` plus every `craft\services\*` component reachable off `Craft::$app` - it has
no knowledge of this plugin's services, which live behind `CoreSeoGeo::getInstance()->getX()`
(`src/services/ServicesTrait.php`), not `Craft::$app`.

Rather than registering our services into Yii's container just to satisfy constructor
injection, our capability methods call `CoreSeoGeo::getInstance()->getStructuredDataMappings()`
etc. directly inside each method body - the same way `CoreSeoGeoVariable` already does for
Twig. Simpler, and consistent with how the rest of this plugin accesses its own services; no new
wiring pattern to maintain. (`CapabilityContainer` still needs to instantiate the capability
*class* itself via `new`, which is trivial since it takes no constructor arguments.)

### Payload shape bridging

`StructuredDataMappingService::saveMapping()` takes `properties` as
`array<string, array{template?: string|null}>`, keyed by schema.org property name - convenient
in PHP, but PHP associative arrays keyed by arbitrary strings don't have a clean fixed JSON
Schema (the keys aren't enumerable ahead of time). The MCP tool instead accepts a list:

```php
/** @param list<array{property: string, template: string}> $properties */
```

and the capability method bridges it before calling the service:

```php
$keyed = [];
foreach ($properties as $row) {
    $keyed[$row['property']] = ['template' => $row['template']];
}
```

Use an explicit `#[Schema]` on the `$properties` parameter rather than relying on the SDK's
docblock-shape inference, since that inference path isn't something we've verified handles
PHP's `array{property: string, template: string}` shape syntax:

```php
#[Schema(
    type: 'array',
    items: [
        'type' => 'object',
        'properties' => [
            'property' => ['type' => 'string', 'description' => 'A schema.org property name, e.g. "offers".'],
            'template' => ['type' => 'string', 'description' => 'A Twig template string, rendered against the entry.'],
        ],
        'required' => ['property', 'template'],
    ],
)]
array $properties,
```

### Gating

This plugin has no custom permission system today - `StructuredDataMappingsController` gates
its whole controller with `$this->requireAdmin(false)`. Match that:

| Tool | Attributes |
|---|---|
| `list`, `get`, `preview` | `#[RequiresAdmin]` |
| `create`, `update`, `delete`, `sync` | `#[RequiresAdmin]`, `#[RequiresAdminChanges]` |

`#[RequiresAdminChanges]` is exactly the gate that makes this a dev/staging tool in any
environment with `allowAdminChanges: false` - no extra work needed to keep it out of prod write
paths.

## Tool catalog

All tools live under one `StructuredDataMappings` capability unless noted. Naming follows
Craft's own `<noun>_<verb>` convention (`fields_list`, `fields_create`, ...), so
`structured_data_mappings_list`, etc.

### `structured_data_mappings_list`
`#[RequiresAdmin]`, `ToolAnnotations(readOnlyHint: true)`

```php
/**
 * @param string $entryTypeHandle Entry type handle, e.g. "product".
 * @return array{count: int, mappings: list<array<string, mixed>>}
 */
public function list(string $entryTypeHandle): array
```
Wraps `StructuredDataMappingService::getRowsForEntryType()`. Serialized mapping shape: `id`,
`entryTypeHandle`, `label`, `type`, `properties` (as the list-of-`{property, template}` shape,
decoded from the stored JSON), `enabled`, `previewElementId`, `sortOrder`.

### `structured_data_mappings_get`
`#[RequiresAdmin]`, `ToolAnnotations(readOnlyHint: true)`

```php
public function get(int $id, string $entryTypeHandle): array
```
Wraps `getMappingById()`. Throws `ToolCallException` (not found) matching `Fields::find()`'s
pattern.

### `structured_data_mappings_create` / `_update`
`#[RequiresAdmin]`, `#[RequiresAdminChanges]`, `ToolAnnotations(destructiveHint: false, idempotentHint: ...)`
(`false` for create - each call makes a new row; `true` for update - same id, same end state)

```php
/**
 * @param string $entryTypeHandle
 * @param string $type A schema.org type name, e.g. "Product". See craft://core-seo-geo/schema-types.
 * @param list<array{property: string, template: string}> $properties
 * @param string|null $label Optional, disambiguates multiple mappings of the same type on one entry type.
 * @param int|null $previewElementId Entry used as the mapping editor's "Preview Entry".
 * @param bool $enabled
 */
public function create(string $entryTypeHandle, string $type, array $properties, ?string $label = null, ?int $previewElementId = null, bool $enabled = true): array
public function update(int $id, string $entryTypeHandle, string $type, array $properties, ?string $label = null, ?int $previewElementId = null, bool $enabled = true): array
```
Both call `saveMapping()`, surface validation failures as `ToolCallException` built from
`$mapping->getErrorSummary(true)` (same pattern as `Fields::save()`). `update` resolves the
existing record via `getMappingById()` first, matching `actionSaveMapping()`'s own flow.
`label` isn't wired to `saveMapping()` today (see **Required service change** below) - setting
it needs one small addition to `StructuredDataMappingService`, not a new concept.

### `structured_data_mappings_delete`
`#[RequiresAdmin]`, `#[RequiresAdminChanges]`, `ToolAnnotations(destructiveHint: true, idempotentHint: true)`

```php
public function delete(int $id, string $entryTypeHandle): array
```
Wraps `deleteMapping()`. This is a **hard** delete (per the service's own docblock: a
`StructuredData` row with no mapping behind it is dead weight, not something to soft-delete) -
the tool's description text must say so plainly, since Craft's own server instructions tell
agents to "default to soft deletion" and this is an explicit, documented exception.

### `structured_data_mappings_preview` - the key safety net
`#[RequiresAdmin]`, `ToolAnnotations(readOnlyHint: true)`

This is the tool that makes the whole workflow safe to iterate on before anything is persisted.
It wraps `StructuredDataService::renderProperties()` directly - no mapping row required:

```php
/**
 * Renders property templates against a real entry without saving anything.
 *
 * @param int $entryId An entry of the mapping's own entry type - get one via Craft's `elements_list`.
 * @param string $type
 * @param list<array{property: string, template: string}> $properties
 * @return array{data: array<string, mixed>, errors: array<string, string>}
 */
public function preview(int $entryId, string $type, array $properties): array
```
Returns both the rendered JSON-LD data *and* the per-property `$errors` out-param
`renderProperties()` already supports - a template typo surfaces as a keyed error message, not a
silently-dropped property. An agent drafts properties, calls `preview` against a real entry,
reads `data`/`errors`, revises, and only calls `create`/`update` once the preview looks right.

Deliberately **does not** require an existing mapping row, so draft properties never touch the
database until the agent is ready to persist them.

### `structured_data_mappings_sync`
`#[RequiresAdmin]`, `#[RequiresAdminChanges]`, `ToolAnnotations(idempotentHint: true)`

```php
/** @return array{synced: int} */
public function sync(int $id, string $entryTypeHandle): array
```
Wraps `syncEntryType()` for one mapping's entry type. `saveMapping()` already queues
`SyncStructuredDataMappings` automatically on save when `enabled`, so this tool exists purely for
an interactive agent session that wants the backfill to happen *now*, synchronously, instead of
waiting on a queue worker - exactly what we did by hand (`ddev craft queue/run`) after seeding
Hoevebakkerij's migration.

## Resources

Modeled on `Fields::resource()`/`resourceByIdentifier()` - cheap, cacheable, passive discovery
that doesn't cost a tool call.

### `craft://core-seo-geo/schema-types` (`SchemaOrgRegistry`)
`#[McpResource]`, `#[RequiresAdmin]` - `SchemaOrgService::getTypeOptions()` (name => label). Flat
list of ~940 types; small payload, lets an agent confirm a type name exists before committing to
it.

### `craft://core-seo-geo/schema-types/{type}` (`SchemaOrgRegistry`)
`#[McpResourceTemplate]`, `#[RequiresAdmin]` - `SchemaOrgService::getTypeWithProperties($type)`.
**This is the one that matters most.** It's the difference between an agent hallucinating
property names and an agent reading `Product`'s real ~80 properties, each with its `comment`
(description) and `rangeIncludes` (expected value type/s), resolved from the vendored
schema.org registry (`src/static/schemaorg/registry.php`) - the exact data this session used by
hand (`php -r '...'` against the CSVs) to design the Hoevebakkerij mapping. Throw
`ResourceReadException` for an unknown type, same as `Fields::resourceByIdentifier()`.

### `craft://core-seo-geo/mappings` / `craft://core-seo-geo/mappings/{entryTypeHandle}` (`StructuredDataMappings`)
Read-only mirror of the `list`/`get` tools, for clients that prefer resource discovery over tool
calls (per Craft's own instructions: "Discover craft:// resources through resources/list...").

## The agent workflow, end to end

This is the part that actually makes the feature "agent-native" rather than just "a few more
tools." An agent connecting cold has no idea this plugin exists, let alone its conventions - so
the workflow needs to be *taught*, not just made possible.

1. Discover the target entry type's field layout via Craft's own native tools
   (`entry_types_get`, `fields_list`) - don't duplicate this.
2. Browse `craft://core-seo-geo/schema-types` to pick a schema.org type, then read
   `craft://core-seo-geo/schema-types/{type}` for its real property list.
3. Draft `{property, template}` pairs, writing each `template` as a Twig string against `entry`.
4. Call `structured_data_mappings_preview` against a real entry of that type; read `data` and
   `errors`; revise; repeat.
5. Call `structured_data_mappings_create` (or `_update`) once the preview is clean.
6. Call `structured_data_mappings_sync` to backfill existing entries immediately, or leave it to
   the queue.
7. Tell the human that shipping this to other environments still needs a content migration (see
   Non-goals) - the agent shouldn't imply the DB write it just made is the end of the story.

### Teaching this to any connecting agent, not just this session

Steps 1-7 need to live in the MCP server's own instructions, via
`craft\mcp\AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS` (short, sent to every client on
connect) and/or `EVENT_COLLECT_INSTRUCTIONS` (the fuller text `info_get` returns) - exactly how
Craft's own `EditionFeatures` instructions get appended today. Register in
`registerMcpCapabilities()` alongside the capability types:

```php
Event::on(
    AdminInstructions::class,
    AdminInstructions::EVENT_COLLECT_INSTRUCTIONS,
    function(CollectingAdminInstructions $event) {
        $event->instructions[] = <<<'MARKDOWN'
            Core SEO/GEO structured data mappings (schema.org JSON-LD per entry type):
            1. Inspect the entry type's fields with entry_types_get/fields_list.
            2. Browse craft://core-seo-geo/schema-types, then craft://core-seo-geo/schema-types/{type}
               for the chosen type's real properties.
            3. Draft {property, template} pairs as Twig strings against `entry`.
            4. Always call structured_data_mappings_preview against a real entry before create/update -
               it renders without persisting and surfaces template errors per property.
            5. structured_data_mappings_delete is a hard delete, not Craft's usual soft deletion.
            6. Common field-type gotchas: a Money field needs `.amount` (minor units, divide by 100);
               a Dropdown/ButtonGroup/RadioButtons field needs `.value` for comparisons; an Assets
               field needs `.one().url`; a relation field needs `.all()`/`.one()`; a rich text field
               needs `|striptags|trim` for a plain-text property. Build a nested object with
               `craft.coreSeoGeo.createSchema('Offer').price(...)...` rather than hand-written JSON
               where possible.
            MARKDOWN;
    }
);
```

This section is deliberately full of the exact gotchas hand-discovered while building
Hoevebakkerij's `Product` mapping (moneyphp's `Money::getAmount()` returns minor units;
`craft\fields\data\OptionData::$value`; CKEditor needs stripping) - codifying what took
investigation this session into something every future agent gets for free.

## Required service change

`saveMapping()` doesn't currently accept `label` (confirmed against both the vendored copy and
this repo - `actionSaveMapping()` never sets it either, so today it's dead on every mapping).
Add it as an optional trailing param:

```php
public function saveMapping(?StructuredDataMappingRecord $mapping, string $entryTypeHandle, string $type, array $properties, ?int $previewElementId = null, bool $enabled = true, ?string $label = null): ?StructuredDataMappingRecord {
    $mapping ??= new StructuredDataMappingRecord(['entryTypeHandle' => $entryTypeHandle]);
    $mapping->type = $type;
    $mapping->label = $label;
    // ...unchanged
}
```
Small, backward compatible, and lets the MCP tool (and eventually the CP editor) disambiguate
mappings - the record's own docblock already anticipates "a `Product` one and a
`BreadcrumbList` one" per entry type.

## Phased rollout

| Phase | Scope | Risk |
|---|---|---|
| 0 - Spike | Register one trivial capability class with zero methods; confirm it shows up in `tools/list` over stdio (`php craft mcp:serve`) and the authenticated HTTP endpoint. Confirms `CapabilityContainer` resolves a no-constructor class and the event hook fires. | Low - no behavior change if abandoned. |
| 1 - Read-only | `list`, `get`, both resource classes. Nothing new can be written through this surface yet. | Low. |
| 2 - Preview | `preview`. Still read-only in effect (renders, never persists). | Low. |
| 3 - Writes | `create`, `update`, `delete`, the `saveMapping()` `label` param. | Medium - gated by `RequiresAdminChanges`/`RequiresAdmin`, but this is real write access to live SEO config. |
| 4 - Sync | `sync`. | Low - `syncEntryType()` is already exercised by the existing queue job. |
| 5 - Instructions | `EVENT_COLLECT_SERVER_INSTRUCTIONS` / `EVENT_COLLECT_INSTRUCTIONS` content, written incrementally alongside phases 1-4 rather than bolted on at the end. | Low. |
| 6 - Tests + docs | Unit tests for the `{property, template}` <-> keyed-array bridging and for each tool's validation-error surfacing; smoke test with an MCP inspector or Claude Code itself; update `docs/`/`dev/structured-data-roadmap.md`. | Low. |

## Open questions

- Should `create`/`update` reject a `type`/`properties` combination that references a property
  not in the registry at all (typo protection), or leave that to `preview` + human judgment? Lean
  toward a soft warning in the response rather than a hard validation failure - `renderProperties()`
  itself doesn't validate property *names* against the registry today, only `StructuredDataMapping::rules()`
  validates the `type`.
- Is per-entry-type access control ever needed (e.g. a user who should manage `Product` mappings
  but not `BlogPost` ones)? Nothing in this plugin models that today; if it comes up, it's a
  `craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY` listener, not a new permission system.

## Future ideas (not in scope for v1)

- **Read-only `ElementAdapterRegistry` entry for the computed `StructuredData` element.** It
  already implements `ElementInterface`, so Craft's generic `elements_list`/`elements_get` could
  expose already-synced JSON-LD without any bespoke tool - lower priority than `preview` since
  `preview` already covers "what would this render as" more directly (including for entries that
  haven't been synced yet).
- **Register a content-model check** (`craft\mcp\contentmodel\CheckRegistry`) for "entry types
  with no structured data mapping" or "a mapping whose template references a field handle that no
  longer exists," surfaced through Craft's own `content_model_audit` tool rather than a parallel
  one. Needs a short spike to confirm how plugins register into `CheckRegistry` (no public event
  constant found on it yet - worth checking how Craft's own built-in checks register themselves).
- **`#[PublicMcp]`** - explicitly not planned; no reason to expose mapping configuration to an
  unauthenticated server.
