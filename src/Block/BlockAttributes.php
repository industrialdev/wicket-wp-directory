<?php

declare(strict_types=1);

namespace Wicket\Directory\Block;

use Wicket\Directory\Config\DirectoryType;

/**
 * The per-placement display options of one Wicket Directory block.
 *
 * Instances only come from from_array(), so every value is sanitized: the
 * directory ID is 0 or more, the page size is clamped, and each Hide toggle is
 * a real boolean. The block's attributes are described in the MVP plan,
 * "Block `wicket/directory`".
 *
 * The default sort depends on the directory's type, which isn't known until the
 * directory is loaded. So $default_sort holds the editor's raw token, and
 * sort() resolves it against the type.
 *
 * A group directory's member list (the roster) has options of its own, the
 * block's Group Member List panel: the `roster`, `hide_roster_*` and
 * `hide_group_description` values. They apply in both views that show member
 * lists. for_roster() gives a copy whose main options are the member list's,
 * so the shared templates read one set of options.
 */
final class BlockAttributes
{
    /**
     * Smallest page size.
     */
    public const MIN_RESULTS_PER_PAGE = 1;

    /**
     * Largest page size.
     */
    public const MAX_RESULTS_PER_PAGE = 50;

    /**
     * Page size when none (or a non-integer) is given.
     */
    public const DEFAULT_RESULTS_PER_PAGE = 6;

    /**
     * Use from_array().
     *
     * @param int    $directory_id              Directory post ID; 0 when none is picked.
     * @param string $default_sort              Sort token from the editor, sanitized but not yet
     *                                          checked against the type; '' when unset. Read it
     *                                          through sort().
     * @param int    $results_per_page          Page size, MIN_RESULTS_PER_PAGE to MAX_RESULTS_PER_PAGE.
     * @param bool   $hide_keyword              Hide keyword search; its GET param is ignored.
     * @param bool   $hide_location             Hide location search; its GET param is ignored.
     * @param bool   $hide_filters              Hide the Refine Results panel; facet params are ignored.
     * @param bool   $hide_order_by             Hide Order by; the sort param is ignored.
     * @param bool   $collapse_refine_on_mobile The Refine Results panel starts collapsed on mobile and tablet.
     * @param int    $roster_results_per_page   A group's member list page size; 0 uses
     *                                          $results_per_page. Read it through roster_per_page().
     * @param bool   $collapse_roster_refine_on_mobile The member list's Refine Results panel starts
     *                                          collapsed on mobile and tablet.
     * @param string $roster_default_sort       The member list's sort token, sanitized but not yet
     *                                          checked; '' when unset. Read it through roster_sort().
     * @param bool   $hide_roster_back_link     Hide the member list's Back to Directory link (the
     *                                          Group List + Member List view has one).
     * @param bool   $hide_group_description    Hide the group's description above its member list.
     * @param bool   $hide_roster_keyword       Hide the member list's keyword search; its GET param is ignored.
     * @param bool   $hide_roster_location      Hide the member list's location search; its GET param is ignored.
     * @param bool   $hide_roster_filters       Hide the member list's Refine Results panel; facet params are ignored.
     * @param bool   $hide_roster_order_by      Hide the member list's Order by; the sort param is ignored.
     */
    private function __construct(
        public readonly int $directory_id,
        public readonly string $default_sort,
        public readonly int $results_per_page,
        public readonly bool $hide_keyword,
        public readonly bool $hide_location,
        public readonly bool $hide_filters,
        public readonly bool $hide_order_by,
        public readonly bool $collapse_refine_on_mobile,
        public readonly int $roster_results_per_page = 0,
        public readonly bool $collapse_roster_refine_on_mobile = false,
        public readonly string $roster_default_sort = '',
        public readonly bool $hide_roster_back_link = false,
        public readonly bool $hide_group_description = false,
        public readonly bool $hide_roster_keyword = false,
        public readonly bool $hide_roster_location = false,
        public readonly bool $hide_roster_filters = false,
        public readonly bool $hide_roster_order_by = false,
    ) {}

    /**
     * Sanitize a block's attributes.
     *
     * Missing or invalid values get the block.json defaults.
     *
     * @param array<string, mixed> $attributes Raw attributes, as the render callback gets them.
     *
     * @return self
     */
    public static function from_array(array $attributes): self
    {
        $per_page = self::int($attributes['resultsPerPage'] ?? null) ?? self::DEFAULT_RESULTS_PER_PAGE;
        $roster_per_page = self::int($attributes['rosterResultsPerPage'] ?? null) ?? 0;
        $sort = $attributes['defaultSort'] ?? '';
        $roster_sort = $attributes['rosterDefaultSort'] ?? '';

        return new self(
            max(0, self::int($attributes['directoryId'] ?? null) ?? 0),
            is_string($sort) ? sanitize_key($sort) : '',
            min(self::MAX_RESULTS_PER_PAGE, max(self::MIN_RESULTS_PER_PAGE, $per_page)),
            self::bool($attributes['hideKeyword'] ?? null),
            self::bool($attributes['hideLocation'] ?? null),
            self::bool($attributes['hideFilters'] ?? null),
            self::bool($attributes['hideOrderBy'] ?? null),
            self::bool($attributes['collapseRefineOnMobile'] ?? null),
            // 0 (or less) means "same as resultsPerPage".
            $roster_per_page < 1 ? 0 : min(self::MAX_RESULTS_PER_PAGE, $roster_per_page),
            self::bool($attributes['collapseRosterRefineOnMobile'] ?? null),
            is_string($roster_sort) ? sanitize_key($roster_sort) : '',
            self::bool($attributes['hideRosterBackLink'] ?? null),
            self::bool($attributes['hideGroupDescription'] ?? null),
            self::bool($attributes['hideRosterKeyword'] ?? null),
            self::bool($attributes['hideRosterLocation'] ?? null),
            self::bool($attributes['hideRosterFilters'] ?? null),
            self::bool($attributes['hideRosterOrderBy'] ?? null),
        );
    }

    /**
     * The options a group's member list renders with.
     *
     * A copy whose page size, sort, Hide toggles and Collapse toggle are the
     * member list's (Group Member List panel), so `directory.php` and its
     * parts read them as they read a list's. The roster values themselves
     * are kept.
     *
     * @return self
     */
    public function for_roster(): self
    {
        return new self(
            $this->directory_id,
            $this->roster_sort(),
            $this->roster_per_page(),
            $this->hide_roster_keyword,
            $this->hide_roster_location,
            $this->hide_roster_filters,
            $this->hide_roster_order_by,
            $this->collapse_roster_refine_on_mobile,
            $this->roster_results_per_page,
            $this->collapse_roster_refine_on_mobile,
            $this->roster_default_sort,
            $this->hide_roster_back_link,
            $this->hide_group_description,
            $this->hide_roster_keyword,
            $this->hide_roster_location,
            $this->hide_roster_filters,
            $this->hide_roster_order_by,
        );
    }

    /**
     * The member list's default sort. Members are people, so it is an individual sort.
     *
     * @return string A token from DirectoryType::Individual->sort_options(). Without a
     *                member list sort of its own, the block's default sort when it is an
     *                individual one (blocks saved before the member list had its own
     *                sort), else First Name (A–Z).
     */
    public function roster_sort(): string
    {
        return DirectoryType::Individual->sanitize_sort($this->roster_default_sort !== '' ? $this->roster_default_sort : $this->default_sort);
    }

    /**
     * A group's member list page size.
     *
     * @return int The member list's own size, or $results_per_page when it has none.
     */
    public function roster_per_page(): int
    {
        return $this->roster_results_per_page > 0 ? $this->roster_results_per_page : $this->results_per_page;
    }

    /**
     * The block's default sort for a directory type.
     *
     * @param DirectoryType $type The directory's type.
     *
     * @return string A token from $type->sort_options(); the type's default when the
     *                block's is unset or belongs to another type.
     */
    public function sort(DirectoryType $type): string
    {
        return $type->sanitize_sort($this->default_sort);
    }

    /**
     * Coerce an integer attribute.
     *
     * The editor sends integers, but REST and hand-written block markup can
     * give numeric strings.
     *
     * @param mixed $value Raw value.
     *
     * @return int|null Null when the value isn't an integer.
     */
    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return $int === false ? null : $int;
    }

    /**
     * Coerce a toggle attribute. Anything that isn't boolean-like is false.
     *
     * @param mixed $value Raw value.
     *
     * @return bool
     */
    private static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return false;
    }
}
