---
title: "Filter Tickets"
audience: [developer, agent]
updated: 2026-12-09
---

# `wicket-wp-directory` filter tickets

Build tickets for the request **"Filters - Missing ability to certain details as filters"**. Today the Refine Results panel offers enum data fields, the organization type (organization directories) and the group type (group directories). The request asks for more. IDs are `F.{n}`. Refer to a ticket by its ID, e.g. "let's do ticket F.4". The same IDs prefix the subtasks of the Asana task **WWID-3196** (`[Directory F.4] …`), where the dependencies are linked too.

There is no approved plan for this work. These tickets are the scope. Settle open questions in the ticket that raises them, and record the outcome here.

Every ticket must stay backwards compatible. Existing directories, their saved config, their block attributes and their GET params keep working unchanged, and a saved directory renders the same until an admin adds one of the new filters. Unit tests go in `qa/tests/Unit/Directory/` with each ticket, as in the MVP and Phase 2.

Keep the **Status** column current: `To do`, `In progress`, `Done`.

## The request, mapped

| Ask | Ticket |
|---|---|
| Membership tiers, for all directories | [F.1](#f1) |
| Membership status (when the directory isn't limited to active members) | [F.2](#f2) |
| Organization types, for organization directories | **Already built.** Filters tab → Select a Field → Organization → *Organization type* (`DirectoryMetaBoxes::facet_choices()`). Ask the reporter what they couldn't find before doing anything |
| Groups: group roles, active status (when set to All) | [F.5](#f5) (group directories), [F.4](#f4) (roles on individual directories) |
| Conditional and repeater data fields can't be selected | [F.3](#f3) |
| Filter people by their active role in groups of a type (CRA's "Committees") | [F.4](#f4) |
| An easy way for developers to add groups as filters | [F.6](#f6) |

## Index

| ID | Ticket | Depends on | Status |
|---|---|---|---|
| F.0 | [API spike: filters](#f0) | — | Done |
| F.1 | [Membership tier filter](#f1) | F.0 | Done |
| F.2 | [Membership status filter](#f2) | F.1 | Done |
| F.3 | [Data-field picker: conditional fields, repeater subfields, yes/no fields](#f3) | F.0 | Done |
| F.4 | [Group filters on individual directories: group, role, group type](#f4) | F.1 | Done |
| F.5 | [Group directory filters: group status, member status, member role](#f5) | F.1 | Done |
| F.6 | [`wicket_directory/facets`: custom filters from code](#f6) | F.1 | Done |
| F.7 | [Acceptance: compatibility, theme check, docs and Atlas](#f7) | F.1–F.6 | Done |

## Shared design

These rules apply to every ticket below. F.1 builds the shared parts; later tickets add to them.

**New facet sources.** A facet is `{source, schema_key, field, label}` (`DirectoryConfig` `Facet`). Each new filter is a new `source`. Its key (`RequestParams::facet_key()`) is the source name. A data field's key always contains `__`, so the two never clash. Like `org_type` today, each source appears at most once per facet list.

| Source | Individual | Organization | Group list | Member list | Ticket |
|---|---|---|---|---|---|
| `data_field` | ✔ | ✔ | — | ✔ | built; F.3 widened it |
| `org_type` | — | ✔ | — | — | built |
| `group_type` | — | — | ✔ | — | built |
| `tier` | ✔ | ✔ | — | ✔ | F.1 |
| `membership_status` | ✔ when not active-only | ✔ when not active-only | — | open | F.2 |
| `member_group`, `group_role`, `member_group_type` | ✔ | — | — | — | F.4 (built; `group` was renamed, see its outcome) |
| `group_status` | — | — | ✔ when Group status is All | — | F.5 (built) |
| `member_status`, `member_role` | — | — | — | ✔ (`member_status` when Group member status is All) | F.5 (built) |

**Per-facet settings.** Some sources need a setting, e.g. which group types the Group filter lists. Add an optional `settings` array to `Facet` (default `[]`), sanitized per source. Saved facets without it read back unchanged.

**Choices** come from the MDP, never from the result set (`FacetOptions`, one method per source). Labels load through `EnumLabels` and go in its per-language transient (`labels_cache_ttl`). `RequestParams` keeps only allowed values, as it does today.

**Query.** Each builder emits only keys verified in [api-queries.md](api-queries.md#filters-f0). When eligibility and a filter use the same key, send the intersection as one key, as `OrganizationQueryBuilder::org_types()` does. An empty intersection means the query matches nothing (`DirectoryQuery` `matches_nothing`), never "no condition".

**Admin.** The Filters tab's Select a Field picker gains groups for the new sources ("Membership", "Groups"). A source that doesn't apply to the directory type, or to its current settings (e.g. `membership_status` on an active-only directory), isn't offered. A saved facet that no longer applies shows as unavailable, as a missing data field does today.

**Visitors.** `parts/filters.php` renders every source with the same checkbox markup. Default headings and option labels are visitor strings: give them a context (`_x`), add Canadian French to the `.po`, and rebuild (AGENTS.md, Translations).

**Hooks.** `query_args` sees the new keys. Nothing else changes for existing callbacks. F.6 adds `wicket_directory/facets` (custom facets from code).

## 0. API spike

<a id="f0"></a>

### F.0 — API spike: filters

Verify, against the staging MDP, every key F.1–F.5 needs, with a no-match check (→ 0) and a plausible positive. Record the results in [api-queries.md](api-queries.md).

**Outcome (2026-12-06):** see [api-queries.md, Filters](api-queries.md#filters-f0). In short:

- **Tiers:** the existing eligibility keys work as filters. Tier and `status_eq: Active` match the same membership row.
- **Membership status:** `status_eq: Active` is fine. Every way to say "not active" has a catch:
  - `status_eq: Inactive` also matches records that never had a membership, and active people who have an old row.
  - `status_not_eq: Active` is the exact complement on people, but not on organizations.
  - `status_not_eq: Active` combined with a tier is an **HTTP 500**.
  F.2 has to choose an approach.
- **Groups on people:**
  - `group_members_group_uuid_in`, `group_members_resource_type_slug_in` and `group_members_group_resource_type_slug_in` (new) all work with `group_members_active_eq: true`, and match the right people for every group type and role on staging.
  - **`group_members_active_eq: true` alone is wrong** (187 people; 9 actually have an active row). Never send it without one of those three keys.
  - Same-row matching for group type + active is consistent with every staging case, but staging has no person who could tell a row mismatch apart.
- **Data fields:** a conditional field is filtered by its normal path (`data_fields.license_details.value.licensingBody`). A repeater subfield is filtered by a dotted path (`data_fields.insurance.value.insurrepeat.insuropt`). Booleans were already verified.

## 1. Membership

<a id="f1"></a>

### F.1 — Membership tier filter

**Depends on:** F.0

Visitors filter by membership tier on individual and organization directories and on a group directory's member list. This ticket also builds the shared plumbing for new facet sources (see [Shared design](#shared-design)).

- Source `tier`. Choices: the tiers of the listed type (`individual` for people and member lists, `organization` for orgs) from `GET memberships`, labelled `name_{lang}`. When the directory is limited to tiers (`eligibility.membership_ids`), offer only those. Load them through a new `EnumLabels` loader, so the labels share its per-language transient. `Admin\MembershipTiers` already loads the same list for the admin; share the parsing, not the request.
- Query: one key, the eligibility tiers narrowed by the selection.
  - People and member lists: `membership_people_membership_uuid_in`.
  - Organizations: `membership_entries_membership_uuid_in`.
  - With Active members only, the tier and status keys match the same row, so the filter means "active in tier X".
- Admin: "Membership › Membership tier" in the picker.
- Visitor strings: default heading "Membership tier".

**Open question:**

- Without Active members only, the tier key alone matches a membership in any status, so lapsed members show up under "Full Member". **Recommended:** the tier filter always adds `status_eq: Active`, because that is what visitors read "Full Member" as. Settle this together with F.2, because of the 500 noted there.
- Should inactive tiers (`attributes.active: false`) be offered? **Recommended:** no, unless the directory is limited to them.

**Acceptance criteria:**

- Eligibility tiers and the facet send one intersected key. An empty intersection matches nothing.
- Existing directories, configs and GET params are unchanged.
- Unit tests: config sanitize (source per type), choices (narrowed, labels, failed load), query keys for both types and the member list, `parts/filters.php`.

**Outcome (2026-12-07):**

- **Open questions, settled as recommended:**
  - A tier pick always adds `{association}_status_eq: Active`, so "Full Member" means a current one, active-only directory or not. With nothing picked, the query is what it was. F.2 must revisit this: a "not active" status pick can't combine with it (and `status_not_eq` + a tier is the HTTP 500).
  - Visitors see only active tiers (`attributes.active`). A directory limited to tiers offers exactly those, inactive ones included, because the admin chose them.
- **Shared plumbing built:**
  - `RequestParams::facet_key()` is the source for every source but `data_field`.
  - `DirectoryConfig::sanitize_facets()` takes `tier` on individual and organization directories and on member lists, and drops it from group lists.
  - `FacetOptions::for_facet()` takes the listed type (`Individual` for a member list).
  - `QueryBuilder::membership_conditions()` holds the eligibility status and tiers plus the facet. Person, organization and member list queries all use it.
  - The picker gets a "Membership" group.
  - The per-facet `settings` key from [Shared design](#shared-design) isn't built: no F.1 source needs it. F.4 adds it.
- **Tiers** load through the new `Api\MembershipTierList`: `fetch()` reads every page and `parse()` gives UUID => label and active.
  - `Admin\MembershipTiers` and the new `EnumLabels::tiers(type, lang, active_only)` share it, each with its own request.
  - Tier labels go in the label transient (`tiers:{type}[:active]`).
- **Visitor string:** "Membership tier" (`label`), fr_CA "Catégorie d'adhésion".
- **Verified on staging** through the builders and `FacetOptions`:
  - 30 active individual tiers and 21 active organization tiers are offered.
  - "Full Member" → 9 people, whether or not the directory is active-only (F.0: 9 active, 13 in any status).
  - Organization "Test Org Tier B" → 6.
- **Tests:** `qa/tests/Unit/Directory/TierFilterTest.pest.php`.
  - Three `DirectoryFiltersBoxTest` cases no longer assume the picker has no Membership group. They pass with and without F.1.

<a id="f2"></a>

### F.2 — Membership status filter

**Depends on:** F.1

Visitors filter by membership status on directories that aren't limited to active members (`require_active_membership` off).

- Source `membership_status`. Not offered, and ignored if saved, while Active members only is on.
- Choices: **Active** and **Not active**. Both selected = no condition.
- Active: `membership_people_status_eq` / `membership_entries_status_eq: 'Active'` (verified).

**Decision needed: how to send "Not active".** The F.0 findings rule out the obvious keys:

| Approach | People | Organizations | With a tier |
|---|---|---|---|
| `status_eq: 'Inactive'` | ✘ 151: includes 108 never-members and active people with an old row | ✘ 19,944 of 19,952 | — |
| `status_not_eq: 'Active'` | ✔ the exact complement (122 = 191 − 69, includes never-members) | ✘ not the complement (19,944 + 24 > 19,952) | ✘ **HTTP 500** |
| `uuid_not_in` the active records' UUIDs | ✔ | ✔ | ✔ (UUIDs of the records active in those tiers) |

**Recommended: `uuid_not_in`**, the pattern the member list's Inactive mode already uses (P2.3):

- One `person_memberships/query` (or `organization_memberships/query`) with `status_eq: 'Active'` (plus `membership_uuid_in` when tiers apply), `page[size]=2000`, cached with the page.
- Past 2000 rows, show the list as unavailable rather than wrong.
- Before building, verify `membership_uuid_in` on those two endpoints (F.0 didn't).

Ask the reporter:

- Does "Not active" include records that **never had** a membership? Add `membership_people_id_null: false` / `membership_entries_id_null: false` (recognised in F.0) to leave them out. That makes the option "Former member".
- Should the filter exist on a group directory's member list?

**Acceptance criteria:**

- Never sends `status_not_eq` together with a tier key.
- Not active never lists a record that holds an active membership (in the selected tiers).
- Unit tests for the choices, both options alone and with tiers, the cap, and the admin's conditional offer.

**Outcome (2026-12-07):**

- **Decisions** (Alex, 2026-12-07; the reporter wasn't asked):
  - "Not active" means **former members**: a membership, none active now. Records that never had one stay out (`*_id_null: false`). On staging that's 14 people instead of 122, and 6 organizations instead of 19,928.
  - **With a tier**, "Not active" means not active *in that tier*: held it, not active in it now, even if active in another tier. This mirrors "Active + tier".
  - **Member lists** offer the filter too. Their "Only list active members" isn't a thing, so it always applies there.
  - **Both** options picked = any membership: Active ∪ Not active. That's `*_id_null: false`, or the tier key alone.
  - This revisits F.1's rule. A tier pick alone still means active in it. With a status picked, the status decides.
- **"Not active" is sent as `uuid_not_in`**, as recommended:
  - `QueryBuilder::inactive_lookup()` gives the `{person|organization}_memberships/query` filter: `status_eq: Active`, plus `membership_uuid_in` for the picked or eligible tiers.
  - `DirectoryRepository::active_members()` runs it. It reads 2000 rows per page (a person can have several active rows: staging has 174 rows for 69 people). It reads at most 5 pages (`ACTIVE_MEMBERS_MAX_PAGES`, 10,000 rows); past that, the page shows as unavailable. The UUIDs are cached like a page.
  - `excluding()` hands them to the builder. `status_not_eq` is never sent.
  - A member list with Group Member Status Inactive merges both exclusion lists into one `uuid_not_in`.
- **Config:** `membership_status` (values `active`, `inactive`) is allowed where `tier` is.
  - `DirectoryConfig::offers_membership_status(members)` says when it applies.
  - A saved facet is kept on an active-only directory, but not offered (`FacetOptions` gives no choices) and not sent.
- **Admin:**
  - "Membership › Membership status" is in the picker.
  - On a directory's own list, the script hides the choice while "Only list active members" is ticked, and a saved row says it isn't shown.
  - Without the script, the choice stays, and the setting still decides.
- **Visitor strings:** heading "Membership status" ("Statut d'adhésion"); options "Active" ("Actif", existing) and "Not active" ("Non actif"). The options live in `FacetOptions`, which `TranslationsTest` now scans.
- **Verified** with `wp eval` against staging, through `DirectoryRepository` (uncached). See [api-queries.md](api-queries.md#membership-status) for the keys.

  | Pick | People | Organizations |
  |---|---|---|
  | Active | 69 | 24 |
  | Not active | 14 | 6 |
  | Both | 83 | 30 |
  | Full Member / Test Org Tier B | 9 | 6 |
  | That tier + Not active | 4 | 2 |
  | That tier + both | 13 | 8 |

- **Tests:** `qa/tests/Unit/Directory/MembershipStatusFilterTest.pest.php`. One `TierFilterTest` case now checks the picker's tier entry only.
- **Not checked:** the admin script in a browser.

## 2. Data fields

<a id="f3"></a>

### F.3 — Data-field picker: conditional fields, repeater subfields, yes/no fields

**Depends on:** F.0

The picker offers only top-level enum fields. On staging that hides `license_details.licensingBody`, which is inside `dependencies → haveLicense → oneOf`. It also hides every repeater (`insurance.insurrepeat`, `eduhistory.courserepeat`, `education_details.entries`, `organization_operational_information.inactivityPeriods`) and every yes/no field (`haveLicense`, `includedir`, `warehouse`, `isActive`).

- **Conditional fields.**
  - `Admin\SchemaFields` also reads properties defined inside the schema's `dependencies`, `oneOf`, `anyOf`, `allOf` and `if` / `then` / `else` branches (top level of the schema only).
  - A top-level definition wins: `haveLicense` stays a boolean although its branches redefine it as `enum: [false]` / `[true]`.
  - A field defined in several branches gets the union of their enums.
  - `EnumLabels::data_field()` finds enums and labels in the same places.
  - The stored value is at the normal path, so the query doesn't change.
- **Repeater subfields.**
  - An array of objects offers each item property that has an enum, as "Schema › Repeater › Subfield".
  - Query path: `data_fields.{schema}.value.{field}.{sub}` (verified).
  - It matches if any repeater row holds the value. Two subfield filters can't be tied to the same row; say so in the picker's help text.
  - Labels come from the item's `enumNames` / `ui_schema.{field}.items.{sub}.ui:i18n`.
  - Date, text and number subfields aren't offered: a checkbox list needs known values.
- **Reference format.** Today a data-field reference is `"schema_key.field"`, split on the one dot, and its facet key is `{schema_key}__{field}`.
  - Add a `sub` part: `"schema_key.field.sub"` in the picker, and a `sub` key on the facet (default `''`).
  - The facet key gains a separator identifiers can't hold, so keys stay unique and survive PHP's GET name mangling (no dots or spaces).
  - Two-part references and existing facet keys stay exactly as they are.
- **Yes/no fields.**
  - Boolean fields are offered as facets with the choices Yes and No, sent as `true` / `false` (verified).
  - On the opt-in field, the existing opt-in rule applies (`QueryBuilder::search_query()`).
  - Visitor strings: "Yes", "No" (context `value`).
- **Card pickers are unchanged.** `SchemaFields::for_type()` feeds the card and Advance pickers too, and `EntryMapper` shows nothing for booleans and repeaters. Give the facet picker its own list, or a flag the card pickers skip, so no new field reaches a card picker.

**Acceptance criteria:**

- Staging's `licensingBody`, `insurrepeat › insuropt`, `haveLicense` and `includedir` are offered, and each one filters.
- Existing facets, their GET params and the card pickers are unchanged.
- Unit tests: `SchemaFields` (each branch keyword, precedence, enum union, repeaters, booleans), `EnumLabels`, reference sanitize (two and three parts), facet keys, query paths.

**Outcome (2026-12-08):**

- **`Data\SchemaProperties`** (new) reads a schema's fields for the picker and for labels alike:
  - `all()` gives the top-level properties first, then fields found only in branches. `find(schema, field, sub)` gives one definition.
  - Branches: schema-valued `dependencies` (property-list dependencies are skipped), `oneOf` / `anyOf` / `allOf`, `if` / `then` / `else`, nested up to 8 levels.
  - A top-level definition wins. A field defined in several branches gets the union of their enums, with `enumNames` kept in step.
  - `subfields()` = a repeater's `items.properties`; `type()` = the first non-null type; `enum()` = `{values, names}` from `enum` or `items.enum`.
- **Picker:** `SchemaFields::for_facets(type, lang)` is the Filters tab's own list. `for_type()` and the card and Advance pickers are unchanged.
  - Entries are keyed `field` or `field.sub`, each with `kind` text | list | **boolean**.
  - A repeater's enum subfields show as "Repeater › Subfield". Its heading defaults to the subfield's label.
  - The Filters tab offers enum fields and yes/no fields. Date, text and number subfields aren't offered.
  - Help text: a repeater filter matches when any row holds a chosen value; two repeater filters can each match a different row.
- **Reference and key:**
  - The picker posts `"schema.field.sub"`, and a facet stores `sub` only when it has one, so two-part facets save exactly as before.
  - The facet key is `{schema}__{field}~{sub}`. `~` can't be in an identifier, and PHP keeps it in GET names. Existing keys don't change.
- **Query:** `data_fields.{schema}.value.{field}.{sub}` for a subfield.
  - Yes/no picks are sent as the strings `'true'` / `'false'`. The MDP matches them against stored booleans, and the allow-list stays string-only.
  - On the opt-in field, the opt-in rule applies as before.
- **Labels:**
  - `EnumLabels::data_field(schema, field, lang, sub)` falls back to the schema through `SchemaProperties` when the base helper has no map. That happens always for a subfield, and for a branch-only field the helper misses.
  - Label order: `ui:i18n` in the visitor's language, then in the site's language, then `enumNames`, then English, then the key. A subfield's ui is `ui_schema.{field}.items.{sub}`.
  - `EnumLabels::is_boolean()` tells yes/no fields apart. Its answer is kept in the per-language label transient. Nothing is stored when the schemas fail to load.
- **Visitor strings:** "Yes" ("Oui") and "No" ("Non"), context `value`, in `FacetOptions`.
- **Verified** with `wp eval` against staging, through `FacetOptions` and `DirectoryRepository` (uncached):

  | Facet | Choices | Pick → results |
  |---|---|---|
  | `license_details.licensingBody` (conditional) | 11 | Department of Yukon Services → 1 |
  | `insurance.insurrepeat › insuropt` (repeater) | 3 (Insurance Option 1–3) | opt1 → 3, opt3 → 1 |
  | `license_details.haveLicense` (yes/no) | Yes, No | Yes → 3, No → 1, both → 4 |
  | `org_general.includedir` (organizations, yes/no) | Yes, No | Yes → 3, No → 1 |

  New picker entries on staging:
  - individuals: `insurrepeat › insuropt`, `haveLicense`, `licensingBody`;
  - organizations: `warehouse`, `includedir`, `isActive`.
- **Tests:** `qa/tests/Unit/Directory/DataFieldFacetTest.pest.php`.
- **Not checked:** the admin picker in a browser.

## 3. Groups

<a id="f4"></a>

### F.4 — Group filters on individual directories: group, role, group type

**Depends on:** F.1

People filtered by their **active** group membership. CRA's "Committees" filter is the Group source with its group type set to the committee type.

- **Group** (`group`).
  - Setting: the group types to list (empty = all).
  - Choices: the active groups of those types (`groups/query`, `resource_type_slug_in` + `active_eq: true`, 2000, sort `name_{lang}`), labelled `name_{lang}`, cached in the labels transient. Three staging groups have empty names, so give unnamed groups a fallback label or leave them out.
  - Query: `group_members_group_uuid_in`.
- **Role** (`group_role`).
  - Setting: the roles to offer (empty = all).
  - Choices: `EnumLabels::group_member_roles()`.
  - Query: `group_members_resource_type_slug_in`.
- **Group type** (`member_group_type`).
  - Setting: the types to offer (empty = all).
  - Choices: `EnumLabels::group_types()`.
  - Query: `group_members_group_resource_type_slug_in` (new in F.0).
- **Active is always on.** When any of the three is selected, add one `group_members_active_eq: true`. **Never send it alone**: on its own it returns nearly every person (F.0).
- **They combine on one row.** All `group_members_*` keys match the same group member row, so "Role: Chair" + "Group: Board" means "active chair of the Board". That's the reading we want. It also means two Group facets (Committees and Communities) would ask for one row in both, which returns nothing. Hence one facet per source.
- Admin: a "Groups" picker group; the facet row shows its setting as a chip picker (`views/chip-picker.php`, choices from `Admin\Groups` / `Admin\ResourceTypes`).
- Visitor strings: default headings "Group", "Group role", "Group type".

**Open questions:**

- CRA lists **groups**. Does the reporter also want group types or roles as visitor filters, or only as the Group filter's setting? Build all three only if asked; Group alone covers CRA.
- If a client needs two independent group filters (any active committee row AND any active community row), F.6's hook covers it until there's a second request.
- Before release, check same-row matching on a tenant with a person who has an inactive row in a group of type A and an active row in type B (staging has none), or with fixtures.

**Acceptance criteria:**

- On staging: Group (board groups) → the 3 people `group_members/query` finds; Role: Member → 6.
- `group_members_active_eq` never appears without one of the three keys.
- Unit tests: settings sanitize, choices (types, empty names, failed load), the query keys alone and combined, admin rows.

**Outcome (2026-12-08):**

- **Scope:** all three filters (Alex, 2026-12-08). Each is optional per directory.
- **Sources:** `member_group`, `group_role` and `member_group_type` (`DirectoryConfig::GROUP_FACETS`).
  - **`group` was renamed `member_group`.** A facet's GET param is `wd{ID}_{source}`, and `wd{ID}_group` already picks a group directory's member list (`RequestParams::GROUP_PARAM`).
  - **Individual directories only**, never a member list (a member list is already one group's members, and its `group_members_group_uuid_eq` would share the row). `sanitize_facets()` drops them anywhere else.
- **Per-facet settings:** built as planned (Shared design), as `settings: {types: [...]}`.
  - Only the group facets carry it, always, so other facets read back with exactly their keys.
  - `types` = group type slugs (Group, Group type) or role slugs (Group role); empty = all.
- **Choices** (`FacetOptions`):
  - Group: `EnumLabels::groups(lang, types)`. One `groups/query` per language (`active_eq: true`, 2000, sorted by `name_{lang}`). Names and types are both kept in the label transient (`groups:active`, `groups:active:types`).
  - **Unnamed groups are left out:** visitors couldn't tell them apart. Staging's three nameless board groups don't show.
  - Group role and Group type: `EnumLabels::group_member_roles()` / `group_types()`, narrowed to the setting, in API order.
  - A failed group load gives no choices, so the filter is hidden. It is logged and not stored.
- **Query** (`QueryBuilder::group_member_conditions()`, sent by `PersonQueryBuilder` after the membership keys):
  - one key per picked filter, plus `group_members_active_eq: true`;
  - nothing at all when none is picked. The active flag never goes alone.
- **Admin:**
  - The picker has a "Groups" group (Group, Group role, Group type).
  - A group row holds its setting as a chip picker ("Group types to list", "Roles to offer", "Group types to offer"; none = all). A saved slug Wicket no longer has stays listed.
  - New rows are cloned from a `<template>` per source. `admin.js` starts their chip picker (`wicketDirectoryChips()`) and renumbers `[settings][types][]` with the row.
  - Help text explains the one-row match.
  - Checked with jsdom against the real view: add, tick, untick, move and remove post the right names.
- **Visitor strings:** headings "Group" ("Groupe"), "Group role" ("Rôle dans le groupe"), "Group type" (existing, "Type de groupe").
- **Verified** with `wp eval` against staging, through `FacetOptions` and `DirectoryRepository` (uncached):

  | Pick | People |
  |---|---|
  | Group: Test Group (board) | 3 |
  | Group: Group Test 1 (committee) | 1 |
  | Group role: Member | 6 |
  | Group role: Chair | 0 (both chairs' rows are inactive) |
  | Group type: Board | 3 |
  | Group type: Working Group | 5 |
  | Group type: Board + Group role: Member | 0 (same row) |

  The board groups' `group_members_group_uuid_in` + active → 3 and Member + active → 6, the same people `group_members/query` finds.
- **Tests:** `qa/tests/Unit/Directory/GroupFilterTest.pest.php`. `DirectoryFiltersBoxTest`, `TierFilterTest` and `MembershipStatusFilterTest` now ignore the new picker group and templates.
- **Not checked:**
  - the admin screen in a real browser (the local site's certificate isn't trusted by the browser pane);
  - the open same-row case (an inactive row in one type, an active row in another), which staging can't show.

<a id="f5"></a>

### F.5 — Group directory filters: group status, member status, member role

**Depends on:** F.1

- **Group status** (`group_status`, group list). Offered only when Group status is All.
  - Choices: Active, Inactive.
  - Query: `active_eq: true` / `false`. Both selected = no key.
  - No inactive group exists on staging; check Inactive with fixtures.
- **Member status** (`member_status`, member list `member_facets`). Offered only when Group member status is All.
  - Choices: Active, Inactive.
  - Query: Active = `group_members_active_eq: true`. That's safe here, because the member list always sends `group_members_group_uuid_eq`.
  - Inactive = `uuid_not_in` the group's active people. The member list's Inactive mode already fetches them (`RosterQueryBuilder`), so reuse that request and its cap.
  - Both selected = no condition.
- **Member role** (`member_role`, member list).
  - Choices: `EnumLabels::group_member_roles()`.
  - Query: top-level `group_members_resource_type_slug_in`, same row as the group (P2.0). It sits beside the keyword's role OR group in `g`; check that the two don't clash.
  - This reverses P2.4's "No role facet: the keyword already matches roles". Record that here.
- Visitor strings: "Group status", "Member status", "Role", "Active", "Inactive" (some exist already with a context; reuse them).

**Acceptance criteria:**

- Each filter is ignored when its directory setting isn't All (a saved facet and a hand-written GET param alike).
- Member status Inactive + a role lists former holders of that role only.
- Unit tests for each query branch and the conditional offer.

**Outcome (2026-12-08):**

- **Sources:**
  - `group_status`: a group directory's group list.
  - `member_status` and `member_role`: its member lists (`member_facets`).
  - The status values are `active` / `inactive` (`DirectoryConfig::STATUS_*`).
  - `sanitize_facets()` keeps them only there.
- **Only while All:**
  - `DirectoryConfig::offers_group_status()` / `offers_member_status()` decide whether a status facet applies.
  - When its setting isn't All, a saved status facet is kept, but `FacetOptions` gives it no choices (so it's hidden, and `RequestParams` drops a hand-written param), and the builders ignore its pick anyway.
- **Group status query:** one pick sends `active_eq: true` / `false` (`GroupQueryBuilder`). Both or neither sends no key.
- **Member status query:**
  - `RosterQueryBuilder::member_status(config, params)` gives the effective Group Member Status: the setting, or, while it's All, a single pick.
  - The builder and `DirectoryRepository::fetch_roster()` use it. Inactive reuses the Inactive mode's active-people request (`active_people()`), with the same cap and cache.
  - The Group Member card's row lookup follows it too: active rows only when it's Active.
- **Member role query:** a top-level `group_members_resource_type_slug_in`, on the same row as the group and the active flag.
  - Active + Chair = a current chair. Inactive + Chair = someone with a Chair row and no active row in the group: a former chair.
  - With All, any row counts, so a past chair who is still a member is listed, and their card may show their current role.
- **Role filter and keyword:** the keyword's role match (`g`) is ANDed on the same row. A role pick plus a keyword that only matches another role finds nobody: Test Group, Member + "chair" → 0. That's a narrowing, not an error, so it's kept.
- **This reverses P2.4's "No role facet: the keyword already matches roles."** Visitors can now pick a role directly; the keyword still matches roles.
- **Admin:**
  - The picker offers Group › Group status on group lists, and Group membership › Member status | Role on member lists.
  - A status choice carries `needs_all` (`DirectoryMetaBoxes::NEEDS_ALL_GROUP_STATUS` / `_MEMBER_STATUS`, the end of its select's name).
  - `admin.js` hides the choice and shows a saved row's note ("Not shown: Group status isn't All…") while that select isn't All.
  - Without the script, the saved setting decides.
  - Checked with jsdom against the real view.
- **Visitor strings:** headings "Group status" ("Statut du groupe"), "Member status" ("Statut du membre") and "Role" ("Rôle"). The options reuse "Active" / "Inactive" (context `status`).
- **Verified** with `wp eval` against staging, through `DirectoryRepository` (uncached). Staging now has one inactive group and two former Test Group members:

  | Pick | Result | Truth |
  |---|---|---|
  | Group status: Active / Inactive / both | 8 / 1 / 9 groups | 8 / 1 / 9 |
  | Group status Inactive while Group status is Active (hand-written) | 8 (ignored) | — |
  | Test Group: Member status Active / Inactive / both | 3 / 2 / 5 | 3 active, 2 inactive |
  | Test Group: Role Immediate Past Chair | 3 | 3 people with that row |
  | Test Group: Active + Immediate Past Chair | 3 | 3 active rows of it |
  | Test Group: Inactive + Chair / Member / Immediate Past Chair | 1 / 1 / 0 | the former chair, the former member, none |
  | Member status Inactive while Group member status is Active (hand-written) | 3 (ignored) | — |

- **Tests:** `qa/tests/Unit/Directory/GroupDirectoryFilterTest.pest.php`. `GroupAdminTest` ignores the new group status choice.
- **Not checked:** the admin screen in a real browser (the local site's certificate isn't trusted by the browser pane).

## 4. Developers

<a id="f6"></a>

### F.6 — `wicket_directory/facets`: custom filters from code

**Depends on:** F.1

Today a developer can change the query (`query_args`), but a visitor's choice can't reach it:

- `RequestParams` drops unknown GET params.
- `parts/filters.php` shows only configured facets.

So a custom filter means overriding the template and reading `$_GET` by hand. Add a filter that registers custom facets.

- New filters `wicket_directory/facets`, then `wicket_directory/facets_{slug}`.
  - Args: `$facets` (`[]`), `DirectoryConfig`, the directory `WP_Post`, and whether this is a member list.
  - Each entry, keyed by `key` (letters, digits, `_`, `-`):
    - `label`;
    - `options`: a list of `{value, label}`, or a callable that returns one;
    - `query`: `fn (array $args, array $values, DirectoryConfig $config, RequestParams $params): array`.
- Rendered after the configured facets, in the same markup. Hide Filters hides them.
- GET param: `wd{ID}_x-{key}` (`wd{ID}m_x-{key}` on member lists). Values are allow-listed against the options. Clear All, sort and pagination treat it like the other facets.
- The `query` callbacks run before `query_args`. A return that isn't an array is ignored. A `Throwable` is logged and that facet is skipped. The cache key already covers the final query.
- The Developer tab lists the hook (`DeveloperTab::hooks()`; its test scans `src/`) and the registered facets of this directory.
- Docs: AGENTS.md's Key Extension Points, with a short CRA-style example (one group facet with the F.0 keys, including the active-flag rule). Record the new hook in the Atlas package doc as a stable surface.

**Acceptance criteria:**

- A test callback adds a facet that renders, filters, survives paging and sorting, and clears.
- Two blocks on one page don't share custom facet selections.
- Unit tests: sanitize, allow-list, GET params, callback order, error handling, Developer tab.

**Outcome (2026-12-09):**

- **`Query\CustomFacets`** holds a list's custom facets. `collect(config, post, members)` runs `wicket_directory/facets`, then `wicket_directory/facets_{slug}`, with `[]`, the config, the post and `$members`.
  - It runs once per list per render, and not at all while the block hides the filters (`none()`).
  - A callback that throws is logged, and the list gets no custom facets.
- **Sanitizing:**
  - **Keys:** an entry is keyed by its key, or is a list item that names it. Keys hold `[A-Za-z0-9_-]`, at most 64 characters, and **no `__`**: a data field's key always has `__` and its schema key may start with `x-`, so without that rule the two could share a param. The first of a key wins.
  - **Label:** `sanitize_text_field()`, else the key.
  - **Options:** a list of `{value, label}`. Int values become strings; items with no value, an empty value or a repeated value are dropped; a missing label becomes the value.
  - **Options callable:** called once per render, with `$lang` and the config. A `Throwable` is logged and the facet gets no choices, so it isn't shown and no pick of it is kept.
  - **`query`:** kept only when callable. A facet without one still renders, and `query_args` callbacks read its picks with `$params->custom('key')`.
- **Params:** custom facets are facets with source `custom` and `field` = the key. `RequestParams::facet_key()` gives `x-{key}`, so the GET param is `wd{ID}_x-{key}[]`, or `wd{ID}m_x-{key}[]` on a member list.
  - `from_request()` and `for_roster()` take them as a new trailing `custom_facets` argument.
  - Their options join `FacetOptions`' choices, which are the allow-list.
  - Clear All, hidden fields, sort and paging work by prefix, so they needed no change.
- **Query:** `DirectoryRepository::fetch()` and `fetch_roster()` take the `CustomFacets` as a new trailing argument. They pass it to `QueryBuilder::with_custom()`, and `build()` runs the callbacks:
  - after the builder's own filter and before `query_args`;
  - only for picked facets, in registration order;
  - not for a query that matches nothing.
  - A non-array return is ignored. A `Throwable` is logged and only that facet is skipped. The cache key covers the final query.
- **Render:** the view's `facets` is the configured list plus the custom ones, so `parts/filters.php` prints them after the configured facets in the same markup. The registered label is the heading. Visitor strings: none new.
- **Developer tab:**
  - `DeveloperTab::hooks()` lists `wicket_directory/facets` first, scoped.
  - `DeveloperTab::facets()` lists the directory's custom facets, plus a group directory's member-list ones (`has_roster()`), without calling options callables.
  - A "Registered custom filters" panel shows label, key, list and the GET param with a Copy button, and notes a facet with no query callback.
- **Docs:** AGENTS.md Key Extension Points (with the CRA-style Committee example) and the Atlas package doc (`exposes`, `pending` until merged).
- **Verified** on the local stack against staging, through `DirectoryRenderer` with a test callback (Committee: Test Group, Group Test 1):

  | Request | Result |
  |---|---|
  | No pick | 191 people, both checkboxes, no group keys in the query |
  | Test Group / Group Test 1 | 3 / 1 people, the box checked, `group_members_group_uuid_in` + `group_members_active_eq: true` (as F.4's Group filter) |
  | Test Group, page 2, sorted Last Name (Z–A) | "3–3 of 3", the filter kept |
  | An unknown value | 191 (dropped) |
  | Hide Filters on, with a pick | 191, no checkboxes |
  | Another directory's param (`wd1883_x-committee`) | 191 here (it stays a hidden field) |
  | Group directory 1897, Test Group's member list: none / Test Group / Group Test 1 | 3 / 3 / no results |

- **Tests:** `qa/tests/Unit/Directory/CustomFacetsTest.pest.php`. `DeveloperTabTest` now ignores the new hook where it counts hooks.

## 5. Acceptance

<a id="f7"></a>

### F.7 — Acceptance: compatibility, theme check, docs and Atlas

**Depends on:** F.1–F.6

- Saved MVP and Phase 2 directories render the same HTML before and after (as P2.11 did). Pin it with a compatibility unit test.
- Manual check on the local stack against staging: each new filter alone and combined with keyword, location, sort and page 2; a CRA-like directory (Group filter on the committee type).
- Theme check of the Refine Results panel with the new filters: Wicket theme and a default theme, desktop and mobile, the panel collapsed on mobile.
- Docs: this file, api-queries.md, AGENTS.md (architecture, config keys, hooks, translations), README.md, the Atlas package doc.
- Translations rebuilt (`.pot`, `.po`, `.mo`, `.l10n.php`); `TranslationsTest` passes.

**Acceptance criteria:**

- `wicket test unit:directory` passes.
- No breaking change to existing directories.

**Outcome (2026-12-09):**

- **No breaking change to directories saved before the filters.** The plugin at `343511b` (the last commit before F.1) and at `8ded39c` (F.6) were each loaded by hand in `wp eval-file --skip-plugins=wicket-wp-directory` on the local stack, against staging, with the cache off.
  - **HTML.** Five directories were stored as the old code saves them (its own `sanitize()->to_array()`): the P2.11 MVP individual config, directories 1818, 1883 and 1897 as saved today, and 1818 with an Advance template. 56 requests were rendered: default, keyword, location, every facet alone and two picks + keyword + page 2, the last sort, page 2, Hide Filters, and for the group directory its member list (default, keyword, page 2 + sort).
    - 34 renders are the same apart from whitespace.
    - The other 22 differ only by two new filter sections on 1818's config, "Do you have a license?" (a yes/no field) and "Licensing body" (a conditional field). The old code stored those facets but showed nothing for them; showing them is what F.3 added. The old Filters picker never offered such fields, so a directory saved through the admin can't contain them.
  - **Queries.** For four configs with every eligibility key set (active-only, tiers, org types, an opt-in, group status and types, an excluded group, member lists, facets), the old and new code store the same config and send byte-identical API calls for 13 requests (lists and member lists; keyword, location, facet picks, sort, paging, a keyword matching a role).
  - New unit test `FilterCompatibilityTest` pins this, with the captured data in `Support/pre-filter-directories.json`. The configs read back unchanged, get no new filter, survive a save with no changes, and `fetch()` / `fetch_roster()` send the captured calls.
- **Every new filter on the local stack against staging** (`wp eval-file`, cache off, temporary directories deleted afterwards). Each was run alone, then with a keyword, a location, the last sort and page 2 (2 per page). The pick stayed checked every time, and every combination gave at most the filter's own count:

  | Filter | Pick | Alone | + keyword | + location | + sort / page 2 |
  |---|---|---|---|---|---|
  | Membership tier (individual) | Basic Membership Plan | 8 | 6 | 0 | 8 |
  | Membership status (individual) | Not active | 14 | 12 | 0 | 14 |
  | Yes/no field (individual) | Yes | 3 | 2 | 0 | 3 |
  | Conditional field (individual) | the first licensing body | 1 | 0 | 0 | 1 |
  | Repeater subfield (individual) | Insurance Option 1 | 3 | 2 | 1 | 3 |
  | Group (individual) | Test Group | 3 | 2 | 1 | 3 |
  | Group role (individual) | Chair | 0 | 0 | 0 | 0 (no active chair on staging) |
  | Group type (individual) | Board | 3 | 2 | 1 | 3 |
  | Membership tier (organization) | Cascadeable Tier | 1 | 0 | 0 | 1 |
  | Membership status (organization) | Active | 5 | 3 | 1 | 5 |
  | Group status (group list) | Active | 8 | 1 | — | 8 |
  | Member status (Test Group) | Active | 3 | 3 | 1 | 3 |
  | Role (Test Group) | Chair | 1 | 1 | 0 | 1 |

  - **CRA-like directory:** an individual directory with one Group filter, labelled "Committees" and limited to the committee type. It lists Group Test 1, the only named committee on staging, and that pick gives 1 person.
- **Theme check (Wicket theme), in the browser pane on the local stack:**
  - **Desktop (1280 px):** the people directory (1818) with every new filter. Membership tier, Membership status, the yes/no and conditional fields, and Group / Group role / Group type with their long and wrapped labels all match the existing sections: Show more, dividers and the caret. Picking Group: Test Group and applying gives "1–3 of 3", shows the section's "(1)" and keeps the box checked. Also checked: the group list (Group status: Inactive gives "Test group Inactive") and the organization directory (Membership status: Active gives 26, beside Organization Contacts).
  - **Mobile (375 px):** the same people directory with two picks (Test Group + Active gives 2): each new section shows its count, and the panel collapses with "+" to the results. Test Group's member list (Member status: Inactive gives 2) shows Member status and Role under the group header and Back to Directory.
  - **No default theme is installed on the local stack** (only `wicket-wp-theme`, `-v1` and `wicket-child`), so the standalone styling (`.wicket-directory--standalone`) wasn't checked in a browser. The new filters add no CSS to `directory.css`: they use the same markup as the existing facets. Decision (2026-12-09): skip the default-theme check and accept F.7 without it.
- **Admin bug found and fixed:** in the Filters tab, the types chip picker of the Group, Group role and Group type rows (F.4) ran 21 px past the right edge of its row. `.wd-facet__setting` is `flex-basis: 100%` with a 36 px indent in `content-box`; it is now `box-sizing: border-box` (`assets/css/admin.css`; `GroupFilterTest` checks the rule). The rest of the Filters tab (people and group directories) looked right.
- **Docs:** this file; AGENTS.md and README.md (status); the Atlas package doc (the new facet sources and keys in Storage, the filters in its status, the F.7 result) and the MVP plan's artifact line. api-queries.md already has F.0–F.5's keys, and F.6 adds none.
- **Translations:** the `.pot`, `.mo` and `.l10n.php` were rebuilt; `TranslationsTest` passes.
