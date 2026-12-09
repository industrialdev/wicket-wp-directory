<?php

declare(strict_types=1);

namespace Wicket\Directory\Query;

use Throwable;
use Wicket\Directory\Config\DirectoryConfig;
use WP_Post;

/**
 * Filters that code adds to a directory (F.6): the `wicket_directory/facets`
 * hook.
 *
 * A callback registers a facet by key, with its heading, its choices and how
 * a pick changes the query:
 *
 *     add_filter('wicket_directory/facets', function (array $facets, DirectoryConfig $config, WP_Post $directory, bool $members): array {
 *         $facets['committee'] = [
 *             'label'   => 'Committee',
 *             'options' => [['value' => 'uuid-1', 'label' => 'Board'], …], // or a callable that returns them
 *             'query'   => function (array $args, array $values, DirectoryConfig $config, RequestParams $params): array {
 *                 $args['filter']['group_members_group_uuid_in'] = $values;
 *                 $args['filter']['group_members_active_eq'] = true;
 *
 *                 return $args;
 *             },
 *         ];
 *
 *         return $facets;
 *     }, 10, 4);
 *
 * A list item may name its key instead (`$facets[] = ['key' => 'committee', …]`).
 * Keys hold letters, digits, `_` and `-` (at most KEY_MAX_LENGTH, and no
 * `__`); other entries are dropped, and so is a key listed twice (the first stays). A
 * facet without a label is labelled with its key.
 *
 * Custom facets render after the configured ones, in the same markup, and
 * Hide Filters hides them. Their GET param is `wd{ID}_x-{key}` (`wd{ID}m_x-{key}`
 * on a member list), and only their options' values are kept. A `query`
 * callback runs only when its facet has a pick, before the query_args
 * filters. A return that isn't an array is ignored; a Throwable from an
 * options or query callback is logged and skips that facet.
 *
 * @phpstan-import-type Facet from DirectoryConfig
 * @phpstan-type Option array{value: string, label: string}
 * @phpstan-type Entry array{key: string, label: string, options: list<Option>|callable, query: callable|null}
 * @phpstan-type Listed array{key: string, label: string, param: string, query: bool, members: bool}
 */
final class CustomFacets
{
    /**
     * The filter that registers custom facets; runs for every directory, then `_{slug}`.
     */
    public const FILTER = 'wicket_directory/facets';

    /**
     * The `source` of a custom facet in the facet lists the templates get.
     * DirectoryConfig never stores it.
     */
    public const SOURCE = 'custom';

    /**
     * What a custom facet's key starts with in GET params and option lists,
     * so it never clashes with a configured facet's.
     */
    public const KEY_PREFIX = 'x-';

    /**
     * Longest key kept.
     */
    public const KEY_MAX_LENGTH = 64;

    /**
     * Log source, as the repository's and renderer's.
     */
    private const LOG_SOURCE = 'wicket-directory';

    /**
     * Use collect() or none().
     *
     * @param array<string, Entry> $entries      Key => facet, in registration order.
     * @param int                  $directory_id For the log.
     * @param bool                 $members      These are a member list's facets.
     */
    private function __construct(
        private array $entries,
        private readonly int $directory_id = 0,
        private readonly bool $members = false,
    ) {}

    /**
     * No custom facets: hidden filters, or nothing registered.
     *
     * @return self
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The custom facets code registers for one list of a directory.
     *
     * Runs FILTER, then its `_{slug}` variant, with `[]`, the config, the
     * directory post and whether this is a group's member list.
     *
     * @param DirectoryConfig $config    The directory's config.
     * @param WP_Post         $directory The directory post.
     * @param bool            $members   A group's member list (its own facets), not the directory's list.
     *
     * @return self
     */
    public static function collect(DirectoryConfig $config, WP_Post $directory, bool $members = false): self
    {
        $facets = [];

        try {
            /**
             * Add filters to a directory from code.
             *
             * @param array           $facets    Key => `label`, `options`, `query`.
             * @param DirectoryConfig $config    The directory's config.
             * @param WP_Post         $directory The directory post.
             * @param bool            $members   A group's member list, not the directory's own list.
             */
            $facets = apply_filters('wicket_directory/facets', [], $config, $directory, $members);

            if ($directory->post_name !== '') {
                /**
                 * Add filters to one directory; runs after wicket_directory/facets.
                 *
                 * `{slug}` is the directory post's slug. Same arguments.
                 */
                $facets = apply_filters('wicket_directory/facets_' . $directory->post_name, is_array($facets) ? $facets : [], $config, $directory, $members);
            }
        } catch (Throwable $e) {
            self::log($directory->ID, 'A wicket_directory/facets callback failed: ' . $e->getMessage());

            return self::none();
        }

        return new self(self::sanitize(is_array($facets) ? $facets : []), $directory->ID, $members);
    }

    /**
     * The GET param key of a custom facet, without the directory prefix.
     *
     * @param string $key The facet's registered key.
     *
     * @return string E.g. `x-committee`.
     */
    public static function param_key(string $key): string
    {
        return self::KEY_PREFIX . $key;
    }

    /**
     * Whether no custom facet is registered.
     *
     * @return bool
     */
    public function is_empty(): bool
    {
        return $this->entries === [];
    }

    /**
     * The custom facets as facets, for RequestParams and the templates.
     *
     * `source` is SOURCE and `field` the key, so RequestParams::facet_key()
     * gives param_key().
     *
     * @return list<Facet>
     */
    public function facets(): array
    {
        $facets = [];

        foreach ($this->entries as $key => $entry) {
            $facets[] = [
                'source'     => self::SOURCE,
                'schema_key' => '',
                'field'      => $key,
                'label'      => $entry['label'],
            ];
        }

        return $facets;
    }

    /**
     * Each custom facet's choices, keyed as FacetOptions keys them.
     *
     * An options callable is called once, with the language and the config.
     * One that throws is logged; its facet then has no choices, so it isn't
     * shown and no pick of it is kept.
     *
     * @param string          $lang   Two-letter language code.
     * @param DirectoryConfig $config The directory's config.
     *
     * @return array<string, list<Option>> param_key() => choices.
     */
    public function options(string $lang, DirectoryConfig $config): array
    {
        $options = [];

        foreach ($this->entries as $key => $entry) {
            $choices = $entry['options'];

            if (is_callable($choices)) {
                try {
                    $choices = $choices($lang, $config);
                } catch (Throwable $e) {
                    $this->log_error(sprintf('The options of custom facet "%s" failed: %s', $key, $e->getMessage()));
                    $choices = [];
                }

                $choices = self::sanitize_options($choices);
            }

            $options[self::param_key($key)] = $choices;
        }

        return $options;
    }

    /**
     * Run the query callbacks of the facets the visitor picked.
     *
     * In registration order, each with the args so far, its picks, the config
     * and the params. A return that isn't an array is ignored; a Throwable is
     * logged and the facet is skipped.
     *
     * @param array<string, mixed> $args   Query args: `filter`, `page`, `sort`, `include`.
     * @param DirectoryConfig      $config The directory's config.
     * @param RequestParams        $params The visitor's sanitized choices.
     *
     * @return array<string, mixed>
     */
    public function apply(array $args, DirectoryConfig $config, RequestParams $params): array
    {
        foreach ($this->entries as $key => $entry) {
            $values = $params->custom($key);

            if ($entry['query'] === null || $values === []) {
                continue;
            }

            try {
                $result = ($entry['query'])($args, $values, $config, $params);
            } catch (Throwable $e) {
                $this->log_error(sprintf('The query of custom facet "%s" failed: %s', $key, $e->getMessage()));

                continue;
            }

            if (is_array($result)) {
                $args = $result;
            }
        }

        return $args;
    }

    /**
     * The custom facets, for the Developer tab.
     *
     * Options callables aren't called: the edit screen doesn't query the API
     * for them.
     *
     * @param int $directory_id Directory post ID, for the GET param.
     *
     * @return list<Listed>
     */
    public function listed(int $directory_id): array
    {
        $prefix = $this->members ? RequestParams::roster_prefix($directory_id) : RequestParams::prefix($directory_id);
        $listed = [];

        foreach ($this->entries as $key => $entry) {
            $listed[] = [
                'key'     => $key,
                'label'   => $entry['label'],
                'param'   => $prefix . self::param_key($key),
                'query'   => $entry['query'] !== null,
                'members' => $this->members,
            ];
        }

        return $listed;
    }

    /**
     * The well-formed entries of a filter's return.
     *
     * @param array<mixed> $facets What the filters returned.
     *
     * @return array<string, Entry>
     */
    private static function sanitize(array $facets): array
    {
        $entries = [];

        foreach ($facets as $key => $facet) {
            if (!is_array($facet)) {
                continue;
            }

            // A list item names its key; a position is no key.
            $key = is_int($key) ? ($facet['key'] ?? null) : $key;

            if (!self::is_key($key) || isset($entries[$key])) {
                continue;
            }

            $label = is_string($facet['label'] ?? null) ? sanitize_text_field($facet['label']) : '';
            $options = $facet['options'] ?? [];
            $query = $facet['query'] ?? null;

            $entries[$key] = [
                'key'     => $key,
                'label'   => $label !== '' ? $label : $key,
                // A callable runs only when the facet renders (options()).
                'options' => is_callable($options) ? $options : self::sanitize_options($options),
                'query'   => is_callable($query) ? $query : null,
            ];
        }

        return $entries;
    }

    /**
     * Whether a registered key is usable.
     *
     * Letters, digits, `_` and `-`, at most KEY_MAX_LENGTH, and no `__`: a
     * data-field facet's key always holds `__`, and its schema key may start
     * with `x-`, so without that rule the two could share a GET param.
     *
     * @param mixed $key The key.
     *
     * @return bool
     */
    private static function is_key(mixed $key): bool
    {
        return is_string($key)
            && preg_match('/^[A-Za-z0-9_-]{1,' . self::KEY_MAX_LENGTH . '}$/', $key) === 1
            && !str_contains($key, '__');
    }

    /**
     * A list of `{value, label}` choices.
     *
     * Values are strings (an int becomes one); an item without one, or with
     * a value already listed, is dropped. A choice without a label is
     * labelled with its value.
     *
     * @param mixed $options Raw choices.
     *
     * @return list<Option>
     */
    private static function sanitize_options(mixed $options): array
    {
        if (!is_array($options)) {
            return [];
        }

        $choices = [];

        foreach ($options as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : null;

            if (is_int($value)) {
                $value = (string) $value;
            }

            if (!is_string($value) || $value === '' || isset($choices[$value])) {
                continue;
            }

            $label = is_string($option['label'] ?? null) ? sanitize_text_field($option['label']) : '';
            $choices[$value] = ['value' => $value, 'label' => $label !== '' ? $label : $value];
        }

        return array_values($choices);
    }

    /**
     * Log a failed callback.
     *
     * @param string $message What failed.
     *
     * @return void
     */
    private function log_error(string $message): void
    {
        self::log($this->directory_id, $message);
    }

    /**
     * Log a failed callback for a directory.
     *
     * @param int    $directory_id Directory post ID.
     * @param string $message      What failed.
     *
     * @return void
     */
    private static function log(int $directory_id, string $message): void
    {
        if (!function_exists('Wicket')) {
            return;
        }

        Wicket()->log()->error($message, [
            'source'       => self::LOG_SOURCE,
            'directory_id' => $directory_id,
        ]);
    }
}
