<?php

declare(strict_types=1);

namespace Wicket\Directory\Query;

use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;

/**
 * Builds `people/query` for individual directories.
 *
 * The keys are the verified ones in api-queries.md, "People" and "Groups on
 * people" (the group filters, F.4).
 *
 * @phpstan-import-type ContactRule from DirectoryConfig
 */
final class PersonQueryBuilder extends QueryBuilder
{
    /**
     * @return DirectoryType
     */
    protected function type(): DirectoryType
    {
        return DirectoryType::Individual;
    }

    /**
     * @return string
     */
    protected function endpoint(): string
    {
        return 'people/query';
    }

    /**
     * @return string
     */
    protected function membership_entity(): string
    {
        return 'person';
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

        // Status and tier on the same association match the same membership row.
        $filter = $this->membership_conditions(
            'membership_people',
            $eligibility['require_active_membership'],
            $eligibility['membership_ids'],
            $config,
            $params,
        );

        if ($filter === null) {
            return null;
        }

        // The Group, Group role and Group type filters (F.4): one active group member row.
        $filter += $this->group_member_conditions($config, $params);

        // Keyword and location are separate OR groups, ANDed with each other.
        $groups = array_values(array_filter([
            self::keyword_group($params->keyword, $config->card['email']),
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
     * @param string $token One of DirectoryType::Individual->sort_options().
     * @param string $lang  Two-letter language code (unused: person names aren't translated).
     *
     * @return string
     */
    protected function sort_key(string $token, string $lang): string
    {
        return self::person_sort_key($token);
    }

    /**
     * The `people/query` sort key for an individual sort token.
     *
     * Shared with RosterQueryBuilder: a member list sorts on person keys
     * only (sorting on the group member join is an HTTP 500).
     *
     * @param string $token One of DirectoryType::Individual->sort_options().
     *
     * @return string
     */
    public static function person_sort_key(string $token): string
    {
        return match ($token) {
            'first_name_desc' => '-given_name',
            'last_name_asc'   => 'family_name',
            'last_name_desc'  => '-family_name',
            default           => 'given_name',
        };
    }

    /**
     * The keyword OR group, for the filter's `g` list.
     *
     * `identifying_number_eq` lets a visitor find a member by member ID; it's
     * the reason this is a `g` group rather than a Ransack attribute combinator.
     * An email the card can show matches too (email_group()).
     * RosterQueryBuilder adds the matching group roles to the same group.
     *
     * @param string      $keyword Keyword search, or ''.
     * @param ContactRule $email   The card's email rule.
     *
     * @return array<string, mixed>|null Null when there is no keyword.
     */
    public static function keyword_group(string $keyword, array $email): ?array
    {
        if ($keyword === '') {
            return null;
        }

        $group = [
            'm'                     => 'or',
            'given_name_cont'       => $keyword,
            'family_name_cont'      => $keyword,
            'full_name_cont'        => $keyword,
            'identifying_number_eq' => $keyword,
        ];
        $emails = self::email_group($keyword, $email);

        if ($emails !== null) {
            $group['g'] = [$emails];
        }

        return $group;
    }
}
