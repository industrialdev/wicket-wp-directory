<?php

declare(strict_types=1);

namespace Wicket\Directory\Api;

use Closure;
use RuntimeException;
use Throwable;
use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;
use Wicket\Directory\Query\CustomFacets;
use Wicket\Directory\Query\DirectoryQuery;
use Wicket\Directory\Query\GroupQueryBuilder;
use Wicket\Directory\Query\OrganizationQueryBuilder;
use Wicket\Directory\Query\PersonQueryBuilder;
use Wicket\Directory\Query\QueryBuilder;
use Wicket\Directory\Query\RequestParams;
use Wicket\Directory\Query\RosterQueryBuilder;
use WP_Post;

/**
 * Runs a directory's MDP query and returns one page of results.
 *
 * - Picks the query builder from the directory type and sends the query through the
 *   default client factory, which wraps wicket_api_client() in ClientLimits:
 *   every request carries a connect/total timeout, and transport failures arrive as
 *   ApiUnavailableException. (The MDP SDK itself builds its HTTP client without a
 *   timeout, so without the wrapper a single dead connect can hang a render for
 *   minutes — and a page save renders the page twice.)
 * - Caches each page (with its tier labels, Organization Contacts, employers or group member
 *   counts) in a transient. The TTL defaults
 *   to CACHE_TTL and can be changed with the wicket_directory/cache_ttl filter.
 *   The same transient also holds the page as last good material: its `fresh_until`
 *   timestamp marks the fresh window (the TTL); after that the entry survives for
 *   LAST_GOOD_TTL and is served, possibly stale, while the API is unreachable.
 * - Never throws and never prints: an API failure is logged and returned as an
 *   empty page flagged `unavailable`. Failures aren't cached.
 * - A transport failure (ApiUnavailableException) also closes a short-lived circuit
 *   breaker (BREAKER_KEY, wicket_directory/breaker_ttl filter, default BREAKER_TTL):
 *   while it is open, renders skip the API entirely and serve the last good page,
 *   so a save that renders the page twice, and the autosave after it, don't each
 *   pay the timeout again.
 *
 * @phpstan-import-type Tier from ResultPage
 * @phpstan-import-type Membership from ResultPage
 * @phpstan-import-type EmployerSettings from DirectoryConfig
 */
final class DirectoryRepository
{
    /**
     * Default cache lifetime in seconds (10 minutes).
     */
    public const CACHE_TTL = 600;

    /**
     * Transient name prefix. A directory's entries add its ID and an md5 hash
     * (see transient_prefix()), so names stay well under the 172-character limit.
     */
    public const TRANSIENT_PREFIX = 'wicket_directory_';

    /**
     * Bump when the cached ResultPage shape changes, so old entries are skipped.
     */
    public const CACHE_FORMAT = 1;

    /**
     * Log source: entries go to the wicket-directory-*.log files.
     */
    public const LOG_SOURCE = 'wicket-directory';

    /**
     * Transient holding the circuit breaker's expiry timestamp. It is global:
     * a transport failure means the MDP is down for every directory.
     */
    public const BREAKER_KEY = 'wicket_directory_api_down';

    /**
     * Default breaker lifetime in seconds (1 minute), changed with the
     * wicket_directory/breaker_ttl filter.
     */
    public const BREAKER_TTL = 60;

    /**
     * Seconds past `fresh_until` that a cached page stays as last good material.
     */
    public const LAST_GOOD_TTL = 86400;

    /**
     * Page size of the tier lookup. The MDP caps page[size] at 2000, and people
     * often hold several active memberships, so ask for the maximum.
     */
    public const TIER_PAGE_SIZE = 2000;

    /**
     * Page size of the group member count batch: the MDP's cap. A page of
     * groups with more active member rows than this falls back to the groups'
     * own `active_member_count`.
     */
    public const MEMBER_COUNT_PAGE_SIZE = 2000;

    /**
     * Page size of the active-people lookup for an Inactive member list:
     * the MDP's cap. A group with more active member rows than this can't
     * list its inactive members; the list shows as unavailable.
     */
    public const ACTIVE_PEOPLE_PAGE_SIZE = 2000;

    /**
     * Page size of a member list page's `group_members` batch: the MDP's cap.
     * A page of people holds far fewer rows; if it ever doesn't fit, the
     * oldest rows are the ones left out.
     */
    public const GROUP_MEMBERS_PAGE_SIZE = 2000;

    /**
     * Page size of the active-memberships lookup for a "Not active" pick:
     * the MDP's cap.
     */
    public const ACTIVE_MEMBERS_PAGE_SIZE = 2000;

    /**
     * Most pages of the active-memberships lookup. Past this many active
     * membership rows (10,000) "Not active" can't be listed, and the page
     * shows as unavailable. `uuid_not_in` was verified with 10,000 UUIDs
     * (api-queries.md, "Filters (F.0)").
     */
    public const ACTIVE_MEMBERS_MAX_PAGES = 5;

    /**
     * Returns the API client.
     *
     * @var Closure(): mixed
     */
    private Closure $client_factory;

    /**
     * Whether pages are read from and written to the transient cache.
     */
    private bool $cache = true;

    /**
     * @param (callable(): mixed)|null $client_factory Returns the API client. Defaults to
     *                                                 wicket_api_client(). Tests pass a fake.
     */
    public function __construct(?callable $client_factory = null)
    {
        $this->client_factory = $client_factory !== null
            ? Closure::fromCallable($client_factory)
            : static fn (): mixed => ClientLimits::wrap(wicket_api_client());
    }

    /**
     * A copy that never reads or writes the transient cache.
     *
     * The admin card preview (DirectoryRenderer::render_preview()) uses it:
     * its config isn't saved, so every change would leave a transient behind
     * that only the next save purges, and a cached page could hide the change.
     *
     * @return self
     */
    public function uncached(): self
    {
        $copy = clone $this;
        $copy->cache = false;

        return $copy;
    }

    /**
     * Fetch one page of a directory.
     *
     * A query that can't match anything (DirectoryQuery::$matches_nothing)
     * returns an empty page without calling the API. A page number past the
     * last page returns the last page. A membership status "Not active" pick
     * first lists the records active in the tiers (active_members(), cached);
     * when that fails, the page is unavailable.
     *
     * The card can add batch requests per page, never per row: the tiers;
     * a group's member counts; an organization's Organization Contacts
     * (OrganizationContacts: the owners come with the tier request's
     * `include=owner`, then up to one `connections/query` and one
     * `people/query`); a person's Employer (PersonEmployers: one
     * `connections/query`). A batch that fails is logged, the page shows
     * without it and isn't cached.
     *
     * @param WP_Post           $directory The directory post. Its ID, slug and modified date feed the
     *                                     cache key; its slug feeds the query_args_{slug} filter.
     * @param DirectoryConfig   $config    The directory's config.
     * @param RequestParams     $params    The visitor's sanitized choices.
     * @param int               $per_page  Page size; the builders clamp it to 1–50.
     * @param string|null       $lang      Two-letter language code. Defaults to wicket_get_current_language().
     * @param CustomFacets|null $custom    The list's custom facets (F.6); their query callbacks run
     *                                     before the query_args filters.
     * @param array<string, string> $type_labels Org-type slug => label in the current language, for
     *                                     an organization keyword (EnumLabels::org_types()).
     *
     * @return ResultPage
     */
    public function fetch(
        WP_Post $directory,
        DirectoryConfig $config,
        RequestParams $params,
        int $per_page,
        ?string $lang = null,
        ?CustomFacets $custom = null,
        array $type_labels = [],
    ): ResultPage {
        try {
            $lang ??= (string) wicket_get_current_language();
            $builder = $this->without_active_members($directory, $config, $params, $this->builder($config->type, OrganizationQueryBuilder::matching_types($params->keyword, $type_labels)));

            if ($custom !== null) {
                $builder->with_custom($custom);
            }

            $query = $builder->build($config, $params, $per_page, $directory->post_name, $lang);
        } catch (Throwable $e) {
            $this->trip_on_transport($e);
            $this->log_error($directory, 'Could not build the directory query: ' . $e->getMessage());

            return ResultPage::empty($per_page, true);
        }

        return $this->load($directory, $config, $query, $per_page, $lang, function (object $client, ResultPage $page) use ($directory, $config, $lang): array {
            $cacheable = true;
            $contact = $config->org_contact();
            $wants_tiers = ($config->card['membership_tier'] ?? false) === true;
            $wants_owners = $contact !== null && $contact['source'] === DirectoryConfig::ORG_CONTACT_OWNER;
            $memberships = null;

            if ($wants_tiers || $wants_owners) {
                try {
                    $entity = $config->type === DirectoryType::Individual ? 'person' : 'organization';
                    // One request serves the tier line and the membership owners.
                    $memberships = $this->memberships($client, $entity, $page->items, $wants_owners ? 'membership,owner' : 'membership');

                    if ($wants_tiers) {
                        $page = $page->with_tiers(self::tiers($memberships, $entity, $config->eligibility['membership_ids'], $page->items, $lang));
                    }
                } catch (Throwable $e) {
                    $this->trip_on_transport($e);
                    // Show the results without tiers or owners, but don't cache them, so the next visit retries.
                    $this->log_error($directory, 'Directory membership lookup (tiers, owners) failed: ' . $e->getMessage());
                    $cacheable = false;
                }
            }

            if ($contact !== null && (!$wants_owners || $memberships !== null)) {
                try {
                    $loaded = (new OrganizationContacts($client))->load(self::ids($page->items), $contact, $memberships, $config->eligibility['membership_ids']);
                    $page = $page->with_org_contacts($loaded['contacts'], $loaded['people'], $loaded['included']);
                } catch (Throwable $e) {
                    $this->trip_on_transport($e);
                    // The cards show without the section; don't cache, so the next visit retries.
                    $this->log_error($directory, 'Directory organization contact lookup failed: ' . $e->getMessage());
                    $cacheable = false;
                }
            }

            $employer = $config->employer();

            if ($employer !== null) {
                [$page, $loaded] = $this->with_employers($directory, $client, $page, $employer, $lang);
                $cacheable = $cacheable && $loaded;
            }

            if ($config->type === DirectoryType::Group && ($config->card['member_count'] ?? false) === true) {
                try {
                    $page = $page->with_member_counts($this->member_counts($client, $page->items));
                } catch (Throwable $e) {
                    $this->trip_on_transport($e);
                    // The cards fall back to active_member_count; don't cache, so the next visit retries.
                    $this->log_error($directory, 'Directory group member count failed: ' . $e->getMessage());
                    $cacheable = false;
                }
            }

            return [$page, $cacheable];
        }, self::should_retain_last_good($params));
    }

    /**
     * Fetch one page of a group's member list (the roster).
     * The group must already have been looked up with group(): this query
     * only joins people to the group's member rows (RosterQueryBuilder).
     * Group Member Status Inactive (the setting, or the member status facet's
     * pick while it is All, F.5) first asks for the group's active people
     * (one `group_members/query`, cached like a page), to leave them out.
     * Pages are cached and fall back to the last page like fetch()'s.
     *
     * The Group Member card can add three batch requests per page, as
     * fetch()'s cards do: the people's tiers (when it shows the tier), their
     * rows in the group (when it shows the role, status or a date) and their
     * employers (when it shows Employer). A batch that fails is logged, the
     * page shows without it and isn't cached.
     *
     * @param WP_Post               $directory   The directory post.
     * @param DirectoryConfig       $config      The group directory's config.
     * @param string                $group       The group's UUID.
     * @param RequestParams         $params      The member list's params (RequestParams::for_roster()).
     * @param int                   $per_page    Page size; clamped to 1–50.
     * @param array<string, string> $role_labels Role slug => label in the current language, for the
     *                                           keyword (EnumLabels::group_member_roles()).
     * @param string|null           $lang        Two-letter language code. Defaults to wicket_get_current_language().
     * @param CustomFacets|null     $custom      The member list's custom facets (F.6); their query
     *                                           callbacks run before the query_args filters.
     *
     * @return ResultPage A page of `people` resources.
     */
    public function fetch_roster(
        WP_Post $directory,
        DirectoryConfig $config,
        string $group,
        RequestParams $params,
        int $per_page,
        array $role_labels = [],
        ?string $lang = null,
        ?CustomFacets $custom = null,
    ): ResultPage {
        try {
            $lang ??= (string) wicket_get_current_language();
            $active_people = null;

            // The setting, or the member status facet's pick while it is All (F.5).
            $member_status = RosterQueryBuilder::member_status($config, $params);

            if ($member_status === DirectoryConfig::MEMBER_STATUS_INACTIVE) {
                $active_people = $this->active_people($directory, $config, $group);
            }

            $builder = new RosterQueryBuilder($group, RosterQueryBuilder::matching_roles($params->keyword, $role_labels), $active_people);
            $builder = $this->without_active_members($directory, $config, $params, $builder);

            if ($custom !== null) {
                $builder->with_custom($custom);
            }

            $query = $builder->build($config, $params, $per_page, $directory->post_name, $lang);
        } catch (Throwable $e) {
            $this->trip_on_transport($e);

            if (!($e instanceof ApiUnavailableException && $this->cache && $this->breaker_open())) {
                $this->log_error($directory, 'Could not build the member list query: ' . $e->getMessage());
            }

            return ResultPage::empty($per_page, true);
        }

        return $this->load($directory, $config, $query, $per_page, $lang, function (object $client, ResultPage $page) use ($directory, $config, $group, $lang, $member_status): array {
            $cacheable = true;

            if (($config->member_card['membership_tier'] ?? false) === true) {
                try {
                    // A group directory has no tier eligibility, so every active tier shows.
                    $memberships = $this->memberships($client, 'person', $page->items, 'membership');
                    $page = $page->with_tiers(self::tiers($memberships, 'person', [], $page->items, $lang));
                } catch (Throwable $e) {
                    $this->trip_on_transport($e);
                    $this->log_error($directory, 'Member list tier lookup failed: ' . $e->getMessage());
                    $cacheable = false;
                }
            }

            if ($config->shows_membership()) {
                try {
                    $active_only = $member_status === DirectoryConfig::MEMBER_STATUS_ACTIVE;
                    $page = $page->with_group_members($this->group_members($client, $group, $page->items, $active_only));
                } catch (Throwable $e) {
                    $this->trip_on_transport($e);
                    $this->log_error($directory, 'Member list group member lookup failed: ' . $e->getMessage());
                    $cacheable = false;
                }
            }

            $employer = $config->employer(true);

            if ($employer !== null) {
                [$page, $loaded] = $this->with_employers($directory, $client, $page, $employer, $lang);
                $cacheable = $cacheable && $loaded;
            }

            return [$page, $cacheable];
        }, self::should_retain_last_good($params));
    }

    /**
     * Add the page's employers (one `connections/query`, see PersonEmployers).
     *
     * @param WP_Post          $directory The directory post, for the log.
     * @param object           $client    API client.
     * @param ResultPage       $page      A page of `people` resources.
     * @param EmployerSettings $settings  The card's Employer settings (DirectoryConfig::employer()).
     * @param string           $lang      Language code.
     *
     * @return array{ResultPage, bool} The page, and false when the lookup failed (logged; the page
     *                                 shows without employers and mustn't be cached).
     */
    private function with_employers(WP_Post $directory, object $client, ResultPage $page, array $settings, string $lang): array
    {
        try {
            $loaded = (new PersonEmployers($client))->load(self::ids($page->items), $settings, $lang);

            return [$page->with_employers($loaded['employers'], $loaded['organizations']), true];
        } catch (Throwable $e) {
            $this->trip_on_transport($e);
            $this->log_error($directory, 'Directory employer lookup failed: ' . $e->getMessage());

            return [$page, false];
        }
    }

    /**
     * Run a built query: cache lookup, the API request, the last-page
     * fallback, extra lookups, then the cache write.
     *
     * @param WP_Post                                                     $directory The directory post.
     * @param DirectoryConfig                                             $config    The directory's config.
     * @param DirectoryQuery                                              $query     The built query.
     * @param int                                                         $per_page  Requested page size.
     * @param string                                                      $lang      Language code.
     * @param (Closure(object, ResultPage): array{ResultPage, bool})|null $decorate Adds batch lookups to a
     *                                                                               non-empty page. Returns the
     *                                                                               page and whether to cache it.
     *
     * @return ResultPage
     */
    private function load(
        WP_Post $directory,
        DirectoryConfig $config,
        DirectoryQuery $query,
        int $per_page,
        string $lang,
        ?Closure $decorate = null,
        bool $retain_last_good = true,
    ): ResultPage {
        $page_size = self::page_size($query, $per_page);

        if ($query->matches_nothing) {
            return ResultPage::empty($page_size);
        }

        $ttl = $this->cache_ttl($directory, $config);
        $key = self::cache_key($directory, $config, $query, $lang);

        $stale = null;

        if ($ttl > 0) {
            $entry = self::cache_entry(get_transient($key));

            if ($entry !== null) {
                if ($entry['fresh']) {
                    return $entry['page'];
                }

                if (self::last_good_ttl() > 0) {
                    $stale = $entry['page'];
                }
            }
        }

        if ($this->cache && $this->breaker_open()) {
            return $stale ?? ResultPage::empty($page_size, true);
        }

        try {
            $client = $this->client();
            $response = $this->query($client, $query);
            $requested = self::page_number($query);
            $last = self::int($response['meta']['page']['total_pages'] ?? null);

            // A link past the last page (e.g. after results shrank) shows the last page, not an empty one.
            if (($response['data'] ?? []) === [] && $last >= 1 && $requested > $last) {
                $query = $query->with_page($last);
                $requested = $last;
                $response = $this->query($client, $query);
            }
        } catch (Throwable $e) {
            $this->trip_on_transport($e);

            $this->log_error($directory, sprintf('Directory query %s failed: %s', $query->endpoint, $e->getMessage()));

            return self::should_serve_stale($e) && $stale !== null
                ? $stale
                : ResultPage::empty($page_size, true);
        }

        $page = ResultPage::from_response($response, $requested, $page_size);
        $cacheable = true;

        if ($decorate !== null && !$page->is_empty()) {
            [$page, $cacheable] = $decorate($client, $page);
        }

        if ($cacheable && $ttl > 0) {
            $transient_ttl = $retain_last_good ? max($ttl, self::last_good_ttl()) : $ttl;

            set_transient($key, [
                'format'      => self::CACHE_FORMAT,
                'page'        => $page->to_array(),
                'fresh_until' => time() + $ttl,
            ], $transient_ttl);
        }

        return $page;
    }

    /**
     * One group a group directory can list, by UUID.
     *
     * The lookup sends every eligibility key with the UUID (see
     * GroupQueryBuilder::lookup()), so a group that is inactive, excluded or
     * of another type is never found, however the visitor got its UUID. Use it
     * for anything that reaches a group outside the listing, e.g. a roster link.
     * Not cached: it's one small request, and a stale hit could show a group
     * that was just excluded.
     *
     * @param WP_Post         $directory The directory post, for the log.
     * @param DirectoryConfig $config    The directory's config.
     * @param string          $uuid      The group's UUID, untrusted.
     *
     * @return array<string, mixed>|null The `groups` resource; null when the directory can't list it,
     *                                   the UUID is invalid or the API failed (logged).
     */
    public function group(WP_Post $directory, DirectoryConfig $config, string $uuid): ?array
    {
        $query = (new GroupQueryBuilder())->lookup($config, $uuid);

        if ($query->matches_nothing) {
            return null;
        }

        $ttl = $this->cache_ttl($directory, $config);
        $key = self::transient_prefix($directory->ID) . md5(serialize([
            self::CACHE_FORMAT,
            'group',
            $directory->ID,
            $config->cache_version,
            $directory->post_modified_gmt,
            $config->to_array(),
            strtolower(trim($uuid)),
        ]));
        $stale = null;

        if ($ttl > 0) {
            $entry = self::cached_group(get_transient($key));

            if ($entry !== null) {
                if ($entry['fresh']) {
                    return $entry['group'];
                }

                if (self::last_good_ttl() > 0) {
                    $stale = $entry['group'];
                }
            }
        }

        // An uncached() copy (the admin card preview) skips the breaker too: it wants
        // live data, bounded by the HTTP timeout, and must not touch the cache at all.
        if ($this->cache && $this->breaker_open()) {
            return $stale;
        }

        try {
            $response = $this->query($this->client(), $query);
        } catch (Throwable $e) {
            $this->trip_on_transport($e);
            $this->log_error($directory, 'Directory group lookup failed: ' . $e->getMessage());

            return self::should_serve_stale($e) ? $stale : null;
        }

        $group = $response['data'][0] ?? null;
        $id = is_array($group) ? ($group['id'] ?? null) : null;

        // Only the group that was asked for; never trust a looser match.
        if (!is_string($id) || strtolower($id) !== strtolower(trim($uuid))) {
            return null;
        }

        if ($ttl > 0) {
            set_transient($key, [
                'format'      => self::CACHE_FORMAT,
                'group'       => $group,
                'fresh_until' => time() + $ttl,
            ], max($ttl, self::last_good_ttl()));
        }

        return $group;
    }

    /**
     * Decode a cached group lookup envelope.
     *
     * @param mixed $raw Transient value.
     *
     * @return array{group: array<string, mixed>, fresh: bool}|null
     */
    private static function cached_group(mixed $raw): ?array
    {
        if (
            !is_array($raw)
            || ($raw['format'] ?? null) !== self::CACHE_FORMAT
            || !is_array($raw['group'] ?? null)
            || !is_int($raw['fresh_until'] ?? null)
        ) {
            return null;
        }

        return [
            'group' => $raw['group'],
            'fresh' => time() < $raw['fresh_until'],
        ];
    }

    /**
     * Decode a cached inactive-roster list envelope.
     *
     * Lists written before the envelope existed (a bare array of UUIDs) read
     * as fresh: they can only be one cache TTL old and expire on their own.
     *
     * @param mixed $raw Transient value.
     *
     * @return array{people: array<int, string>, fresh: bool}|null Null when unusable.
     */
    private static function cached_active_people(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        if (($raw['format'] ?? null) === self::CACHE_FORMAT && array_is_list($raw['people'] ?? null) && is_int($raw['fresh_until'] ?? null)) {
            return [
                'people' => array_values(array_filter($raw['people'], 'is_string')),
                'fresh'  => time() < $raw['fresh_until'],
            ];
        }

        if (!array_is_list($raw)) {
            return null;
        }

        return [
            'people' => array_values(array_filter($raw, 'is_string')),
            'fresh'  => true,
        ];
    }

    /**
     * The query builder for a directory type.
     *
     * @param DirectoryType $type       Directory type.
     * @param list<string>  $type_slugs Org types matching the keyword; organizations only.
     *
     * @return PersonQueryBuilder|OrganizationQueryBuilder|GroupQueryBuilder
     */
    private function builder(DirectoryType $type, array $type_slugs = []): PersonQueryBuilder|OrganizationQueryBuilder|GroupQueryBuilder
    {
        return match ($type) {
            DirectoryType::Individual   => new PersonQueryBuilder(),
            DirectoryType::Organization => new OrganizationQueryBuilder($type_slugs),
            DirectoryType::Group        => new GroupQueryBuilder(),
        };
    }

    /**
     * Decode a cached page.
     *
     * Current writes are envelopes (`format`, `page`, `fresh_until`); pages
     * written before the envelope existed read as fresh (they can only be a
     * cache TTL old, and expire on their own).
     *
     * @param mixed $raw Transient value.
     *
     * @return array{page: ResultPage, fresh: bool}|null Null when unusable.
     */
    private static function cache_entry(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        if (($raw['format'] ?? null) === self::CACHE_FORMAT && is_array($raw['page'] ?? null) && is_int($raw['fresh_until'] ?? null)) {
            $page = ResultPage::from_array($raw['page']);

            return $page === null ? null : ['page' => $page, 'fresh' => time() < $raw['fresh_until']];
        }

        $page = ResultPage::from_array($raw);

        return $page === null ? null : ['page' => $page, 'fresh' => true];
    }

    /**
     * Whether the circuit breaker is closed over the API: set when a transport
     * failure happened within the last wicket_directory/breaker_ttl seconds.
     *
     * @return bool True when the breaker is open (the API is skipped).
     */
    /**
     * Whether the circuit breaker is currently open.
     *
     * @return bool
     */
    public static function is_breaker_open(): bool
    {
        if (!function_exists('get_transient')) {
            return false;
        }

        $ends = get_transient(self::BREAKER_KEY);

        return is_numeric($ends) && (int) $ends > time();
    }

    /**
     * Whether this repository's circuit breaker is open.
     *
     * @return bool
     */
    private function breaker_open(): bool
    {
        return self::is_breaker_open();
    }

    /**
     * Whether a query should be retained for the 24h last-good fallback.
     *
     * Without an external object cache, keeping every search, filter, and page
     * combination for 24h bloats wp_options. Retain only unfiltered page-1 views.
     *
     * @param RequestParams $params Request parameters.
     *
     * @return bool
     */
    private static function should_retain_last_good(RequestParams $params): bool
    {
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            return true;
        }

        return $params->keyword === ''
            && $params->location === ''
            && $params->facets === []
            && $params->page <= 1;
    }

    /**
     * Whether a failure is transient enough to serve the last-good cached copy.
     *
     * Deterministic 4xx client errors should surface instead of serving stale data.
     *
     * @param Throwable $e Caught failure.
     *
     * @return bool
     */
    private static function should_serve_stale(Throwable $e): bool
    {
        if ($e instanceof ApiUnavailableException) {
            return true;
        }

        if (class_exists(\GuzzleHttp\Exception\ConnectException::class) && $e instanceof \GuzzleHttp\Exception\ConnectException) {
            return true;
        }

        if (class_exists(\GuzzleHttp\Exception\ServerException::class) && $e instanceof \GuzzleHttp\Exception\ServerException) {
            return true;
        }

        if (class_exists(\GuzzleHttp\Exception\RequestException::class) && $e instanceof \GuzzleHttp\Exception\RequestException) {
            $response = $e->getResponse();

            return $response === null || $response->getStatusCode() === 429 || $response->getStatusCode() >= 500;
        }

        return false;
    }

    /**
     * The breaker lifetime in seconds.
     *
     * @return int
     */
    private static function breaker_ttl(): int
    {
        /**
         * Change how long a transport failure keeps directory renders off the API.
         *
         * @param int $ttl Seconds. Default 60.
         */
        $ttl = apply_filters('wicket_directory/breaker_ttl', self::BREAKER_TTL);

        return is_numeric($ttl) ? max(1, (int) $ttl) : self::BREAKER_TTL;
    }

    /**
     * Trip the breaker when a transport failure reaches us. The decorate and
     * query-build catches swallow Throwable broadly so the cards still
     * render; without this a connect failure there would close no breaker
     * and every render would pay the connect timeout again. An already open
     * breaker is not re-armed, so its expiry still probes the API, and an
     * uncached() copy (the admin preview) never writes the cache.
     *
     * @param Throwable $e
     */
    private function trip_on_transport(Throwable $e): void
    {
        if (!$e instanceof ApiUnavailableException || !$this->cache || $this->breaker_open()) {
            return;
        }

        set_transient(self::BREAKER_KEY, time() + self::breaker_ttl(), self::breaker_ttl());
    }

    /**
     * Seconds past `fresh_until` a cached page may still be served while the
     * API is down.
     *
     * @return int
     */
    private static function last_good_ttl(): int
    {
        /**
         * Change how long a broken API keeps serving the last good page.
         *
         * @param int $ttl Seconds. Default 86400. 0 never serves stale pages.
         */
        $ttl = apply_filters('wicket_directory/last_good_ttl', self::LAST_GOOD_TTL);

        return is_numeric($ttl) ? max(0, (int) $ttl) : self::LAST_GOOD_TTL;
    }

    /**
     * The API client.
     *
     * @throws RuntimeException When the client can't be created (SDK missing or the API is down).
     *
     * @return object
     */
    private function client(): object
    {
        $client = ($this->client_factory)();

        if (!is_object($client) || !method_exists($client, 'post')) {
            throw new RuntimeException('The Wicket API client is not available.');
        }

        return $client;
    }

    /**
     * Send a directory query.
     *
     * @param object         $client API client.
     * @param DirectoryQuery $query  The query; must not match nothing.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, mixed>
     */
    private function query(object $client, DirectoryQuery $query): array
    {
        $response = $client->post($query->path(), ['json' => $query->body()]);

        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Unexpected response from ' . $query->endpoint . '.');
        }

        return $response;
    }

    /**
     * Active memberships of the entities on a page: one batch request.
     *
     * `include=person_memberships` doesn't exist on people/query, so this asks
     * `{person|organization}_memberships/query` for every entity on the page.
     * See api-queries.md, "Tiers on the card". An organization page that shows
     * its membership owners adds `owner` to the include ("Membership owner").
     *
     * @param object                     $client  API client.
     * @param string                     $entity  `person` or `organization`.
     * @param list<array<string, mixed>> $items   The page's resources.
     * @param string                     $include `membership`, or `membership,owner`.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, mixed> The response; empty when the page has no IDs.
     */
    private function memberships(object $client, string $entity, array $items, string $include): array
    {
        $ids = self::ids($items);

        if ($ids === []) {
            return [];
        }

        $query_string = preg_replace('/\%5B\d+\%5D/', '%5B%5D', http_build_query([
            'page'    => ['size' => self::TIER_PAGE_SIZE],
            'include' => $include,
        ]));

        $response = $client->post($entity . '_memberships/query?' . $query_string, ['json' => ['filter' => [
            $entity . '_uuid_in' => $ids,
            'status_eq'          => 'Active',
        ]]]);

        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Unexpected response from ' . $entity . '_memberships/query.');
        }

        return $response;
    }

    /**
     * Active membership tiers for the entities on a page, from memberships().
     *
     * When the directory is limited to tiers, only those tiers are kept;
     * otherwise every distinct active tier is.
     *
     * @param array<string, mixed>       $response The memberships() response.
     * @param string                     $entity   `person` or `organization`.
     * @param list<string>               $allowed  The directory's tier UUIDs (lower case); empty for any.
     * @param list<array<string, mixed>> $items    The page's resources.
     * @param string                     $lang     Two-letter language code, for `name_{lang}`.
     *
     * @return array<string, list<Tier>> Keyed by entity UUID; entities with no tier are left out.
     */
    private static function tiers(array $response, string $entity, array $allowed, array $items, string $lang): array
    {
        $ids = self::ids($items);

        if ($ids === []) {
            return [];
        }

        $memberships = [];

        foreach (is_array($response['included'] ?? null) ? $response['included'] : [] as $record) {
            if (is_array($record) && ($record['type'] ?? null) === 'memberships' && is_string($record['id'] ?? null)) {
                $memberships[$record['id']] = self::tier($record, $lang);
            }
        }

        $allowed = array_flip($allowed);
        $wanted = array_flip($ids);
        $tiers = [];

        foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $row) {
            $owner = $row['relationships'][$entity]['data']['id'] ?? null;
            $tier_id = $row['relationships']['membership']['data']['id'] ?? null;

            if (!is_string($owner) || !isset($wanted[$owner]) || !is_string($tier_id) || !isset($memberships[$tier_id])) {
                continue;
            }

            if ($allowed !== [] && !isset($allowed[strtolower($tier_id)])) {
                continue;
            }

            $tiers[$owner][$tier_id] = $memberships[$tier_id];
        }

        return array_map('array_values', $tiers);
    }

    /**
     * The distinct, non-empty IDs of a page's resources, in order.
     *
     * @param list<array<string, mixed>> $items The page's resources.
     *
     * @return list<string>
     */
    private static function ids(array $items): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (array $item): string => is_string($item['id'] ?? null) ? $item['id'] : '', $items),
            static fn (string $id): bool => $id !== ''
        )));
    }

    /**
     * Distinct active members per group on a page: one batch request.
     *
     * The groups' `active_member_count` counts active member rows, so a person
     * with two overlapping active terms counts twice and the card would
     * disagree with the roster total. This asks `group_members/query` for the
     * page's active rows and counts distinct people per group (api-queries.md,
     * "Active member count").
     *
     * @param object                     $client API client.
     * @param list<array<string, mixed>> $items  The page's `groups` resources.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, int> Group UUID => distinct active members, for every group on the page.
     *                            Empty when the rows don't fit in one request; the cards then
     *                            use `active_member_count`.
     */
    private function member_counts(object $client, array $items): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (array $item): string => is_string($item['id'] ?? null) ? $item['id'] : '', $items),
            static fn (string $id): bool => $id !== ''
        )));

        if ($ids === []) {
            return [];
        }

        $query_string = http_build_query(['page' => ['size' => self::MEMBER_COUNT_PAGE_SIZE]]);

        $response = $client->post('group_members/query?' . $query_string, ['json' => ['filter' => [
            'group_uuid_in' => $ids,
            'active_eq'     => true,
        ]]]);

        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Unexpected response from group_members/query.');
        }

        // Paging through the rest would cost more requests; the attribute is close enough.
        if (self::int($response['meta']['page']['total_items'] ?? null) > count($response['data'])) {
            return [];
        }

        $people = array_fill_keys($ids, []);

        foreach ($response['data'] as $row) {
            $group = is_array($row) ? ($row['relationships']['group']['data']['id'] ?? null) : null;
            $person = is_array($row) ? ($row['relationships']['person']['data']['id'] ?? null) : null;

            if (is_string($group) && isset($people[$group]) && is_string($person) && $person !== '') {
                $people[$group][$person] = true;
            }
        }

        return array_map('count', $people);
    }

    /**
     * Each person's row in a group, for a page of its member list: one batch request.
     *
     * A person can have several rows (one per term), so the rows come newest
     * first (`sort=-start_date`) and each person gets their newest active row,
     * else their newest row. In the Active view only active rows are asked
     * for, so it's the newest active term; in Inactive, the latest term; in
     * All, the current term if there is one (api-queries.md, "Roster card:
     * role, status and dates").
     *
     * @param object                     $client      API client.
     * @param string                     $group       The group's UUID.
     * @param list<array<string, mixed>> $items       The page's `people` resources.
     * @param bool                       $active_only Ask for active rows only (Group Member Status Active).
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, Membership> Keyed by person UUID; people without a row are left out.
     */
    private function group_members(object $client, string $group, array $items, bool $active_only): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (array $item): string => is_string($item['id'] ?? null) ? $item['id'] : '', $items),
            static fn (string $id): bool => $id !== ''
        )));

        if ($ids === []) {
            return [];
        }

        $filter = [
            'group_uuid_eq'  => strtolower(trim($group)),
            'person_uuid_in' => $ids,
        ];

        if ($active_only) {
            $filter['active_eq'] = true;
        }

        $query_string = http_build_query(['page' => ['size' => self::GROUP_MEMBERS_PAGE_SIZE], 'sort' => '-start_date']);
        $response = $client->post('group_members/query?' . $query_string, ['json' => ['filter' => $filter]]);

        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Unexpected response from group_members/query.');
        }

        $wanted = array_flip($ids);
        $rows = [];

        foreach ($response['data'] as $row) {
            $person = is_array($row) ? ($row['relationships']['person']['data']['id'] ?? null) : null;

            if (!is_string($person) || !isset($wanted[$person])) {
                continue;
            }

            $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $active = is_bool($attributes['active'] ?? null) ? $attributes['active'] : null;

            // Rows come newest first: keep the first, unless a later one is active and it isn't.
            if (isset($rows[$person]) && ($rows[$person]['active'] === true || $active !== true)) {
                continue;
            }

            $rows[$person] = [
                'role'       => is_string($attributes['type'] ?? null) ? $attributes['type'] : '',
                'active'     => $active,
                'start_date' => is_string($attributes['start_date'] ?? null) ? $attributes['start_date'] : '',
                'end_date'   => is_string($attributes['end_date'] ?? null) ? $attributes['end_date'] : null,
            ];
        }

        return $rows;
    }

    /**
     * The builder, given the records to leave out when the visitor picked
     * membership status "Not active" (QueryBuilder::inactive_lookup()).
     *
     * @template T of QueryBuilder
     *
     * @param WP_Post         $directory The directory post (cache key and TTL).
     * @param DirectoryConfig $config    The directory's config.
     * @param RequestParams   $params    The visitor's choices.
     * @param T               $builder   The listing's builder.
     *
     * @throws RuntimeException When the active records can't be listed.
     *
     * @return T
     */
    private function without_active_members(WP_Post $directory, DirectoryConfig $config, RequestParams $params, QueryBuilder $builder): QueryBuilder
    {
        $lookup = $builder->inactive_lookup($config, $params);

        if ($lookup === null) {
            return $builder;
        }

        return $builder->excluding($this->active_members($directory, $config, $lookup['entity'], $lookup['filter']));
    }

    /**
     * The people or organizations with an active membership (in some tiers),
     * for a "Not active" pick.
     *
     * `{entity}_memberships/query`, page by page (a record can have several
     * active rows), cached for the directory's TTL like a page of results.
     *
     * @param WP_Post              $directory The directory post (cache key and TTL).
     * @param DirectoryConfig      $config    The directory's config (cache key and TTL).
     * @param string               $entity    `person` or `organization`.
     * @param array<string, mixed> $filter    `status_eq: Active`, and `membership_uuid_in` for tiers.
     *
     * @throws RuntimeException When a request fails, or there are more rows than ACTIVE_MEMBERS_MAX_PAGES hold.
     *
     * @return list<string> Distinct UUIDs.
     */
    private function active_members(WP_Post $directory, DirectoryConfig $config, string $entity, array $filter): array
    {
        $ttl = $this->cache_ttl($directory, $config);
        $key = self::transient_prefix($directory->ID) . md5(serialize([
            self::CACHE_FORMAT,
            'active_members',
            $directory->ID,
            $config->cache_version,
            $directory->post_modified_gmt,
            $entity,
            $filter,
        ]));

        if ($ttl > 0) {
            $cached = get_transient($key);

            if (is_array($cached) && array_is_list($cached)) {
                return array_values(array_filter($cached, 'is_string'));
            }
        }

        $client = $this->client();
        $records = [];

        for ($page = 1; ; $page++) {
            $query_string = http_build_query(['page' => ['size' => self::ACTIVE_MEMBERS_PAGE_SIZE, 'number' => $page]]);
            $response = $client->post($entity . '_memberships/query?' . $query_string, ['json' => ['filter' => $filter]]);

            if (!is_array($response) || !is_array($response['data'] ?? null)) {
                throw new RuntimeException('Unexpected response from ' . $entity . '_memberships/query.');
            }

            $total = self::int($response['meta']['page']['total_items'] ?? null);

            // A partial list would show active members as not active.
            if ($total > self::ACTIVE_MEMBERS_PAGE_SIZE * self::ACTIVE_MEMBERS_MAX_PAGES) {
                throw new RuntimeException('Too many active memberships to list the records without one.');
            }

            foreach ($response['data'] as $row) {
                $id = is_array($row) ? ($row['relationships'][$entity]['data']['id'] ?? null) : null;

                if (is_string($id) && $id !== '') {
                    $records[strtolower($id)] = true;
                }
            }

            if ($response['data'] === [] || $page * self::ACTIVE_MEMBERS_PAGE_SIZE >= $total) {
                break;
            }
        }

        $records = array_map('strval', array_keys($records));

        if ($ttl > 0) {
            set_transient($key, $records, $ttl);
        }

        return $records;
    }

    /**
     * The people with an active member row in a group, for an Inactive member list.
     *
     * One `group_members/query` (`group_uuid_eq` + `active_eq: true`), cached
     * for the directory's TTL like a page of results.
     *
     * @param WP_Post         $directory The directory post (cache key and TTL).
     * @param DirectoryConfig $config    The directory's config (cache key and TTL).
     * @param string          $group     The group's UUID.
     *
     * @throws RuntimeException When the request fails, or the rows don't fit in one request.
     *
     * @return list<string> Distinct person UUIDs.
     */
    private function active_people(WP_Post $directory, DirectoryConfig $config, string $group): array
    {
        $group = strtolower(trim($group));
        $ttl = $this->cache_ttl($directory, $config);
        $key = self::transient_prefix($directory->ID) . md5(serialize([
            self::CACHE_FORMAT,
            'active_people',
            $directory->ID,
            $config->cache_version,
            $directory->post_modified_gmt,
            $group,
        ]));

        $stale = null;

        if ($ttl > 0) {
            $entry = self::cached_active_people(get_transient($key));

            if ($entry !== null) {
                if ($entry['fresh']) {
                    return $entry['people'];
                }

                if (self::last_good_ttl() > 0) {
                    $stale = $entry['people'];
                }
            }
        }

        // Without this stale fallback the breaker throw would kill the roster
        // build before load() ever sees its stale page: inactive rosters
        // would lose their last-good content while the API is down.
        if ($this->cache && $this->breaker_open()) {
            if ($stale !== null) {
                return $stale;
            }

            throw new ApiUnavailableException('The Wicket API is unreachable: the circuit breaker is open.');
        }

        try {
            $query_string = http_build_query(['page' => ['size' => self::ACTIVE_PEOPLE_PAGE_SIZE]]);
            $response = $this->client()->post('group_members/query?' . $query_string, ['json' => ['filter' => [
                'group_uuid_eq' => $group,
                'active_eq'     => true,
            ]]]);

            if (!is_array($response) || !is_array($response['data'] ?? null)) {
                throw new RuntimeException('Unexpected response from group_members/query.');
            }

            // A partial list would show active members as inactive.
            if (self::int($response['meta']['page']['total_items'] ?? null) > count($response['data'])) {
                throw new RuntimeException('The group has too many active member rows to list its inactive members.');
            }

            $people = [];

            foreach ($response['data'] as $row) {
                $person = is_array($row) ? ($row['relationships']['person']['data']['id'] ?? null) : null;

                if (is_string($person) && $person !== '') {
                    $people[$person] = true;
                }
            }

            $people = array_map('strval', array_keys($people));

            if ($ttl > 0) {
                set_transient($key, [
                    'format'      => self::CACHE_FORMAT,
                    'people'      => $people,
                    'fresh_until' => time() + $ttl,
                ], max($ttl, self::last_good_ttl()));
            }

            return $people;
        } catch (Throwable $e) {
            $this->trip_on_transport($e);

            if (self::should_serve_stale($e) && $stale !== null) {
                $this->log_error($directory, sprintf('Active people lookup failed, serving the last good list: %s', $e->getMessage()));

                return $stale;
            }

            throw $e;
        }
    }

    /**
     * A tier label from an included `memberships` record.
     *
     * @param array<string, mixed> $record Included record.
     * @param string               $lang   Two-letter language code.
     *
     * @return Tier
     */
    private static function tier(array $record, string $lang): array
    {
        $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
        $slug = is_string($attributes['slug'] ?? null) ? $attributes['slug'] : '';
        $name = '';

        foreach (['name_' . strtolower($lang), 'name', 'name_en'] as $key) {
            if (is_string($attributes[$key] ?? null) && $attributes[$key] !== '') {
                $name = $attributes[$key];

                break;
            }
        }

        return [
            'id'   => (string) $record['id'],
            'slug' => $slug,
            'name' => $name !== '' ? $name : $slug,
        ];
    }

    /**
     * The start of every transient name that holds one directory's results.
     *
     * The trailing underscore keeps directory 1's names apart from directory 12's.
     *
     * @param int $directory_id The directory post ID.
     *
     * @return string
     */
    public static function transient_prefix(int $directory_id): string
    {
        return self::TRANSIENT_PREFIX . $directory_id . '_';
    }

    /**
     * The cache lifetime for a directory.
     *
     * Public so the edit screen's Publish box can tell admins how often
     * results refresh (DirectoryMetaBoxes::render_cache_note()).
     *
     * @param WP_Post         $directory The directory post.
     * @param DirectoryConfig $config    The directory's config.
     *
     * @return int Seconds; 0 or less disables the cache. Always 0 for an uncached() copy.
     */
    public function cache_ttl(WP_Post $directory, DirectoryConfig $config): int
    {
        if (!$this->cache) {
            return 0;
        }

        /**
         * Change how long a directory's API responses are cached.
         *
         * Return 0 to disable the cache (e.g. while debugging).
         *
         * @param int             $ttl       Seconds. Default 600 (10 minutes).
         * @param DirectoryConfig $config    The directory's config.
         * @param WP_Post         $directory The directory post.
         */
        $ttl = apply_filters('wicket_directory/cache_ttl', self::CACHE_TTL, $config, $directory);

        return is_numeric($ttl) ? (int) $ttl : self::CACHE_TTL;
    }

    /**
     * The transient name for a query.
     *
     * The hash covers the directory ID, cache_version, language and the full
     * query (filter, sort, page, includes, after the query_args filters). It
     * also covers the whole stored config and the post's modified date, so
     * every save invalidates the directory's cache, even one that writes the
     * meta without bumping cache_version (REST, code) or changes nothing. The
     * name starts with transient_prefix(), so DirectoryCache can delete a
     * directory's old entries when it is saved; otherwise they expire with their TTL.
     *
     * @param WP_Post         $directory The directory post.
     * @param DirectoryConfig $config    The directory's config.
     * @param DirectoryQuery  $query     The built query.
     * @param string          $lang      Language code.
     *
     * @return string
     */
    private static function cache_key(WP_Post $directory, DirectoryConfig $config, DirectoryQuery $query, string $lang): string
    {
        return self::transient_prefix($directory->ID) . md5(serialize([
            self::CACHE_FORMAT,
            $directory->ID,
            $config->cache_version,
            $lang,
            $directory->post_modified_gmt,
            $config->to_array(),
            $query->endpoint,
            $query->args,
        ]));
    }

    /**
     * The page number a query asks for.
     *
     * @param DirectoryQuery $query The query.
     *
     * @return int
     */
    private static function page_number(DirectoryQuery $query): int
    {
        return max(1, self::int($query->args['page']['number'] ?? null));
    }

    /**
     * The page size a query asks for.
     *
     * @param DirectoryQuery $query    The query.
     * @param int            $fallback Used when a query_args filter removed it.
     *
     * @return int
     */
    private static function page_size(DirectoryQuery $query, int $fallback): int
    {
        return max(1, self::int($query->args['page']['size'] ?? null) ?: $fallback);
    }

    /**
     * A non-negative integer from a decoded or filtered value.
     *
     * @param mixed $value Raw value.
     *
     * @return int 0 when the value isn't numeric.
     */
    private static function int(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * Log an error to the wicket-directory log.
     *
     * @param WP_Post $directory The directory post.
     * @param string  $message   What failed.
     *
     * @return void
     */
    private function log_error(WP_Post $directory, string $message): void
    {
        Wicket()->log()->error($message, [
            'source'       => self::LOG_SOURCE,
            'directory_id' => $directory->ID,
        ]);
    }
}
