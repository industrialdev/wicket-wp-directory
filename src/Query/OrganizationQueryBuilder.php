<?php

declare(strict_types=1);

namespace Wicket\Directory\Query;

use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;

/**
 * Builds `organizations/query` for organization directories.
 *
 * The keys are the verified ones in api-queries.md, "Organizations".
 */
final class OrganizationQueryBuilder extends QueryBuilder
{
    /**
     * Shortest keyword matched against descriptions and org-type labels.
     */
    public const MIN_TEXT_LENGTH = 3;

    /**
     * @param list<string> $type_slugs Org types whose labels match the keyword (matching_types()).
     */
    public function __construct(private readonly array $type_slugs = []) {}

    /**
     * @return DirectoryType
     */
    protected function type(): DirectoryType
    {
        return DirectoryType::Organization;
    }

    /**
     * @return string
     */
    protected function endpoint(): string
    {
        return 'organizations/query';
    }

    /**
     * @return string
     */
    protected function membership_entity(): string
    {
        return 'organization';
    }

    /**
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     * @param string          $lang   Two-letter language code.
     *
     * @return array<string, mixed>|null
     */
    protected function filter(DirectoryConfig $config, RequestParams $params, string $lang): ?array
    {
        $eligibility = $config->eligibility;

        $filter = $this->membership_conditions(
            'membership_entries',
            $eligibility['require_active_membership'],
            $eligibility['membership_ids'],
            $config,
            $params,
        );

        if ($filter === null) {
            return null;
        }

        $types = $this->org_types($config, $params);

        if ($types === null) {
            return null;
        }

        if ($types !== []) {
            $filter['type_in'] = $types;
        }

        // Keyword and location are separate groups, ANDed with each other.
        $groups = array_values(array_filter([
            $this->keyword_group($params->keyword, $config, $lang),
            $this->location_group($params->location, $config->card['address']),
        ]));

        if ($groups !== []) {
            $filter['g'] = $groups;
        }

        $search = $this->search_query($config, $params);

        if ($search === null) {
            return null;
        }

        if ($search !== []) {
            $filter['search_query'] = $search;
        }

        return $filter;
    }

    /**
     * @param string $token One of DirectoryType::Organization->sort_options().
     * @param string $lang  Two-letter language code.
     *
     * @return string
     */
    protected function sort_key(string $token, string $lang): string
    {
        // Bare `legal_name` is ignored as a sort key; only the language column sorts.
        return ($token === 'name_desc' ? '-' : '') . 'legal_name_' . $lang;
    }

    /**
     * The keyword OR group, for the filter's `g` list.
     *
     * Matches the name, the exact ID (`_cont` on it is an HTTP 500), the
     * matching org types, an email the card can show (email_group()) and,
     * while the card shows it, the description.
     *
     * @param string          $keyword Keyword search, or ''.
     * @param DirectoryConfig $config  The directory's config.
     * @param string          $lang    Two-letter language code.
     *
     * @return array<string, mixed>|null Null when there is no keyword.
     */
    private function keyword_group(string $keyword, DirectoryConfig $config, string $lang): ?array
    {
        if ($keyword === '') {
            return null;
        }

        $group = [
            'm'                            => 'or',
            'legal_name_' . $lang . '_cont' => $keyword,
            'identifying_number_eq'        => $keyword,
        ];

        // One or two letters are in nearly every description.
        if ($config->card['description'] && mb_strlen($keyword) >= self::MIN_TEXT_LENGTH) {
            $group['description_' . $lang . '_cont'] = $keyword;
        }

        if ($this->type_slugs !== []) {
            $group['type_in'] = $this->type_slugs;
        }

        $emails = self::email_group($keyword, $config->card['email']);

        if ($emails !== null) {
            $group['g'] = [$emails];
        }

        return $group;
    }

    /**
     * The org-type slugs with a word in their label that starts with the keyword.
     *
     * The MDP matches types by slug only, so the labels are matched here. Not
     * inside words: "any" isn't a search for every Company.
     *
     * @param string                $keyword Keyword search, or ''.
     * @param array<string, string> $labels  Org-type slug => label (EnumLabels::org_types()).
     *
     * @return list<string>
     */
    public static function matching_types(string $keyword, array $labels): array
    {
        if (mb_strlen($keyword) < self::MIN_TEXT_LENGTH) {
            return [];
        }

        $slugs = [];

        foreach ($labels as $slug => $label) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($keyword, '/') . '/iu', $label) === 1) {
                $slugs[] = (string) $slug;
            }
        }

        return $slugs;
    }

    /**
     * The org-type slugs for one `type_in`: the eligible types, narrowed by the visitor's selection.
     *
     * One hash can't hold two `type_in` keys, so eligibility and the facet are
     * intersected here.
     *
     * @param DirectoryConfig $config The directory's config.
     * @param RequestParams   $params The visitor's choices.
     *
     * @return list<string>|null Empty for no condition; null when the selection has no eligible type.
     */
    private function org_types(DirectoryConfig $config, RequestParams $params): ?array
    {
        $eligible = $config->eligibility['org_types'];
        $selected = [];

        foreach ($config->facets as $facet) {
            if ($facet['source'] === DirectoryConfig::FACET_ORG_TYPE) {
                $selected = $params->facet_values($facet);
                break;
            }
        }

        if ($selected === []) {
            return $eligible;
        }

        if ($eligible === []) {
            return $selected;
        }

        // An empty type_in is blank to Ransack, which drops it and lists every eligible type.
        $types = array_values(array_intersect($eligible, $selected));

        return $types === [] ? null : $types;
    }
}
