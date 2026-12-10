<?php
/**
 * Core SEO/GEO plugin for Craft CMS
 *
 * A no fluff SEO/GEO solution for Craft CMS websites.
 *
 * @link      https://digitalastronaut.be
 * @copyright Copyright (c) 2026 Digitalastronaut
 */

namespace digitalastronaut\craftcoreseogeo\mcp\capabilities;

use Craft;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\mcp\attributes\RequiresAdmin;
use craft\mcp\attributes\RequiresAdminChanges;

use digitalastronaut\craftcoreseogeo\CoreSeoGeo;
use digitalastronaut\craftcoreseogeo\records\StructuredDataMapping as StructuredDataMappingRecord;

use Mcp\Capability\Attribute\McpResource;
use Mcp\Capability\Attribute\McpResourceTemplate;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Class StructuredDataMappings
 *
 * MCP capability for the `coreseogeo_structured_data_mappings` table - the schema.org
 * type/property configuration for an entry type (see `StructuredDataMappingService`). Lets an
 * MCP-connected agent discover, draft, preview, and persist mappings without a human clicking
 * through the CP editor, or a developer writing a content migration for every environment.
 *
 * `StructuredDataMapping` is a plain `craft\db\ActiveRecord`, not a Craft element, so it has no
 * generic `elements_*` MCP coverage at all - this capability is the only way to reach it over
 * MCP. Registered via `PluginTrait::registerMcpCapabilities()`'s
 * `craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES` listener.
 *
 * Deliberately not constructor-injected the way Craft's own `craft\mcp\capabilities\Fields`
 * takes `craft\services\Fields`: `craft\mcp\CapabilityContainer` only auto-binds classes already
 * in `Yii::$container` plus `craft\services\*` components reachable off `Craft::$app`, and this
 * plugin's own services live behind `CoreSeoGeo::getInstance()->getX()` instead - the same way
 * `CoreSeoGeoVariable` already reaches them for Twig. Calling that facade directly from each
 * method avoids registering a parallel DI wiring path just for this one capability class.
 *
 * @author      Digitalastronaut
 * @package     CoreSeoGeo
 * @since       v1.41.0
 */
class StructuredDataMappings {
    // Tools
    // =========================================================================

    /**
     * @param string $entryTypeHandle Entry type handle, e.g. `product`.
     * @return array{count: int, mappings: list<array<string, mixed>>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_list',
        description: 'Lists the structured data (schema.org JSON-LD) mappings configured for a Craft entry type.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function list(string $entryTypeHandle): array {
        $mappings = array_map(
            $this->_serialize(...),
            CoreSeoGeo::getInstance()->getStructuredDataMappings()->getRowsForEntryType($entryTypeHandle),
        );

        return ['count' => count($mappings), 'mappings' => $mappings];
    }

    /**
     * @param int $id
     * @param string $entryTypeHandle
     * @return array{mapping: array<string, mixed>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_get',
        description: 'Gets one structured data mapping by ID.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function get(int $id, string $entryTypeHandle): array {
        return ['mapping' => $this->_serialize($this->_find($id, $entryTypeHandle))];
    }

    /**
     * @param string $entryTypeHandle
     * @param string $type A schema.org type name, e.g. `Product`. See `craft://core-seo-geo/schema-types`.
     * @param list<array{property: string, template: string}> $properties
     * @param string|null $label Optional. Disambiguates multiple mappings of the same type on one entry type.
     * @param int|null $previewElementId An entry used as this mapping's "Preview Entry" in the CP editor.
     * @param bool $enabled
     * @return array{mapping: array<string, mixed>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_create',
        description: 'Creates a new structured data mapping for an entry type. Call structured_data_mappings_preview first to verify the property templates against a real entry.',
        annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: false),
    )]
    #[RequiresAdmin]
    #[RequiresAdminChanges]
    public function create(
        string $entryTypeHandle,
        string $type,
        #[Schema(
            type: 'array',
            items: [
                'type' => 'object',
                'properties' => [
                    'property' => ['type' => 'string', 'description' => 'A schema.org property name, e.g. "offers".'],
                    'template' => ['type' => 'string', 'description' => 'A Twig template string, rendered against `entry`.'],
                ],
                'required' => ['property', 'template'],
            ],
        )]
        array $properties,
        ?string $label = null,
        ?int $previewElementId = null,
        bool $enabled = true,
    ): array {
        return ['mapping' => $this->_serialize($this->_save(null, $entryTypeHandle, $type, $properties, $label, $previewElementId, $enabled))];
    }

    /**
     * @param int $id
     * @param string $entryTypeHandle
     * @param string $type
     * @param list<array{property: string, template: string}> $properties
     * @param string|null $label
     * @param int|null $previewElementId
     * @param bool $enabled
     * @return array{mapping: array<string, mixed>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_update',
        description: 'Updates an existing structured data mapping. This replaces type/properties/label/previewElementId/enabled wholesale - it does not merge, so resend every value you want kept.',
        annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: true),
    )]
    #[RequiresAdmin]
    #[RequiresAdminChanges]
    public function update(
        int $id,
        string $entryTypeHandle,
        string $type,
        #[Schema(
            type: 'array',
            items: [
                'type' => 'object',
                'properties' => [
                    'property' => ['type' => 'string'],
                    'template' => ['type' => 'string'],
                ],
                'required' => ['property', 'template'],
            ],
        )]
        array $properties,
        ?string $label = null,
        ?int $previewElementId = null,
        bool $enabled = true,
    ): array {
        return ['mapping' => $this->_serialize($this->_save($this->_find($id, $entryTypeHandle), $entryTypeHandle, $type, $properties, $label, $previewElementId, $enabled))];
    }

    /**
     * @param int $id
     * @param string $entryTypeHandle
     * @return array{deleted: true}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_delete',
        description: 'Permanently deletes a structured data mapping and every already-computed StructuredData row it produced. This is a hard delete, not Craft\'s usual soft deletion - there is no trash and no undo.',
        annotations: new ToolAnnotations(destructiveHint: true, idempotentHint: true),
    )]
    #[RequiresAdmin]
    #[RequiresAdminChanges]
    public function delete(int $id, string $entryTypeHandle): array {
        $mapping = $this->_find($id, $entryTypeHandle);

        if (!CoreSeoGeo::getInstance()->getStructuredDataMappings()->deleteMapping($mapping)) {
            throw new ToolCallException('Mapping could not be deleted.');
        }

        return ['deleted' => true];
    }

    /**
     * Renders property templates against a real entry without saving anything - the dry-run
     * step to use before `structured_data_mappings_create`/`_update`.
     *
     * @param int $entryId An entry of the mapping's own entry type - get one via Craft's `elements_list`.
     * @param string $type A schema.org type name, used only to shape the response; not validated against the registry here.
     * @param list<array{property: string, template: string}> $properties
     * @return array{data: array<string, mixed>, errors: array<string, string>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_preview',
        description: 'Renders structured data property templates against a real entry without persisting anything. Always call this before creating or updating a mapping; a template that fails to render is reported per-property in "errors" and silently omitted from "data", not thrown.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function preview(
        int $entryId,
        string $type,
        #[Schema(
            type: 'array',
            items: [
                'type' => 'object',
                'properties' => [
                    'property' => ['type' => 'string'],
                    'template' => ['type' => 'string'],
                ],
                'required' => ['property', 'template'],
            ],
        )]
        array $properties,
    ): array {
        /** @var Entry|null $entry */
        $entry = Craft::$app->getElements()->getElementById($entryId, Entry::class);

        if ($entry === null) {
            throw new ToolCallException("No entry exists with ID {$entryId}.");
        }

        $errors = [];
        $data = CoreSeoGeo::getInstance()->getStructuredData()->renderProperties($entry, $this->_keyProperties($properties), $errors);

        return ['data' => CoreSeoGeo::getInstance()->getStructuredData()->toJsonLd($type, $data), 'errors' => $errors];
    }

    /**
     * @param int $id
     * @param string $entryTypeHandle
     * @return array{synced: int}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpTool(
        name: 'structured_data_mappings_sync',
        description: 'Immediately backfills every entry of this mapping\'s entry type against its current configuration, instead of waiting on the queue worker that saving a mapping already schedules.',
        annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: true),
    )]
    #[RequiresAdmin]
    #[RequiresAdminChanges]
    public function sync(int $id, string $entryTypeHandle): array {
        // 404s if the mapping doesn't exist on this entry type, before doing any work.
        $this->_find($id, $entryTypeHandle);

        return ['synced' => CoreSeoGeo::getInstance()->getStructuredDataMappings()->syncEntryType($entryTypeHandle)];
    }

    // Resources
    // =========================================================================

    /**
     * @return array{count: int, mappings: list<array<string, mixed>>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpResource(
        uri: 'craft://core-seo-geo/mappings',
        name: 'core-seo-geo-mappings',
        title: 'Core SEO/GEO Structured Data Mappings',
        description: 'A JSON list of every structured data mapping, across every entry type that has at least one.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resource(): array {
        $service = CoreSeoGeo::getInstance()->getStructuredDataMappings();
        $mappings = [];

        foreach ($service->getMappedEntryTypeHandles() as $entryTypeHandle) {
            foreach ($service->getRowsForEntryType($entryTypeHandle) as $row) {
                $mappings[] = $this->_serialize($row);
            }
        }

        return ['count' => count($mappings), 'mappings' => $mappings];
    }

    /**
     * @param string $entryTypeHandle
     * @return array{count: int, mappings: list<array<string, mixed>>}
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpResourceTemplate(
        uriTemplate: 'craft://core-seo-geo/mappings/{entryTypeHandle}',
        name: 'core-seo-geo-mappings-for-entry-type',
        title: 'Core SEO/GEO Structured Data Mappings',
        description: 'A JSON list of structured data mappings configured for one entry type.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resourceForEntryType(string $entryTypeHandle): array {
        return $this->list($entryTypeHandle);
    }

    // Private Methods
    // =========================================================================

    /**
     * @param int $id
     * @param string $entryTypeHandle
     * @return StructuredDataMappingRecord
     * @throws ToolCallException if no mapping with this ID exists on this entry type
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    private function _find(int $id, string $entryTypeHandle): StructuredDataMappingRecord {
        $mapping = CoreSeoGeo::getInstance()->getStructuredDataMappings()->getMappingById($id, $entryTypeHandle);

        if ($mapping === null) {
            throw new ToolCallException("No structured data mapping exists with ID {$id} on entry type \"{$entryTypeHandle}\".");
        }

        return $mapping;
    }

    /**
     * Bridges the MCP-friendly `list<array{property, template}>` shape to the
     * `array<string, array{template}>` shape `StructuredDataMappingService`/`StructuredDataService`
     * expect - a plain PHP associative array keyed by arbitrary property name has no clean fixed
     * JSON Schema, so the tools accept a list instead and convert it here.
     *
     * @param list<array{property: string, template: string}> $properties
     * @return array<string, array{template: string}>
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    private function _keyProperties(array $properties): array {
        $keyed = [];

        foreach ($properties as $row) {
            $keyed[$row['property']] = ['template' => $row['template']];
        }

        return $keyed;
    }

    /**
     * Shared by `create()`/`update()`. Builds (or reuses) the record ourselves, rather than
     * letting `saveMapping()` build a brand new one internally for the `create` case, so we keep
     * a reference to read validation errors off of when it returns `null` on failure - a fresh
     * record `saveMapping()` built and discarded internally would otherwise be unreachable from
     * here.
     *
     * @param StructuredDataMappingRecord|null $mapping
     * @param string $entryTypeHandle
     * @param string $type
     * @param list<array{property: string, template: string}> $properties
     * @param string|null $label
     * @param int|null $previewElementId
     * @param bool $enabled
     * @return StructuredDataMappingRecord
     * @throws ToolCallException on validation/save failure
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    private function _save(?StructuredDataMappingRecord $mapping, string $entryTypeHandle, string $type, array $properties, ?string $label, ?int $previewElementId, bool $enabled): StructuredDataMappingRecord {
        $record = $mapping ?? new StructuredDataMappingRecord(['entryTypeHandle' => $entryTypeHandle]);

        $saved = CoreSeoGeo::getInstance()->getStructuredDataMappings()->saveMapping(
            $record,
            $entryTypeHandle,
            $type,
            $this->_keyProperties($properties),
            $previewElementId,
            $enabled,
            $label,
        );

        if ($saved === null) {
            throw new ToolCallException(implode("\n", $record->getErrorSummary(true)) ?: "Couldn't save the structured data mapping.");
        }

        return $saved;
    }

    /**
     * @param StructuredDataMappingRecord $mapping
     * @return array<string, mixed>
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    private function _serialize(StructuredDataMappingRecord $mapping): array {
        $properties = Json::decode($mapping->properties ?? '[]') ?: [];
        $list = [];

        foreach ($properties as $property => $data) {
            $list[] = ['property' => $property, 'template' => $data['template'] ?? null];
        }

        return [
            'id' => $mapping->id,
            'entryTypeHandle' => $mapping->entryTypeHandle,
            'label' => $mapping->label,
            'type' => $mapping->type,
            'properties' => $list,
            'enabled' => (bool)$mapping->enabled,
            'previewElementId' => $mapping->previewElementId,
            'sortOrder' => $mapping->sortOrder,
        ];
    }
}
