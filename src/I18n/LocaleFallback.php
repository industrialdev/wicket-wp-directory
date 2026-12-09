<?php

declare(strict_types=1);

namespace Wicket\Directory\I18n;

use Wicket\Directory\Plugin;

/**
 * Serves the bundled Canadian French translation to every French locale.
 *
 * The plugin ships `fr_CA` only. A site whose French is another locale (WPML's
 * default is `fr_FR`) would otherwise get English: WordPress looks for
 * `wicket-directory-fr_FR.mo` in the plugin's languages folder and finds
 * nothing. This swaps that missing file for the `fr_CA` one.
 *
 * Site translations win: a file for the site's own locale, in the plugin
 * folder or in `wp-content/languages/plugins/`, is readable, so it loads as is.
 */
final class LocaleFallback
{
    /**
     * The locale the plugin bundles.
     */
    public const BUNDLED_LOCALE = 'fr_CA';

    /**
     * @param string $languages_dir Absolute path of the plugin's languages folder.
     */
    public function __construct(private readonly string $languages_dir) {}

    /**
     * Hooks the fallback.
     *
     * @return void
     */
    public function register(): void
    {
        add_filter('load_translation_file', [$this, 'filter_file'], 10, 3);
    }

    /**
     * `load_translation_file` callback: WordPress runs it for each file it tries (.l10n.php, then .mo).
     *
     * @param mixed $file   File path WordPress is about to load.
     * @param mixed $domain Text domain.
     * @param mixed $locale Locale.
     *
     * @return mixed The fr_CA file when it stands in for this one, else $file unchanged.
     */
    public function filter_file(mixed $file, mixed $domain = '', mixed $locale = ''): mixed
    {
        if (!is_string($file) || $domain !== Plugin::TEXT_DOMAIN || !is_string($locale)) {
            return $file;
        }

        return $this->fallback($file, $locale);
    }

    /**
     * The bundled file that stands in for a missing French file, or $file.
     *
     * @param string $file   File path WordPress is about to load.
     * @param string $locale Locale.
     *
     * @return string
     */
    public function fallback(string $file, string $locale): string
    {
        if (!self::falls_back($locale) || is_readable($file)) {
            return $file;
        }

        // Only the plugin's own folder: elsewhere, a missing file isn't ours to replace.
        if (rtrim(dirname($file), '/') !== rtrim($this->languages_dir, '/')) {
            return $file;
        }

        $name = basename($file);
        $prefix = Plugin::TEXT_DOMAIN . '-' . $locale . '.';

        if (!str_starts_with($name, $prefix)) {
            return $file;
        }

        $bundled = dirname($file) . '/' . Plugin::TEXT_DOMAIN . '-' . self::BUNDLED_LOCALE . '.' . substr($name, strlen($prefix));

        return is_readable($bundled) ? $bundled : $file;
    }

    /**
     * Whether a locale uses the bundled translation when it has none of its own.
     *
     * @param string $locale Locale, e.g. fr_FR.
     *
     * @return bool True for any French locale but fr_CA itself (fr_FR, fr_BE, fr_CH…).
     */
    public static function falls_back(string $locale): bool
    {
        return $locale !== self::BUNDLED_LOCALE && preg_match('/^fr(_[A-Za-z0-9]+)*$/', $locale) === 1;
    }
}
