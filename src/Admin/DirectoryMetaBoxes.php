<?php

declare(strict_types=1);

namespace Wicket\Directory\Admin;

use Wicket\Directory\Api\DirectoryRepository;
use Wicket\Directory\Api\OrganizationContacts;
use Wicket\Directory\Api\PersonEmployers;
use Wicket\Directory\Config\DirectoryConfig;
use Wicket\Directory\Config\DirectoryType;
use Wicket\Directory\Data\ContactResolver;
use Wicket\Directory\Data\EnumLabels;
use Wicket\Directory\Data\WordPressImages;
use Wicket\Directory\PostType\DirectoryPostType;
use Wicket\Directory\Query\RequestParams;
use Wicket\Directory\Template\FieldCatalog;
use Wicket\Directory\Template\TemplateGenerator;
use WP_Post;

/**
 * The settings meta box on the classic directory edit screen, and its save handler.
 *
 * One box holds the whole config: the Directory panels (type and eligibility)
 * on top, then the Card View, Filters and Developer tabs. A group directory has two
 * cards, each with its own facets: the Group card, and the Group Member card
 * of its member lists. Both tabs hold both (`data-wd-card`); in the Group List
 * + Member List view a switch above the tabs picks the one to set up, and the
 * other views show only the card visitors can reach. Each part posts its sections of
 * the config under one field (`wicket_directory[...]`). The save handler lays
 * the posted sections over the stored config, so a section that wasn't posted
 * keeps its stored value, and runs the result through
 * DirectoryConfig::sanitize() with the stored config as `$previous`. That
 * resets the type's settings on a type change and bumps cache_version.
 *
 * Views live in `src/Admin/views/` and aren't theme-overridable.
 */
final class DirectoryMetaBoxes
{
    /**
     * Name of the posted config array.
     */
    public const FIELD = 'wicket_directory';

    /**
     * Nonce action for the save handler.
     */
    public const NONCE_ACTION = 'wicket_directory_save';

    /**
     * Name of the nonce field.
     */
    public const NONCE_FIELD = '_wicket_directory_nonce';

    /**
     * Config sections the box posts. Each one replaces the stored section as
     * a whole, so every field of a section must have a control.
     */
    public const SECTIONS = ['type', 'eligibility', 'card', 'facets', 'member_card', 'member_facets', 'roster', 'developer'];

    /**
     * `data-wd-card` of the group card's settings.
     */
    public const CARD_GROUP = 'group';

    /**
     * `data-wd-card` of the Group Member card's settings.
     */
    public const CARD_MEMBER = 'member';

    /**
     * Key of the field picker's group of registered custom fields.
     */
    public const CUSTOM_FIELDS = 'custom';

    /**
     * Script handle for the edit screen.
     */
    public const SCRIPT_HANDLE = 'wicket-directory-admin';

    /**
     * Style handle for the edit screen.
     */
    public const STYLE_HANDLE = 'wicket-directory-admin';

    /**
     * A Filters tab choice that applies only while Group status is All (F.5):
     * the end of that select's name, for admin.js.
     */
    public const NEEDS_ALL_GROUP_STATUS = '[eligibility][group_status]';

    /**
     * A Filters tab choice that applies only while Group member status is All
     * (F.5): the end of that select's name, for admin.js.
     */
    public const NEEDS_ALL_MEMBER_STATUS = '[roster][member_status]';

    /**
     * Membership tier choices.
     */
    private MembershipTiers $tiers;

    /**
     * Organization and contact record types.
     */
    private ResourceTypes $resource_types;

    /**
     * Data-field choices.
     */
    private SchemaFields $schema_fields;

    /**
     * Group choices for the exclude list.
     */
    private Groups $groups;

    /**
     * The MDP features this environment has on.
     */
    private EnvironmentFeatures $features;

    /**
     * Each data source is loaded once, however many panels use it. Tests pass
     * ones with fake loaders.
     *
     * @param MembershipTiers|null $tiers          Tier choices.
     * @param ResourceTypes|null   $resource_types Organization, group and contact record types.
     * @param SchemaFields|null    $schema_fields  Data-field choices.
     * @param Groups|null          $groups         Group choices for the exclude list.
     * @param EnvironmentFeatures|null $features   The environment's MDP features.
     */
    public function __construct(?MembershipTiers $tiers = null, ?ResourceTypes $resource_types = null, ?SchemaFields $schema_fields = null, ?Groups $groups = null, ?EnvironmentFeatures $features = null)
    {
        $this->tiers = $tiers ?? new MembershipTiers();
        $this->resource_types = $resource_types ?? new ResourceTypes();
        $this->schema_fields = $schema_fields ?? new SchemaFields();
        $this->groups = $groups ?? new Groups();
        $this->features = $features ?? new EnvironmentFeatures();
    }

    /**
     * Hook into WordPress.
     *
     * @return void
     */
    public function register(): void
    {
        add_action('add_meta_boxes_' . DirectoryPostType::POST_TYPE, [$this, 'add_meta_boxes']);
        add_action('save_post_' . DirectoryPostType::POST_TYPE, [$this, 'save'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_filter('enter_title_here', [$this, 'title_placeholder'], 10, 2);
        add_action('post_submitbox_misc_actions', [$this, 'render_cache_note']);
    }

    /**
     * Tell admins, in the Publish box, how often a published directory's
     * results refresh from Wicket, and that Update refreshes them now.
     *
     * The interval is DirectoryRepository::cache_ttl(), so it follows the
     * wicket_directory/cache_ttl filter. Update works under a persistent
     * object cache too: a save changes every cache key (see DirectoryCache).
     * Drafts never render, so they get no note.
     *
     * @param WP_Post $post Post being edited (any post type).
     *
     * @return void
     */
    public function render_cache_note(WP_Post $post): void
    {
        if ($post->post_type !== DirectoryPostType::POST_TYPE || $post->post_status !== 'publish') {
            return;
        }

        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();
        $ttl = (new DirectoryRepository())->cache_ttl($post, $config);

        $this->view('cache-note', [
            'interval' => $ttl > 0 ? self::interval_label($ttl) : '',
        ]);
    }

    /**
     * A cache lifetime in words: whole hours, else whole minutes, else seconds.
     *
     * @param int $seconds Positive number of seconds.
     *
     * @return string E.g. "10 minutes".
     */
    public static function interval_label(int $seconds): string
    {
        if ($seconds % 3600 === 0) {
            $hours = intdiv($seconds, 3600);

            /* translators: %d: number of hours. */
            return sprintf(_n('%d hour', '%d hours', $hours, 'wicket-directory'), $hours);
        }

        if ($seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            /* translators: %d: number of minutes. */
            return sprintf(_n('%d minute', '%d minutes', $minutes, 'wicket-directory'), $minutes);
        }

        /* translators: %d: number of seconds. */
        return sprintf(_n('%d second', '%d seconds', $seconds, 'wicket-directory'), $seconds);
    }

    /**
     * Add the settings box.
     *
     * @return void
     */
    public function add_meta_boxes(): void
    {
        add_meta_box(
            'wicket-directory-settings',
            __('Directory settings', 'wicket-directory'),
            [$this, 'render_box'],
            DirectoryPostType::POST_TYPE,
            'normal',
            'high'
        );
    }

    /**
     * Print the settings box: the nonce, the Directory panels, then the Card
     * View, Filters and Developer tabs.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_box(WP_Post $post): void
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

        $this->view('settings', [
            'directory' => fn () => $this->render_directory_box($post),
            'switch'    => fn () => $this->render_card_switch($post),
            'tabs'      => [
                'card'      => [__('Card View', 'wicket-directory'), fn () => $this->render_card_box($post)],
                'filters'   => [__('Filters', 'wicket-directory'), fn () => $this->render_filters_box($post)],
                'developer' => [__('Developer', 'wicket-directory'), fn () => $this->render_developer_box($post)],
            ],
        ]);
    }

    /**
     * The title field's placeholder on the directory edit screen.
     *
     * @param string $placeholder The default placeholder.
     * @param mixed  $post        Post being edited (WordPress passes a WP_Post).
     *
     * @return string
     */
    public function title_placeholder(string $placeholder, mixed $post = null): string
    {
        return $post instanceof WP_Post && $post->post_type === DirectoryPostType::POST_TYPE
            ? __('Directory name, e.g. Individual Members', 'wicket-directory')
            : $placeholder;
    }

    /**
     * Print the Directory panels: type, eligibility and, for groups, the
     * member list (Default View, its group, Group Member Status).
     *
     * Tiers are listed for the stored type only. A type change clears them on
     * save, so the box asks the admin to save before choosing new ones. The
     * groups to exclude are loaded only for a saved group directory, for the
     * same reason and to spare the request on other types.
     * Selections that the MDP no longer lists (or that couldn't be loaded) are
     * still shown, checked, so saving doesn't drop them silently.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_directory_box(WP_Post $post): void
    {
        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();
        $lang = (string) wicket_get_current_language();

        $is_group = $config->type === DirectoryType::Group;
        $tiers = $is_group ? [] : $this->tiers->for_type($config->type, $lang);
        $org_types = $this->resource_types->for('organizations', $lang);
        $group_types = $this->resource_types->for('groups', $lang);
        $groups = $is_group ? $this->groups->choices($lang) : [];

        $this->view('directory', [
            'field'           => self::FIELD,
            'config'          => $config,
            'types'           => DirectoryType::cases(),
            /* translators: %s: Membership tier UUID. */
            'tiers'           => self::with_saved($tiers, $config->eligibility['membership_ids'], __('Unknown tier (%s)', 'wicket-directory')),
            'tiers_failed'      => !$is_group && $this->tiers->failed(),
            /* translators: %s: Organization type slug. */
            'org_types'         => self::with_saved($org_types, $config->eligibility['org_types'], __('Unknown type (%s)', 'wicket-directory')),
            'org_types_empty'   => $org_types === [],
            /* translators: %s: Group type slug. */
            'group_types'       => self::with_saved($group_types, $config->eligibility['group_types'], __('Unknown type (%s)', 'wicket-directory')),
            'group_types_empty' => $group_types === [],
            'group_statuses'    => [
                DirectoryConfig::GROUP_STATUS_ACTIVE   => __('Active', 'wicket-directory'),
                DirectoryConfig::GROUP_STATUS_INACTIVE => __('Inactive', 'wicket-directory'),
                DirectoryConfig::GROUP_STATUS_ALL      => __('All', 'wicket-directory'),
            ],
            /* translators: %s: Group UUID. */
            'groups'            => self::with_saved($groups, $config->eligibility['excluded_groups'], __('Unknown group (%s)', 'wicket-directory')),
            'groups_failed'     => $is_group && $this->groups->failed($lang),
            'views'             => [
                DirectoryConfig::VIEW_GROUPS         => __('Group List', 'wicket-directory'),
                DirectoryConfig::VIEW_MEMBERS        => __('Group Members', 'wicket-directory'),
                DirectoryConfig::VIEW_GROUPS_MEMBERS => __('Group List + Member List', 'wicket-directory'),
            ],
            /* translators: %s: Group UUID. */
            'roster_groups'     => self::with_saved($groups, array_filter([$config->roster['group']]), __('Unknown group (%s)', 'wicket-directory')),
            'member_statuses'   => [
                DirectoryConfig::MEMBER_STATUS_ACTIVE   => __('Active', 'wicket-directory'),
                DirectoryConfig::MEMBER_STATUS_INACTIVE => __('Inactive', 'wicket-directory'),
                DirectoryConfig::MEMBER_STATUS_ALL      => __('All', 'wicket-directory'),
            ],
        ]);
    }

    /**
     * Print the Group Card / Group Member Card switch, for a saved group directory.
     *
     * It shows only in the Group List + Member List view, the one with both
     * cards; `assets/js/admin.js` then shows the chosen card's settings in the
     * Card View and Filters tabs. It isn't part of the config: its radios
     * aren't under `wicket_directory[...]`.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_card_switch(WP_Post $post): void
    {
        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();

        if ($config->type !== DirectoryType::Group) {
            return;
        }

        $this->view('card-switch', [
            'view'  => $config->roster['default_view'],
            'cards' => [
                self::CARD_GROUP  => __('Group Card', 'wicket-directory'),
                self::CARD_MEMBER => __('Group Member Card', 'wicket-directory'),
            ],
        ]);
    }

    /**
     * Print the Card View tab: what each card shows.
     *
     * Each card has a Layout switch: Standard (the checklist) or Advance (its
     * `[col]` / `{{field}}` template, with a field picker from
     * Template\FieldCatalog and the template the checklist stands for, from
     * Template\TemplateGenerator, to start from). The picker ends with the
     * custom fields code registers (DeveloperTab::fields(), `extra.{key}`), on
     * both of a group directory's cards.
     *
     * The live preview (CardPreview, `views/preview.php`) comes first: one
     * panel, which shows whichever card's settings are shown.
     *
     * Only the saved type's settings are shown, in card_groups() order. A type
     * change resets the card on save, so the tab asks the admin to save first.
     * As in the Directory panels, saved data fields and contact types the MDP
     * no longer lists are still offered, selected. A group directory gets the
     * Group card and the Group Member card (member_card_groups() order), each
     * in its own `data-wd-card` section.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_card_box(WP_Post $post): void
    {
        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();
        $lang = (string) wicket_get_current_language();
        $custom = self::custom_field_group(DeveloperTab::fields($config, $post));

        $this->view('preview', CardPreview::panel_args($post));

        if ($config->type !== DirectoryType::Group) {
            $this->view('card', $this->card_view_args($config, $config->card, $config->type, self::card_fields($config->type), self::card_groups($config->type), $lang, false, $custom));

            return;
        }

        $this->card_sections($config, [
            self::CARD_GROUP  => fn () => $this->view('card', [
                'label' => __('Group card details', 'wicket-directory'),
                'intro' => __('Choose what each group\'s card shows in the group list.', 'wicket-directory'),
            ] + $this->card_view_args($config, $config->card, DirectoryType::Group, self::card_fields(DirectoryType::Group), self::card_groups(DirectoryType::Group), $lang, false, $custom)),
            self::CARD_MEMBER => fn () => $this->view('card', [
                'section'   => 'member_card',
                'id_prefix' => 'wicket-directory-member-card-',
                'label'     => __('Group Member card details', 'wicket-directory'),
                'intro'     => __('Choose what each member\'s card shows in a group\'s member list. Contact details start off: the list is public.', 'wicket-directory'),
            ] + $this->card_view_args($config, $config->member_card, DirectoryType::Individual, self::member_card_fields(), self::member_card_groups(), $lang, true, $custom)),
        ]);
    }

    /**
     * Print the Filters tab: the facets visitors refine results with.
     *
     * Rows are the configured facets, in order. The add picker offers every
     * data field with an enum (a facet's choices come from it) and, for
     * organization directories, the organization type. Group directories
     * offer the group type only, and their member lists (a section of their
     * own) every person data field with an enum. Adding, removing and
     * reordering rows is `assets/js/admin.js`; without it, labels can still be
     * edited. A saved facet the picker no longer offers stays, marked: the
     * directory hides it from visitors until it has choices again.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_filters_box(WP_Post $post): void
    {
        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();
        $lang = (string) wicket_get_current_language();

        if ($config->type !== DirectoryType::Group) {
            $this->view('filters', $this->filters_view_args($config->facets, $config->type, $lang, false, $config->eligibility['require_active_membership'], $config));

            return;
        }

        $this->card_sections($config, [
            self::CARD_GROUP  => fn () => $this->view('filters', [
                'label' => __('Group list filter facets', 'wicket-directory'),
            ] + $this->filters_view_args($config->facets, DirectoryType::Group, $lang, false, false, $config)),
            self::CARD_MEMBER => fn () => $this->view('filters', [
                'section'   => 'member_facets',
                'id_prefix' => 'wicket-directory-member-facet',
                'label'     => __('Member list filter facets', 'wicket-directory'),
            ] + $this->filters_view_args($config->member_facets, DirectoryType::Individual, $lang, true, false, $config)),
        ]);
    }

    /**
     * Print the Developer tab: the Custom code switch and Developer Notes, the
     * hook reference with this directory's slug-scoped names, and the custom
     * fields and filters code registers (DeveloperTab).
     *
     * Nothing here changes how the directory renders.
     *
     * @param WP_Post $post Directory being edited.
     *
     * @return void
     */
    public function render_developer_box(WP_Post $post): void
    {
        $config = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();

        $this->view('developer', [
            'field'     => self::FIELD,
            'developer' => $config->developer,
            'slug'      => $post->post_name,
            'hooks'     => DeveloperTab::hooks($post->post_name),
            'fields'    => DeveloperTab::fields($config, $post),
            'facets'    => DeveloperTab::facets($config, $post),
        ]);
    }

    /**
     * Print a group directory's two card sections, Group and Group Member.
     *
     * Each is wrapped in `data-wd-card`. A section whose card the saved
     * Default View can't reach starts hidden; `assets/js/admin.js` keeps them
     * in step with the Default View and the card switch. Both are always
     * printed, and post, so switching views never loses settings.
     *
     * @param DirectoryConfig                 $config   The saved group directory's config.
     * @param array<string, callable(): void> $sections CARD_GROUP and CARD_MEMBER => printer.
     *
     * @return void
     */
    private function card_sections(DirectoryConfig $config, array $sections): void
    {
        $hidden = match ($config->roster['default_view']) {
            DirectoryConfig::VIEW_GROUPS  => self::CARD_MEMBER,
            DirectoryConfig::VIEW_MEMBERS => self::CARD_GROUP,
            default                       => '',
        };

        foreach ($sections as $card => $print) {
            printf('<div class="wd-card-section" data-wd-card="%s"%s>', esc_attr($card), $card === $hidden ? ' hidden' : '');
            $print();
            echo '</div>';
        }
    }

    /**
     * The Card View view's args for one card.
     *
     * @param DirectoryConfig      $config      The saved config.
     * @param array<string, mixed> $card        The card's saved toggles.
     * @param DirectoryType        $schema_type Whose data fields and contact records the card shows.
     * @param array{toggles: array<string, array{label: string, description: string}>, images: array<string, string>, refs: array<string, array{label: string, description: string, kinds: list<string>}>, contacts: array<string, string>} $fields From card_fields().
     * @param list<list<string>>   $groups      From card_groups().
     * @param string               $lang        Two-letter language code.
     * @param bool                 $members     The Group Member card.
     * @param array<string, array{label: string, fields: array<string, string>}> $custom From custom_field_group(): added to the field picker.
     *
     * @return array<string, mixed>
     */
    private function card_view_args(DirectoryConfig $config, array $card, DirectoryType $schema_type, array $fields, array $groups, string $lang, bool $members = false, array $custom = []): array
    {
        $schemas = $this->schema_fields->for_type($schema_type, $lang);
        $tag_values = array_map(self::ref_value(...), $card['tag_chips'] ?? []);
        $refs = [];

        foreach ($fields['refs'] as $key => $ref) {
            $selected = self::ref_value($card[$key]);
            $refs[$key] = $ref + ['selected' => $selected, 'choices' => self::ref_choices($schemas, $ref['kinds'], [$selected])];
        }

        $toggles = $fields['toggles'];

        if (isset($toggles['post_nominal']) && $this->features->enabled(EnvironmentFeatures::POST_NOMINAL) === false) {
            $toggles['post_nominal'] = [
                'description' => __('Designation is not enabled in this MDP environment.', 'wicket-directory'),
                'locked'      => true,
            ] + $toggles['post_nominal'];
        }

        $images = [];

        foreach ($fields['images'] as $key => $label) {
            $images[$key] = ['label' => $label, 'selected' => $card[$key], 'choices' => $this->image_choices($schema_type)];
        }

        $contacts = [];

        foreach (ContactResolver::RELATIONSHIPS as $key => $resource_type) {
            // Group cards have no contact rules.
            if (!isset($fields['contacts'][$key])) {
                continue;
            }

            $saved = $card[$key]['type'] === DirectoryConfig::CONTACT_ANY ? [] : [$card[$key]['type']];

            $contacts[$key] = [
                'label' => $fields['contacts'][$key],
                'noun'  => self::contact_nouns()[$key],
                /* translators: %s: Contact record type slug. */
                'types' => self::with_saved($this->resource_types->for($resource_type, $lang), $saved, __('Unknown type (%s)', 'wicket-directory')),
            ];
        }

        $org_contact = null;

        if (isset($card['org_contact'])) {
            $records = [];

            foreach (DirectoryConfig::ORG_CONTACT_RECORDS as $key) {
                $saved = $card['org_contact'][$key]['type'] === DirectoryConfig::CONTACT_ANY ? [] : [$card['org_contact'][$key]['type']];

                $records[$key] = [
                    'label' => self::contact_labels()[$key],
                    'noun'  => self::contact_nouns()[$key],
                    /* translators: %s: Contact record type slug. */
                    'types' => self::with_saved($this->resource_types->for(ContactResolver::RELATIONSHIPS[$key], $lang), $saved, __('Unknown type (%s)', 'wicket-directory')),
                ];
            }

            $org_contact = [
                'sources' => [
                    DirectoryConfig::ORG_CONTACT_OWNER        => __('Membership Owner', 'wicket-directory'),
                    DirectoryConfig::ORG_CONTACT_RELATIONSHIP => __('Relationship Types', 'wicket-directory'),
                ],
                /* translators: %s: Relationship type slug. */
                'types'   => self::with_saved($this->resource_types->for(EnumLabels::RELATIONSHIP_TYPES, $lang), $card['org_contact']['relationship_types'], __('Unknown type (%s)', 'wicket-directory')),
                'hints'   => [
                    DirectoryConfig::ORG_CONTACT_OWNER        => __('The owner of the organization\'s active membership. With types chosen, only an owner with an active relationship of one of them to the organization shows. When the directory is limited to tiers, only those memberships\' owners count; otherwise every owner does.', 'wicket-directory'),
                    DirectoryConfig::ORG_CONTACT_RELATIONSHIP => sprintf(
                        /* translators: %d: The most people one card lists. */
                        __('Everyone with an active relationship of the chosen types to the organization, or of any type when none is chosen. Up to %d people per card.', 'wicket-directory'),
                        OrganizationContacts::MAX_PER_ORG,
                    ),
                ],
                'toggles' => [
                    'name'         => __('Name', 'wicket-directory'),
                    'relationship' => __('Relationship type, next to the name', 'wicket-directory'),
                    'title'        => __('Job title', 'wicket-directory'),
                ],
                'records' => $records,
            ];
        }

        $employer = null;

        if (isset($card['employer'])) {
            $employer = [
                /* translators: %s: Relationship type slug. */
                'types' => self::with_saved($this->resource_types->for(EnumLabels::RELATIONSHIP_TYPES, $lang), $card['employer']['relationship_types'], __('Unknown type (%s)', 'wicket-directory')),
                'hint'  => __('Only organizations linked by one of these relationship types are shown. Leave empty to include every relationship type.', 'wicket-directory'),
                // The quantity field: the individual card's only, not the Group Member card's.
                'limit' => $members ? null : [
                    'max'         => PersonEmployers::MAX_PER_PERSON,
                    'placeholder' => sprintf(
                        /* translators: %d: The most organizations one card lists. */
                        __('Max (%d)', 'wicket-directory'),
                        PersonEmployers::MAX_PER_PERSON,
                    ),
                    'hint'        => sprintf(
                        /* translators: %1$d: The most organizations one card lists. */
                        __('Up to %1$d organizations per card. If left empty, the card shows the maximum of %1$d.', 'wicket-directory'),
                        PersonEmployers::MAX_PER_PERSON,
                    ),
                ],
            ];
        }

        return [
            'field'                 => self::FIELD,
            'config'                => $config,
            'card'                  => $card,
            'org_contact'           => $org_contact,
            'employer'              => $employer,
            'groups'                => $groups,
            'toggles'               => $toggles,
            'images'                => $images,
            'refs'                  => $refs,
            'tag_chips'             => self::ref_choices($schemas, [SchemaFields::KIND_TEXT, SchemaFields::KIND_LIST], $tag_values),
            'tag_values'            => $tag_values,
            'schemas_failed'        => $fields['refs'] !== [] && $this->schema_fields->failed(),
            'contacts'              => $contacts,
            'resource_types_failed' => ($contacts !== [] || $org_contact !== null || $employer !== null) && $this->resource_types->failed(),
            'address_formats'       => [
                'full'                  => __('Full address', 'wicket-directory'),
                'city_province_country' => __('City, province/state, country', 'wicket-directory'),
                'city_province'         => __('City, province/state', 'wicket-directory'),
            ],
            'fields'                => FieldCatalog::grouped($config->type, $members, self::catalog_data_fields($schemas)) + $custom,
            'generated'             => TemplateGenerator::generate($config->type, $card, $members),
        ];
    }

    /**
     * The field picker's Custom Fields group: the fields code registers
     * through `wicket_directory/fields`, as `extra.{key}` tags.
     *
     * @param list<array{key: string, label: string, description: string, tag: string}> $fields From DeveloperTab::fields().
     *
     * @return array<string, array{label: string, fields: array<string, string>}> Empty when none are registered.
     */
    public static function custom_field_group(array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        $tags = [];

        foreach ($fields as $field) {
            $tags['extra.' . $field['key']] = $field['label'];
        }

        return [self::CUSTOM_FIELDS => ['label' => __('Custom Fields', 'wicket-directory'), 'fields' => $tags]];
    }

    /**
     * Where a profile image or logo can come from.
     *
     * A source that can't work here is listed but can't be chosen: photos are
     * off in the MDP, or this site has no Account Centre.
     *
     * @param DirectoryType $type Whose image it is.
     *
     * @return array<string, array{label: string, available: bool}> DirectoryConfig::IMAGE_SOURCES => choice.
     */
    private function image_choices(DirectoryType $type): array
    {
        $organization = $type === DirectoryType::Organization;
        $photos = $this->features->enabled(
            EnvironmentFeatures::PROFILE_PHOTOS,
            $organization ? EnvironmentFeatures::ORGANIZATION_PHOTO : EnvironmentFeatures::PERSON_PHOTO,
        ) !== false;
        $uploads = WordPressImages::available();

        /* translators: %s: Image source. */
        $no_photos = __('%s (not enabled in this environment)', 'wicket-directory');
        /* translators: %s: Image source. */
        $no_uploads = __('%s (needs the Wicket Account Centre plugin)', 'wicket-directory');
        $choice = static fn (string $label, bool $available, string $reason): array => [
            'label'     => $available ? $label : sprintf($reason, $label),
            'available' => $available,
        ];

        return [
            DirectoryConfig::IMAGE_MDP              => $choice(
                $organization ? __('Logo stored in the MDP', 'wicket-directory') : __('Profile photo stored in the MDP', 'wicket-directory'),
                $photos,
                $no_photos,
            ),
            DirectoryConfig::IMAGE_WORDPRESS           => $choice(
                $organization ? __('Logo stored in WordPress', 'wicket-directory') : __('Profile picture stored in WordPress', 'wicket-directory'),
                $uploads,
                $no_uploads,
            ),
            DirectoryConfig::IMAGE_MDP_OR_WORDPRESS => $choice(
                __('MDP, or WordPress when the MDP has none', 'wicket-directory'),
                $uploads,
                $no_uploads,
            ),
        ];
    }

    /**
     * The data fields the Advance editor's field picker lists: every field of
     * the card's schemas, labelled "Schema › Field".
     *
     * @param array<string, array{label: string, fields: array<string, array{label: string, kind: string, enum: bool}>}> $schemas From SchemaFields::for_type().
     *
     * @return list<array{schema_key: string, field: string, label: string}>
     */
    private static function catalog_data_fields(array $schemas): array
    {
        $fields = [];

        foreach ($schemas as $schema_key => $schema) {
            foreach ($schema['fields'] as $field => $meta) {
                $fields[] = [
                    'schema_key' => (string) $schema_key,
                    'field'      => (string) $field,
                    'label'      => $schema['label'] . ' › ' . $meta['label'],
                ];
            }
        }

        return $fields;
    }

    /**
     * The Filters view's args for one list of facets.
     *
     * @param list<array{source: string, schema_key: string, field: string, label: string}> $facets The saved facets.
     * @param DirectoryType $type What the facets filter: picks the choices offered.
     * @param string        $lang Two-letter language code.
     * @param bool          $members     For a group directory's member lists.
     * @param bool          $active_only The directory is limited to active members (saved setting).
     * @param DirectoryConfig|null $config The saved config: which status settings are All (F.5).
     *
     * @return array<string, mixed>
     */
    private function filters_view_args(array $facets, DirectoryType $type, string $lang, bool $members = false, bool $active_only = false, ?DirectoryConfig $config = null): array
    {
        $choices = self::facet_choices($type, $this->schema_fields->for_facets($type, $lang), $members);
        $any_status = !$members && $type !== DirectoryType::Group;
        $available = [];

        foreach ($choices as $group) {
            $available += $group;
        }

        $rows = [];

        foreach ($facets as $facet) {
            $key = RequestParams::facet_key($facet);

            $rows[] = $facet + [
                'sub'         => '',
                'setting'     => $this->facet_setting($facet['source'], $facet['settings']['types'] ?? [], $lang),
                'key'         => $key,
                'name'        => $available[$key]['name'] ?? self::facet_code($facet),
                'placeholder' => self::facet_placeholder($facet),
                'available'   => isset($available[$key]),
                'code'        => self::facet_code($facet),
                'status_off'  => $any_status && $active_only && $facet['source'] === DirectoryConfig::FACET_MEMBERSHIP_STATUS,
                // A status facet whose setting isn't All (F.5): kept, not shown.
                'needs_all'   => $available[$key]['needs_all'] ?? '',
            ];
        }

        foreach ($choices as $group => $group_choices) {
            foreach ($group_choices as $key => $choice) {
                $choices[$group][$key]['code'] = self::facet_code($choice);
            }
        }

        // A new row of a facet with a setting is cloned from its own template, which holds the picker.
        $settings = [];

        foreach ($choices as $group_choices) {
            foreach ($group_choices as $choice) {
                $setting = $this->facet_setting($choice['source'], [], $lang);

                if ($setting !== null) {
                    $settings[$choice['source']] = $setting;
                }
            }
        }

        return [
            'field'          => self::FIELD,
            'rows'           => $rows,
            'choices'        => $choices,
            'settings'       => $settings,
            'schemas_failed' => $type !== DirectoryType::Group && $this->schema_fields->failed(),
            'any_status'     => $any_status,
            // The status settings this list's choices wait on (F.5): end of the select's name => not All.
            'needs_all'      => self::needs_all($choices, $config),
            'active_only'    => $active_only,
        ];
    }

    /**
     * The status settings a list's choices wait on (F.5), and whether each is
     * off (not All) in the saved config.
     *
     * @param array<string, array<string, array<string, mixed>>> $choices facet_choices()' result.
     * @param DirectoryConfig|null                               $config  The saved config.
     *
     * @return array<string, bool> NEEDS_ALL_* => not All.
     */
    private static function needs_all(array $choices, ?DirectoryConfig $config): array
    {
        $needs = [];

        foreach ($choices as $group) {
            foreach ($group as $choice) {
                $setting = $choice['needs_all'] ?? '';

                if ($setting !== '') {
                    $needs[$setting] = $config !== null && !match ($setting) {
                        self::NEEDS_ALL_GROUP_STATUS => $config->offers_group_status(),
                        default                      => $config->offers_member_status(),
                    };
                }
            }
        }

        return $needs;
    }

    /**
     * A facet's setting, for its row in the Filters tab (F.4).
     *
     * The group facets pick the group types (Group, Group type) or the roles
     * (Group role) they offer; none ticked = all. Saved values Wicket no
     * longer has stay listed, so saving keeps them.
     *
     * @param string       $source Facet source.
     * @param list<string> $saved  The saved `settings.types`.
     * @param string       $lang   Two-letter language code.
     *
     * @return array{label: string, help: string, choices: array<string, array<string, string>>, selected: list<string>}|null
     *         Null for a facet without a setting.
     */
    private function facet_setting(string $source, array $saved, string $lang): ?array
    {
        [$label, $help, $resource_type] = match ($source) {
            DirectoryConfig::FACET_MEMBER_GROUP      => [
                __('Group types to list', 'wicket-directory'),
                __('Visitors pick from the active groups of these types. None = every type.', 'wicket-directory'),
                'groups',
            ],
            DirectoryConfig::FACET_GROUP_ROLE        => [
                __('Roles to offer', 'wicket-directory'),
                __('None = every role.', 'wicket-directory'),
                'group_members',
            ],
            DirectoryConfig::FACET_MEMBER_GROUP_TYPE => [
                __('Group types to offer', 'wicket-directory'),
                __('None = every group type.', 'wicket-directory'),
                'groups',
            ],
            default                                  => [null, null, null],
        };

        if ($resource_type === null) {
            return null;
        }

        return [
            'label'    => $label,
            'help'     => $help,
            /* translators: %s: Resource type slug. */
            'choices'  => ['' => self::with_saved($this->resource_types->for($resource_type, $lang), $saved, __('Unknown type (%s)', 'wicket-directory'))],
            'selected' => $saved,
        ];
    }

    /**
     * Save the posted config.
     *
     * Runs on save_post_wicket_directory. Skips autosaves, revisions, requests
     * without a valid nonce (REST, quick edit, code) and users who can't manage
     * directories.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post object.
     *
     * @return void
     */
    public function save(int $post_id, WP_Post $post): void
    {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE_FIELD]) && is_string($_POST[self::NONCE_FIELD])
            ? sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD]))
            : '';

        if ($nonce === '' || !wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }

        if (!current_user_can(DirectoryPostType::CAPABILITY) || !current_user_can('edit_post', $post_id)) {
            return;
        }

        $posted = isset($_POST[self::FIELD]) && is_array($_POST[self::FIELD]) ? wp_unslash($_POST[self::FIELD]) : [];
        $previous = DirectoryConfig::from_post($post) ?? DirectoryConfig::defaults();

        $config = DirectoryConfig::sanitize(self::merge($previous->to_array(), $posted), $previous);

        update_post_meta($post_id, DirectoryPostType::META_KEY, $config->to_array());
    }

    /**
     * Load the edit screen script and styles on directory edit screens only.
     *
     * @param string $hook_suffix The current admin page.
     *
     * @return void
     */
    public function enqueue_assets(string $hook_suffix): void
    {
        if (!in_array($hook_suffix, ['post.php', 'post-new.php'], true)) {
            return;
        }

        $screen = get_current_screen();

        if ($screen === null || $screen->post_type !== DirectoryPostType::POST_TYPE) {
            return;
        }

        wp_enqueue_style(
            self::STYLE_HANDLE,
            WICKET_DIRECTORY_URL . 'assets/css/admin.css',
            [],
            WICKET_DIRECTORY_VERSION
        );

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            WICKET_DIRECTORY_URL . 'assets/js/admin.js',
            [],
            WICKET_DIRECTORY_VERSION,
            ['in_footer' => true]
        );
    }

    /**
     * Lay the posted sections over the stored config.
     *
     * Each section in SECTIONS that was posted replaces the stored one whole;
     * anything else posted is ignored. sanitize() validates the result.
     *
     * @param array<string, mixed> $stored The stored config, as from to_array().
     * @param array<mixed>         $posted The posted `wicket_directory` array.
     *
     * @return array<string, mixed>
     */
    public static function merge(array $stored, array $posted): array
    {
        return array_replace($stored, array_intersect_key($posted, array_flip(self::SECTIONS)));
    }

    /**
     * The card settings of a type, with their admin labels.
     *
     * Keys match DirectoryConfig's card defaults for the type: `toggles` are
     * its boolean keys, `images` its image sources, `refs` its single data-field references (with the
     * field kinds each accepts), `contacts` its contact rules. tag_chips,
     * address_format and website_label have controls of their own.
     *
     * @param DirectoryType $type Directory type.
     *
     * @return array{
     *     toggles: array<string, array{label: string, description: string}>,
     *     images: array<string, string>,
     *     refs: array<string, array{label: string, description: string, kinds: list<string>}>,
     *     contacts: array<string, string>,
     * }
     */
    public static function card_fields(DirectoryType $type): array
    {
        $any = [SchemaFields::KIND_TEXT, SchemaFields::KIND_LIST];
        $eyebrow = [
            'label'       => __('Eyebrow', 'wicket-directory'),
            'description' => __('A data field shown above the name, e.g. a business type.', 'wicket-directory'),
            'kinds'       => $any,
        ];
        $shared = [
            'member_id'       => [
                'label'       => __('Member ID', 'wicket-directory'),
                'description' => '',
            ],
            'membership_tier' => [
                'label'       => __('Membership tier', 'wicket-directory'),
                'description' => __('Adds one API request per page of results.', 'wicket-directory'),
            ],
        ];

        return match ($type) {
            DirectoryType::Individual => [
                'toggles'  => [
                    'salutation'   => ['label' => __('Salutation', 'wicket-directory'), 'description' => ''],
                    'middle_name'  => ['label' => __('Middle name', 'wicket-directory'), 'description' => ''],
                    'suffix'       => ['label' => __('Suffix', 'wicket-directory'), 'description' => ''],
                    'job_title'    => ['label' => __('Job title', 'wicket-directory'), 'description' => ''],
                    'post_nominal' => [
                        'label'       => __('Designation', 'wicket-directory'),
                        'description' => __('The person\'s post-nominal letters in the MDP, after the name: "Jane Doe, PhD".', 'wicket-directory'),
                    ],
                ] + $shared,
                'images'   => ['profile_image' => __('Profile image', 'wicket-directory')],
                'refs'     => ['eyebrow' => $eyebrow],
                'contacts' => self::contact_labels(),
            ],
            DirectoryType::Organization => [
                'toggles'  => [
                    'org_type'    => ['label' => __('Organization type', 'wicket-directory'), 'description' => ''],
                    'description' => [
                        'label'       => __('Description', 'wicket-directory'),
                        'description' => __('Long descriptions get a Show more link.', 'wicket-directory'),
                    ],
                ] + $shared,
                'images'   => ['logo' => __('Logo', 'wicket-directory')],
                'refs'     => ['eyebrow' => $eyebrow],
                'contacts' => self::contact_labels(),
            ],
            DirectoryType::Group => [
                'toggles'  => [
                    'status'       => ['label' => __('Status', 'wicket-directory'), 'description' => __('Active or Inactive, next to the name.', 'wicket-directory')],
                    'group_type'   => ['label' => __('Group type', 'wicket-directory'), 'description' => ''],
                    'description'  => ['label' => __('Description', 'wicket-directory'), 'description' => ''],
                    'member_count' => [
                        'label'       => __('Active member count', 'wicket-directory'),
                        'description' => __('Counts each active member once. Adds one API request per page of results.', 'wicket-directory'),
                    ],
                    'view_members' => [
                        'label'       => __('View Members button', 'wicket-directory'),
                        'description' => __('Opens the group\'s member list. Shown only in the Group List + Member List view; when off, the card has no way to reach it.', 'wicket-directory'),
                    ],
                ],
                'images'   => [],
                'refs'     => [],
                'contacts' => [],
            ],
        };
    }

    /**
     * The order of the Card View list: groups of card keys, shown with a
     * divider between groups.
     *
     * Every key of card_fields() is in exactly one group, plus `tag_chips`
     * (not for groups), `org_contact` (organizations only) and `employer`
     * (individuals and group members), which have controls of their own. `address_format` and `website_label` are shown
     * under their contact rule.
     *
     * @param DirectoryType $type Directory type.
     *
     * @return list<list<string>>
     */
    public static function card_groups(DirectoryType $type): array
    {
        $shared = [
            ['eyebrow', 'tag_chips'],
            ['address'],
            ['member_id', 'membership_tier'],
            ['email', 'phone'],
            ['website'],
        ];

        return match ($type) {
            DirectoryType::Individual => [
                ['profile_image', 'salutation', 'post_nominal', 'middle_name', 'suffix'],
                ['job_title', 'employer'],
                ...$shared,
            ],
            DirectoryType::Organization => [
                ['logo', 'org_type', 'description'],
                ...$shared,
                ['org_contact'],
            ],
            DirectoryType::Group => [
                ['status', 'group_type'],
                ['description'],
                ['member_count', 'view_members'],
            ],
        };
    }

    /**
     * The Group Member card's settings, with their admin labels.
     *
     * The individual card's (card_fields()), plus the toggles of the
     * member's row in the group: DirectoryConfig::MEMBERSHIP_FIELDS.
     *
     * @return array{
     *     toggles: array<string, array{label: string, description: string}>,
     *     images: array<string, string>,
     *     refs: array<string, array{label: string, description: string, kinds: list<string>}>,
     *     contacts: array<string, string>,
     * }
     */
    public static function member_card_fields(): array
    {
        $fields = self::card_fields(DirectoryType::Individual);
        $batch = __('Role, status and dates add one API request per page of results together.', 'wicket-directory');

        $fields['toggles'] = [
            'role'       => ['label' => __('Role', 'wicket-directory'), 'description' => __('The member\'s role in the group, e.g. Chair, under the name.', 'wicket-directory') . ' ' . $batch],
            'status'     => ['label' => __('Member status', 'wicket-directory'), 'description' => __('Active or Inactive in the group, next to the name. Not the person\'s account status.', 'wicket-directory')],
            'start_date' => ['label' => __('Start date', 'wicket-directory'), 'description' => ''],
            'end_date'   => ['label' => __('End date', 'wicket-directory'), 'description' => __('"Present" while the term has no end date.', 'wicket-directory')],
        ] + $fields['toggles'];

        return $fields;
    }

    /**
     * The order of the Group Member card's Card View list, as card_groups().
     *
     * @return list<list<string>>
     */
    public static function member_card_groups(): array
    {
        $groups = self::card_groups(DirectoryType::Individual);

        // After the name: the member's role and status, then the term.
        array_splice($groups, 1, 0, [['role', 'status'], ['start_date', 'end_date']]);

        return $groups;
    }

    /**
     * The facets a directory of this type can add, grouped for the picker.
     *
     * Keys are RequestParams::facet_key(), which is also what makes two
     * facets duplicates.
     *
     * `name` is what the admin sees in the list; `default` is the label a new
     * facet starts with; `placeholder` is the heading visitors see when the
     * label is emptied (see facet_placeholder()).
     *
     * `needs_any_status` marks a choice that only applies while the directory
     * isn't limited to active members (the membership status, outside a
     * member list). `needs_all` marks one that only applies while a status
     * setting is All (F.5): NEEDS_ALL_GROUP_STATUS (the group status, a group
     * list) or NEEDS_ALL_MEMBER_STATUS (the member status, a member list).
     *
     * An individual directory's own list also offers the group facets (F.4)
     * under "Groups", each with empty `settings`.
     *
     * @param DirectoryType $type    Directory type; `Individual` for a group's member lists.
     * @param array<string, array{label: string, fields: array<string, array{label: string, kind: string, enum: bool, field?: string, sub?: string, heading?: string}>}> $schemas From
     *                       SchemaFields::for_facets() (or for_type(): top-level fields only).
     * @param bool          $members For a group directory's member lists.
     *
     * @return array<string, array<string, array{source: string, schema_key: string, field: string, name: string, default: string, placeholder: string, sub?: string, needs_any_status?: bool, needs_all?: string, settings?: array{types: list<string>}}>> Group label => facet key => facet.
     */
    public static function facet_choices(DirectoryType $type, array $schemas, bool $members = false): array
    {
        $choices = [];

        if ($type === DirectoryType::Organization) {
            $org_type = [
                'source'     => DirectoryConfig::FACET_ORG_TYPE,
                'schema_key' => '',
                'field'      => '',
                'name'       => __('Organization type', 'wicket-directory'),
                'default'    => __('Organization type', 'wicket-directory'),
            ];
            $org_type['placeholder'] = self::facet_placeholder($org_type);
            $choices[__('Organization', 'wicket-directory')][RequestParams::facet_key($org_type)] = $org_type;
        }

        if ($type === DirectoryType::Group) {
            $group_type = [
                'source'     => DirectoryConfig::FACET_GROUP_TYPE,
                'schema_key' => '',
                'field'      => '',
                'name'       => __('Group type', 'wicket-directory'),
                'default'    => __('Group type', 'wicket-directory'),
            ];
            $group_type['placeholder'] = self::facet_placeholder($group_type);
            $choices[__('Group', 'wicket-directory')][RequestParams::facet_key($group_type)] = $group_type;

            // F.5: only while Group status is All; admin.js hides it otherwise.
            $group_status = self::source_choice(DirectoryConfig::FACET_GROUP_STATUS) + ['needs_all' => self::NEEDS_ALL_GROUP_STATUS];
            $choices[__('Group', 'wicket-directory')][RequestParams::facet_key($group_status)] = $group_status;

            // No JSON schema is bound to groups, so there are no data-field facets.
            return $choices;
        }

        // Individual and organization tiers and status; a member list (type Individual) gets the person's.
        $tier = [
            'source'     => DirectoryConfig::FACET_TIER,
            'schema_key' => '',
            'field'      => '',
            'name'       => __('Membership tier', 'wicket-directory'),
            'default'    => __('Membership tier', 'wicket-directory'),
        ];
        $tier['placeholder'] = self::facet_placeholder($tier);
        $choices[__('Membership', 'wicket-directory')][RequestParams::facet_key($tier)] = $tier;

        $status = [
            'source'     => DirectoryConfig::FACET_MEMBERSHIP_STATUS,
            'schema_key' => '',
            'field'      => '',
            'name'       => __('Membership status', 'wicket-directory'),
            'default'    => __('Membership status', 'wicket-directory'),
        ];
        $status['placeholder'] = self::facet_placeholder($status);

        // A directory limited to active members has nothing to filter by status; admin.js hides it then.
        if (!$members) {
            $status['needs_any_status'] = true;
        }

        $choices[__('Membership', 'wicket-directory')][RequestParams::facet_key($status)] = $status;

        // A member's place in the group (F.5): member lists only. The status only while Group member status is All.
        if ($members) {
            $member_status = self::source_choice(DirectoryConfig::FACET_MEMBER_STATUS) + ['needs_all' => self::NEEDS_ALL_MEMBER_STATUS];
            $member_role = self::source_choice(DirectoryConfig::FACET_MEMBER_ROLE);
            $choices[__('Group membership', 'wicket-directory')] = [
                RequestParams::facet_key($member_status) => $member_status,
                RequestParams::facet_key($member_role)   => $member_role,
            ];
        }

        // Group memberships (F.4): people only, and not a member list, which is already one group's members.
        if ($type === DirectoryType::Individual && !$members) {
            foreach (DirectoryConfig::GROUP_FACETS as $source) {
                $group = [
                    'source'     => $source,
                    'schema_key' => '',
                    'field'      => '',
                    'name'       => self::facet_placeholder(['source' => $source, 'field' => '']),
                    'default'    => self::facet_placeholder(['source' => $source, 'field' => '']),
                    'settings'   => ['types' => []],
                ];
                $group['placeholder'] = self::facet_placeholder($group);
                $choices[__('Groups', 'wicket-directory')][RequestParams::facet_key($group)] = $group;
            }
        }

        foreach ($schemas as $schema_key => $schema) {
            foreach ($schema['fields'] as $field => $meta) {
                // Enums, and yes/no fields (SchemaFields::for_facets(), F.3).
                if (!$meta['enum'] && ($meta['kind'] ?? '') !== SchemaFields::KIND_BOOLEAN) {
                    continue;
                }

                $sub = $meta['sub'] ?? '';
                $facet = [
                    'source'     => DirectoryConfig::FACET_DATA_FIELD,
                    'schema_key' => $schema_key,
                    'field'      => $meta['field'] ?? (string) $field,
                    'name'       => $schema['label'] . ' › ' . $meta['label'],
                    'default'    => $meta['heading'] ?? $meta['label'],
                ] + ($sub !== '' ? ['sub' => $sub] : []);
                $facet['placeholder'] = self::facet_placeholder($facet);
                $choices[$schema['label']][RequestParams::facet_key($facet)] = $facet;
            }
        }

        return $choices;
    }

    /**
     * A picker choice for a facet source with no field: its name, default
     * label and placeholder are the source's heading.
     *
     * @param string $source Facet source.
     *
     * @return array{source: string, schema_key: string, field: string, name: string, default: string, placeholder: string}
     */
    private static function source_choice(string $source): array
    {
        $heading = self::facet_placeholder(['source' => $source, 'field' => '']);

        return [
            'source'      => $source,
            'schema_key'  => '',
            'field'       => '',
            'name'        => $heading,
            'default'     => $heading,
            'placeholder' => $heading,
        ];
    }

    /**
     * The heading visitors see for a facet with an empty label.
     *
     * Matches the fallback in `templates/parts/filters.php`.
     *
     * @param array{source: string, field: string, sub?: string} $facet Facet.
     *
     * @return string
     */
    private static function facet_placeholder(array $facet): string
    {
        if (($facet['sub'] ?? '') !== '') {
            return $facet['sub'];
        }

        return match ($facet['source']) {
            DirectoryConfig::FACET_ORG_TYPE          => __('Organization type', 'wicket-directory'),
            DirectoryConfig::FACET_GROUP_TYPE        => __('Group type', 'wicket-directory'),
            DirectoryConfig::FACET_TIER              => __('Membership tier', 'wicket-directory'),
            DirectoryConfig::FACET_MEMBERSHIP_STATUS => __('Membership status', 'wicket-directory'),
            DirectoryConfig::FACET_MEMBER_GROUP      => __('Group', 'wicket-directory'),
            DirectoryConfig::FACET_GROUP_ROLE        => __('Group role', 'wicket-directory'),
            DirectoryConfig::FACET_MEMBER_GROUP_TYPE => __('Group type', 'wicket-directory'),
            DirectoryConfig::FACET_GROUP_STATUS      => __('Group status', 'wicket-directory'),
            DirectoryConfig::FACET_MEMBER_STATUS     => __('Member status', 'wicket-directory'),
            DirectoryConfig::FACET_MEMBER_ROLE       => __('Role', 'wicket-directory'),
            default                                  => $facet['field'],
        };
    }

    /**
     * The code shown next to a facet: its source (`org_type`, `group_type`, `tier`…), or
     * `"schema_key.field"` (`"schema_key.field.sub"` for a repeater subfield).
     *
     * @param array{source: string, schema_key: string, field: string, sub?: string} $facet Facet.
     *
     * @return string
     */
    private static function facet_code(array $facet): string
    {
        if ($facet['source'] !== DirectoryConfig::FACET_DATA_FIELD) {
            return $facet['source'];
        }

        $sub = $facet['sub'] ?? '';

        return $facet['schema_key'] . '.' . $facet['field'] . ($sub !== '' ? '.' . $sub : '');
    }

    /**
     * The contact rules' records in lower case, for the hints.
     *
     * @return array<string, string>
     */
    private static function contact_nouns(): array
    {
        return [
            'address' => __('address', 'wicket-directory'),
            'email'   => __('email', 'wicket-directory'),
            'phone'   => __('phone number', 'wicket-directory'),
            'website' => __('website', 'wicket-directory'),
        ];
    }

    /**
     * Admin labels of the contact rules.
     *
     * @return array<string, string>
     */
    private static function contact_labels(): array
    {
        return [
            'address' => __('Address', 'wicket-directory'),
            'email'   => __('Email', 'wicket-directory'),
            'phone'   => __('Phone', 'wicket-directory'),
            'website' => __('Website', 'wicket-directory'),
        ];
    }

    /**
     * Picker choices: the fields of the accepted kinds, grouped by schema.
     *
     * Values are `"schema_key.field"`, as DirectoryConfig accepts them. A saved
     * value missing from the schemas is added in an "Unavailable" group.
     *
     * @param array<string, array{label: string, fields: array<string, array{label: string, kind: string, enum: bool}>}> $schemas From SchemaFields::for_type().
     * @param list<string> $kinds Accepted field kinds.
     * @param list<string> $saved Saved values (`''` for none).
     *
     * @return array<string, array<string, string>> Group label => value => label.
     */
    private static function ref_choices(array $schemas, array $kinds, array $saved): array
    {
        $groups = [];
        $known = [];

        foreach ($schemas as $schema_key => $schema) {
            foreach ($schema['fields'] as $field => $meta) {
                if (in_array($meta['kind'], $kinds, true)) {
                    $value = $schema_key . '.' . $field;
                    $groups[$schema['label']][$value] = $meta['label'] === $field ? $field : $meta['label'] . ' (' . $field . ')';
                    $known[$value] = true;
                }
            }
        }

        $missing = [];

        foreach ($saved as $value) {
            if ($value !== '' && !isset($known[$value])) {
                /* translators: %s: Data field reference, "schema_key.field". */
                $missing[$value] = sprintf(__('Unknown field (%s)', 'wicket-directory'), $value);
            }
        }

        if ($missing !== []) {
            $groups[__('Unavailable', 'wicket-directory')] = $missing;
        }

        return $groups;
    }

    /**
     * A data-field reference as a picker value.
     *
     * @param array{schema_key: string, field: string} $ref Data-field reference.
     *
     * @return string `"schema_key.field"`, or `''` when the reference is off.
     */
    private static function ref_value(array $ref): string
    {
        return $ref['schema_key'] === '' ? '' : $ref['schema_key'] . '.' . $ref['field'];
    }

    /**
     * Choices plus any saved value missing from them.
     *
     * @param array<string, string> $choices Value => label.
     * @param list<string>          $saved   Saved values.
     * @param string                $missing Label format for a missing value; `%s` is the value.
     *
     * @return array<string, string>
     */
    private static function with_saved(array $choices, array $saved, string $missing): array
    {
        foreach ($saved as $value) {
            $choices[$value] ??= sprintf($missing, $value);
        }

        return $choices;
    }

    /**
     * Print an admin view.
     *
     * @param string               $name View name, without `.php`.
     * @param array<string, mixed> $args Passed to the view as `$args`.
     *
     * @return void
     */
    private function view(string $name, array $args): void
    {
        // A static closure, so the view sees $args and not $this.
        (static function (string $__file, array $args): void {
            include $__file;
        })(__DIR__ . '/views/' . $name . '.php', $args);
    }
}
