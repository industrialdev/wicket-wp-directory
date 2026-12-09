<?php

declare(strict_types=1);

namespace Wicket\Directory\Api;

use Closure;
use RuntimeException;
use Wicket\Directory\Config\DirectoryType;

/**
 * Loads and reads the MDP's membership tiers (`GET memberships`).
 *
 * The edit screen (Admin\MembershipTiers) and the visitor's tier filter
 * (Data\EnumLabels::tiers()) each make their own request through it, and
 * read the records the same way.
 *
 * Each record has `attributes.type` (`individual` or `organization`), so a
 * directory only uses the tiers of the type it lists.
 */
final class MembershipTierList
{
    /**
     * Tiers per request. The MDP's maximum page size.
     */
    public const PAGE_SIZE = 100;

    /**
     * Stop after this many pages, so a misreported total can't loop forever.
     */
    public const MAX_PAGES = 10;

    /**
     * The default page loader: one page of `GET memberships` through the API client.
     *
     * @return Closure(int): mixed Takes a 1-based page number.
     */
    public static function page_loader(): Closure
    {
        return static fn (int $page): mixed => wicket_api_client()->get('memberships?' . http_build_query([
            'page' => ['size' => self::PAGE_SIZE, 'number' => $page],
        ]));
    }

    /**
     * Every tier resource, page by page.
     *
     * @param callable(int): mixed $page_loader Returns one page (1-based) of `GET memberships`
     *                                          (`['data' => [...], 'meta' => [...]]`).
     *
     * @throws RuntimeException When a page isn't a JSON:API list. The loader's own errors pass through.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetch(callable $page_loader): array
    {
        $records = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $page_loader($page);

            if (!is_array($response) || !is_array($response['data'] ?? null)) {
                throw new RuntimeException('Unexpected response from memberships.');
            }

            $data = array_values(array_filter($response['data'], 'is_array'));
            array_push($records, ...$data);

            $total = $response['meta']['page']['total_items'] ?? null;

            if ($data === [] || !is_numeric($total) || $page * self::PAGE_SIZE >= (int) $total) {
                break;
            }
        }

        return $records;
    }

    /**
     * The tiers of one type, labelled.
     *
     * Records without a UUID are skipped.
     *
     * @param list<mixed>   $records Tier resources, as fetch() gives them.
     * @param DirectoryType $type    `Individual` or `Organization`; any other type has no tiers.
     * @param string        $lang    Two-letter language code.
     *
     * @return array<string, array{label: string, active: bool}> Lower-case UUID => its label
     *                                                           (`name_{lang}`, else `name`, else
     *                                                           `name_en`, else the slug, else the
     *                                                           UUID) and whether the tier is active,
     *                                                           sorted by label.
     */
    public static function parse(array $records, DirectoryType $type, string $lang): array
    {
        $tiers = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
            $id = is_string($record['id'] ?? null) ? strtolower($record['id']) : '';

            if (($attributes['type'] ?? null) !== $type->value || !wp_is_uuid($id)) {
                continue;
            }

            $tiers[$id] = [
                'label'  => self::first_label([
                    $attributes['name_' . $lang] ?? null,
                    $attributes['name'] ?? null,
                    $attributes['name_en'] ?? null,
                    $attributes['slug'] ?? null,
                ]) ?? $id,
                'active' => ($attributes['active'] ?? true) !== false,
            ];
        }

        uasort($tiers, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $tiers;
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
