<?php

declare(strict_types=1);

namespace Wicket\Directory\Data;

use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;
use Wicket\Directory\Query\QueryBuilder;
use Wicket\Directory\Query\RequestParams;

/**
 * The choices each of a directory's facets offers.
 *
 * Choices come from the MDP's enums, never from the current results:
 * - a data-field facet offers the field's schema enum, labelled through
 *   EnumLabels (`ui:i18n` in the visitor's language first), wherever the
 *   schema defines it: the top level, a conditional branch or a repeater's
 *   items (`sub`). A yes/no field offers Yes and No (`true`, `false`);
 * - the org-type facet offers the organization resource types, narrowed to
 *   `eligibility.org_types` when that is set;
 * - the group-type facet offers the group resource types, narrowed to
 *   `eligibility.group_types` when that is set;
 * - the tier facet offers the membership tiers of the listed type (a member
 *   list's are individual tiers): the active ones, or, when the directory is
 *   limited to tiers (`eligibility.membership_ids`), those tiers, active or
 *   not;
 * - the membership status facet offers Active and Not active, unless the
 *   directory is limited to active members (a member list always offers
 *   them). Yes, No and these two labels are this class's own visitor strings;
 * - the group facets (F.4, an individual directory's own list only) offer
 *   the active groups (Group), the group member roles (Group role) or the
 *   group types (Group type), each narrowed to its `settings.types` when
 *   set: the groups of those types, or those roles or types;
 * - the group status facet (a group list) and the member status facet (a
 *   member list) offer Active and Inactive, only while their directory
 *   setting is All (F.5);
 * - the member role facet (a member list) offers the group member roles.
 *
 * Labels come from EnumLabels, so the facets and the cards share its
 * per-language transient.
 *
 * @phpstan-import-type Facet from DirectoryConfig
 *
 * @phpstan-type FacetOption array{value: string, label: string}
 */
final class FacetOptions
{
    /**
     * Label lookup.
     */
    private EnumLabels $labels;

    /**
     * @param EnumLabels|null $labels Label lookup. Defaults to the per-request shared one.
     */
    public function __construct(?EnumLabels $labels = null)
    {
        $this->labels = $labels ?? EnumLabels::shared();
    }

    /**
     * The choices for every facet a directory offers.
     *
     * A facet with no choices (not an enum, or its schema failed to load) maps
     * to `[]`; the filters template hides it.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param string|null     $lang   Two-letter language code. Defaults to wicket_get_current_language().
     *
     * @return array<string, list<FacetOption>> Facet key (RequestParams::facet_key()) => choices,
     *                                          in config order, each facet's in enum order.
     */
    public function for_config(DirectoryConfig $config, ?string $lang = null): array
    {
        return $this->for_list($config->facets, $config, $lang, $config->type);
    }

    /**
     * The choices for every facet of a group directory's member lists.
     *
     * They filter people (DirectoryConfig::$member_facets).
     *
     * @param DirectoryConfig $config The group directory's config.
     * @param string|null     $lang   Two-letter language code. Defaults to wicket_get_current_language().
     *
     * @return array<string, list<FacetOption>> Facet key => choices, as for_config() gives them.
     */
    public function for_members(DirectoryConfig $config, ?string $lang = null): array
    {
        return $this->for_list($config->member_facets, $config, $lang, DirectoryType::Individual);
    }

    /**
     * The choices for a list of facets.
     *
     * @param list<Facet>     $facets Facets, in display order.
     * @param DirectoryConfig $config The directory's config.
     * @param string|null     $lang   Two-letter language code.
     * @param DirectoryType   $listed What the facets filter.
     *
     * @return array<string, list<FacetOption>>
     */
    private function for_list(array $facets, DirectoryConfig $config, ?string $lang, DirectoryType $listed): array
    {
        $lang = QueryBuilder::language($lang ?? wicket_get_current_language());
        $options = [];

        foreach ($facets as $facet) {
            $options[RequestParams::facet_key($facet)] = $this->for_facet($facet, $config, $lang, $listed);
        }

        return $options;
    }

    /**
     * The choices for one facet.
     *
     * @param Facet              $facet  A facet from DirectoryConfig::$facets or ::$member_facets.
     * @param DirectoryConfig    $config The directory's config (type and eligible org or group types, tiers).
     * @param string|null        $lang   Two-letter language code. Defaults to wicket_get_current_language().
     * @param DirectoryType|null $listed What the facet filters: the directory's type (the default),
     *                                   or `Individual` for a group's member list.
     *
     * @return list<FacetOption>
     */
    public function for_facet(array $facet, DirectoryConfig $config, ?string $lang = null, ?DirectoryType $listed = null): array
    {
        $lang = QueryBuilder::language($lang ?? wicket_get_current_language());
        $listed ??= $config->type;

        if ($facet['source'] === DirectoryConfig::FACET_ORG_TYPE) {
            $labels = $config->type === DirectoryType::Organization ? $this->labels->org_types($lang) : [];
            $eligible = $config->eligibility['org_types'];

            // Offer only org types the directory can list; the query builder intersects the same way.
            if ($eligible !== []) {
                $labels = array_intersect_key($labels, array_flip($eligible));
            }
        } elseif ($facet['source'] === DirectoryConfig::FACET_GROUP_TYPE) {
            $labels = $config->type === DirectoryType::Group ? $this->labels->group_types($lang) : [];
            $eligible = $config->eligibility['group_types'];

            if ($eligible !== []) {
                $labels = array_intersect_key($labels, array_flip($eligible));
            }
        } elseif ($facet['source'] === DirectoryConfig::FACET_TIER) {
            $labels = $listed === DirectoryType::Group ? [] : $this->tiers($config, $listed, $lang);
        } elseif (in_array($facet['source'], DirectoryConfig::GROUP_FACETS, true)) {
            $labels = $config->type === DirectoryType::Individual && $listed === DirectoryType::Individual
                ? $this->group_facet($facet, $lang)
                : [];
        } elseif ($facet['source'] === DirectoryConfig::FACET_GROUP_STATUS) {
            $labels = $listed === DirectoryType::Group && $config->offers_group_status() ? self::statuses() : [];
        } elseif ($facet['source'] === DirectoryConfig::FACET_MEMBER_STATUS) {
            $labels = $listed !== $config->type && $config->offers_member_status() ? self::statuses() : [];
        } elseif ($facet['source'] === DirectoryConfig::FACET_MEMBER_ROLE) {
            $labels = $listed !== $config->type && $config->type === DirectoryType::Group ? $this->labels->group_member_roles($lang) : [];
        } elseif ($facet['source'] === DirectoryConfig::FACET_MEMBERSHIP_STATUS) {
            $labels = $listed !== DirectoryType::Group && $config->offers_membership_status($listed !== $config->type)
                ? [
                    DirectoryConfig::MEMBERSHIP_ACTIVE   => _x('Active', 'status', 'wicket-directory'),
                    DirectoryConfig::MEMBERSHIP_INACTIVE => _x('Not active', 'status', 'wicket-directory'),
                ]
                : [];
        } else {
            $sub = $facet['sub'] ?? '';
            $labels = $this->labels->is_boolean($facet['schema_key'], $facet['field'], $lang, $sub)
                ? [
                    // The MDP matches these strings against the stored booleans (F.3).
                    'true'  => _x('Yes', 'value', 'wicket-directory'),
                    'false' => _x('No', 'value', 'wicket-directory'),
                ]
                : $this->labels->data_field($facet['schema_key'], $facet['field'], $lang, $sub);
        }

        $options = [];

        foreach ($labels as $value => $label) {
            // Numeric enum keys come back as int array keys; values are always strings.
            $options[] = ['value' => (string) $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * The group and member status choices (F.5).
     *
     * @return array<string, string>
     */
    private static function statuses(): array
    {
        return [
            DirectoryConfig::STATUS_ACTIVE   => _x('Active', 'status', 'wicket-directory'),
            DirectoryConfig::STATUS_INACTIVE => _x('Inactive', 'status', 'wicket-directory'),
        ];
    }

    /**
     * A group facet's choices (F.4).
     *
     * @param Facet  $facet A group facet.
     * @param string $lang  Two-letter language code.
     *
     * @return array<string, string> Value => label: group UUIDs by name, or role or group type
     *                               slugs in API order.
     */
    private function group_facet(array $facet, string $lang): array
    {
        $types = $facet['settings']['types'] ?? [];

        if ($facet['source'] === DirectoryConfig::FACET_MEMBER_GROUP) {
            return $this->labels->groups($lang, $types);
        }

        $labels = $facet['source'] === DirectoryConfig::FACET_GROUP_ROLE
            ? $this->labels->group_member_roles($lang)
            : $this->labels->group_types($lang);

        return $types === [] ? $labels : array_intersect_key($labels, array_flip($types));
    }

    /**
     * The tier facet's choices.
     *
     * Only the tiers the listing can hold: the directory's tiers when it is
     * limited to some (inactive ones included, since the admin chose them),
     * else every active tier. The query builders intersect the same way. A
     * member list has no tier eligibility of its own.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param DirectoryType   $listed `Individual` or `Organization`.
     * @param string          $lang   Two-letter language code.
     *
     * @return array<string, string> UUID => label, sorted by label.
     */
    private function tiers(DirectoryConfig $config, DirectoryType $listed, string $lang): array
    {
        $eligible = $listed === $config->type ? $config->eligibility['membership_ids'] : [];

        if ($eligible === []) {
            return $this->labels->tiers($listed, $lang, true);
        }

        return array_intersect_key($this->labels->tiers($listed, $lang), array_flip($eligible));
    }

    /**
     * The allowed values per facet, as RequestParams::from_request() takes them.
     *
     * @param array<string, list<FacetOption>> $options for_config()'s result.
     *
     * @return array<string, list<string>> Facet key => allowed values.
     */
    public static function values(array $options): array
    {
        return array_map(
            static fn (array $choices): array => array_column($choices, 'value'),
            $options,
        );
    }
}
