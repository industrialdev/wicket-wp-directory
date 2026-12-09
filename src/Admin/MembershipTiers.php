<?php

declare(strict_types=1);

namespace Wicket\Directory\Admin;

use Closure;
use Throwable;
use Wicket\Directory\Api\ClientLimits;
use Wicket\Directory\Api\DirectoryRepository;
use Wicket\Directory\Api\MembershipTierList;
use Wicket\Directory\Config\DirectoryType;

/**
 * Membership tier choices for the directory edit screen.
 *
 * Tiers come from `GET memberships`, through MembershipTierList. A directory
 * only offers the tiers of its own type. All pages are loaded once per
 * instance, on first use.
 *
 * A failed load is logged and remembered for the rest of the request.
 * failed() then tells the edit screen to say so, and for_type() gives no tiers.
 */
final class MembershipTiers
{
    /**
     * Tiers per request. The MDP's maximum page size.
     */
    public const PAGE_SIZE = MembershipTierList::PAGE_SIZE;

    /**
     * Stop after this many pages, so a misreported total can't loop forever.
     */
    public const MAX_PAGES = MembershipTierList::MAX_PAGES;

    /**
     * Returns one page of the `GET memberships` response.
     *
     * @var Closure(int): mixed
     */
    private Closure $loader;

    /**
     * Tier resources; null until loaded.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $records = null;

    /**
     * Whether the last load failed.
     */
    private bool $failed = false;

    /**
     * @param (callable(int): mixed)|null $loader Returns one page (1-based) of `GET memberships`
     *                                            (`['data' => [...], 'meta' => [...]]`).
     *                                            Defaults to the API client. Tests pass a fake.
     */
    public function __construct(?callable $loader = null)
    {
        $this->loader = $loader !== null
            ? Closure::fromCallable($loader)
            : static fn (int $page): mixed => ClientLimits::wrap(wicket_api_client())->get('memberships?' . http_build_query([
                'page' => ['size' => self::PAGE_SIZE, 'number' => $page],
            ]));
    }

    /**
     * Tiers a directory of this type can be limited to.
     *
     * @param DirectoryType $type Directory type.
     * @param string        $lang Two-letter language code.
     *
     * @return array<string, string> Lower-case UUID => label (`name_{lang}`, else `name`,
     *                               else `name_en`, else the slug), sorted by label.
     *                               Inactive tiers are marked. Empty when the load failed.
     */
    public function for_type(DirectoryType $type, string $lang): array
    {
        $tiers = [];

        foreach (MembershipTierList::parse($this->records(), $type, $lang) as $id => $tier) {
            /* translators: %s: Membership tier name. */
            $tiers[$id] = $tier['active'] ? $tier['label'] : sprintf(__('%s (inactive)', 'wicket-directory'), $tier['label']);
        }

        return $tiers;
    }

    /**
     * Whether the tiers couldn't be loaded.
     *
     * @return bool
     */
    public function failed(): bool
    {
        $this->records();

        return $this->failed;
    }

    /**
     * Every tier resource. Loaded on first use.
     *
     * @return list<array<string, mixed>>
     */
    private function records(): array
    {
        if ($this->records !== null) {
            return $this->records;
        }

        try {
            $records = MembershipTierList::fetch($this->loader);
        } catch (Throwable $e) {
            // The base client is called without a check, so a missing one is an Error; catch both.
            Wicket()->log()->error('Could not load membership tiers for the directory edit screen: ' . $e->getMessage(), [
                'source' => DirectoryRepository::LOG_SOURCE,
            ]);

            $this->failed = true;
            $records = [];
        }

        return $this->records = $records;
    }
}
