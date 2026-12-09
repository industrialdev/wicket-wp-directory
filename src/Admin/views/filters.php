<?php
/**
 * The Filters tab: the facets visitors refine results with, in order.
 *
 * Each row posts `facets[i][source|schema_key|field|sub|label]` (`sub`: a
 * repeater subfield, F.3, else empty); the rows' order
 * in the form is the order on the page. The hidden `facets` marker comes
 * first, so a tab with every row removed still posts the section and saving
 * clears it. `assets/js/admin.js` adds rows from the `<template>` when a field
 * is picked, moves and removes them, renumbers their names, filters the picker
 * by its search box and disables picker choices already in the list.
 * DirectoryConfig drops duplicates whatever is posted.
 *
 * Only the saved type's filters are printed; a type change resets them on save.
 *
 * A group directory prints it twice: for `facets`, and for its member lists
 * (`section` `member_facets`, with its own `id_prefix` and `label`).
 *
 * The membership status filter only applies while the directory isn't
 * limited to active members (`any_status`, the directory's own filters).
 * While "Only list active members" is ticked, its choice is hidden and a
 * saved row says it isn't shown; admin.js follows the checkbox.
 *
 * The group status (a group list) and member status (a member list) filters
 * apply only while Group status / Group member status is All (F.5).
 * `needs_all` lists the settings this list's choices wait on (the end of the
 * select's name => not All now). Such a choice is hidden while its setting
 * isn't All, and every row has a note per setting that its row shows then
 * (`data-wd-needs-all` on the row); admin.js follows the selects.
 *
 * A group facet's row (F.4) holds its setting, a chip picker posting
 * `facets[i][settings][types][]`. A new row of such a facet is cloned from
 * its source's own `<template>` (`settings`: source => the empty setting).
 *
 * @var array{
 *     field: string,
 *     section?: string,
 *     id_prefix?: string,
 *     label?: string,
 *     rows: list<array{source: string, schema_key: string, field: string, sub?: string, label: string, key: string, name: string, placeholder: string, available: bool, code: string, status_off?: bool, setting?: array{label: string, help: string, choices: array<string, array<string, string>>, selected: list<string>}|null}>,
 *     settings?: array<string, array{label: string, help: string, choices: array<string, array<string, string>>, selected: list<string>}>,
 *     choices: array<string, array<string, array{source: string, schema_key: string, field: string, name: string, default: string, placeholder: string, code: string, needs_any_status?: bool, needs_all?: string}>>,
 *     schemas_failed: bool,
 *     any_status?: bool,
 *     needs_all?: array<string, bool>,
 *     active_only?: bool,
 * } $args
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

$name = $args['field'] . '[' . ($args['section'] ?? 'facets') . ']';
$id_prefix = $args['id_prefix'] ?? 'wicket-directory-facet';
$keys = array_column($args['rows'], 'key');

// The blank row admin.js clones; it fills in the values and renumbers the names.
$template_row = [
    'source'      => '',
    'schema_key'  => '',
    'field'       => '',
    'sub'         => '',
    'label'       => '',
    'key'         => '',
    'name'        => '',
    'placeholder' => '',
    'available'   => true,
    'code'        => '',
    'needs_all'   => '',
];

// One note per status setting this list waits on (F.5).
$all_notes = [];

foreach (array_keys($args['needs_all'] ?? []) as $setting) {
    $all_notes[$setting] = $setting === Wicket\Directory\Admin\DirectoryMetaBoxes::NEEDS_ALL_GROUP_STATUS
        ? __('Not shown: Group status isn\'t All. Set it to All to offer this filter.', 'wicket-directory')
        : __('Not shown: Group member status isn\'t All. Set it to All to offer this filter.', 'wicket-directory');
}

/**
 * Print one facet row.
 *
 * @param string               $name  The facets field name.
 * @param int|string           $index Row index, or '' for the template.
 * @param array<string, mixed> $row   The row's facet, key, name, code and placeholder.
 * @param bool                 $first Whether it's the first row (no Move up).
 * @param bool                 $last  Whether it's the last row (no Move down).
 * @param string               $ids   Prefix of the label field's id.
 */
$chip_picker = static function (array $args): void {
    include __DIR__ . '/chip-picker.php';
};

$print_row = static function (string $name, int|string $index, array $row, bool $first = false, bool $last = false, string $ids = 'wicket-directory-facet') use ($chip_picker, $all_notes, $args): void {
    $prefix = $name . '[' . $index . ']';
    $setting = $row['setting'] ?? null;
    ?>
    <div class="wd-facet" data-wd-facet-row data-facet-key="<?php echo esc_attr($row['key']); ?>" data-wd-needs-all="<?php echo esc_attr($row['needs_all'] ?? ''); ?>">
        <div class="wd-facet__move">
            <button type="button" class="wd-icon-button" data-wd-facet-move="-1" <?php disabled($first); ?>>
                <span class="dashicons dashicons-arrow-up-alt2" aria-hidden="true"></span>
                <span class="screen-reader-text"><?php esc_html_e('Move up', 'wicket-directory'); ?></span>
            </button>
            <button type="button" class="wd-icon-button" data-wd-facet-move="1" <?php disabled($last); ?>>
                <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                <span class="screen-reader-text"><?php esc_html_e('Move down', 'wicket-directory'); ?></span>
            </button>
        </div>
        <div class="wd-facet__field">
            <span class="wd-caption"><?php esc_html_e('Field', 'wicket-directory'); ?></span>
            <strong data-wd-facet-name><?php echo esc_html($row['name']); ?></strong>
            <code class="wd-code" data-wd-facet-code><?php echo esc_html($row['code']); ?></code>
            <?php if (!$row['available']) : ?>
                <span class="wd-help"><?php esc_html_e('Not available: this field has no choices in Wicket, so visitors don\'t see this filter.', 'wicket-directory'); ?></span>
            <?php endif; ?>
            <span class="wd-help" data-wd-any-status-note <?php echo ($row['status_off'] ?? false) ? '' : 'hidden'; ?>><?php esc_html_e('Not shown: the directory only lists active members. Untick "Only list active members" to offer it.', 'wicket-directory'); ?></span>
            <?php foreach ($all_notes as $waits_on => $note) : ?>
                <span class="wd-help" data-wd-needs-all-note="<?php echo esc_attr($waits_on); ?>" <?php echo ($row['needs_all'] ?? '') === $waits_on && ($args['needs_all'][$waits_on] ?? false) ? '' : 'hidden'; ?>><?php echo esc_html($note); ?></span>
            <?php endforeach; ?>
            <?php foreach (['source', 'schema_key', 'field', 'sub'] as $part) : ?>
                <input type="hidden" data-wd-facet-input="<?php echo esc_attr($part); ?>" name="<?php echo esc_attr($prefix . '[' . $part . ']'); ?>" value="<?php echo esc_attr($row[$part] ?? ''); ?>">
            <?php endforeach; ?>
        </div>
        <div class="wd-facet__label">
            <label class="wd-caption" for="<?php echo esc_attr($ids . '-' . $row['key']); ?>"><?php esc_html_e('Label', 'wicket-directory'); ?></label>
            <input type="text" id="<?php echo esc_attr($ids . '-' . $row['key']); ?>" class="wd-field" data-wd-facet-input="label" name="<?php echo esc_attr($prefix . '[label]'); ?>" value="<?php echo esc_attr($row['label']); ?>" placeholder="<?php echo esc_attr($row['placeholder']); ?>">
        </div>
        <button type="button" class="wd-icon-button wd-icon-button--delete" data-wd-facet-remove>
            <span class="dashicons dashicons-trash" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php esc_html_e('Remove', 'wicket-directory'); ?></span>
        </button>
        <?php if ($setting !== null) : ?>
            <div class="wd-facet__setting" data-wd-facet-setting>
                <span class="wd-caption"><?php echo esc_html($setting['label']); ?></span>
                <?php
                $chip_picker([
                    'name'     => $prefix . '[settings][types][]',
                    'label'    => $setting['label'],
                    'choices'  => $setting['choices'],
                    'selected' => $setting['selected'],
                ]);
            ?>
                <p class="wd-help"><?php echo esc_html($setting['help']); ?></p>
            </div>
        <?php endif; ?>
    </div>
    <?php
};
?>
<div class="wicket-directory-filter-settings" data-wicket-directory-filters data-name="<?php echo esc_attr($name); ?>" data-id-prefix="<?php echo esc_attr($id_prefix); ?>"<?php echo ($args['any_status'] ?? false) ? ' data-wd-any-status' : ''; ?>>
    <p class="wd-help" data-wd-type-changed hidden><?php esc_html_e('Save the directory to set up filters for the new type.', 'wicket-directory'); ?></p>
    <div data-wd-type-unchanged>
        <?php if ($args['schemas_failed']) : ?>
            <div class="notice notice-error inline">
                <p><?php esc_html_e('Data fields couldn\'t be loaded from Wicket. Saved filters are kept.', 'wicket-directory'); ?></p>
            </div>
        <?php endif; ?>
        <p class="wd-panel__label"><?php echo esc_html($args['label'] ?? __('Available filter facets', 'wicket-directory')); ?></p>
        <p class="wd-help wd-help--intro"><?php esc_html_e('Filters appear in Refine Results in this order, with these labels; an empty label shows the field\'s key. Only fields with a fixed list of choices (or yes / no) can be filters, and each can be added once.', 'wicket-directory'); ?></p>
        <p class="wd-help"><?php esc_html_e('A repeater field (Repeater › Field) matches when any of a record\'s rows holds a chosen value. Two repeater filters can each match a different row.', 'wicket-directory'); ?></p>
        <?php if (($args['settings'] ?? []) !== []) : ?>
            <p class="wd-help"><?php esc_html_e('The Groups filters match one active group membership: Group role "Chair" with Group "Board" finds the Board\'s chairs.', 'wicket-directory'); ?></p>
        <?php endif; ?>
        <input type="hidden" name="<?php echo esc_attr($name); ?>" value="">
        <div class="wd-facets" data-wd-facet-rows>
            <?php foreach ($args['rows'] as $index => $row) : ?>
                <?php $print_row($name, $index, $row, $index === 0, $index === count($args['rows']) - 1, $id_prefix); ?>
            <?php endforeach; ?>
        </div>
        <p class="wd-help" data-wd-facet-empty <?php echo $args['rows'] === [] ? '' : 'hidden'; ?>><?php esc_html_e('No filters yet. Visitors see no Refine Results panel.', 'wicket-directory'); ?></p>
        <details class="wd-popover wd-fieldpicker" data-wd-popover data-wd-facet-picker>
            <summary class="button">
                <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                <?php esc_html_e('Add filter field…', 'wicket-directory'); ?>
            </summary>
            <div class="wd-fieldpicker__panel">
                <div class="wd-fieldpicker__search">
                    <span class="dashicons dashicons-search" aria-hidden="true"></span>
                    <label class="screen-reader-text" for="<?php echo esc_attr($id_prefix . '-search'); ?>"><?php esc_html_e('Search fields', 'wicket-directory'); ?></label>
                    <input type="search" id="<?php echo esc_attr($id_prefix . '-search'); ?>" placeholder="<?php esc_attr_e('Search fields…', 'wicket-directory'); ?>" data-wd-facet-search>
                </div>
                <div class="wd-fieldpicker__list">
                    <?php foreach ($args['choices'] as $group => $choices) : ?>
                        <div class="wd-fieldpicker__group" data-wd-facet-group>
                            <p class="wd-menu__group"><?php echo esc_html((string) $group); ?></p>
                            <?php foreach ($choices as $key => $choice) : ?>
                                <button
                                    type="button"
                                    class="wd-fieldpicker__row"
                                    data-wd-facet-choice
                                    value="<?php echo esc_attr((string) $key); ?>"
                                    data-source="<?php echo esc_attr($choice['source']); ?>"
                                    data-schema-key="<?php echo esc_attr($choice['schema_key']); ?>"
                                    data-field="<?php echo esc_attr($choice['field']); ?>"
                                    data-sub="<?php echo esc_attr($choice['sub'] ?? ''); ?>"
                                    data-name="<?php echo esc_attr($choice['name']); ?>"
                                    data-code="<?php echo esc_attr($choice['code']); ?>"
                                    data-default="<?php echo esc_attr($choice['default']); ?>"
                                    data-placeholder="<?php echo esc_attr($choice['placeholder']); ?>"
                                    <?php echo ($choice['needs_any_status'] ?? false) ? 'data-wd-needs-any-status' : ''; ?>
                                    <?php echo ($choice['needs_any_status'] ?? false) && ($args['active_only'] ?? false) ? 'hidden' : ''; ?>
                                    <?php echo ($choice['needs_all'] ?? '') !== '' ? 'data-wd-needs-all="' . esc_attr($choice['needs_all']) . '"' : ''; ?>
                                    <?php echo ($args['needs_all'][$choice['needs_all'] ?? ''] ?? false) ? 'hidden' : ''; ?>
                                    <?php disabled(in_array((string) $key, $keys, true)); ?>
                                >
                                    <span class="wd-fieldpicker__label"><?php echo esc_html($choice['default']); ?></span>
                                    <code class="wd-code"><?php echo esc_html($choice['code']); ?></code>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    <p class="wd-fieldpicker__empty" data-wd-facet-no-match <?php echo $args['choices'] === [] ? '' : 'hidden'; ?>><?php esc_html_e('No fields to add.', 'wicket-directory'); ?></p>
                </div>
            </div>
        </details>
        <template data-wd-facet-template>
            <?php $print_row($name, '', $template_row, false, false, $id_prefix); ?>
        </template>
        <?php foreach ($args['settings'] ?? [] as $source => $setting) : ?>
            <template data-wd-facet-template="<?php echo esc_attr((string) $source); ?>">
                <?php $print_row($name, '', ['setting' => $setting] + $template_row, false, false, $id_prefix); ?>
            </template>
        <?php endforeach; ?>
        <p class="wd-help"><?php esc_html_e('Whether the keyword search, location search, filters and Order by are shown is set on each Wicket Directory block, not here.', 'wicket-directory'); ?></p>
    </div>
</div>
