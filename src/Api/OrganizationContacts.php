<?php

declare(strict_types=1);

namespace Wicket\Directory\Api;

use RuntimeException;
use Wicket\Directory\Config\DirectoryConfig;

/**
 * Who each organization on a page lists under Organization Contact: batch
 * requests per page, never one per organization (api-queries.md, "Membership
 * owner" and "Relationship Types contacts on the org card").
 *
 * - Membership Owner: the owners of the organizations' active memberships,
 *   from the `organization_memberships/query` response the caller already
 *   made with `include=owner`. Relationship types play no part: any the
 *   config still holds (chosen for the other source) are ignored.
 * - Relationship Types: one `connections/query` (`include=person`) for every
 *   active relationship of the chosen types (any type when none is chosen).
 * - Either way, one `people/query` (`uuid_in`, `include=emails,phones`) when
 *   the section shows an email or a phone: nested includes don't work.
 *
 * It only collects references and raw resources; EntryMapper turns them into
 * the card's contacts, through ContactResolver.
 *
 * @phpstan-import-type OrgContact from DirectoryConfig
 * @phpstan-import-type OrgContactRef from ResultPage
 */
final class OrganizationContacts
{
    /**
     * Page size of each batch: the MDP's cap. A page of organizations with
     * more rows than this loses the rows past it.
     */
    public const PAGE_SIZE = 2000;

    /**
     * The most people one card lists. "Any type" on a large organization
     * could otherwise list its whole staff.
     */
    public const MAX_PER_ORG = 10;

    /**
     * @param object $client API client (wicket_api_client()), with post().
     */
    public function __construct(private readonly object $client) {}

    /**
     * Load the contacts of a page of organizations.
     *
     * @param list<string>              $orgs        The page's organization UUIDs.
     * @param OrgContact                $settings    The card's Organization Contact settings.
     * @param array<string, mixed>|null $memberships The page's `organization_memberships/query`
     *                                               response with `include=owner`. Needed for
     *                                               the Membership Owner source.
     * @param list<string>              $tiers       The directory's tier UUIDs (lower case); empty
     *                                               for any. Only those memberships' owners count.
     *
     * @throws RuntimeException When a request fails or its response isn't a JSON:API list.
     *
     * @return array{contacts: array<string, list<OrgContactRef>>, people: list<array<string, mixed>>, included: list<array<string, mixed>>}
     */
    public function load(array $orgs, array $settings, ?array $memberships, array $tiers = []): array
    {
        $orgs = array_values(array_unique(array_filter($orgs, static fn (mixed $id): bool => is_string($id) && $id !== '')));

        if ($orgs === []) {
            return ['contacts' => [], 'people' => [], 'included' => []];
        }

        if ($settings['source'] === DirectoryConfig::ORG_CONTACT_RELATIONSHIP) {
            $types = $settings['relationship_types'];
            $response = $this->connections($orgs, $types);
            $people = self::people(is_array($response['included'] ?? null) ? $response['included'] : []);
            $contacts = array_map(
                static fn (array $refs): array => self::sorted($refs, $people, $types),
                self::connection_contacts($response, $orgs, $types),
            );
        } else {
            $memberships ??= [];
            $contacts = self::owners($memberships, $orgs, $tiers);
            $people = self::people(is_array($memberships['included'] ?? null) ? $memberships['included'] : []);
        }

        $contacts = array_map(
            static fn (array $refs): array => array_slice($refs, 0, self::MAX_PER_ORG),
            $contacts,
        );

        $wanted = [];

        foreach ($contacts as $refs) {
            foreach ($refs as $ref) {
                $wanted[$ref['person']] = true;
            }
        }

        $people = array_intersect_key($people, $wanted);
        $included = [];

        if ($wanted !== [] && ($settings['email']['show'] || $settings['phone']['show'])) {
            [$people, $included] = $this->contact_records(array_keys($wanted));
        }

        return [
            'contacts' => $contacts,
            'people'   => array_values($people),
            'included' => $included,
        ];
    }

    /**
     * Every distinct owner of each organization's active memberships.
     *
     * When the directory is limited to tiers, only the owners of memberships
     * in those tiers count, as on the tier line. Otherwise every owner does.
     * Newest membership first (`starts_at`).
     *
     * @param array<string, mixed> $response `organization_memberships/query` with `include=owner`.
     * @param list<string>         $orgs     The page's organization UUIDs.
     * @param list<string>         $tiers    Tier UUIDs (lower case); empty for any.
     *
     * @return array<string, list<OrgContactRef>> Keyed by organization UUID, with no types.
     */
    public static function owners(array $response, array $orgs, array $tiers): array
    {
        $rows = array_values(array_filter(is_array($response['data'] ?? null) ? $response['data'] : [], 'is_array'));

        usort($rows, static fn (array $a, array $b): int => strcmp(
            self::text($b['attributes']['starts_at'] ?? null),
            self::text($a['attributes']['starts_at'] ?? null),
        ));

        $wanted = array_flip($orgs);
        $allowed = array_flip($tiers);
        $owners = [];

        foreach ($rows as $row) {
            $org = $row['relationships']['organization']['data']['id'] ?? null;
            $owner = $row['relationships']['owner']['data']['id'] ?? null;
            $tier = $row['relationships']['membership']['data']['id'] ?? null;

            if (!is_string($org) || !isset($wanted[$org]) || !is_string($owner) || $owner === '') {
                continue;
            }

            if ($allowed !== [] && (!is_string($tier) || !isset($allowed[strtolower($tier)]))) {
                continue;
            }

            $owners[$org][$owner] = ['person' => $owner, 'types' => []];
        }

        return array_map('array_values', $owners);
    }

    /**
     * One `connections/query` for active person ⟷ organization relationships,
     * with each one's person (name and job title).
     *
     * @param list<string> $orgs  Organization UUIDs.
     * @param list<string> $types Relationship type slugs; empty for any.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, mixed>
     */
    private function connections(array $orgs, array $types): array
    {
        $filter = [
            'connection_type_eq'   => 'person_to_organization',
            'organization_uuid_in' => array_values($orgs),
            'active_eq'            => true,
        ];

        if ($types !== []) {
            $filter['resource_type_slug_in'] = $types;
        }

        $query = ['page' => ['size' => self::PAGE_SIZE], 'include' => 'person'];

        return $this->post('connections/query?' . http_build_query($query), $filter);
    }

    /**
     * The people's emails and phones: one `people/query`.
     *
     * @param list<string> $ids Person UUIDs.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array{array<string, array<string, mixed>>, list<array<string, mixed>>} The people keyed by
     *                                                                                UUID, and their records.
     */
    private function contact_records(array $ids): array
    {
        $query = http_build_query(['page' => ['size' => self::PAGE_SIZE], 'include' => 'emails,phones']);
        $response = $this->post('people/query?' . $query, ['uuid_in' => $ids]);

        return [
            self::people($response['data']),
            array_values(array_filter(is_array($response['included'] ?? null) ? $response['included'] : [], 'is_array')),
        ];
    }

    /**
     * Send a query.
     *
     * @param string               $path   Endpoint with its query string.
     * @param array<string, mixed> $filter Ransack filter.
     *
     * @throws RuntimeException When the response isn't a JSON:API list.
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $filter): array
    {
        $response = $this->client->post($path, ['json' => ['filter' => $filter]]);

        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Unexpected response from ' . strtok($path, '?') . '.');
        }

        return $response;
    }

    /**
     * The people with a qualifying relationship to each organization.
     *
     * A person with several (e.g. Employee and Primary Contact) is listed
     * once, with every type.
     *
     * @param array<string, mixed> $response `connections/query` response.
     * @param list<string>         $orgs     The page's organization UUIDs.
     * @param list<string>         $types    The chosen types; empty for any. Rows of other types are
     *                                       ignored, in case the filter wasn't applied.
     *
     * @return array<string, list<OrgContactRef>> Keyed by organization UUID.
     */
    private static function connection_contacts(array $response, array $orgs, array $types): array
    {
        $wanted = array_flip($orgs);
        $allowed = array_flip($types);
        $contacts = [];

        foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $row) {
            if (!is_array($row) || ($row['attributes']['active'] ?? true) === false) {
                continue;
            }

            $org = $row['relationships']['organization']['data']['id'] ?? null;
            $person = $row['relationships']['person']['data']['id'] ?? null;
            $type = self::text($row['attributes']['type'] ?? null);

            if (!is_string($org) || !isset($wanted[$org]) || !is_string($person) || $person === '') {
                continue;
            }

            if ($allowed !== [] && !isset($allowed[$type])) {
                continue;
            }

            $contacts[$org][$person] ??= ['person' => $person, 'types' => []];

            if ($type !== '' && !in_array($type, $contacts[$org][$person]['types'], true)) {
                $contacts[$org][$person]['types'][] = $type;
            }
        }

        return array_map('array_values', $contacts);
    }

    /**
     * One organization's Relationship Types contacts in display order.
     *
     * By the first of their types in the admin's order, then by family and
     * given name. The sort is stable, so ties keep the API's order.
     *
     * @param list<OrgContactRef>                 $refs   Contacts.
     * @param array<string, array<string, mixed>> $people `people` resources by UUID.
     * @param list<string>                        $types  The chosen types, in the admin's order.
     *
     * @return list<OrgContactRef>
     */
    private static function sorted(array $refs, array $people, array $types): array
    {
        $rank = array_flip($types);
        $key = static function (array $ref) use ($people, $rank): array {
            $ranks = array_map(static fn (string $type): int => $rank[$type] ?? PHP_INT_MAX, $ref['types']);
            $attributes = $people[$ref['person']]['attributes'] ?? [];

            return [
                $ranks === [] ? PHP_INT_MAX : min($ranks),
                strtolower(self::text($attributes['family_name'] ?? null)),
                strtolower(self::text($attributes['given_name'] ?? null) ?: self::text($attributes['full_name'] ?? null)),
            ];
        };

        usort($refs, static fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $refs;
    }

    /**
     * The `people` resources in a list, keyed by UUID.
     *
     * @param array<mixed> $records Resources, e.g. a response's `included`.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function people(array $records): array
    {
        $people = [];

        foreach ($records as $record) {
            if (is_array($record) && ($record['type'] ?? null) === 'people' && is_string($record['id'] ?? null)) {
                $people[$record['id']] ??= $record;
            }
        }

        return $people;
    }

    /**
     * A trimmed string attribute.
     *
     * @param mixed $value Raw value.
     *
     * @return string '' for anything that isn't a string.
     */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
