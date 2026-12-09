# Wicket Directory: Developer guide

**Audience:** developers working on client sites or on the plugin
**Repo:** `wicket-wp-directory` (in the Wicket WP Stack at `src/web/app/plugins/wicket-wp-directory`)
**Requires:** `wicket-wp-base-plugin`, PHP 8.3, WordPress 6.6+

Source-of-truth docs live in the repo: `CLAUDE.md` / `AGENTS.md` (architecture map), `docs/engineering/mvp-plan.md`, `docs/engineering/api-queries.md` (verified MDP filters) and the ticket files.

## Architecture in one minute

- **Custom post type** `wicket_directory` holds each directory. Its whole config is one post-meta array, `_wicket_directory_config`, read through `Wicket\Directory\Config\DirectoryConfig`.
- **Classic meta boxes** (`Admin\DirectoryMetaBoxes`) edit the config. No ACF, Carbon Fields or HyperFields.
- **One dynamic block**, `wicket/directory`, is the only embed point. There are no shortcodes. Per-placement options are block attributes.
- **One render path:** `Render\DirectoryRenderer`. The frontend, the block editor preview (`ServerSideRender`) and the admin card preview all go through it.

Request flow:

```
Block render_callback
  → BlockAttributes (sanitize, clamp)
  → DirectoryRenderer::render()
      → RequestParams          (GET params prefixed wd{ID}_…)
      → before_render action
      → Person / Organization / GroupQueryBuilder → DirectoryQuery (Ransack filter)
      → DirectoryRepository    (wicket_api_client() + transient cache) → ResultPage
      → EntryMapper            → PersonEntry / OrganizationEntry / GroupEntry
      → TemplateLoader         → templates/directory.php, parts/*, cards/*
```

**Filtering happens in the MDP query** (`people/query`, `organizations/query`, `groups/query`). Nothing fetches everything and filters in PHP. Facet options come from schema and resource-type enums, not from the result set.

> The MDP **silently ignores unknown predicates**. A typo returns unfiltered results. Use only keys documented in `docs/engineering/api-queries.md`.

## Local development

```bash
# Composer runs in the stack's PHP container
docker exec -w /var/www/html/web/app/plugins/wicket-wp-directory wicket-wp-stack-php-1 composer install
docker exec -w /var/www/html/web/app/plugins/wicket-wp-directory wicket-wp-stack-php-1 composer cs:lint
docker exec -w /var/www/html/web/app/plugins/wicket-wp-directory wicket-wp-stack-php-1 composer cs:fix
```

```bash
# Block editor script (Node pinned by Volta)
volta run npm run build
volta run npm run start
volta run npm run lint:js
```

- `build/` is committed (releases don't run a JS build). **Rebuild after any change under `blocks/`**, including `block.json`.
- Every PHP file starts with `declare(strict_types=1);`. Style: `@PSR12`, `@PER-CS`, `@PHP82Migration`.
- Namespace `Wicket\Directory\` → `src/`. Text domain `wicket-directory`.

## Tests

Tests live in the shared QA suite (`qa/tests/Unit/Directory/`), never in this repo. Every code change needs unit tests in the same PR.

```bash
docker exec -w /var/www/qa wicket-wp-stack-php-1 composer test:unit:directory
```

(Once the `wicket` CLI registers the package: `wicket test unit:directory`.)

Guard new test files with `wicket_skip_if_missing()` on a symbol your change introduces, so qa `main` stays green while the plugin PR is open. QA also enforces CSS rules (`DirectoryCssTest`), translations (`TranslationsTest`) and that `build/` matches `blocks/` (`DirectoryBlockTest`).

## Hooks

Most hooks have a per-directory variant ending in `_{slug}` (the directory post's slug). The global one runs first, then the slug one. The **Developer** tab on each directory lists every hook with its exact slug name.

> Changing a directory's slug changes its `_{slug}` hook names. Tick **This directory runs custom code** on the Developer tab so admins know.

| Hook | Type | Use it to |
|---|---|---|
| `wicket_directory/query_args`, `…_{slug}` | filter | Change the API query before it runs. Gets `$args` (`filter`, `page`, `sort`, `include`), `DirectoryConfig`, `RequestParams`. A group member list's query is a `people/query`; tell it apart with `$params->is_roster()`. |
| `wicket_directory/entry`, `…_{slug}` | filter | Change one card's data. Gets the entry's `to_array()`, the raw API resource and `DirectoryConfig`. Unknown keys are dropped and wrong-typed values are ignored; put custom data under `extra`. |
| `wicket_directory/before_render`, `…_{slug}` | action | Run code (or print output) before the listing. Gets `DirectoryConfig`, `RequestParams`, the `WP_Post`. Not fired for unpublished directories or the admin preview. |
| `wicket_directory/card_template` | filter | Swap the card template file. Gets the located path, `DirectoryConfig`, the `WP_Post`. A return that isn't an existing file is ignored. |
| `wicket_directory/facets`, `…_{slug}` | filter | Add filters to Refine Results from code (see below). |
| `wicket_directory/fields`, `…_{slug}` | filter | Register the `extra` fields your code adds, so the Developer tab lists them and the Advance editor offers them as `{{extra.key}}`. Edit screen only. |
| `wicket_directory/cache_ttl` | filter | API cache lifetime in seconds (default 600). `0` disables it. |
| `wicket_directory/labels_cache_ttl` | filter | Lifetime of the per-language label cache (default 3600). `0` disables it. |

### Example: add a field to cards

```php
use Wicket\Directory\Config\DirectoryConfig;

// 1. Put the value on each entry.
add_filter('wicket_directory/entry_members', function (array $entry, array $resource, DirectoryConfig $config): array {
    // $resource is the raw MDP record (id, attributes, relationships).
    $entry['extra']['chapter'] = my_chapter_name($resource['id']); // Your own lookup; keep it cheap or cached.
    return $entry;
}, 10, 3);

// 2. Register it so admins can insert {{extra.chapter}} in an Advance card.
add_filter('wicket_directory/fields_members', function (array $fields): array {
    $fields['chapter'] = 'Chapter';
    return $fields;
});
```

### Example: a filter from code

```php
use Wicket\Directory\Config\DirectoryConfig;

add_filter('wicket_directory/facets_members', function (array $facets, DirectoryConfig $config, WP_Post $directory, bool $members): array {
    if ($members) {
        return $facets; // The directory's own list only, not group member lists.
    }

    $facets['committee'] = [
        'label'   => __('Committee', 'my-theme'),
        'options' => fn (string $lang): array => my_committee_options($lang), // [['value' => group UUID, 'label' => name], …]
        'query'   => function (array $args, array $values): array {
            $args['filter']['group_members_group_uuid_in'] = $values;
            $args['filter']['group_members_active_eq'] = true; // Never send this key alone.
            return $args;
        },
    ];

    return $facets;
}, 10, 4);
```

Rules for custom facets:
- Keys: letters, digits, `_`, `-`; no `__`; max 64 characters.
- GET param: `wd{ID}_x-{key}[]` (`wd{ID}m_x-{key}[]` on member lists). Only option values are accepted.
- `query` runs only when the facet has a pick, before `query_args`. A non-array return is ignored; a `Throwable` is logged and the facet is skipped.
- Read picks elsewhere with `$params->custom('key')`.
- Custom facets render after the configured ones. **Hide Filters** hides them too.

## Theme overrides

Copy any template from the plugin's `templates/` folder to `{theme}/wicket-directory/` with the same relative path. A child theme wins over its parent.

```
templates/directory.php
templates/parts/search-bar.php | filters.php | results-header.php | pagination.php | no-results.php | roster-header.php
templates/cards/card-individual.php | card-organization.php | card-group.php | card-group-member.php | card-template.php
```

Example: `wp-content/themes/my-child/wicket-directory/cards/card-organization.php`.

Prefer, in this order: an **Advance template** (no code), the `entry` filter, then a template override. Overrides don't get plugin updates to that file.

When writing templates:
- **Escape everything.** The base plugin's `button`, `link` and `icon` components don't escape their args, so pass `esc_url()` / `esc_html()` values.
- **Contact info always goes through `Data\ContactResolver`.** Don't pick address/email/phone/website records by hand.
- Reuse base components (`get_component('button' | 'tag' | 'link' | 'icon' | 'alert' | 'search-form')`) and the theme's `wicket_pagination()`.

## Styling

- One stylesheet, `assets/css/directory.css`, loaded only on posts that contain the block.
- All colours and sizes come from a `--wd-*` token layer on `.wicket-directory`, mapped from the Wicket theme's runtime variables with fallbacks, e.g. `--wd-accent: var(--text-accent, #0a5c8a)`.
- To restyle on a client site, override `--wd-*` tokens rather than individual rules:

```css
.wicket-directory {
    --wd-accent: var(--text-accent-strong, #00406b);
    --wd-radius: 0;
}
```

- Card layout uses container queries.
- Styles needed only by non-Wicket themes go under `.wicket-directory--standalone`.
- No hard-coded colours or sizes outside the token layer, and no Tailwind utilities in plugin markup (QA enforces this).

## Translations

- Visitor-facing strings ship in Canadian French (`languages/wicket-directory-fr_CA.*`). Admin screens and the block editor stay English.
- Other French locales without their own file (e.g. `fr_FR` on WPML) fall back to `fr_CA`.
- Site translations (Loco Translate, `wp-content/languages/plugins/`) win over the bundled ones.
- New visitor strings: give short strings a context (`_x`, `esc_html_x`), add the French to the `.po`, then rebuild:

```bash
wp i18n make-pot . languages/wicket-directory.pot --domain=wicket-directory --slug=wicket-wp-directory --no-location --exclude=node_modules,vendor,tests,.ci,docs,dist,build --headers='{"Report-Msgid-Bugs-To":"https://wicket.io"}'
```

```bash
wp i18n make-mo languages/wicket-directory-fr_CA.po languages/
```

```bash
wp i18n make-php languages/wicket-directory-fr_CA.po languages/
```

## Caching

- Each page of results is cached in a transient for 10 minutes (`wicket_directory/cache_ttl`).
- Saving a directory (or deleting it) purges its transients and the shared label cache.
- The admin card preview never reads or writes the cache.
- Under a persistent object cache, old result keys simply expire.

## Rules of thumb

- Reuse `wicket-wp-base-plugin`: `wicket_api_client()`, `wicket_get_schema()`, `wicket_get_resource_types()`, `wicket_get_current_language()` (not `ICL_LANGUAGE_CODE`), `Wicket()->log()`.
- **Never call these per result row:** `wicket_search_organizations()`, `wicket_get_resource_type_name_by_slug()`, `wicket_get_*_connections_by_id()`.
- Every change must stay backwards-compatible: client sites run this stack. A breaking change is `feat!:` with `#major` in the PR title.
- Releases are automated on merge to `main`. Don't bump versions or tag by hand.
