<?php
/**
 * The Publish box note on a published directory: how often its results
 * refresh from Wicket, and that Update refreshes them now.
 *
 * @var array{interval: string} $args `interval` is the cache lifetime in words
 *                                    ("10 minutes"), or '' when the cache is off.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

/* translators: %s: how often results refresh, e.g. "10 minutes". */
$refresh = sprintf(__('Results refresh from Wicket every %s.', 'wicket-directory'), $args['interval']);
?>
<div class="misc-pub-section wicket-directory-cache-note">
    <?php if ($args['interval'] !== '') : ?>
        <p>
            <strong><?php echo esc_html($refresh); ?></strong>
            <?php esc_html_e('To refresh them now, click Update. You don\'t need to change anything.', 'wicket-directory'); ?>
        </p>
    <?php else : ?>
        <p><?php esc_html_e('Results aren\'t cached: every page view loads fresh data from Wicket.', 'wicket-directory'); ?></p>
    <?php endif; ?>
</div>
