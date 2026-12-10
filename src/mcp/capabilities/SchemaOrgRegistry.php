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

use craft\mcp\attributes\RequiresAdmin;

use digitalastronaut\craftcoreseogeo\CoreSeoGeo;

use Mcp\Capability\Attribute\McpResource;
use Mcp\Capability\Attribute\McpResourceTemplate;
use Mcp\Exception\ResourceReadException;

/**
 * Class SchemaOrgRegistry
 *
 * Exposes the plugin's vendored schema.org registry (`SchemaOrgService`,
 * `src/static/schemaorg/`) as MCP resources, so an agent can look up real property
 * names/descriptions/expected types for a schema.org type instead of guessing them when drafting
 * a `StructuredDataMappings` property list. Read-only, cheap, and cacheable by any MCP client -
 * this is reference data that only changes when this plugin bumps its pinned schema.org version.
 *
 * @author      Digitalastronaut
 * @package     CoreSeoGeo
 * @since       v1.41.0
 */
class SchemaOrgRegistry {
    /**
     * @return array<string, string> schema.org type name => label
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpResource(
        uri: 'craft://core-seo-geo/schema-types',
        name: 'core-seo-geo-schema-types',
        title: 'Schema.org Types',
        description: 'A flat list of every schema.org type name this plugin knows, name => label. Read craft://core-seo-geo/schema-types/{type} for one type\'s own properties.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resource(): array {
        return CoreSeoGeo::getInstance()->getSchemaOrg()->getTypeOptions();
    }

    /**
     * @param string $type
     * @return array{label: string, description: string, parentTypes: list<string>, properties: array<string, array{description: string, expectedTypes: list<string>, nativeTypes: list<string>}>}
     * @throws ResourceReadException if `$type` isn't a known schema.org type
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    #[McpResourceTemplate(
        uriTemplate: 'craft://core-seo-geo/schema-types/{type}',
        name: 'core-seo-geo-schema-type',
        title: 'Schema.org Type',
        description: 'One schema.org type\'s own + inherited properties, each with its description and expected value type(s) - the real property list to draft structured_data_mappings_create/_update properties against.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resourceByType(string $type): array {
        $resolved = CoreSeoGeo::getInstance()->getSchemaOrg()->getTypeWithProperties($type);

        if ($resolved === null) {
            throw new ResourceReadException("\"{$type}\" isn't a known schema.org type.");
        }

        return $resolved;
    }
}
