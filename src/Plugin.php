<?php

declare(strict_types=1);

namespace Wicket\Directory;

use Wicket\Directory\Admin\CardPreview;
use Wicket\Directory\Admin\DirectoryMetaBoxes;
use Wicket\Directory\Admin\ListColumns;
use Wicket\Directory\Api\DirectoryCache;
use Wicket\Directory\Block\DirectoryBlock;
use Wicket\Directory\I18n\LocaleFallback;
use Wicket\Directory\PostType\DirectoryPostType;
use Wicket\Directory\PostType\NameRequirement;

/**
 * Main plugin class.
 *
 * Boots the directory components once the base plugin is available.
 */
final class Plugin
{
    /**
     * Text domain for all plugin strings.
     */
    public const TEXT_DOMAIN = 'wicket-directory';

    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * Whether plugin_setup() has already run.
     *
     * @var bool
     */
    private bool $booted = false;

    /**
     * Use get_instance().
     */
    private function __construct() {}

    /**
     * Access this plugin's working instance.
     *
     * @return self
     */
    public static function get_instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Regular plugin setup. Runs on plugins_loaded.
     *
     * @return void
     */
    public function plugin_setup(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        load_plugin_textdomain(
            self::TEXT_DOMAIN,
            false,
            dirname(WICKET_DIRECTORY_BASENAME) . '/languages'
        );
        // fr_CA is the bundled French: other French locales (fr_FR…) use it too.
        (new LocaleFallback(WICKET_DIRECTORY_PATH . 'languages'))->register();

        (new DirectoryPostType())->register();
        // Every request: REST and code can save directories too.
        (new NameRequirement())->register();
        (new DirectoryBlock())->register();
        (new DirectoryCache())->register();
        // The edit screen's card preview endpoint: REST requests aren't admin requests.
        (new CardPreview())->register();

        if (is_admin()) {
            (new DirectoryMetaBoxes())->register();
            (new ListColumns())->register();
        }
    }
}
