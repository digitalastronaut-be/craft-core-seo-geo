<?php
/**
 * Core SEO/GEO plugin for Craft CMS
 *
 * A no fluff SEO/GEO solution for Craft CMS websites.
 *
 * @link      https://digitalastronaut.be
 * @copyright Copyright (c) 2026 Digitalastronaut
 */

namespace digitalastronaut\craftcoreseogeo\services;

use craft\base\Component;
use craft\elements\Asset;

use digitalastronaut\craftcoreseogeo\fields\SeoField;
use digitalastronaut\craftcoreseogeo\models\SeoData;

/**
 * Class MetaOverrideService
 *
 * The request-scoped meta title/description/canonical/robots/image override a template sets via
 * `craft.coreSeoGeo.setMeta()` - for a page with no backing element (e.g. a `config/routes.php`
 * route) to still get `<head>` tags injected, or for an entry-backed page to override just one
 * field of what its own `SeoField`/section/global fallback would otherwise resolve. Accumulates
 * the same way `JsonLdGraphService` accumulates `@graph` nodes: set during template rendering,
 * read once by `PluginTrait::_renderSeoTags()` when `View::EVENT_AFTER_RENDER_PAGE_TEMPLATE` fires
 * afterward.
 *
 * @author      Digitalastronaut
 * @package     CoreSeoGeo
 * @since       v1.44.0
 */
class MetaOverrideService extends Component {
    /**
     * @since v1.44.0
     */
    private ?SeoData $override = null;

    /**
     * Applies only the keys present in `$attributes` on top of whatever's already been set this
     * request - an earlier call's untouched keys (or an entry's own resolved values, once merged
     * in by `PluginTrait::_renderSeoTags()`) are left alone, so a shared layout can set defaults
     * and a specific page can override just one field without repeating the rest.
     *
     * @param array{title?: string|null, description?: string|null, canonicalUrl?: string|null, robots?: string[], image?: Asset|int|null} $attributes
     * @return void
     *
     * @author      Digitalastronaut
     * @since       v1.44.0
     */
    public function set(array $attributes): void {
        $seo = $this->override ?? new SeoData();

        if (\array_key_exists('title', $attributes)) $seo->metaTitle = $attributes['title'];
        if (\array_key_exists('description', $attributes)) $seo->metaDescription = $attributes['description'];
        if (\array_key_exists('canonicalUrl', $attributes)) $seo->canonicalUrl = $attributes['canonicalUrl'];
        if (\array_key_exists('robots', $attributes)) $seo->robots = SeoField::normalizeRobots($attributes['robots']);
        if (\array_key_exists('image', $attributes)) $seo->setImage($attributes['image']);

        $this->override = $seo;
    }

    /**
     * @return SeoData|null `null` if `set()` was never called this request
     *
     * @author      Digitalastronaut
     * @since       v1.44.0
     */
    public function get(): ?SeoData {
        return $this->override;
    }
}
