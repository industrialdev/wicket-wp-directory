<?php

declare(strict_types=1);

namespace Wicket\Directory\Data;

use Closure;
use Throwable;
use Wicket\Directory\Api\ClientLimits;
use Wicket\Directory\Api\DirectoryRepository;
use Wicket\Directory\Api\MembershipTierList;
use Wicket\Directory\Config\DirectoryType;

/**
 * Display labels for data-field enum keys, organization type slugs, the
 * group type, group member role and relationship type slugs, membership
 * tier UUIDs and active groups.
 *
 * Each source is loaded at most once per instance, and only when a label is
 * first asked for. EntryMapper and FacetOptions use the shared() instance, so
 * every directory on a page shares one `json_schemas` request, one
 * `resource_types` request, one `memberships` load per source and one
 * `groups/query` per language.
 *
 * The shared() instance also keeps the resolved label maps in one transient
 * per language (LABELS_CACHE_TTL, changed with the
 * wicket_directory/labels_cache_ttl filter). While it is warm, neither source
 * is loaded at all. Maps from a failed or empty load aren't stored.
 *
 * A failed load is logged and remembered for the rest of the request. Callers
 * then get no labels and show the raw keys.
 */
final class EnumLabels
{
    /**
     * Default lifetime of the label transient in seconds (1 hour).
     */
    public const LABELS_CACHE_TTL = 3600;

    /**
     * Bump when the stored label maps change shape, so old transients are skipped.
     */
    public const LABELS_CACHE_FORMAT = 1;

    /**
     * The `resource_type` of person ⟷ organization relationship types.
     */
    public const RELATIONSHIP_TYPES = 'connection_person_to_organizations';

    /**
     * Active groups asked for: the MDP's page[size] cap. Tenants have a
     * handful of groups; ones past it aren't offered.
     */
    public const GROUPS_PAGE_SIZE = 2000;

    /**
     * The instance shared by every directory rendered in this request.
     */
    private static ?self $shared = null;

    /**
     * Returns the json_schemas response.
     *
     * @var Closure(): mixed
     */
    private Closure $schemas_loader;

    /**
     * Returns the organization resource types.
     *
     * @var Closure(): mixed
     */
    private Closure $org_types_loader;

    /**
     * Returns the `GET resource_types` response.
     *
     * @var Closure(): mixed
     */
    private Closure $resource_types_loader;

    /**
     * Returns every membership tier resource.
     *
     * @var Closure(): mixed
     */
    private Closure $tiers_loader;

    /**
     * Returns the active groups for a language.
     *
     * @var Closure(string): mixed
     */
    private Closure $groups_loader;

    /**
     * Membership tier resources; null until loaded.
     *
     * @var list<mixed>|null
     */
    private ?array $tier_records = null;

    /**
     * Resource-type attributes grouped by their `resource_type`; null until loaded.
     *
     * @var array<string, list<array<string, mixed>>>|null
     */
    private ?array $resource_types = null;

    /**
     * Schema resources keyed by schema key; null until loaded.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $schemas = null;

    /**
     * Organization resource types; null until loaded.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $org_types = null;

    /**
     * Resolved label maps, keyed by "lang|schema_key|field", "lang|org_types",
     * "lang|resource_types:{resource_type}", "lang|tiers:{type}[:active]" or
     * "lang|groups:active[:types]".
     *
     * @var array<string, array<string, string>>
     */
    private array $maps = [];

    /**
     * Keep label maps in a transient per language.
     */
    private bool $persistent;

    /**
     * Label maps read from each language's transient, keyed by language, then
     * by "schema_key|field", "org_types", "resource_types:{resource_type}" or
     * "tiers:{type}[:active]". A language is missing until read.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private array $stored = [];

    /**
     * Transient lifetime per language, from the filter.
     *
     * @var array<string, int>
     */
    private array $ttls = [];

    /**
     * @param (callable(): mixed)|null $schemas    Returns the json_schemas response (`['data' => [...]]`).
     *                                             Defaults to wicket_get_schemas(). Tests pass a fake.
     * @param (callable(): mixed)|null $org_types  Returns the organization resource types (a list of
     *                                             resources). Defaults to wicket_get_org_types_list().
     * @param bool                     $persistent Keep label maps in a transient per language.
     *                                             shared() turns this on.
     * @param (callable(): mixed)|null $resource_types Returns `GET resource_types` (`['data' => [...]]`).
     *                                                 Defaults to wicket_get_resource_types(). Tests
     *                                                 pass a fake.
     * @param (callable(): mixed)|null $tiers          Returns every membership tier resource (a list).
     *                                                 Defaults to MembershipTierList::fetch() through
     *                                                 the API client. Tests pass a fake.
     * @param (callable(string): mixed)|null $groups   Returns `groups/query` (`['data' => [...]]`) of the
     *                                                 active groups, sorted by `name_{lang}`, for a
     *                                                 two-letter language. Defaults to the API client.
     *                                                 Tests pass a fake.
     */
    public function __construct(?callable $schemas = null, ?callable $org_types = null, bool $persistent = false, ?callable $resource_types = null, ?callable $tiers = null, ?callable $groups = null)
    {
        $this->groups_loader = $groups !== null
            ? Closure::fromCallable($groups)
            : static fn (string $lang): mixed => wicket_api_client()->post('groups/query?' . http_build_query([
                'page' => ['size' => self::GROUPS_PAGE_SIZE],
                'sort' => 'name_' . $lang,
            ]), ['json' => ['filter' => ['active_eq' => true]]]);
        $this->tiers_loader = $tiers !== null
            ? Closure::fromCallable($tiers)
            : static fn (): array => MembershipTierList::fetch(MembershipTierList::page_loader());
        $this->resource_types_loader = $resource_types !== null
            ? Closure::fromCallable($resource_types)
            : function (): mixed {
                if ($this->persistent && DirectoryRepository::is_breaker_open()) {
                    return null;
                }

                return ClientLimits::wrap(wicket_api_client())->get('resource_types');
            };
        $this->schemas_loader = $schemas !== null
            ? Closure::fromCallable($schemas)
            : function (): mixed {
                if ($this->persistent && DirectoryRepository::is_breaker_open()) {
                    return null;
                }

                return ClientLimits::wrap(wicket_api_client())->get('json_schemas');
            };
        $this->org_types_loader = $org_types !== null
            ? Closure::fromCallable($org_types)
            : function (): mixed {
                if ($this->persistent && DirectoryRepository::is_breaker_open()) {
                    return null;
                }

                $response = ClientLimits::wrap(wicket_api_client())->get('resource_types');

                if (!is_array($response) || !is_array($response['data'] ?? null)) {
                    return [];
                }

                return array_values(array_filter(
                    $response['data'],
                    static fn (mixed $item): bool => is_array($item) && ($item['attributes']['resource_type'] ?? null) === 'organizations',
                ));
            };
        $this->persistent = $persistent;
    }

    /**
     * The instance shared by this request. It keeps label maps in transients.
     *
     * @return self
     */
    public static function shared(): self
    {
        return self::$shared ??= new self(persistent: true);
    }

    /**
     * The start of every label transient name, whatever its format or language.
     *
     * @return string
     */
    public static function transient_prefix(): string
    {
        return DirectoryRepository::TRANSIENT_PREFIX . 'labels_';
    }

    /**
     * The transient name for a language's label maps.
     *
     * @param string $lang Two-letter language code.
     *
     * @return string
     */
    public static function transient_name(string $lang): string
    {
        return self::transient_prefix() . self::LABELS_CACHE_FORMAT . '_' . $lang;
    }

    /**
     * Labels for a data field's enum keys.
     *
     * Keys and site-language labels come from wicket_get_schemas_options().
     * That helper reads labels in the site language only, and misses the
     * schema's own `enumNames`, so each key's label is the first non-empty of:
     * 1. `ui_schema.{field}.ui:i18n.enumNames.{lang}`;
     * 2. the helper's label (site language);
     * 3. the schema's `enumNames` (untranslated);
     * 4. `ui_schema.{field}.ui:i18n.enumNames.en`;
     * 5. the key itself.
     *
     * The helper reads top-level fields only. A field only a conditional
     * branch defines, and a repeater subfield ($sub, F.3), are read through
     * SchemaProperties with the same order of labels; a subfield's
     * translations are at `ui_schema.{field}.items.{sub}.ui:i18n`.
     *
     * @param string $schema_key Schema key, as in a data-field reference.
     * @param string $field      Field name within the schema's value.
     * @param string $lang       Two-letter language code.
     * @param string $sub        A repeater subfield, or ''.
     *
     * @return array<string, string> Enum key => label, in schema order. Empty when the
     *                               field isn't an enum or the schema can't be loaded.
     */
    public function data_field(string $schema_key, string $field, string $lang, string $sub = ''): array
    {
        $stored_key = $schema_key . '|' . $field . ($sub !== '' ? '|' . $sub : '');
        $cache_key = $lang . '|' . $stored_key;

        if (isset($this->maps[$cache_key])) {
            return $this->maps[$cache_key];
        }

        $stored = $this->stored($lang, $stored_key);

        if ($stored !== null) {
            return $this->maps[$cache_key] = $stored;
        }

        $schemas = $this->schemas();
        $schema = $schemas[$schema_key] ?? null;
        $map = [];

        if ($schema !== null && $sub === '' && function_exists('wicket_get_schemas_options')) {
            $attributes = is_array($schema['attributes'] ?? null) ? $schema['attributes'] : [];
            $i18n = $attributes['ui_schema'][$field]['ui:i18n']['enumNames'] ?? [];
            $property = $attributes['schema']['properties'][$field] ?? [];
            $enum_names = $property['enumNames'] ?? $property['items']['enumNames'] ?? [];

            foreach (array_values((array) wicket_get_schemas_options($schema, $field, '')) as $index => $option) {
                $key = $option['key'] ?? null;

                if (!is_scalar($key) || is_bool($key) || (string) $key === '') {
                    continue;
                }

                $map[(string) $key] = self::first_label([
                    $i18n[$lang][$index] ?? null,
                    $option['value'] ?? null,
                    $enum_names[$index] ?? null,
                    $i18n['en'][$index] ?? null,
                ]) ?? (string) $key;
            }
        }

        if ($schema !== null && $map === []) {
            $map = self::schema_enum_labels($schema, $field, $sub, $lang);
        }

        // An empty schema list is a failed load; don't keep its empty map.
        if ($schemas !== [] && function_exists('wicket_get_schemas_options')) {
            $this->remember($lang, $stored_key, $map);
        }

        return $this->maps[$cache_key] = $map;
    }

    /**
     * Whether a data field is a yes/no field (a JSON `boolean`), wherever the schema defines it.
     *
     * Kept in the language's label transient like the labels (key
     * `boolean:{schema_key}|{field}[|{sub}]`), so a warm cache loads no schema.
     *
     * @param string $schema_key Schema key.
     * @param string $field      Field name.
     * @param string $lang       Two-letter language code: whose transient holds the answer.
     * @param string $sub        A repeater subfield, or ''.
     *
     * @return bool False too when the schema can't be loaded.
     */
    public function is_boolean(string $schema_key, string $field, string $lang, string $sub = ''): bool
    {
        $stored_key = 'boolean:' . $schema_key . '|' . $field . ($sub !== '' ? '|' . $sub : '');
        $cache_key = $lang . '|' . $stored_key;

        if (!isset($this->maps[$cache_key])) {
            $stored = $this->stored($lang, $stored_key);

            if ($stored === null) {
                $schemas = $this->schemas();
                $json = $schemas[$schema_key]['attributes']['schema'] ?? null;
                $property = is_array($json) ? SchemaProperties::find($json, $field, $sub) : null;
                $stored = ['boolean' => $property !== null && SchemaProperties::type($property) === 'boolean' ? '1' : ''];

                // An empty schema list is a failed load; don't keep the answer.
                if ($schemas !== []) {
                    $this->remember($lang, $stored_key, $stored);
                }
            }

            $this->maps[$cache_key] = $stored;
        }

        return ($this->maps[$cache_key]['boolean'] ?? '') === '1';
    }

    /**
     * Enum labels read straight from a schema resource, for fields the base helper doesn't find.
     *
     * @param array<string, mixed> $schema The schema resource.
     * @param string               $field  Field name.
     * @param string               $sub    A repeater subfield, or ''.
     * @param string               $lang   Two-letter language code.
     *
     * @return array<string, string> Enum key => label.
     */
    private static function schema_enum_labels(array $schema, string $field, string $sub, string $lang): array
    {
        $attributes = is_array($schema['attributes'] ?? null) ? $schema['attributes'] : [];
        $json = is_array($attributes['schema'] ?? null) ? $attributes['schema'] : [];
        $property = SchemaProperties::find($json, $field, $sub);
        $enum = $property !== null ? SchemaProperties::enum($property) : null;

        if ($enum === null) {
            return [];
        }

        $ui = $sub === '' ? ($attributes['ui_schema'][$field] ?? null) : ($attributes['ui_schema'][$field]['items'][$sub] ?? null);
        $i18n = is_array($ui) ? ($ui['ui:i18n']['enumNames'] ?? []) : [];
        $i18n = is_array($i18n) ? $i18n : [];
        $site = strtok((string) get_bloginfo('language'), '-');
        $map = [];

        foreach ($enum['values'] as $index => $key) {
            if (!is_scalar($key) || is_bool($key) || (string) $key === '') {
                continue;
            }

            $map[(string) $key] = self::first_label([
                $i18n[$lang][$index] ?? null,
                is_string($site) ? ($i18n[$site][$index] ?? null) : null,
                $enum['names'][$index] ?? null,
                $i18n['en'][$index] ?? null,
            ]) ?? (string) $key;
        }

        return $map;
    }

    /**
     * Labels for organization type slugs.
     *
     * @param string $lang Two-letter language code.
     *
     * @return array<string, string> Slug => `name_{lang}`, else `name`, else `name_en`, else the slug.
     */
    public function org_types(string $lang): array
    {
        $cache_key = $lang . '|org_types';

        if (isset($this->maps[$cache_key])) {
            return $this->maps[$cache_key];
        }

        $stored = $this->stored($lang, 'org_types');

        if ($stored !== null) {
            return $this->maps[$cache_key] = $stored;
        }

        if ($this->org_types === null) {
            $loaded = $this->load($this->org_types_loader, 'organization types');
            $this->org_types = is_array($loaded) ? array_values(array_filter($loaded, 'is_array')) : [];
        }

        $map = [];

        foreach ($this->org_types as $type) {
            $attributes = is_array($type['attributes'] ?? null) ? $type['attributes'] : [];
            $slug = $attributes['slug'] ?? null;

            if (!is_string($slug) || $slug === '') {
                continue;
            }

            $map[$slug] = self::first_label([
                $attributes['name_' . $lang] ?? null,
                $attributes['name'] ?? null,
                $attributes['name_en'] ?? null,
            ]) ?? $slug;
        }

        // The helper gives [] when the request fails, so an empty list isn't kept.
        if ($this->org_types !== []) {
            $this->remember($lang, 'org_types', $map);
        }

        return $this->maps[$cache_key] = $map;
    }

    /**
     * Labels for group type slugs (`groups.type`, the `resource_type_slug_in` values).
     *
     * @param string $lang Two-letter language code.
     *
     * @return array<string, string> Slug => `name_{lang}`, else `name`, else `name_en`, else the slug,
     *                               in API order.
     */
    public function group_types(string $lang): array
    {
        return $this->resource_type_labels('groups', $lang);
    }

    /**
     * Labels for group member roles (`group_members.type`, the
     * `group_members_resource_type_slug_in` values).
     *
     * A member list matches its keyword against these, so a visitor can find
     * a group's chair by typing "chair".
     *
     * @param string $lang Two-letter language code.
     *
     * @return array<string, string> Slug => `name_{lang}`, else `name`, else `name_en`, else the slug,
     *                               in API order.
     */
    public function group_member_roles(string $lang): array
    {
        return $this->resource_type_labels('group_members', $lang);
    }

    /**
     * Labels for person ⟷ organization relationship types (`connections.type`,
     * the `resource_type_slug_in` values), e.g. Primary Contact.
     *
     * @param string $lang Two-letter language code.
     *
     * @return array<string, string> Slug => `name_{lang}`, else `name`, else `name_en`, else the slug,
     *                               in API order.
     */
    public function relationship_types(string $lang): array
    {
        return $this->resource_type_labels(self::RELATIONSHIP_TYPES, $lang);
    }

    /**
     * Labels for membership tiers, as the tier filter offers them.
     *
     * A failed load is logged and gives no tiers; it isn't stored.
     *
     * @param DirectoryType $type        What is listed: `Organization` for organization tiers;
     *                                   any other type for individual tiers (a group's member
     *                                   list lists people).
     * @param string        $lang        Two-letter language code.
     * @param bool          $active_only Leave out tiers that aren't active.
     *
     * @return array<string, string> Lower-case UUID => label (MembershipTierList::parse()), sorted by label.
     */
    public function tiers(DirectoryType $type, string $lang, bool $active_only = false): array
    {
        $type = $type === DirectoryType::Organization ? DirectoryType::Organization : DirectoryType::Individual;
        $stored_key = 'tiers:' . $type->value . ($active_only ? ':active' : '');
        $cache_key = $lang . '|' . $stored_key;

        if (isset($this->maps[$cache_key])) {
            return $this->maps[$cache_key];
        }

        $stored = $this->stored($lang, $stored_key);

        if ($stored !== null) {
            return $this->maps[$cache_key] = $stored;
        }

        if ($this->tier_records === null) {
            $loaded = $this->load($this->tiers_loader, 'membership tiers');
            $this->tier_records = is_array($loaded) ? array_values($loaded) : [];
        }

        $map = [];

        foreach (MembershipTierList::parse($this->tier_records, $type, $lang) as $id => $tier) {
            if ($tier['active'] || !$active_only) {
                $map[$id] = $tier['label'];
            }
        }

        // A failed load gives no records, so nothing loaded isn't kept.
        if ($this->tier_records !== []) {
            $this->remember($lang, $stored_key, $map);
        }

        return $this->maps[$cache_key] = $map;
    }

    /**
     * Labels for the active groups, as the Group filter offers them (F.4).
     *
     * One `groups/query` per language (`active_eq: true`, sorted by
     * `name_{lang}`). A group's label is `name_{lang}`, else `name`, else
     * `name_en`. A group with none is left out: visitors couldn't tell it
     * from another. The labels and each group's type go in the label
     * transient. A failed load is logged and gives no groups; it isn't stored.
     *
     * @param string       $lang  Two-letter language code.
     * @param list<string> $types Group type slugs to keep; empty for every type.
     *
     * @return array<string, string> Lower-case UUID => label, in API order (by name).
     */
    public function groups(string $lang, array $types = []): array
    {
        $labels = $this->active_groups($lang, false);

        if ($types === []) {
            return $labels;
        }

        $group_types = $this->active_groups($lang, true);

        return array_filter(
            $labels,
            static fn (string $id): bool => in_array($group_types[$id] ?? '', $types, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The active groups' labels, or their types.
     *
     * @param string $lang  Two-letter language code.
     * @param bool   $types Give each group's type slug instead of its label.
     *
     * @return array<string, string> Lower-case UUID => label or type slug.
     */
    private function active_groups(string $lang, bool $types): array
    {
        $stored_key = 'groups:active' . ($types ? ':types' : '');
        $cache_key = $lang . '|' . $stored_key;

        if (isset($this->maps[$cache_key])) {
            return $this->maps[$cache_key];
        }

        $stored = $this->stored($lang, $stored_key);

        if ($stored !== null) {
            return $this->maps[$cache_key] = $stored;
        }

        $loaded = $this->load(fn (): mixed => ($this->groups_loader)($lang), 'groups');
        $labels = [];
        $group_types = [];

        foreach (is_array($loaded) && is_array($loaded['data'] ?? null) ? $loaded['data'] : [] as $record) {
            $attributes = is_array($record) && is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
            $id = is_array($record) && is_string($record['id'] ?? null) ? strtolower($record['id']) : '';
            $label = self::first_label([
                $attributes['name_' . $lang] ?? null,
                $attributes['name'] ?? null,
                $attributes['name_en'] ?? null,
            ]);

            if (!wp_is_uuid($id) || $label === null) {
                continue;
            }

            $labels[$id] = $label;
            $group_types[$id] = is_string($attributes['type'] ?? null) ? $attributes['type'] : '';
        }

        $this->maps[$lang . '|groups:active'] = $labels;
        $this->maps[$lang . '|groups:active:types'] = $group_types;

        // A failed load gives no response; a tenant with no named active group stores the empty maps.
        if (is_array($loaded) && is_array($loaded['data'] ?? null)) {
            $this->remember($lang, 'groups:active', $labels);
            $this->remember($lang, 'groups:active:types', $group_types);
        }

        return $this->maps[$cache_key];
    }

    /**
     * Labels for one list of `GET resource_types`.
     *
     * @param string $resource_type The list's `resource_type`, e.g. `groups`.
     * @param string $lang          Two-letter language code.
     *
     * @return array<string, string> Slug => label.
     */
    private function resource_type_labels(string $resource_type, string $lang): array
    {
        $stored_key = 'resource_types:' . $resource_type;
        $cache_key = $lang . '|' . $stored_key;

        if (isset($this->maps[$cache_key])) {
            return $this->maps[$cache_key];
        }

        $stored = $this->stored($lang, $stored_key);

        if ($stored !== null) {
            return $this->maps[$cache_key] = $stored;
        }

        if ($this->resource_types === null) {
            $loaded = $this->load($this->resource_types_loader, 'resource types');
            $this->resource_types = [];

            foreach (is_array($loaded) && is_array($loaded['data'] ?? null) ? $loaded['data'] : [] as $record) {
                $attributes = is_array($record) && is_array($record['attributes'] ?? null) ? $record['attributes'] : null;
                $group = $attributes['resource_type'] ?? null;

                if (is_string($group) && $group !== '') {
                    $this->resource_types[$group][] = $attributes;
                }
            }
        }

        $map = [];

        foreach ($this->resource_types[$resource_type] ?? [] as $attributes) {
            $slug = $attributes['slug'] ?? null;

            if (!is_string($slug) || $slug === '') {
                continue;
            }

            $map[$slug] ??= self::first_label([
                $attributes['name_' . $lang] ?? null,
                $attributes['name'] ?? null,
                $attributes['name_en'] ?? null,
            ]) ?? $slug;
        }

        // The helper gives false when the request fails, so nothing loaded isn't kept.
        if ($this->resource_types !== []) {
            $this->remember($lang, $stored_key, $map);
        }

        return $this->maps[$cache_key] = $map;
    }

    /**
     * A label map from the language's transient.
     *
     * The transient is read once per language, on first use.
     *
     * @param string $lang Two-letter language code.
     * @param string $key  "schema_key|field[|sub]", "boolean:…", "org_types", "resource_types:{resource_type}", "tiers:{type}[:active]" or "groups:active[:types]".
     *
     * @return array<string, string>|null Null when not persistent, not stored or malformed.
     */
    private function stored(string $lang, string $key): ?array
    {
        if (!$this->persistent || $this->ttl($lang) <= 0) {
            return null;
        }

        if (!isset($this->stored[$lang])) {
            $value = get_transient(self::transient_name($lang));
            $this->stored[$lang] = is_array($value) ? array_filter($value, 'is_array') : [];
        }

        $map = $this->stored[$lang][$key] ?? null;

        if ($map === null || array_filter($map, 'is_string') !== $map) {
            return null;
        }

        return $map;
    }

    /**
     * Add a label map to the language's transient.
     *
     * Call stored() for the language first, so the maps already in the
     * transient are kept.
     *
     * @param string                $lang Two-letter language code.
     * @param string                $key  "schema_key|field[|sub]", "boolean:…", "org_types", "resource_types:{resource_type}", "tiers:{type}[:active]" or "groups:active[:types]".
     * @param array<string, string> $map  Label map.
     *
     * @return void
     */
    private function remember(string $lang, string $key, array $map): void
    {
        if (!$this->persistent || $this->ttl($lang) <= 0) {
            return;
        }

        $this->stored[$lang][$key] = $map;
        set_transient(self::transient_name($lang), $this->stored[$lang], $this->ttl($lang));
    }

    /**
     * The label transient's lifetime for a language.
     *
     * @param string $lang Two-letter language code.
     *
     * @return int Seconds; 0 or less disables the transient.
     */
    private function ttl(string $lang): int
    {
        if (!isset($this->ttls[$lang])) {
            /**
             * Change how long data-field enum labels, organization type labels,
             * group type labels, membership tier labels and active group names are cached. Facet
             * options and card labels share them.
             *
             * Return 0 to disable the cache (e.g. right after editing a schema).
             *
             * @param int    $ttl  Seconds. Default 3600 (1 hour).
             * @param string $lang Two-letter language code.
             */
            $ttl = apply_filters('wicket_directory/labels_cache_ttl', self::LABELS_CACHE_TTL, $lang);
            $this->ttls[$lang] = is_numeric($ttl) ? (int) $ttl : self::LABELS_CACHE_TTL;
        }

        return $this->ttls[$lang];
    }

    /**
     * The schemas, keyed by schema key. Loaded on first use.
     *
     * @return array<string, array<string, mixed>>
     */
    private function schemas(): array
    {
        if ($this->schemas !== null) {
            return $this->schemas;
        }

        $loaded = $this->load($this->schemas_loader, 'JSON schemas');
        $this->schemas = [];

        foreach (is_array($loaded['data'] ?? null) ? $loaded['data'] : [] as $schema) {
            $key = is_array($schema) ? ($schema['attributes']['key'] ?? null) : null;

            if (is_string($key) && $key !== '') {
                $this->schemas[$key] ??= $schema;
            }
        }

        return $this->schemas;
    }

    /**
     * Run a loader. Failures are logged and give null.
     *
     * The base helpers call the API client without checking it, so a missing
     * client is an Error, not an exception; catch both.
     *
     * @param Closure(): mixed $loader Loader.
     * @param string           $what   What it loads, for the log.
     *
     * @return mixed
     */
    private function load(Closure $loader, string $what): mixed
    {
        try {
            return $loader();
        } catch (Throwable $e) {
            Wicket()->log()->error(sprintf('Could not load %s for directory labels: %s', $what, $e->getMessage()), [
                'source' => DirectoryRepository::LOG_SOURCE,
            ]);

            return null;
        }
    }

    /**
     * The first non-empty string.
     *
     * @param list<mixed> $candidates Candidate labels, in order of preference.
     *
     * @return string|null
     */
    private static function first_label(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
