<?php

declare(strict_types=1);

namespace Wicket\Directory\Query;

use InvalidArgumentException;
use LogicException;
use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;

/**
 * Builds the Ransack payload for one directory type's `{people|organizations|groups}/query`.
 *
 * Holds what both builders share: the location group, data-field conditions,
 * sort whitelisting, paging, includes and the query_args filters.
 *
 * The MDP silently ignores unknown predicates and sort keys, so a typo
 * returns unfiltered results (for eligibility: the whole tenant). Emit only
 * the keys verified in docs/engineering/api-queries.md.
 *
 * @phpstan-import-type Facet from DirectoryConfig
 * @phpstan-import-type ContactRule from DirectoryConfig
 */
abstract class QueryBuilder
{
    /**
     * Contact records every person and organization card may need.
     */
    public const INCLUDE = 'emails,phones,addresses,web_addresses';

    /**
     * Smallest page size. The MDP errors on 0.
     */
    public const MIN_PER_PAGE = 1;

    /**
     * Largest page size, matching the block's resultsPerPage clamp.
     */
    public const MAX_PER_PAGE = 50;

    /**
     * Language used when the current one isn't a two-letter code.
     */
    public const DEFAULT_LANGUAGE = 'en';

    /**
     * Both membership statuses picked: any membership.
     */
    private const ANY_MEMBERSHIP = 'any';

    /**
     * Records to leave out for "Not active"; null until excluding() sets them.
     *
     * @var list<string>|null
     */
    private ?array $excluded = null;

    /**
     * Facets code adds (F.6), whose query callbacks run before the query_args filters.
     */
    private ?CustomFacets $custom = null;

    /**
     * Build the query for a directory request.
     *
     * @param DirectoryConfig $config   The directory's config. Must be of this builder's type (group,
     *                                  for a member list).
     * @param RequestParams   $params   The visitor's sanitized choices.
     * @param int             $per_page Page size; clamped to MIN_PER_PAGE–MAX_PER_PAGE.
     * @param string          $slug     The directory post's slug, for the query_args_{slug} filter.
     * @param string|null     $lang     Two-letter language code. Defaults to wicket_get_current_language().
     *
     * @throws InvalidArgumentException When the config is of another directory type.
     *
     * @return DirectoryQuery
     */
    public function build(
        DirectoryConfig $config,
        RequestParams $params,
        int $per_page,
        string $slug = '',
        ?string $lang = null,
    ): DirectoryQuery {
        if ($config->type !== $this->type()) {
            throw new InvalidArgumentException(sprintf(
                '%s needs a %s directory, got %s.',
                static::class,
                $this->type()->value,
                $config->type->value
            ));
        }

        $lang = self::language($lang ?? wicket_get_current_language());
        $filter = $this->filter($config, $params, $lang);

        $args = [
            'filter'  => $filter ?? [],
            'page'    => [
                'size'   => max(self::MIN_PER_PAGE, min(self::MAX_PER_PAGE, $per_page)),
                'number' => max(1, $params->page),
            ],
            'sort'    => $this->sort_key($this->listed_type()->sanitize_sort($params->sort), $lang),
            'include' => $this->includes(),
        ];

        if ($filter === null) {
            return new DirectoryQuery($this->endpoint(), $args, true);
        }

        if ($this->custom !== null) {
            $args = $this->custom->apply($args, $config, $params);
        }

        return new DirectoryQuery($this->endpoint(), $this->apply_filters($args, $config, $params, $slug));
    }

    /**
     * Run the query callbacks of these custom facets (F.6) in build().
     *
     * They run after the builder's own filter, before the query_args
     * filters, and only for the facets the visitor picked. Not for a query
     * that matches nothing.
     *
     * @param CustomFacets $custom The list's custom facets.
     *
     * @return static
     */
    public function with_custom(CustomFacets $custom): static
    {
        $this->custom = $custom;

        return $this;
    }

    /**
     * The directory type this builder handles.
     *
     * @return DirectoryType
     */
    abstract protected function type(): DirectoryType;

    /**
     * What the query lists, which decides the valid sort tokens.
     *
     * The directory's own type, except for a group's member list (people).
     *
     * @return DirectoryType
     */
    protected function listed_type(): DirectoryType
    {
        return $this->type();
    }

    /**
     * The query endpoint, e.g. `organizations/query`.
     *
     * @return string
     */
    abstract protected function endpoint(): string;

    /**
     * The related records to include, for the query string.
     *
     * @return string Comma-separated relationships; '' for none (DirectoryQuery::path() then
     *                leaves `include` out).
     */
    protected function includes(): string
    {
        return self::INCLUDE;
    }

    /**
     * The Ransack filter: eligibility, keyword, location and facets.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     * @param string          $lang   Two-letter language code.
     *
     * @return array<string, mixed>|null Null when the conditions can't match any record.
     */
    abstract protected function filter(DirectoryConfig $config, RequestParams $params, string $lang): ?array;

    /**
     * The MDP sort key for a valid sort token.
     *
     * @param string $token One of DirectoryType::sort_options().
     * @param string $lang  Two-letter language code.
     *
     * @return string E.g. `legal_name_en`, or `-legal_name_en` for descending.
     */
    abstract protected function sort_key(string $token, string $lang): string;

    /**
     * The location OR group, for the filter's `g` list.
     *
     * Matches the city, the stored province or state, and the name of a
     * Canadian province or US state, stored as a code (StateNames). Only on
     * an address the card's rule can show (contact_conditions()), so a
     * visitor isn't given a match on an address the card leaves out. A card
     * that hides addresses still searches the ones its rule picks: showing
     * the location field is the block's choice.
     *
     * @param string      $location Location search, or ''.
     * @param ContactRule $rule     The card's address rule.
     *
     * @return array<string, mixed>|null Null when there is no location.
     */
    protected function location_group(string $location, array $rule): ?array
    {
        if ($location === '') {
            return null;
        }

        $match = [
            'm'                           => 'or',
            'addresses_city_i_cont'       => $location,
            'addresses_state_name_i_cont' => $location,
        ];
        $codes = StateNames::codes($location);

        if ($codes !== []) {
            $match['addresses_state_name_in'] = $codes;
        }

        $conditions = self::contact_conditions('addresses', $rule);

        return ['m' => 'and', ...$conditions, 'g' => [$match, ...($conditions['g'] ?? [])]];
    }

    /**
     * ContactResolver's rule as conditions on one contact record.
     *
     * Put them in the same `g` group as the condition on the record's value:
     * the MDP joins the association once, so they all test the same record
     * (api-queries.md, "Location").
     *
     * With neither flag set the card shows the first show-in-directory record,
     * else the first primary one. Ransack can't say "else", so either matches:
     * a record with both, on different addresses, also matches on the primary.
     *
     * @param string      $association `addresses` or `emails` (web addresses have no `primary`).
     * @param ContactRule $rule        The contact field's rule. Its `show` isn't read.
     *
     * @return array<string, mixed>
     */
    protected static function contact_conditions(string $association, array $rule): array
    {
        $conditions = [];

        if ($rule['type'] !== DirectoryConfig::CONTACT_ANY) {
            $conditions[$association . '_resource_type_slug_eq'] = $rule['type'];
        }

        if ($rule['only_directory']) {
            $conditions[$association . '_consent_directory_eq'] = true;
        }

        if ($rule['only_primary']) {
            $conditions[$association . '_primary_eq'] = true;
        }

        if (!$rule['only_directory'] && !$rule['only_primary']) {
            $conditions['g'] = [[
                'm'                                   => 'or',
                $association . '_consent_directory_eq' => true,
                $association . '_primary_eq'           => true,
            ]];
        }

        return $conditions;
    }

    /**
     * The email condition for the keyword's OR group.
     *
     * Only when the card shows emails, and only on one its rule can show:
     * otherwise a visitor could work out a hidden address by searching parts
     * of it. Without an `@` the keyword matches the start of the address, so
     * "com" or "mail" doesn't list everyone.
     *
     * @param string      $keyword Keyword search, not ''.
     * @param ContactRule $rule    The card's email rule.
     *
     * @return array<string, mixed>|null Null when emails aren't searched.
     */
    protected static function email_group(string $keyword, array $rule): ?array
    {
        if (!$rule['show']) {
            return null;
        }

        $predicate = str_contains($keyword, '@') ? 'emails_address_cont' : 'emails_address_start';

        return ['m' => 'and', $predicate => $keyword, ...self::contact_conditions('emails', $rule)];
    }

    /**
     * The `search_query` conditions: the opt-in and each data-field facet.
     *
     * Each key is ANDed; an array value means any-of. Facets with nothing
     * selected are left out, never sent as `''` (which the MDP reads as "no
     * condition"). A yes/no facet's `true` / `false` go as strings: the MDP
     * matches them against the stored booleans (F.3).
     *
     * If a facet is on the opt-in field, the opt-in wins: the selection only
     * narrows it, so the record set never grows past eligibility.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return array<string, mixed>|null Empty when there are no conditions; null when they can't match.
     */
    protected function search_query(DirectoryConfig $config, RequestParams $params): ?array
    {
        $search = [];
        $opt_in = $config->eligibility['opt_in'];
        $opt_in_path = null;

        if ($opt_in !== null) {
            $opt_in_path = self::data_field_path($opt_in['schema_key'], $opt_in['field']);
            $search[$opt_in_path] = $opt_in['value'];
        }

        foreach ($this->facets($config) as $facet) {
            if ($facet['source'] !== DirectoryConfig::FACET_DATA_FIELD) {
                continue;
            }

            $values = $params->facet_values($facet);

            if ($values === []) {
                continue;
            }

            // A repeater subfield's path matches when any row holds the value (F.0).
            $sub = $facet['sub'] ?? '';
            $path = self::data_field_path($facet['schema_key'], $facet['field']) . ($sub !== '' ? '.' . $sub : '');

            if ($path === $opt_in_path) {
                if (!in_array(self::scalar_string($opt_in['value']), $values, true)) {
                    return null;
                }

                continue;
            }

            $search[$path] = $values;
        }

        return $search;
    }

    /**
     * The `*_memberships/query` lookup "Not active" needs, if any.
     *
     * "Not active" is the records with a membership (in the picked or
     * eligible tiers) and none active (in them), sent as `uuid_not_in` the
     * records active in them. No Ransack key says this: `status_eq:
     * Inactive` also matches active records with an old row, and
     * `status_not_eq: Active` isn't the complement on organizations and is
     * an HTTP 500 with a tier key (api-queries.md, "Filters (F.0)").
     *
     * The caller runs it (DirectoryRepository::active_members()) and passes
     * the UUIDs to excluding() before build().
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return array{entity: string, filter: array<string, mixed>}|null `entity` is `person` or
     *                                                                   `organization`, for
     *                                                                   `{entity}_memberships/query`.
     *                                                                   Null when nothing is needed:
     *                                                                   no "Not active" pick, or no
     *                                                                   tier left to match.
     */
    public function inactive_lookup(DirectoryConfig $config, RequestParams $params): ?array
    {
        $entity = $this->membership_entity();

        if ($entity === null || $this->membership_status($config, $params) !== DirectoryConfig::MEMBERSHIP_INACTIVE) {
            return null;
        }

        $tiers = $this->tiers($config, $params);

        if ($tiers === null) {
            return null;
        }

        $filter = ['status_eq' => 'Active'];

        if ($tiers !== []) {
            $filter['membership_uuid_in'] = $tiers;
        }

        return ['entity' => $entity, 'filter' => $filter];
    }

    /**
     * A copy that leaves these records out, for "Not active".
     *
     * @param list<string> $uuids The records inactive_lookup() found active.
     *
     * @return static
     */
    public function excluding(array $uuids): static
    {
        $copy = clone $this;
        $copy->excluded = array_values(array_map('strval', $uuids));

        return $copy;
    }

    /**
     * The entity of this builder's membership rows.
     *
     * @return string|null `person` or `organization`; null when what it lists has no membership.
     */
    protected function membership_entity(): ?string
    {
        return null;
    }

    /**
     * Whether this builder lists a group directory's member list.
     *
     * @return bool
     */
    protected function is_member_list(): bool
    {
        return $this->type() === DirectoryType::Group && $this->listed_type() === DirectoryType::Individual;
    }

    /**
     * The membership conditions: status and tiers, narrowed by the tier and
     * membership status facets.
     *
     * Tiers: the tier facet's pick intersected with the eligible tiers into
     * one `{association}_membership_uuid_in`, as org_types() does for types.
     * Status and tier on the same association match the same membership row
     * (api-queries.md, "People" and "Filters (F.0)").
     *
     * Status (membership_status()):
     * - nothing picked: `{association}_status_eq: Active` when the
     *   eligibility asks for it or a tier is picked (a visitor who picks
     *   "Full Member" means a current one);
     * - Active: `{association}_status_eq: Active`;
     * - Not active: `uuid_not_in` the records active in those tiers
     *   (excluding()), and `{association}_id_null: false` when no tier key
     *   already needs a membership, so records that never had one stay out;
     * - both: any membership, so the tiers alone, or `_id_null: false`.
     *
     * With neither facet picked the result is the eligibility's keys alone,
     * in the order the builders always sent them.
     *
     * @param string          $association    `membership_people` or `membership_entries`.
     * @param bool            $require_active Eligibility: active members only.
     * @param list<string>    $eligible       Eligibility: tier UUIDs; empty for any.
     * @param DirectoryConfig $config         The directory's config.
     * @param RequestParams   $params         The visitor's choices.
     *
     * @throws LogicException When "Not active" is picked and excluding() wasn't called.
     *
     * @return array<string, mixed>|null Empty for no condition; null when the selection has no eligible tier.
     */
    protected function membership_conditions(
        string $association,
        bool $require_active,
        array $eligible,
        DirectoryConfig $config,
        RequestParams $params,
    ): ?array {
        $tiers = $this->tiers($config, $params, $eligible);

        if ($tiers === null) {
            return null;
        }

        $status = $this->membership_status($config, $params);
        $tier_picked = $this->tier_pick($config, $params) !== [];
        $conditions = [];

        if ($status === DirectoryConfig::MEMBERSHIP_ACTIVE || ($status === null && ($require_active || $tier_picked))) {
            $conditions[$association . '_status_eq'] = 'Active';
        }

        if ($tiers !== []) {
            $conditions[$association . '_membership_uuid_in'] = $tiers;
        } elseif ($status === DirectoryConfig::MEMBERSHIP_INACTIVE || $status === self::ANY_MEMBERSHIP) {
            // Recognised on both associations (F.0); without it, records that never had a membership match.
            $conditions[$association . '_id_null'] = false;
        }

        if ($status === DirectoryConfig::MEMBERSHIP_INACTIVE) {
            if ($this->excluded === null) {
                throw new LogicException('A "Not active" pick needs the active records (excluding()).');
            }

            // Nobody active: every record with a membership qualifies. An empty list would be dropped anyway.
            if ($this->excluded !== []) {
                $conditions['uuid_not_in'] = $this->excluded;
            }
        }

        return $conditions;
    }

    /**
     * The group membership conditions: the Group, Group role and Group type
     * facets' picks (F.4).
     *
     * All `group_members_*` keys match the same group member row, so the
     * picks combine on one active row: "Chair" + "Board" is an active chair
     * of the Board (api-queries.md, "Groups on people").
     * `group_members_active_eq: true` goes with them, never alone: on its own
     * it matches nearly everyone (F.0).
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return array<string, list<string>|true> Empty when none of the three is picked.
     */
    protected function group_member_conditions(DirectoryConfig $config, RequestParams $params): array
    {
        $keys = [
            DirectoryConfig::FACET_MEMBER_GROUP      => 'group_members_group_uuid_in',
            DirectoryConfig::FACET_GROUP_ROLE        => 'group_members_resource_type_slug_in',
            DirectoryConfig::FACET_MEMBER_GROUP_TYPE => 'group_members_group_resource_type_slug_in',
        ];
        $conditions = [];

        foreach ($keys as $source => $key) {
            $picked = $this->facet_pick($config, $params, $source);

            if ($picked !== []) {
                $conditions[$key] = $picked;
            }
        }

        if ($conditions !== []) {
            $conditions['group_members_active_eq'] = true;
        }

        return $conditions;
    }

    /**
     * The visitor's membership status pick, when the facet applies.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return string|null DirectoryConfig::MEMBERSHIP_ACTIVE or MEMBERSHIP_INACTIVE, ANY_MEMBERSHIP
     *                     for both, or null for neither (or when the facet doesn't apply).
     */
    private function membership_status(DirectoryConfig $config, RequestParams $params): ?string
    {
        if ($this->membership_entity() === null || !$config->offers_membership_status($this->is_member_list())) {
            return null;
        }

        $picked = array_values(array_intersect(
            [DirectoryConfig::MEMBERSHIP_ACTIVE, DirectoryConfig::MEMBERSHIP_INACTIVE],
            $this->facet_pick($config, $params, DirectoryConfig::FACET_MEMBERSHIP_STATUS),
        ));

        return match (count($picked)) {
            0       => null,
            1       => $picked[0],
            default => self::ANY_MEMBERSHIP,
        };
    }

    /**
     * The tiers to match: the eligible ones, narrowed by the tier facet's pick.
     *
     * @param DirectoryConfig   $config   The directory's config.
     * @param RequestParams     $params   The visitor's choices.
     * @param list<string>|null $eligible Eligible tier UUIDs; null for the directory's own (none
     *                                    for a member list).
     *
     * @return list<string>|null Empty for any tier; null when the pick has no eligible tier.
     */
    private function tiers(DirectoryConfig $config, RequestParams $params, ?array $eligible = null): ?array
    {
        $eligible ??= $this->is_member_list() ? [] : $config->eligibility['membership_ids'];
        $selected = $this->tier_pick($config, $params);

        if ($selected === []) {
            return array_values($eligible);
        }

        // An empty `_in` is blank to Ransack, which drops it and lists every eligible tier.
        $tiers = $eligible === [] ? $selected : array_values(array_intersect($eligible, $selected));

        return $tiers === [] ? null : array_values($tiers);
    }

    /**
     * The tier facet's pick.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return list<string>
     */
    private function tier_pick(DirectoryConfig $config, RequestParams $params): array
    {
        return $this->facet_pick($config, $params, DirectoryConfig::FACET_TIER);
    }

    /**
     * The pick of this listing's facet of a source.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     * @param string          $source A non-data-field facet source.
     *
     * @return list<string> Empty when the listing has no such facet or nothing is picked.
     */
    protected function facet_pick(DirectoryConfig $config, RequestParams $params, string $source): array
    {
        foreach ($this->facets($config) as $facet) {
            if ($facet['source'] === $source) {
                return $params->facet_values($facet);
            }
        }

        return [];
    }

    /**
     * The facets of what this builder lists.
     *
     * @param DirectoryConfig $config The directory's config.
     *
     * @return list<Facet> The directory's facets; a member list's are its own.
     */
    protected function facets(DirectoryConfig $config): array
    {
        return $config->facets;
    }

    /**
     * The `search_query` key for a data field.
     *
     * @param string $schema_key Schema key.
     * @param string $field      Field name within the schema's value.
     *
     * @return string E.g. `data_fields.orgmemberdir.value.optin`.
     */
    protected static function data_field_path(string $schema_key, string $field): string
    {
        return 'data_fields.' . $schema_key . '.value.' . $field;
    }

    /**
     * Run the query_args filters.
     *
     * A filter that returns something other than an array is ignored.
     *
     * @param array<string, mixed> $args   Query args.
     * @param DirectoryConfig      $config The directory's config.
     * @param RequestParams        $params The visitor's choices.
     * @param string               $slug   The directory post's slug.
     *
     * @return array<string, mixed>
     */
    private function apply_filters(array $args, DirectoryConfig $config, RequestParams $params, string $slug): array
    {
        // Literal hook names, so `grep` and Atlas (ATLAS003) find both hooks.

        /**
         * Modify a directory's MDP query before it runs.
         *
         * @param array           $args   `filter` (JSON body), `sort`, `page` and `include` (query string).
         * @param DirectoryConfig $config The directory's config.
         * @param RequestParams   $params The visitor's sanitized choices.
         */
        $filtered = apply_filters('wicket_directory/query_args', $args, $config, $params);

        if (is_array($filtered)) {
            $args = $filtered;
        }

        if ($slug === '') {
            return $args;
        }

        /**
         * Modify one directory's MDP query; runs after wicket_directory/query_args.
         *
         * `{slug}` is the directory post's slug. Same arguments.
         */
        $filtered = apply_filters("wicket_directory/query_args_{$slug}", $args, $config, $params);

        return is_array($filtered) ? $filtered : $args;
    }

    /**
     * A two-letter language code; it becomes part of MDP keys like `legal_name_en`.
     *
     * EntryMapper uses it too, so attribute names match the query's.
     *
     * @param mixed $lang Raw code.
     *
     * @return string DEFAULT_LANGUAGE when the code isn't two letters.
     */
    public static function language(mixed $lang): string
    {
        $lang = is_string($lang) ? strtolower($lang) : '';

        return preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : self::DEFAULT_LANGUAGE;
    }

    /**
     * A config value as it appears in a GET param.
     *
     * @param string|bool $value Value.
     *
     * @return string
     */
    private static function scalar_string(string|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $value;
    }
}
