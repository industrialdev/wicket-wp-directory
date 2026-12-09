<?php
/**
 * The Refine Results panel: one checkbox group per facet that has choices.
 *
 * The base `filter-form` component only handles WP taxonomies, so this part
 * mirrors its markup and `component-filter-form__*` classes instead. The
 * theme's filter-form styles then apply, and the panel looks like the site's
 * other listings.
 *
 * Checkboxes are fields of the directory form, so Apply Filters submits them
 * with the search and Order by. Clear All links to the page without this
 * directory's params. Alpine adds the mobile collapse (initial state from the
 * block's `collapseRefineOnMobile`), each facet's collapse, Show more / Show less
 * after five options and the live selected count. Without Alpine the panel is
 * open, every option shows, and the JS-only controls stay hidden (`x-cloak`).
 *
 * A group's member list has its own collapse setting, passed as
 * `collapse_refine`.
 *
 * `facets` ends with the filters code adds through `wicket_directory/facets`
 * (source `custom`, F.6). They print the same way, under their GET key
 * `x-{key}`.
 *
 * With `collapseRefineOnMobile`, the panel is printed collapsed, so a phone
 * doesn't show it open until Alpine starts. Alpine's `:class` then owns the
 * class. `directory.css` opens it again when the browser runs no scripts. The
 * editor preview runs no Alpine, so there it's printed open.
 *
 * Override it at `{theme}/wicket-directory/parts/filters.php`.
 *
 * @var array{
 *     config: Wicket\Directory\Config\DirectoryConfig,
 *     attributes: Wicket\Directory\Block\BlockAttributes,
 *     collapse_refine?: bool,
 *     facets?: list<array{source: string, schema_key: string, field: string, label: string, sub?: string}>,
 *     params: Wicket\Directory\Query\RequestParams,
 *     facet_options: array<string, list<array{value: string, label: string}>>,
 *     clear_url: string,
 *     html_id: string,
 *     is_preview: bool,
 * } $args Plus the rest of `directory.php`'s args.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// Options shown before Show more.
$visible_options = 5;
$params = $args['params'];
$panel_id = $args['html_id'] . '-filters';
$facets = [];

// The facets of this listing: a member list has its own.
foreach ($args['facets'] ?? $args['config']->facets as $facet) {
    $key = Wicket\Directory\Query\RequestParams::facet_key($facet);
    $options = $args['facet_options'][$key] ?? [];

    // Not an enum, gone from the schema, no eligible org types, group types or tiers, or a membership
    // status on a directory limited to active members: nothing to pick.
    if ($options === []) {
        continue;
    }

    $label = $facet['label'];

    if ($label === '') {
        $label = match ($facet['source']) {
            Wicket\Directory\Config\DirectoryConfig::FACET_ORG_TYPE          => _x('Organization type', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_GROUP_TYPE        => _x('Group type', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_TIER              => _x('Membership tier', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_MEMBERSHIP_STATUS => _x('Membership status', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_MEMBER_GROUP      => _x('Group', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_GROUP_ROLE        => _x('Group role', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_MEMBER_GROUP_TYPE => _x('Group type', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_GROUP_STATUS      => _x('Group status', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_MEMBER_STATUS     => _x('Member status', 'label', 'wicket-directory'),
            Wicket\Directory\Config\DirectoryConfig::FACET_MEMBER_ROLE       => _x('Role', 'label', 'wicket-directory'),
            // A repeater subfield's own name (F.3), else the field's.
            default                                                            => ($facet['sub'] ?? '') !== '' ? $facet['sub'] : $facet['field'],
        };
    }

    $selected = $params->facet_values($facet);
    $hidden_values = array_column(array_slice($options, $visible_options), 'value');

    $facets[] = [
        'name'     => $params->param($key) . '[]',
        'label'    => $label,
        'options'  => $options,
        'selected' => $selected,
        // A selected option past the fifth keeps the list expanded.
        'show_all' => array_intersect($hidden_values, $selected) !== [],
    ];
}

if ($facets === []) {
    return;
}

// The theme's `lg` breakpoint: below it the panel collapses. The whole top bar
// toggles it; its button gives keyboard focus and state, and clicks bubble up.
$collapse = $args['collapse_refine'] ?? $args['attributes']->collapse_refine_on_mobile;
$show_filters = $collapse
    ? "!window.matchMedia('(max-width: 1023.98px)').matches"
    : 'true';
$panel_classes = ['wicket-directory__filters', 'component-filter-form'];

if ($collapse && !$args['is_preview']) {
    $panel_classes[] = 'wicket-directory__filters--collapsed';
}
?>
<div id="<?php echo esc_attr($panel_id); ?>" class="<?php echo esc_attr(implode(' ', $panel_classes)); ?>"
	x-data="{ showFilters: <?php echo esc_attr($show_filters); ?> }"
	:class="{ 'wicket-directory__filters--collapsed': !showFilters }">
	<div class="component-filter-form__top wicket-directory__filters-top" :class="showFilters ? 'open' : 'closed'" @click="showFilters = !showFilters">
		<span class="wicket-directory__filters-title">
			<?php get_component('icon', [
			    'icon'    => 'fa-solid fa-sliders',
			    'classes' => ['wicket-directory__filters-icon'],
			]); ?>
			<span id="<?php echo esc_attr($panel_id . '-heading'); ?>" class="component-filter-form__heading">
				<?php echo esc_html_x('Refine Results', 'label', 'wicket-directory'); ?>
			</span>
		</span>

		<button type="button" class="wicket-directory__filters-toggle" x-cloak
			aria-labelledby="<?php echo esc_attr($panel_id . '-heading'); ?>"
			aria-controls="<?php echo esc_attr($panel_id . '-group'); ?>"
			:aria-expanded="showFilters.toString()">
			<span x-show="!showFilters">
				<?php get_component('icon', ['icon' => 'fa-solid fa-plus']); ?>
			</span>
			<span x-show="showFilters">
				<?php get_component('icon', ['icon' => 'fa-solid fa-minus']); ?>
			</span>
		</button>
	</div>

	<div id="<?php echo esc_attr($panel_id . '-group'); ?>" class="component-filter-form__group wicket-directory__filters-group">
		<?php foreach ($facets as $index => $facet) : ?>
			<?php
            $facet_id = $panel_id . '-' . $index;
		    $count = count($facet['selected']);
		    ?>
			<div class="component-filter-form__filter-section wicket-directory__facet"
				x-data="{ open: true, showAll: <?php echo $facet['show_all'] ? 'true' : 'false'; ?>, selectedItemsCount: <?php echo (int) $count; ?> }">
				<button type="button" id="<?php echo esc_attr($facet_id . '-toggle'); ?>" class="wicket-directory__facet-toggle"
					aria-controls="<?php echo esc_attr($facet_id); ?>" :aria-expanded="open.toString()" @click="open = !open">
					<span class="component-filter-form__filter-section-label"><?php echo esc_html($facet['label']); ?></span>
					<span class="wicket-directory__facet-status">
						<span class="component-filter-form__selected-items-indicator"
							x-show="selectedItemsCount > 0" x-text="`(${selectedItemsCount})`"
							<?php echo $count === 0 ? 'style="display: none;"' : ''; ?>>(<?php echo (int) $count; ?>)</span>
						<i class="fas fa-caret-up component-filter-form__collapse-icon" aria-hidden="true" x-show="open" x-cloak></i>
						<i class="fas fa-caret-down component-filter-form__expand-icon" aria-hidden="true" x-show="!open" x-cloak></i>
					</span>
				</button>

				<div id="<?php echo esc_attr($facet_id); ?>" role="group" aria-labelledby="<?php echo esc_attr($facet_id . '-toggle'); ?>" x-show="open">
					<ul class="wicket-directory__options">
						<?php foreach ($facet['options'] as $option_index => $option) : ?>
							<?php $option_id = $facet_id . '-' . $option_index; ?>
							<li class="wicket-directory__option"<?php echo $option_index >= $visible_options ? ' x-show="showAll"' : ''; ?>>
								<input type="checkbox" id="<?php echo esc_attr($option_id); ?>" class="wicket-directory__checkbox"
									name="<?php echo esc_attr($facet['name']); ?>" value="<?php echo esc_attr($option['value']); ?>"
									<?php echo in_array($option['value'], $facet['selected'], true) ? 'checked' : ''; ?>
									@change="selectedItemsCount += $event.target.checked ? 1 : -1">
								<label for="<?php echo esc_attr($option_id); ?>"><?php echo esc_html($option['label']); ?></label>
							</li>
						<?php endforeach; ?>
					</ul>

					<?php if (count($facet['options']) > $visible_options) : ?>
						<button type="button" class="component-filter-form__see-more wicket-directory__see-more" x-cloak
							aria-controls="<?php echo esc_attr($facet_id); ?>" :aria-expanded="showAll.toString()" @click="showAll = !showAll">
							<span x-show="!showAll"><?php echo esc_html_x('Show more', 'button label', 'wicket-directory'); ?></span>
							<span x-show="showAll"><?php echo esc_html_x('Show less', 'button label', 'wicket-directory'); ?></span>
						</button>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>

		<div class="wicket-directory__filters-actions">
			<?php get_component('button', [
			    'variant' => 'primary',
			    'label'   => esc_html_x('Apply Filters', 'button label', 'wicket-directory'),
			    'type'    => 'submit',
			    'classes' => ['component-filter-form__submit', 'wicket-directory__apply'],
			]); ?>

			<?php get_component('button', [
			    'variant'     => 'ghost',
			    'label'       => esc_html_x('Clear All', 'button label', 'wicket-directory'),
			    'a_tag'       => true,
			    'prefix_icon' => 'fa-solid fa-xmark',
			    'link'        => esc_url($args['clear_url']),
			    'classes'     => ['component-filter-form__clear-btn', 'wicket-directory__clear'],
			]); ?>
		</div>
	</div>
</div>
