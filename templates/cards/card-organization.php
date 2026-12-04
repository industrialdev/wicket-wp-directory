<?php
/**
 * One organization's card.
 *
 * It has the same structure and `wicket-directory-card__*` classes as the
 * individual card, so one set of rules in `directory.css` styles both. The org
 * type joins the meta line (member ID | org type | membership tiers), the
 * description follows the divider, and the columns are Address, Contact (the
 * organization's own records) and Organization Contact (the people to contact:
 * name, relationship type, job title, email and phone; the column shows only
 * when someone qualifies).
 * The logo comes first in the markup, so it tops a narrow card; a wide card
 * shows it on the right.
 *
 * A description longer than the excerpt gets Show more / Show less (Alpine).
 * Without Alpine the full text shows and the excerpt and toggle stay hidden
 * (`x-cloak`).
 *
 * The entry holds raw values, and anything the card config turns off, or that
 * has no value, is empty. So every row shows only when its value is non-empty,
 * and the card never checks the toggles itself. The `button`, `link` and
 * `icon` components print their args as given, so they get escaped values.
 *
 * Override it at `{theme}/wicket-directory/cards/card-organization.php`, or
 * swap the file with the `wicket_directory/card_template` filter.
 *
 * @var array{
 *     entry: Wicket\Directory\Data\OrganizationEntry,
 *     config: Wicket\Directory\Config\DirectoryConfig,
 *     html_id: string,
 * } $args Plus the rest of `directory.php`'s args.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

$entry = $args['entry'];

// The card toggles of this listing: a member list's aren't the group directory's.
$card = $args['card'] ?? $args['config']->card;
$website_label = $card['website_label'] !== ''
    ? $card['website_label']
    : _x('Visit Website', 'button label', 'wicket-directory');

// Words in the collapsed description. Comparing with one word more tells
// whether the text is longer; wp_trim_words() counts characters for languages
// that don't split words with spaces.
$excerpt_words = 40;
$excerpt = $entry->description !== '' ? wp_trim_words($entry->description, $excerpt_words, '') : '';
$is_long = $excerpt !== '' && $excerpt !== wp_trim_words($entry->description, $excerpt_words + 1, '');
$description_id = $args['html_id'] . '-' . sanitize_key($entry->id) . '-description';

$member_id = $entry->member_id !== ''
    /* translators: %s: member ID. */
    ? sprintf(_x('ID: %s', 'label', 'wicket-directory'), $entry->member_id)
    : '';

$has_meta = $member_id !== '' || $entry->org_type_label !== '' || $entry->tiers !== [];
$has_contact = $entry->emails !== [] || $entry->phones !== [];

/**
 * A phone number with its extension.
 *
 * @param array{number: string, extension: string, uri: string} $phone Phone.
 */
$phone_text = static fn (array $phone): string => $phone['extension'] !== ''
    ? sprintf(
        /* translators: 1: phone number, 2: phone extension. */
        _x('%1$s ext. %2$s', 'label', 'wicket-directory'),
        $phone['number'],
        $phone['extension'],
    )
    : $phone['number'];
?>
<article class="component-card-listing wicket-directory-card wicket-directory-card--organization">
	<?php if ($entry->image_url !== '') : ?>
		<div class="wicket-directory-card__media">
			<?php // The name follows, so the logo is decorative.?>
			<img class="wicket-directory-card__image wicket-directory-card__image--logo" src="<?php echo esc_url($entry->image_url); ?>" alt="" loading="lazy" decoding="async">
		</div>
	<?php endif; ?>

	<div class="component-card-listing__content wicket-directory-card__content">
		<header class="wicket-directory-card__header">
			<?php if ($entry->eyebrow !== '') : ?>
				<div class="component-card-listing__content-type wicket-directory-card__eyebrow"><?php echo esc_html($entry->eyebrow); ?></div>
			<?php endif; ?>

			<h3 class="component-card-listing__title wicket-directory-card__title"><?php echo esc_html($entry->name); ?></h3>

			<?php if ($has_meta) : ?>
				<ul class="wicket-directory-card__meta">
					<?php if ($member_id !== '') : ?>
						<li class="wicket-directory-card__member-id"><?php echo esc_html($member_id); ?></li>
					<?php endif; ?>
					<?php if ($entry->org_type_label !== '') : ?>
						<li class="wicket-directory-card__org-type"><?php echo esc_html($entry->org_type_label); ?></li>
					<?php endif; ?>
					<?php if ($entry->tiers !== []) : ?>
						<li class="wicket-directory-card__tiers"><?php echo esc_html(implode(', ', $entry->tiers)); ?></li>
					<?php endif; ?>
				</ul>
			<?php endif; ?>
		</header>

		<?php if ($entry->description !== '') : ?>
			<div class="component-card-listing__excerpt wicket-directory-card__description"<?php echo $is_long ? ' x-data="{ expanded: false }"' : ''; ?>>
				<div id="<?php echo esc_attr($description_id); ?>">
					<?php if ($is_long) : ?>
						<p class="wicket-directory-card__description-excerpt" x-show="!expanded" x-cloak>
							<?php
                            /* translators: %s: the first words of a description. */
                            echo esc_html(sprintf(__('%s…', 'wicket-directory'), $excerpt));
					    ?>
						</p>
					<?php endif; ?>
					<p class="wicket-directory-card__description-text"<?php echo $is_long ? ' x-show="expanded"' : ''; ?>><?php echo nl2br(esc_html($entry->description), false); ?></p>
				</div>
				<?php if ($is_long) : ?>
					<button type="button" class="wicket-directory-card__description-toggle" x-cloak
						aria-controls="<?php echo esc_attr($description_id); ?>" :aria-expanded="expanded.toString()" @click="expanded = !expanded">
						<span x-show="!expanded"><?php echo esc_html_x('Show more', 'button label', 'wicket-directory'); ?></span>
						<span x-show="expanded"><?php echo esc_html_x('Show less', 'button label', 'wicket-directory'); ?></span>
					</button>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ($entry->addresses !== [] || $has_contact || $entry->contacts !== []) : ?>
			<div class="wicket-directory-card__columns">
				<?php if ($entry->addresses !== []) : ?>
					<div class="wicket-directory-card__column wicket-directory-card__addresses">
						<h4 class="wicket-directory-card__column-title"><?php echo esc_html_x('Address', 'label', 'wicket-directory'); ?></h4>
						<?php foreach ($entry->addresses as $lines) : ?>
							<address class="wicket-directory-card__address"><?php echo implode('<br>', array_map('esc_html', $lines)); ?></address>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ($has_contact) : ?>
					<div class="wicket-directory-card__column wicket-directory-card__contacts">
						<h4 class="wicket-directory-card__column-title"><?php echo esc_html_x('Contact', 'label', 'wicket-directory'); ?></h4>
						<ul class="wicket-directory-card__contact-list">
							<?php foreach ($entry->emails as $email) : ?>
								<li class="wicket-directory-card__contact">
									<span class="wicket-directory-card__contact-label"><?php echo esc_html_x('Email:', 'label', 'wicket-directory'); ?></span>
									<?php get_component('link', [
									    'url'     => esc_url('mailto:' . $email),
									    'text'    => esc_html($email),
									    'classes' => ['wicket-directory-card__email'],
									]); ?>
								</li>
							<?php endforeach; ?>
							<?php foreach ($entry->phones as $phone) : ?>
								<?php $number = $phone_text($phone); ?>
								<li class="wicket-directory-card__contact">
									<span class="wicket-directory-card__contact-label"><?php echo esc_html_x('Phone:', 'label', 'wicket-directory'); ?></span>
									<?php if ($phone['uri'] !== '') : ?>
										<?php get_component('link', [
										    'url'     => esc_url($phone['uri']),
										    'text'    => esc_html($number),
										    'classes' => ['wicket-directory-card__phone'],
										]); ?>
									<?php else : ?>
										<?php // A filter can clear the URI; show the number without a link.?>
										<span class="wicket-directory-card__phone"><?php echo esc_html($number); ?></span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ($entry->contacts !== []) : ?>
					<div class="wicket-directory-card__column wicket-directory-card__people">
						<h4 class="wicket-directory-card__column-title"><?php echo esc_html(_nx('Organization Contact', 'Organization Contacts', count($entry->contacts), 'label', 'wicket-directory')); ?></h4>
						<ul class="wicket-directory-card__people-list">
							<?php foreach ($entry->contacts as $person) : ?>
								<li class="wicket-directory-card__person">
									<?php if ($person['name'] !== '' || $person['relationship'] !== '') : ?>
										<p class="wicket-directory-card__person-heading">
											<?php if ($person['name'] !== '') : ?>
												<span class="wicket-directory-card__person-name"><?php echo esc_html($person['name']); ?></span>
											<?php endif; ?>
											<?php if ($person['relationship'] !== '') : ?>
												<span class="wicket-directory-card__person-relationship"><?php echo esc_html($person['relationship']); ?></span>
											<?php endif; ?>
										</p>
									<?php endif; ?>
									<?php if ($person['title'] !== '') : ?>
										<p class="wicket-directory-card__person-title"><?php echo esc_html($person['title']); ?></p>
									<?php endif; ?>
									<?php foreach ($person['emails'] as $email) : ?>
										<p class="wicket-directory-card__person-contact">
											<span class="wicket-directory-card__contact-label"><?php echo esc_html_x('Email:', 'label', 'wicket-directory'); ?></span>
											<?php get_component('link', [
											    'url'     => esc_url('mailto:' . $email),
											    'text'    => esc_html($email),
											    'classes' => ['wicket-directory-card__email'],
											]); ?>
										</p>
									<?php endforeach; ?>
									<?php foreach ($person['phones'] as $phone) : ?>
										<p class="wicket-directory-card__person-contact">
											<span class="wicket-directory-card__contact-label"><?php echo esc_html_x('Phone:', 'label', 'wicket-directory'); ?></span>
											<?php if ($phone['uri'] !== '') : ?>
												<?php get_component('link', [
												    'url'     => esc_url($phone['uri']),
												    'text'    => esc_html($phone_text($phone)),
												    'classes' => ['wicket-directory-card__phone'],
												]); ?>
											<?php else : ?>
												<span class="wicket-directory-card__phone"><?php echo esc_html($phone_text($phone)); ?></span>
											<?php endif; ?>
										</p>
									<?php endforeach; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ($entry->websites !== []) : ?>
			<div class="wicket-directory-card__actions">
				<?php foreach ($entry->websites as $website) : ?>
					<?php get_component('button', [
					    'variant'     => 'primary',
					    'label'       => esc_html($website_label),
					    'suffix_icon' => 'fa-solid fa-arrow-up-right-from-square',
					    'a_tag'       => true,
					    'link'        => esc_url($website),
					    'link_target' => '_blank',
					    'classes'     => ['wicket-directory-card__website'],
					    'atts'        => ['rel' => 'noopener'],
					]); ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ($entry->tags !== []) : ?>
			<div class="card__topics wicket-directory-card__tags">
				<?php foreach ($entry->tags as $tag) : ?>
					<?php
                    // tag escapes its own label.
                    get_component('tag', [
					    'label' => $tag,
					    'link'  => '',
                    ]);
				    ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
</article>
