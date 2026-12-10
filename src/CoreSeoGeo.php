<?php
/**
 * Core SEO/GEO plugin for Craft CMS
 *
 * A no fluff SEO/GEO solution for Craft CMS websites.
 *
 * @link      https://digitalastronaut.be
 * @copyright Copyright (c) 2026 Digitalastronaut
 */

namespace digitalastronaut\craftcoreseogeo;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\helpers\UrlHelper;

use digitalastronaut\craftcoreseogeo\models\Settings;
use digitalastronaut\craftcoreseogeo\services\ServicesTrait;

use yii\web\Response;

/**
 * Class CoreSeoGeo
 *
 * @method static CoreSeoGeo getInstance()
 * @method Settings getSettings()
 * @author      Digitalastronaut
 * @package     CoreSeoGeo
 * @since       v1.0.0
 */
class CoreSeoGeo extends Plugin {
    use ServicesTrait;
    use PluginTrait;

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasReadOnlyCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * @return void
     */
    public function init(): void {
        parent::init();

        $this->registerEvents();
    }

    /**
     * @inheritdoc
     *
     * @return array|null
     *
     * @author      Digitalastronaut
     * @since       v1.0.0
     */
    public function getCpNavItem(): ?array {
        $item = parent::getCpNavItem();

        $item['label'] = $this->getSettings()->pluginName ?: Craft::t('core-seo-geo', 'SEO/GEO');
        // Must be the plugin's root handle, not a specific subnav page's URL - Craft's own
        // Cp::nav() only marks this item (and thus the whole subnav) selected when the current
        // path is this URL or starts with "{$url}/", so every subnav page needs to nest under it.
        $item['url'] = 'core-seo-geo';
        $item['icon'] = '@digitalastronaut/craftcoreseogeo/web/assets/icons/seo-geo-field-icon.svg';
        // Each entry is left out entirely for a user who lacks its page's own permission
        // (PluginTrait::registerUserPermissions()), rather than shown as a dead link that 403s
        // the moment it's clicked - the same reasoning the "delete" buttons gated by
        // `currentUser.can(...)` throughout this plugin's templates follow.
        $item['subnav'] = array_filter([
            'global-seo' => $this->_subnavItem('editGlobalSeo', 'Global', 'core-seo-geo/settings/global-seo'),
            'content-seo' => $this->_subnavItem('editContentSeo', 'Content', 'core-seo-geo/settings/content-seo'),
            'tracking-scripts' => $this->_subnavItem('editTrackingScripts', 'Tracking Scripts', 'core-seo-geo/settings/tracking-scripts'),
            'redirects' => $this->_subnavItem('editRedirects', 'Redirects', 'core-seo-geo/redirects'),
            'structured-data' => $this->_subnavItem('viewStructuredData', 'Structured Data', 'core-seo-geo/structured-data'),
            'appearance' => $this->_subnavItem('editAppearance', 'Appearance', 'core-seo-geo/settings/appearance'),
        ]);

        return $item;
    }

    /**
     * One `getCpNavItem()` subnav entry, or `null` if the current user lacks `$permission` -
     * `array_filter()`'s default callback drops any `null` entry, same idiom
     * `AppearanceController`'s sibling controllers' `beforeAction()` methods enforce server-side.
     *
     * @param string $permission
     * @param string $label untranslated - translated here so every call site stays a plain
     * one-liner
     * @param string $url
     * @return array{label: string, url: string}|null
     *
     * @author      Digitalastronaut
     * @since       v1.43.0
     */
    private function _subnavItem(string $permission, string $label, string $url): ?array {
        if (!Craft::$app->getUser()->checkPermission($permission)) return null;

        return [
            'label' => Craft::t('core-seo-geo', $label),
            'url' => $url,
        ];
    }

    /**
     * @return Model|null
     */
    protected function createSettingsModel(): ?Model {
        return Craft::createObject(Settings::class);
    }

    /**
     * Saves a *subset* of this plugin's settings - exactly one page's worth of posted fields -
     * without clobbering every other setting that isn't on that page.
     *
     * `craft\services\Plugins::savePluginSettings()` writes `plugins.core-seo-geo.settings` as
     * one whole project config node, built from `toArray(array_keys($settings))` - only the
     * keys actually present in whatever was posted. Since this plugin now has several
     * independent settings pages (`global-seo.twig`, each `txt-<slug>.twig`, ...) that each post
     * only their own fields under the same `settings` namespace, calling it directly with just
     * `$posted` would silently erase every field from every *other* page the next time any one
     * of them is saved - confirmed happening in practice (ads.txt/security.txt/trust.txt all
     * reverted to their defaults after later, unrelated saves). Merging the posted fields over
     * this plugin's *current, full* settings before handing them to Craft keeps every page's
     * save self-contained again, regardless of how many more settings pages this grows to.
     *
     * @param array $posted this one page's posted fields only
     * @return bool whether the save succeeded
     *
     * @author      Digitalastronaut
     * @since       v1.15.0
     */
    public function savePartialSettings(array $posted): bool {
        $full = array_merge($this->getSettings()->toArray(), $posted);

        return Craft::$app->getPlugins()->savePluginSettings($this, $full);
    }

    /**
     * @inheritdoc
     *
     * Settings are managed through this plugin's own CP nav subpages, not a dedicated settings
     * page, so the "Settings" link on Settings > Plugins sends editors straight to the Global
     * SEO page instead of a blank placeholder.
     *
     * @return Response
     *
     * @author      Digitalastronaut
     * @since       v1.41.0
     */
    public function getSettingsResponse(): mixed {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('core-seo-geo/settings/global-seo'));
    }
}
