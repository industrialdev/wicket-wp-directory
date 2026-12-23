# What This Plugin Does

Wicket Directory adds configurable public directories of **Individuals** and **Organizations** from the Wicket member data platform (MDP). Visitors can search, filter, sort and page through them. Admins set up a directory once in WP Admin and place it on any page with the **Wicket Directory** Gutenberg block. It replaces the per-client member-directory page templates that used to live in child themes.

> **Status: in development, no release yet.** The MVP and Phase 2 are built on `main`. The approved MVP plan is `docs/engineering/mvp-plan.md`. Read it before writing code; it is the source of truth for scope, data model and decisions. Phase 2 decisions are in each ticket's Outcome in `docs/engineering/phase-2-tickets.md`. Keep this file current when classes, paths or hooks change.

MVP scope: Individual and Organization directories only. Phase 2 (`docs/engineering/phase-2-tickets.md`) is built: the Group directory type landed in P2.1 (config, query builder, eligibility, data, admin), its card in P2.2, group member lists (Default View, View Members, Back to Directory) in P2.3, the Group Member card with its own card config and facets in P2.4, Organization Contact on the org card (Membership Owner / Relationship Types) in P2.5, Employer on the individual and Group Member cards (Designation = the post-nominal) in P2.6, and the `[col]/{{field}}` merge-tag card template engine (Advance cards: config, render path, field catalog, Standard → template generator) in P2.7, its admin editor (Standard / Advance switch, template textarea, field picker, dirty flag) in P2.8, the Developer tab (Custom code switch, Developer Notes, hook reference, registered custom fields, Custom Code label on All Directories) in P2.9, and the admin live card preview (one card from the unsaved settings, Desktop / Tablet / Mobile, sample record fallback) in P2.10. The Phase 2 acceptance pass (P2.11) ran on 2026-11-19: MVP directories render the same as before Phase 2, and the Phase 2 features work against staging. Its theme check (Wicket and default themes, light and dark, desktop and mobile) found no issues, so Phase 2 is accepted. The filter tickets (`docs/engineering/filter-tickets.md`) are built and accepted (F.7, 2026-12-09): F.1 built the membership tier filter (facet source `tier`) and the shared plumbing for new facet sources; F.2 the membership status filter (`membership_status`: Active, Not active = former members); F.3 widened the data-field filter to conditional fields, repeater subfields and yes/no fields; F.4 added the Group, Group role and Group type filters to individual directories (`member_group`, `group_role`, `member_group_type`, one active group member row); F.5 the group directory filters (Group status on the group list, Member status and Role on member lists; the statuses only while their setting is All); F.6 the `wicket_directory/facets` hook (filters from code: label, options, query callback; GET param `wd{ID}_x-{key}`). F.7 checked that directories saved before the filter tickets read back unchanged and send the same queries (qa `FilterCompatibilityTest`). Don't build beyond the tickets without being asked.

## Commands

The composer scripts exist (ticket 1.1), and the npm scripts (ticket 4.1). npm pins Node through Volta (`package.json` `volta`), so run them with `volta run npm …` if Volta isn't your default. Composer isn't installed on the host: run it in the stack's PHP container (`docker exec -w /var/www/html/web/app/plugins/wicket-wp-directory wicket-wp-stack-php-1 composer …`).

```bash
composer install          # Install dependencies (including dev)
composer cs:lint          # Check code style (dry run)
composer cs:fix           # Fix code style
composer production       # Fix style → remove dev deps → optimise autoloader (run before tagging)
npm run build             # Build the block editor script (@wordpress/scripts) into build/
npm run start             # Watch mode for the block editor script
npm run lint:js           # Lint blocks/ and assets/js/ (@wordpress/eslint-plugin)
php -l <file>             # Quick PHP syntax check
```

`build/` is kept in the repo because releases don't run a JS build. Rebuild after any change under `blocks/`, including `block.json`: the block registers from the copy in `build/directory/`. `qa`'s `DirectoryBlockTest` fails when the two differ.

Tests live in the shared QA suite at `../../../../../../qa/`, never in this repo. See [Tests](#tests). Read `qa/README.md` and `qa/AGENTS.md` before adding any.

## Tests

**Every time you write or change code, write unit tests for it in the same task.** A change without tests isn't done, however small it is.

- **No Browser tests** Don't write browser tests for now.
- **Run them** with `wicket test unit:directory` before handing off. If any fail, report the output. Until a `wicket` CLI release registers the package, the CLI answers `unknown component "directory"`: run `docker exec -w /var/www/qa wicket-wp-stack-php-1 composer test:unit:directory` instead.
- Tests live in `qa/tests/Unit/Directory/`. `AbstractTestCase` stubs the WordPress functions the config, query and data classes call. `Support/Fixtures` holds MDP payloads. Guard each file with `wicket_skip_if_missing()` on a symbol the change introduces, so qa `main` stays green while the plugin PR is open.

## Architecture

### Bootstrap

```
wicket-wp-directory.php         (landed) header: Requires Plugins: wicket-wp-base-plugin, PHP 8.3; WICKET_DIRECTORY_* constants
  dependency guard               (landed) function_exists('Wicket') → else admin notice + early return; activation hook checks PHP + base
  Plugin::get_instance()         (landed) singleton; plugin_setup() on plugins_loaded:100 (after the base plugin's :99 setup); text domain
    I18n\LocaleFallback          (landed) load_translation_file filter: a missing wicket-directory-{fr_*} file in languages/ loads the
                                 bundled fr_CA one (fr_FR, fr_BE…); a file the site has for its own locale, and fr_CA itself, load as is
    DirectoryPostType            (landed) CPT `wicket_directory` (caps → manage_options, classic editor; menu icon = assets/images/menu-icon.svg as a base64
                                 data URI, one root `fill` so svg-painter can recolour it) + `_wicket_directory_config` post meta (REST `edit` context only)
                                 + read-only `directory_type` and `directory_view` REST fields (`view` context), so the block editor knows each
                                 directory's type and a group directory's Default View
      → Config\DirectoryConfig   (landed) typed config: defaults(type), from_post(post), sanitize(input, ?previous), to_array(); Config\DirectoryType enum
                                 (individual | organization | group; has_location() is false for groups). Every type stores every eligibility key; keys
                                 that don't apply keep their defaults (groups: no tiers/opt-in; others: no group_status/group_types/excluded_groups).
                                 `roster` section (P2.3; defaults for non-groups): default_view groups | members | groups_members (default), group (UUID,
                                 Group Members view), member_status active | inactive | all; has_roster().
                                 `member_card` (P2.4) = the Group Member card: the individual card's keys (contacts off by default) + MEMBERSHIP_FIELDS
                                 role | status | start_date | end_date (on); `member_facets` = data-field and tier facets on people. Groups only: other types keep
                                 the defaults, and a type change resets both. shows_membership() = any group field on; member_card() = the property.
                                 Organization card key `org_contact` (P2.5; off by default): source owner | relationship, relationship_types,
                                 name / title / relationship toggles, email / phone contact rules; relationship_types and relationship apply to the
                                 relationship source only (kept but ignored for owner; admin.js hides them, `data-wd-mode-only`); org_contact() = the settings when on, else null
                                 Individual (and Group Member) card key `employer` (P2.6; off by default): show, relationship_types (none = any),
                                 relationship (label toggle), limit (organizations per card: 1–EMPLOYER_MAX_LIMIT (5), 0 = not set = 5; only the
                                 individual card offers it, the Group Member card keeps 0); employer() = the individual card's settings when on,
                                 employer(true) the Group Member card's
                                 Every card (and member_card) has `mode` standard | advanced and `template` (P2.7; plain text, tags stripped, \n, max
                                 TEMPLATE_MAX_LENGTH). template(members) = the Advance template, else null. for_render() (the renderer calls it once)
                                 sets an Advance card's toggles from its tags (FieldCatalog::toggles(); unused off, OPTION_TOGGLES and org_contact
                                 options only on), so batches and the mapper fill what the template prints; the stored config is never changed
                                 `template_dirty` (P2.8; LAYOUT_KEYS = mode, template, template_dirty): the admin edited the template. Never set on an
                                 empty template; missing or invalid = set (configs before P2.8, the editor without its script). An Advance template
                                 that isn't dirty is rewritten from the card's toggles on every sanitize (TemplateGenerator), so it follows them
                                 `developer` section (P2.9; defaults false / ''): custom_code (has_custom_code()) and notes (plain text, \n, max
                                 NOTES_MAX_LENGTH). Admin labels only: nothing reads them to render. Kept on a type change
                                 Facet sources (F.1): data_field, org_type (organizations), group_type (group lists), tier (individuals,
                                 organizations, member lists), membership_status (F.2; the same, values active | inactive; kept but not applied
                                 while the directory is active-only: offers_membership_status(members)). RequestParams::facet_key() = the source,
                                 or `{schema_key}__{field}` for a data field (`{schema_key}__{field}~{sub}` for a repeater subfield, F.3: a
                                 data-field facet may hold `sub`, stored only when set; the picker posts "schema_key.field.sub")
                                 Group facets (F.4, GROUP_FACETS): member_group (not `group`: wd{ID}_group picks a member list), group_role,
                                 member_group_type; an individual directory's own list only. They always carry `settings` {types: group type or
                                 role slugs, empty = all}; other facets have no `settings` key
                                 Group directory facets (F.5): group_status (group list), member_status and member_role (member lists); values
                                 active | inactive (STATUS_*). The statuses are kept but not applied unless their setting is All:
                                 offers_group_status() / offers_member_status()
    PostType\NameRequirement     (landed) a directory needs a name: wp_insert_post_empty_content refuses any save without one (auto-draft, trash and
                                 trash → draft excepted), so the stored post stays as it was; the edit form goes back with an error notice
                                 (redirect_post_location, `wicket_directory_name_required`), Quick Edit shows the message in the row. admin.js blocks the
                                 form first, with the message (data-name-required) under the name field, so unsaved settings aren't lost
    Admin\DirectoryMetaBoxes     (landed, admin only) one "Directory settings" meta box (render_box → views/settings.php); posts `wicket_directory[...]`;
                                 save_post handler lays the posted SECTIONS (`type`, `eligibility`, `card`, `facets`, `member_card`, `member_facets`,
                                 `roster`, `developer`) over the stored config
                                 → DirectoryConfig::sanitize(…, previous) (nonce, manage_options + edit_post). Directory panels on top (views/directory.php:
                                 type select, chip pickers for tiers/org types, active-members, opt-in; for groups: Group status, group types, groups to exclude.
                                 `data-wd-type` takes space-separated types; Default view, Group and Group member status panels use `data-wd-view` too),
                                 then tabs Card View, Filters and Developer. Card View (views/card.php; one checklist in
                                 card_groups(type) order, card_fields(type) lists its controls; ticked items reveal their options); Filters
                                 (views/filters.php; facet_choices(type, schemas, members) = org type, Membership › Membership tier | Membership status (`needs_any_status` outside member lists: admin.js hides it, and a saved row says it isn't shown, while "Only list active members" is ticked), Group › Group status and Group membership › Member status | Role (F.5; the statuses carry `needs_all` = the end of their select's name, NEEDS_ALL_GROUP_STATUS / _MEMBER_STATUS: admin.js hides the choice and shows a saved row's `data-wd-needs-all-note` while that select isn't All), enum and yes/no data fields (F.3: conditional fields and repeater subfields too, from SchemaFields::for_facets()), Groups › Group | Group role | Group type (F.4, an individual directory's own list; each row holds its setting as a chip picker, `facets[i][settings][types][]`, from facet_setting() over Admin\ResourceTypes, and new rows clone a `<template data-wd-facet-template="{source}">`), or group type only; a hidden `facets` marker lets "no rows" save;
                                 searchable picker); Developer (P2.9, views/developer.php, render_developer_box: Custom code switch (role="switch",
                                 hidden "0"), notes textarea, DeveloperTab::hooks(post_name), DeveloperTab::fields() and DeveloperTab::facets() (F.6); Copy buttons `data-wd-copy`,
                                 hidden until the script finds the Clipboard API). views/chip-picker.php is the shared multi-select. Data-field pickers post "schema_key.field".
                                 A group directory's tabs hold both cards in `data-wd-card="group|member"` sections: the Group card + facets, and the
                                 Group Member card (member_card_fields(), member_card_groups(); section `member_card`, ids `wicket-directory-member-card-*`)
                                 Organization cards end with an Organization Contact item (data-wd-item="org-contact": source radios `data-wd-mode`,
                                 relationship-type chips, toggles, and nested email / phone rules); views/contact-rule.php is the shared contact rule.
                                 Person cards have an Employer item after Job title (data-wd-item="employer": relationship-type chips, "Number of
                                 active person–organization relationships to display on card" field (individual card only; placeholder
                                 "Max (5)"; blank posts '' = not set), label toggle);
                                 the post_nominal toggle is labelled "Designation"
                                 Fixed sources, no data fields: profile_image / logo (IMAGE_FIELDS) = '' | mdp (`profile_photo`) | wordpress | mdp_or_wordpress
                                 (IMAGE_SOURCES; image_choices() disables one the environment lacks); post_nominal = a toggle for `honorific_suffix`,
                                 locked (`wd-item--locked`, saves as off) while EnvironmentFeatures::POST_NOMINAL is off
                                 Above each checklist a Layout switch (P2.8; `mode` radios, `data-wd-layout-panel` standard | advanced, both always post):
                                 Advance = the template textarea, a "Select a Field…" picker (FieldCatalog::grouped() + the card's schema data fields,
                                 then a Custom Fields group of `extra.{key}` tags: custom_field_group(DeveloperTab::fields()), one filter run per box)
                                 and "Use Custom Field Path" (neither posts), `data-wd-generated` = TemplateGenerator of the saved toggles, and the
                                 `template_dirty` hidden input, disabled until the script enables it
                                 + member list facets (person enum data fields; section `member_facets`). views/card-switch.php (render_card_switch, above
                                 the tabs, Group List + Member List only) picks one; the other views show only the card they reach
                                 assets/js/admin.js (no build): type toggles, tabs, popovers, chips, reveals and contact hints, layout switch (fills the
                                 template on Standard → Advance unless dirty, sets dirty on typing / insert, confirm on Advance → Standard when dirty,
                                 which clears the template), facet repeater (it starts a cloned row's chip picker with wicketDirectoryChips() and renumbers its `[settings]` names), Copy buttons (select the name when the clipboard refuses);
                                 assets/css/admin.css styles the box. Everything posts the same without the script
                                 render_cache_note (post_submitbox_misc_actions, published directories only; views/cache-note.php):
                                 "Results refresh from Wicket every {interval}" (DirectoryRepository::cache_ttl(), so the cache_ttl filter;
                                 interval_label() words it) and that Update refreshes them now, or "Results aren't cached" when it's 0
      → Admin\EnvironmentFeatures (landed) one GET app_config: enabled(...keys) from admin_config.features (missing = off; null = load failed, restrict nothing)
      → Admin\MembershipTiers    (landed) tier choices from GET memberships, filtered by type; loads and parses through Api\MembershipTierList
                                 (F.1; fetch(page_loader) every page, parse(records, type, lang) → uuid => {label, active}), which EnumLabels shares
      → Admin\ResourceTypes      (landed) one GET resource_types: org types, group types, relationship types and contact record types (ContactResolver::RELATIONSHIPS)
      → Admin\SchemaFields       (landed) GET json_schemas?include=json_schema_resources: the type's text/list data fields, with an enum flag (none for groups)
                                 for_facets(type, lang) (F.3): the Filters tab's own list, keyed `field` or `field.sub`, kind text | list | boolean;
                                 adds branch-only fields, repeater enum subfields ("Repeater › Sub") and yes/no fields. for_type() (card pickers) is unchanged
                                 Data\SchemaProperties (F.3): all() / find(schema, field, sub) read top-level properties, then dependencies, oneOf /
                                 anyOf / allOf, if / then / else branches (top level wins; branch enums united); subfields(), type(), enum()
      → Admin\Groups             (landed) one groups/query (2000, sorted name_{lang}): every group for the exclude picker; loaded for saved group directories only
      → Admin\DeveloperTab       (landed, P2.9) hooks(slug): every wicket_directory/* hook in render order, kind, args, description and its `_{slug}`
                                 name (null when it has none; `{slug}` while post_name is empty). fields(config, post): applies wicket_directory/fields,
                                 then _{slug}; keys [A-Za-z0-9_-], string = label, list items name their `key`; first of a key wins; tag {{extra.key}}
                                 facets(config, post) (F.6): CustomFacets::listed() of the list, then (has_roster()) of the member lists; the
                                 "Registered custom filters" panel prints label, key, list and the GET param (Copy); options callables not called
    Api\DirectoryCache           (landed) save_post_wicket_directory (priority 20, after the settings save) and before_delete_post → purge(ID):
                                 deletes the directory's `wicket_directory_{ID}_*` transients and the `wicket_directory_labels_*` ones. Under a
                                 persistent object cache: label transients by name per known language; results expire (their keys already changed)
    Admin\CardPreview            (landed, P2.10; every request: REST isn't admin) POST wicket-directory/v1/directories/{id}/preview
                                 (permission: manage_options + edit_post; cookie auth needs the wp_rest nonce): body `wicket_directory[...]` (the box's
                                 sections), `card` card | member, `sample` (from 1), `frame`. config(post, posted) = DirectoryMetaBoxes::merge() over the
                                 stored config → sanitize(…, previous), as the save does; nothing is saved → DirectoryRenderer::render_preview() →
                                 {html, number, total, sample (reason or ''), group} + `frame` when asked: views/preview-frame.php, the site's stylesheets
                                 (wp_enqueue_scripts run in the REST request, then wp_print_styles(), font faces, Additional CSS; no scripts, no admin
                                 bar) and an empty #wicket-directory-preview-root. panel_args(post) → views/preview.php, printed first in the Card View
                                 by render_card_box(): one panel, `hidden` until admin.js shows it, data-wd-type-unchanged, data-url / data-nonce /
                                 data-texts / data-widths (desktop 1280, tablet 768, mobile 375), the iframe, status line, Previous / Next record
                                 assets/js/admin.js: while the panel is on screen (IntersectionObserver), input / change / button clicks in the box →
                                 400 ms later POST the type, eligibility, card, member_card and roster fields (FormData; skipped when unchanged; the
                                 previous request aborted); first response's `frame` → iframe srcdoc, later cards → the root's innerHTML; the frame
                                 keeps its width and scales down to fit; links and submits in it do nothing; heartbeat refreshes the nonce
    Admin\ListColumns            (landed, admin only) Type and Status columns after Title on All Directories; non-published rows say "Not shown on the site";
                                 a "Custom Code" pill (`.wicket-directory-pill`) under the type when has_custom_code(); enqueues admin.css on edit.php
    Block\DirectoryBlock         (landed) dynamic block `wicket/directory` registered from build/directory (built from blocks/directory); adds the `wicket` category if missing;
                                 render_callback → DirectoryRenderer; enqueue_style() puts directory.css in the <head> of a post that has the block;
                                 enqueue_editor_data() prints window.wicketDirectoryEditor.sortOptions (DirectoryType::sort_options() per type) before the editor script
      blocks/directory/edit.js   (landed) sidebar (published directories via useEntityRecords, context view), Placeholder, ServerSideRender in <Disabled>, unpublished-selection Notice;
                                 Hide Location for non-group directories only; a group directory's Group Member List panel (Group Members and
                                 Group List + Member List views; Back to Directory toggle in the latter only) holds the member list's own
                                 options; in the Group Members view the Directory panel shows only the picker
      → Block\BlockAttributes    (landed) from_array(attributes): sanitized, resultsPerPage clamped 1–50; sort(DirectoryType) resolves defaultSort;
                                 roster_per_page() = rosterResultsPerPage, or resultsPerPage when 0; roster_sort() = rosterDefaultSort, else
                                 defaultSort when it's an individual sort, else First Name (A–Z); for_roster() = a copy whose page size, sort,
                                 Hide and Collapse toggles are the member list's (render_roster() passes it to the templates)
```

Namespace `Wicket\Directory\` → `src/`. Text domain `wicket-directory`.

### Request flow

```
Block render_callback / ServerSideRender
  → Block\BlockAttributes (landed; sanitize, clamp; sort(type) → type default for an invalid defaultSort)
  → Render\DirectoryRenderer   (landed) render(BlockAttributes)
      → load directory post (missing/trashed/not `publish` → '' for visitors; parts/notice.php in the editor preview)
      (admin card preview, P2.10: render_preview(post, config, members, sample) instead: for_render(); one record, the sample-th
          (page size 1), through repository->uncached() (no transient read or write); the Group Member card's group = roster.group in
          the Group Members view (group() lookup), else the first group of the list (its member_count batch off); query_args, entry
          and card_template filters as below, before_render not fired; links '#'; no record / API failure / no group →
          Render\PreviewSample (one made-up resource + included contacts matching the card's rules + the tier, employer, Organization
          Contact and group member batches the card asks for; types and roles: the configured ones, else the MDP's first) and a
          SAMPLE_* reason; templates/parts/card-preview.php = the card in .wicket-directory (--preview) > __results > __list > __item;
          a Throwable is logged and gives parts/notice.php)
      → group directory with member lists (has_roster()): the group is roster.group (Group Members view) or wd{ID}_group (Group List +
          Member List); DirectoryRepository::group() guards it (not found → the list, or a notice in the Group Members view), then
          render_roster(): RequestParams::for_roster() (wd{ID}m_ prefix, person sorts) → before_render → fetch_roster()
          (Query\RosterQueryBuilder: people/query + group_members_group_uuid_eq + member status (member_status(config, params): the
          setting, or the member status facet's single pick while it's All, F.5); Inactive = uuid_not_in the group's
          active people; a member_role pick = top-level group_members_resource_type_slug_in (same row); keyword ORs matching role slugs; member_facets as search_query, a tier as membership_people keys) + its batches (tiers; one group_members/query
          per page, sort -start_date, each person's newest active row else newest → ResultPage::group_members) → EntryMapper::map_members()
          (Data\GroupMemberEntry = PersonEntry + role, role_label, status, start_date, end_date `Y-m-d` | END_PRESENT) → directory.php
          with `roster` (GroupEntry header + back URL), `type` Individual, `card` member_card, `facets` member_facets
          (FacetOptions::for_members) → parts/roster-header + cards/card-group-member
      → Data\FacetOptions        (landed) for_config(config, lang) → facet key => [{value, label}] from enums; values() → RequestParams' allow-list
                                 tier (F.1): the listed type's active tiers (EnumLabels::tiers()), or the directory's own tiers when it's limited to some
                                 yes/no data field (F.3; EnumLabels::is_boolean()): true | false, labelled Yes / No; sent as those strings
                                 group facets (F.4): EnumLabels::groups(lang, types) (active, named groups of those types, by name) |
                                 group_member_roles() | group_types(), narrowed to settings.types
                                 group / member status (F.5): Active, Inactive while the setting is All; member role: group_member_roles()
      → Query\CustomFacets       (landed, F.6) collect(config, post, members): wicket_directory/facets, then _{slug} ([], config, post, members);
                                 not run while the block hides the filters (none()). Keys [A-Za-z0-9_-], max 64, no `__`; first of a key wins;
                                 label (sanitized, else the key), options (list of {value, label}, or a callable(lang, config) run once per render;
                                 a Throwable is logged and leaves no choices), query (callable or ignored). facets() = Facet arrays, source `custom`,
                                 field = key, appended after the configured facets (RequestParams, parts/filters); options() keyed `x-{key}`, added
                                 to FacetOptions' choices (the allow-list); apply() runs in QueryBuilder::build() (with_custom(), set by
                                 DirectoryRepository::fetch() / fetch_roster()) after the builder's filter and before query_args, for picked
                                 facets only, in order; a non-array return is ignored, a Throwable logged and the facet skipped
      → Query\RequestParams      (landed) flat GET params prefixed `wd{ID}_…`; sort tokens from DirectoryType::sort_options(); location ignored for groups;
                                 a custom facet's key is `x-{key}` (custom(key) = its picks), so its param is `wd{ID}_x-{key}` / `wd{ID}m_x-{key}`
      → do_action before_render, before_render_{slug} (before the API query; echoed output comes first)
      → Query\OrganizationQueryBuilder | PersonQueryBuilder | GroupQueryBuilder (landed) → Query\DirectoryQuery (landed; path() + body(), or matches_nothing)
          GroupQueryBuilder: groups/query, active_eq / resource_type_slug_in / uuid_not_in, name_{lang}_cont, sort name_{lang}, no include;
          a single group_status pick sends active_eq while Group Status is All (F.5);
          lookup(config, uuid) = uuid_in + every eligibility key, for anything that reaches a group outside the listing (roster links)
          QueryBuilder::membership_conditions() (F.1): eligibility status + tiers, the tier facet intersected into one
          {membership_people|membership_entries}_membership_uuid_in (empty intersection → matches_nothing); a pick adds _status_eq Active
          Membership status (F.2): Active = _status_eq Active; Not active = uuid_not_in the records active (in those tiers) + _id_null
          false when no tier key; both = any membership. Not active needs inactive_lookup() → DirectoryRepository::active_members()
          ({person|organization}_memberships/query status_eq Active [+ membership_uuid_in], 2000 per page, at most 5 pages, else the
          page is unavailable; cached like a page) → excluding(uuids) before build(). A member list merges it with its own uuid_not_in
          Search (2026-12-23): location_group(location, address rule) = city / state_name, + Query\StateNames::codes() (the MDP stores CA / US
          states as codes), only on an address row the card's rule can show (contact_conditions()); email_group() = the same for emails in the
          keyword's OR group, only while the card shows emails (`_start`, or `_cont` with an `@`). Organization keyword = name | exact ID |
          type_in matching_types() (labels from fetch()'s $type_labels) | description (while shown). Member lists use member_card's rules
          Group filters (F.4; QueryBuilder::group_member_conditions(), PersonQueryBuilder only): group_members_group_uuid_in |
          _resource_type_slug_in | _group_resource_type_slug_in per pick, + group_members_active_eq true (never alone); one row
      → Api\DirectoryRepository  (landed) builder by type → API + transient cache → Api\ResultPage (landed; `unavailable` on API failure)
          group directories: one group_members/query batch per page → ResultPage::member_counts (distinct active people; falls back to
          active_member_count past 2000 rows or on failure); group(directory, config, uuid) → the eligible group or null (uncached)
          org directories with Organization Contact: Api\OrganizationContacts (landed, P2.5) → ResultPage::org_contacts / contact_people /
          contact_included. Owners from the tier request (`include=membership,owner`; configured tiers' owners, else every owner, newest
          first); connections/query (relationship source only) for every relationship of the types; people/query uuid_in
          + include=emails,phones when email or phone shows. At most MAX_PER_ORG (10) per card
          person cards with Employer (fetch() and fetch_roster()): Api\PersonEmployers (landed, P2.6) → ResultPage::employers /
          employer_organizations. One connections/query (person_uuid_in, active_eq, resource_type_slug_in when types are chosen,
          include=organization); by type order then name; the first PersonEmployers::limit(settings) per card (the card's limit, else
          MAX_PER_PERSON = EMPLOYER_MAX_LIMIT, 5). primary_organization isn't used
      → Data\EntryMapper (landed; map(page, config, slug, lang) → Data\PersonEntry | OrganizationEntry | GroupEntry, immutable, raw values, empty = hidden;
          OrganizationEntry::$contacts = [{id, name, title, relationship, emails, phones}], records through ContactResolver;
          PersonEntry::$employers = [{id, name, relationship}], legal_name_{lang} and relationship-type labels)
          image_url() reads the card's image source; Data\WordPressImages (landed) = Account Centre uploads (WACC()), one get_users() per page,
          '' for its default picture or a person without a WordPress user
          uses Data\ContactResolver (landed; static resolve(field, records, rule), the truth table)
          and Data\EnumLabels (landed; enum-key, org-type, group-type, role, relationship-type and membership tier labels, one load per source per request; shared() keeps the maps in a transient per language;
          data_field(schema, field, lang, sub) falls back to the schema through SchemaProperties for subfields and branch-only fields;
          groups(lang, types): one groups/query active_eq true per language, names and types in the transient, unnamed groups left out)
      → Render\TemplateLoader (landed) templates/directory.php → parts/*, cards/card-{type} (theme overrides at {theme}/wicket-directory/{name}.php)
          An Advance card (config->template(), template(true) for a member list) uses cards/card-template (DirectoryRenderer::ADVANCE_CARD)
          instead, through the same card_template filter; `merge_tags` (Template\MergeTags with the renderer's labels) is in the args
          parts/roster-header (landed): Back to Directory link (hideRosterBackLink → none), group type eyebrow, h2 name, description
            (hideGroupDescription → none) (member lists only)
          parts/search-bar (landed): search-form + location field
          parts/filters (landed): Refine Results checkbox groups (component-filter-form__* classes), Apply Filters, Clear All → clear_url
          parts/results-header (landed): "Displaying X–Y of N" count + Order by select (submits on change; noscript Sort button)
          parts/pagination (landed): wicket_pagination() if the theme has it, else paginate_links() in nav.wicket-pagination; base on wd{ID}_pg
          parts/no-results (landed): no-results message, or the alert component for an `unavailable` page
          cards/card-individual (landed): component-card-listing classes; details / address / contact columns; tag, button, link + icon components;
            Details = job title, then one `__employer` row per employer (name + muted relationship type; directory.css puts an
            em dash before `__employer-relationship` with ::before, so Advance cards and theme overrides get it too)
          cards/card-group-member (landed): the individual card + status pill (tag) beside the name, role under it, start / end date
            ("Present") in Details after the employers
          cards/card-organization (landed): same structure; org type under the name, logo, description with Show more / Show less (Alpine) past 40 words;
            a third column `__people` ("Organization Contact(s)") when anyone qualifies: name + relationship type, title, email, phone
          cards/card-group (landed): summary row of [name + status pill (tag) / group type] and [member count + View Members button],
            side by side via @container; description with Show more / Show less; no image. The button shows only when
            GroupEntry::$members_url is set: the mapper sets it in the Group List + Member List view when card key view_members is on
          assets/css/directory.css (landed) block viewStyle + editorStyle; one --wd-* token layer on .wicket-directory (theme tokens + fallbacks);
            sidebar layout and the search row (one column under 40rem) via @container; --standalone modifier (no Wicket theme) styles the panel, cards and pagination itself
          cards/card-template (landed, P2.7): an Advance card. Template\CardTemplate::parse(template) (cached per request) → render(MergeTags,
            Template\CardContext::from_page(entry, type, card, page, lang, html_id)) → [media, body], in the same article / content shell
            and `wicket-directory-card__*` classes as the PHP cards, plus `--template`
```

### Card templates (P2.7, `src/Template/`)

```
Template\CardTemplate      syntax: one card row per line; `{{tag}}` merge tags, everything else literal text (escaped); `[col]`…`[/col]` columns
                           (consecutive ones form one __columns row); `# ` title (h3), `## ` heading (h4). A line whose tags are all empty is left
                           out; `, ` and ` | ` split segments that drop on their own (no stray commas); a line with a list field repeats per item
                           of the first one; a tag alone on its line prints its block form; a column with tags but nothing shown is left out.
                           Lines outside columns form groups: the one with the title is the __header, others __rows; the image, description,
                           website buttons and tag chips stand alone; an {{image}} before anything else goes beside the content (media).
                           tags(template) = the distinct tags, for FieldCatalog::toggles()
Template\MergeTags         resolve(tag, CardContext) → TagValue (items = escaped inline HTML, is_list, block, standalone). Chain, first match wins:
                           1 computed (image, email, phone, address, website_button, employer, tag_chips, description, group_*, view_members_button,
                           group_member_*, org_contact / org_contact[n].name|title|relationship|email|phone; may print markup and components)
                           2 typed contact tags addresses|emails|phones|websites[primary|consent|type=…,consent=…,primaryOnly=…].attribute
                           (raw records from the page's included, through ContactResolver; no card toggle needed)
                           3 catalog: entry properties (after the entry filters), data_fields.{schema}.{field} (enum labels), extra.{key}
                           4 FieldCatalog::ALIASES (first_name, legal_name, title, designation…) 5 '' (never an error or a raw tag)
Template\FieldCatalog      fields(type, members, data_fields) / grouped(): tag => label, group (Profile, Group, Addresses, Email, Phone, Website,
                           Membership, Connections, Data Fields), toggles. Backs the Advance editor's picker. toggles(tags) / all_toggles() for for_render()
Template\TemplateGenerator generate(type, card, members): the template a Standard card stands for, in the PHP card's order; only fields its
                           toggles turn on, so for_render() of it gives back the same toggles (the editor prefills Advance with it)
Template\CardContext / TagValue  value objects
```

There is **one render path**. The frontend, the block editor preview and the admin card preview all go through `DirectoryRenderer`. Don't add a second one.

## Key Rules

- **WordPress-native only.** Use a CPT, `register_post_meta`, classic meta boxes, and a native block (`block.json` + `render_callback`, editor via `@wordpress/scripts`). No HyperFields, ACF or Carbon Fields.
- **The block is the only embed point.** Don't add shortcodes. All per-placement options are block attributes:
  - `directoryId`, `defaultSort`, `resultsPerPage`
  - `hideKeyword`, `hideLocation`, `hideFilters`, `hideOrderBy`
  - `collapseRefineOnMobile`
  - Group Member List (a group directory's member lists, in the Group Members and Group List + Member List views):
    `rosterResultsPerPage`, `rosterDefaultSort`, `hideRosterBackLink`, `hideGroupDescription`, `hideRosterKeyword`,
    `hideRosterLocation`, `hideRosterFilters`, `hideRosterOrderBy`, `collapseRosterRefineOnMobile`
- **Reuse `wicket-wp-base-plugin`** helpers and components before writing new ones:
  - API: `wicket_api_client()`
  - Schemas: `wicket_get_schema()` and `wicket_get_schemas_options()`
  - Resource types: `wicket_get_resource_types()`
  - Language: `wicket_get_current_language()` (not `ICL_LANGUAGE_CODE`)
  - Logging: `Wicket()->log()`
  - Components: `get_component('search-form' | 'button' | 'tag' | 'link' | 'icon' | 'alert')`
  - Pagination: the theme's `wicket_pagination()`
- **Don't** use `filter-form`, because it only handles WP taxonomies. `parts/filters.php` mirrors its `component-filter-form__*` classes instead.
- **Don't call these per result row:**
  - `wicket_search_organizations()`: no paging, one request per row
  - `wicket_get_resource_type_name_by_slug()`: refetches everything on every call
  - `wicket_get_*_connections_by_id()`: its static cache ignores the ID
- **Styling:**
  - Use only the CSS variables the Wicket theme prints at runtime, each with a fallback value: its Theme Styling options (`--text-*`, `--interactive`, `--bg-*`, `--border-*`, `--space-*`, `--*-corner-radius`, `--elevation-*`), its typography set (`--{style}-font-size`) and theme.json custom values (`--wp--custom--*`). Not the `--color-*` / `--spacing-*` names in the theme's `_theme-json.scss`: that file isn't compiled, so they never exist on a site. Map them onto the `--wd-*` layer (the first `.wicket-directory {}` rule); every other rule uses only `--wd-*`.
  - No hard-coded colours or sizes outside that layer, and no Tailwind utilities in our own markup. `qa`'s `DirectoryCssTest` enforces both.
  - Use container queries for card layout.
  - Styles only non-Wicket themes need go under `.wicket-directory--standalone`, so they never fight the Wicket theme's own.
- **Escape everything.** Base `button`, `link` and `icon` don't escape their args, so pass `esc_url()` / `esc_html()` values in.
- **Filtering happens in the API query** (Ransack filters on `people/query` / `organizations/query`). Never fetch everything and filter in PHP. Facet options come from schema/resource-type enums, not from the result set.
- **Contact info** (address, email, phone, website) always goes through `ContactResolver` (type → show-in-directory / primary truth table). Don't pick records ad hoc in templates.
- **Draft directories never render** on the frontend, even if a block still points at them.

## Key Extension Points

| Hook | Purpose |
|---|---|
| `wicket_directory/query_args`, `wicket_directory/query_args_{slug}` (filter) | (landed) Modify the API query before it runs. Gets `$args` (`filter`, `page`, `sort`, `include`), `DirectoryConfig`, `RequestParams`. `{slug}` is the directory post's slug. A group member list's query is a `people/query`: tell it by `$params->is_roster()` |
| `wicket_directory/entry`, `wicket_directory/entry_{slug}` (filter) | (landed) Modify one entry's data before its card renders. Gets the entry's `to_array()`, the raw API resource and `DirectoryConfig`; returns the array. Unknown keys are dropped and wrong-typed values keep the original; custom data goes under `extra`. A person's (and a member list's) entries have `employers` (list of `{id, name, relationship}`); a member list's also have `role`, `role_label`, `status`, `start_date`, `end_date`; an organization's have `contacts` (list of `{id, name, title, relationship, emails, phones}`). An Advance card's tags read the filtered entry, and `{{extra.key}}` prints a scalar (or list of scalars) a filter put under `extra` |
| `wicket_directory/before_render`, `wicket_directory/before_render_{slug}` (action) | (landed) Runs before the listing's API query and render. Gets `DirectoryConfig`, `RequestParams`, the directory `WP_Post`. Output it prints comes before the directory. Not fired for a missing or unpublished directory, nor by the admin card preview (it renders one card, not the listing). For a group member list it gets the member list's params and runs after the group lookup |
| `wicket_directory/card_template` (filter) | (landed) Swap the card template file, once per render. Gets the located absolute path (`''` when none), `DirectoryConfig` (as for_render() gives it), the directory `WP_Post`. A return that isn't an existing file keeps the located one. An Advance card's located file is `cards/card-template.php` |
| `wicket_directory/cache_ttl` (filter) | (landed) API response cache lifetime in seconds (default 600). Gets `$ttl`, `DirectoryConfig`, the directory `WP_Post`. `0` disables the cache. The admin card preview never caches and doesn't run it |
| `wicket_directory/labels_cache_ttl` (filter) | (landed) Lifetime of the per-language enum and org-type label transient that facets and cards share (default 3600). Gets `$ttl`, `$lang`. `0` disables it |
| `wicket_directory/http_connect_timeout` (filter) | (landed, WWID-3151) Seconds an API connection may take to open (default 2). Gets `$seconds`. Applies to every directory; a dead connect used to hang a render for minutes |
| `wicket_directory/http_timeout` (filter) | (landed, WWID-3151) Seconds a single API request may take in total (default 10, the SDK's own value). Gets `$seconds`. Applies to every directory |
| `wicket_directory/breaker_ttl` (filter) | (landed, WWID-3151) Seconds a failed API connection keeps renders off the API (default 60). Gets `$ttl`. Applies to every directory. While the breaker is open, renders serve the last good cached page, or the unavailable notice when none exists |
| `wicket_directory/last_good_ttl` (filter) | (landed, WWID-3151) Seconds a broken API keeps serving the last good page (default 86400; the page's own cache TTL on top keeps it fresh in the meantime). Gets `$ttl`. `0` never serves stale pages. Applies to every directory |
| `wicket_directory/facets`, `wicket_directory/facets_{slug}` (filter) | (landed, F.6) Add filters to the Refine Results panel from code. Gets `$facets` (`[]`), `DirectoryConfig`, the directory `WP_Post` and `bool $members` (true for a group directory's member lists); returns the array. Each entry, keyed by `key` (letters, digits, `_`, `-`; no `__`; max 64) or a list item with a `key`: `label`, `options` (list of `{value, label}`, or a callable `fn (string $lang, DirectoryConfig $config): array`) and `query` (`fn (array $args, array $values, DirectoryConfig $config, RequestParams $params): array`). Custom facets render after the configured ones, in the same markup; Hide Filters hides them. GET param `wd{ID}_x-{key}[]` (`wd{ID}m_x-{key}[]` on member lists); only option values are kept; Clear All, sort and paging treat it like the others. `query` runs only for a facet with a pick, before `query_args`; a non-array return is ignored, a `Throwable` is logged and skips that facet. A `query_args` callback reads the picks with `$params->custom('key')`. The Developer tab lists the registered facets. Example below |
| `wicket_directory/fields`, `wicket_directory/fields_{slug}` (filter) | (landed, P2.9) Register the custom fields your code adds, so the Developer tab lists them with their merge tag and the Advance editor's field picker offers them under Custom Fields. Gets `$fields` (`[]`), `DirectoryConfig`, the directory `WP_Post`; returns the array. Add `$fields['key'] = 'Label'` or `['label' => …, 'description' => …]` (or a list item with a `key`), keyed by what your `wicket_directory/entry` callback puts under `extra`, so an Advance card prints it with `{{extra.key}}`. Keys may hold letters, digits, `_` and `-`; others are dropped. Edit screen only: rendering never runs it |

A Committee filter on an individual directory (CRA-style). It uses the group keys from `docs/engineering/api-queries.md`. `group_members_active_eq` is never sent alone: on its own it matches people with any active row in any group.

```php
add_filter('wicket_directory/facets_members', function (array $facets, DirectoryConfig $config, WP_Post $directory, bool $members): array {
    if ($members) {
        return $facets; // The directory's own list only.
    }

    $facets['committee'] = [
        'label'   => __('Committee', 'my-theme'),
        'options' => fn (string $lang): array => my_committee_options($lang), // [['value' => group UUID, 'label' => name], …]
        'query'   => function (array $args, array $values): array {
            $args['filter']['group_members_group_uuid_in'] = $values;
            $args['filter']['group_members_active_eq'] = true; // Same row: an active member of one of these groups.

            return $args;
        },
    ];

    return $facets;
}, 10, 4);
```

## Translations

The plugin bundles Canadian French (`fr_CA`) for **the strings visitors see only**. Admin screens, the admin card preview and the block editor stay in English (decision 2026-12-04). English is the source language, so it needs no file. This follows the stack's Atlas conventions `conventions/proposals/translations.md` and `translation-support.md`, except that it has no pre-commit hook or PR check: the files are rebuilt by hand (decision 2026-12-04).

| File (`languages/`) | What |
|---|---|
| `wicket-directory.pot` | Every string on the `wicket-directory` domain, admin included: the template for Loco Translate |
| `wicket-directory-fr_CA.po` | French for the visitor-facing strings only. Hand-maintained |
| `wicket-directory-fr_CA.mo`, `.l10n.php` | Compiled from the `.po`. WordPress 6.5+ prefers the `.l10n.php` |

- **Visitor-facing sources:** `templates/**`, `src/Template/MergeTags.php` (Advance cards), `DirectoryType::sort_options()` (Order by) and `src/Data/FacetOptions.php` (the membership, group and member status options and the Yes / No of yes/no fields). `DirectoryType::label()` and the renderer's notices are admin or editor only. No frontend JS has strings; Alpine reads them from PHP.
- **New or changed visitor string:** give a 1–3 word string a context (`_x` / `esc_html_x` / `_nx`; kinds `label`, `button label`, `status`, `message`, `accessibility label`, `value placeholder`, `field placeholder`, `count label`), add it to the `.po` in Canadian French, then rebuild. `qa`'s `TranslationsTest` fails when a visitor string has no context or no French, when the `.po` has a string the `.pot` doesn't, when a translation loses a placeholder, or when the `.mo` / `.l10n.php` are stale.
- **Rebuild** (WP-CLI on the host):

```bash
wp i18n make-pot . languages/wicket-directory.pot --domain=wicket-directory --slug=wicket-wp-directory --no-location --exclude=node_modules,vendor,tests,.ci,docs,dist,build --headers='{"Report-Msgid-Bugs-To":"https://wicket.io"}'
wp i18n make-mo languages/wicket-directory-fr_CA.po languages/
wp i18n make-php languages/wicket-directory-fr_CA.po languages/
```

- **Loading:** `Plugin::plugin_setup()` registers `languages/` with `load_plugin_textdomain()`; WordPress 6.7+ loads it just in time, in the locale of the request. Site translations (Loco, `wp-content/languages/plugins/`) win over the bundled ones.
- **Sites:** the plugin ships `fr_CA` only: it's a Canadian product (decision 2026-12-04). `I18n\LocaleFallback` serves it to any other French locale that has no file of its own, so a WPML site on `fr_FR` (WPML's default, and the local stack's) gets the same French. A translation the site adds for its own locale wins. Other Wicket packages have no such fallback: they need WPML French set to `fr_CA`.
- **Stays in one language** (stored content, not code strings): facet labels and the website button label an admin saves (empty ones fall back to the translated defaults), an Advance card's template text, and MDP labels, which follow `wicket_get_current_language()`.

## Code Style

PHP CS Fixer rules are `@PSR12`, `@PER-CS` and `@PHP82Migration`, configured in `.php-cs-fixer.dist.php` (same as the sibling plugins). Every PHP file starts with `declare(strict_types=1);`. Run `composer cs:lint` before handing off work.

## Documentation

| Doc | Audience |
|---|---|
| `docs/engineering/mvp-plan.md` | Developers & agents: approved MVP plan and decisions |
| `docs/engineering/mvp-tickets.md` | Developers & agents: numbered MVP build tickets (`{step}.{n}`, e.g. 2.3) with dependencies, acceptance criteria and status. When asked to "do ticket X.Y", read that ticket and its dependencies first, then set its Status when starting and finishing |
| `docs/engineering/phase-2-tickets.md` | Developers & agents: Phase 2 build tickets (`P2.{n}`, e.g. P2.3): Groups, Organization Contact, the merge-tag editor, Developer tab, live preview. Same use as the MVP tickets; mirrors Asana's BUILD: Phase 2 section. Don't start them unless asked |
| `docs/engineering/filter-tickets.md` | Developers & agents: filter build tickets (`F.{n}`, e.g. F.4) for the "missing filters" request: membership tier and status, conditional, repeater and yes/no data fields, group filters, the `wicket_directory/facets` hook. Same use as the MVP tickets. Don't start them unless asked |
| `docs/engineering/api-queries.md` | Developers & agents: verified MDP filters, sort keys, paging limits, tier lookup and contact-record fields (MVP), plus groups, the group roster, connections, the membership owner and their labels (P2.0), with example payloads. The MDP silently ignores unknown predicates, so use only the keys listed here |

Docs follow the stack's docs conventions (see `wicket-wp-financial-fields/docs/AGENTS.md`): kebab-case names, required frontmatter (`title`, `audience`), and `docs/{product,engineering,guides}/`.
