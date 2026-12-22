<?php

declare(strict_types=1);

namespace Wicket\Directory\PostType;

/**
 * A directory needs a name before it can be saved.
 *
 * The edit screen's script (assets/js/admin.js) stops the form and shows the
 * message next to the name field. This class is the guard behind it: WordPress
 * refuses the save itself, whatever asked for it (the edit form without the
 * script, Quick Edit, REST, code), and leaves the stored directory as it was.
 *
 * Still allowed without a name: the auto-draft WordPress creates when the "Add
 * New" screen opens, moving a directory to the Trash, and restoring one to
 * draft, so directories saved before this rule can be cleaned up or named.
 */
final class NameRequirement
{
    /**
     * Query arg on the edit screen's URL after a refused save.
     */
    public const QUERY_ARG = 'wicket_directory_name_required';

    /**
     * Statuses a directory may have without a name.
     */
    private const UNNAMED_STATUSES = ['auto-draft', 'trash'];

    /**
     * IDs of the directories whose save was refused in this request.
     *
     * @var array<int, true>
     */
    private array $refused = [];

    /**
     * Hook into WordPress.
     *
     * @return void
     */
    public function register(): void
    {
        add_filter('wp_insert_post_empty_content', [$this, 'refuse_unnamed'], 10, 2);
        add_filter('redirect_post_location', [$this, 'redirect_location'], 10, 2);
        add_filter('removable_query_args', [$this, 'removable_query_args']);
        add_action('admin_notices', [$this, 'render_notice']);
        // Before core's own handler, which runs at priority 1.
        add_action('wp_ajax_inline-save', [$this, 'check_quick_edit'], 0);
    }

    /**
     * The validation message.
     *
     * @return string
     */
    public static function message(): string
    {
        return __('Enter a directory name before saving or publishing.', 'wicket-directory');
    }

    /**
     * Whether a title has nothing to show: empty, or only tags and whitespace.
     *
     * @param string $title Post title.
     *
     * @return bool
     */
    public static function is_blank(string $title): bool
    {
        return preg_replace('/[\s\p{Z}]+/u', '', wp_strip_all_tags($title)) === '';
    }

    /**
     * Make wp_insert_post() refuse a directory with no name.
     *
     * @param mixed                $empty Whether WordPress considers the post empty.
     * @param array<string, mixed> $post  Post data about to be saved, merged with the stored post on an update.
     *
     * @return mixed True to refuse the save, else the value passed in.
     */
    public function refuse_unnamed(mixed $empty, array $post): mixed
    {
        if (($post['post_type'] ?? '') !== DirectoryPostType::POST_TYPE) {
            return $empty;
        }

        $status = (string) ($post['post_status'] ?? '');

        if (in_array($status, self::UNNAMED_STATUSES, true) || !self::is_blank((string) ($post['post_title'] ?? ''))) {
            return $empty;
        }

        $id = (int) ($post['ID'] ?? 0);

        if ($id > 0 && $status === 'draft' && get_post_status($id) === 'trash') {
            return $empty;
        }

        $this->refused[$id] = true;

        return true;
    }

    /**
     * After a refused save, send the admin back with the error instead of
     * WordPress's "published" or "updated" message.
     *
     * @param string $location Redirect URL.
     * @param int    $post_id  Post ID.
     *
     * @return string
     */
    public function redirect_location(string $location, int $post_id): string
    {
        if (!isset($this->refused[$post_id])) {
            return $location;
        }

        return add_query_arg(self::QUERY_ARG, '1', remove_query_arg('message', $location));
    }

    /**
     * Drop the flag from the address bar once the notice is shown, so a reload
     * doesn't show it again.
     *
     * @param array<int, string> $args Query args WordPress removes.
     *
     * @return array<int, string>
     */
    public function removable_query_args(array $args): array
    {
        $args[] = self::QUERY_ARG;

        return $args;
    }

    /**
     * Show the message on the edit screen after a refused save.
     *
     * @return void
     */
    public function render_notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a fixed message.
        if (!isset($_GET[self::QUERY_ARG])) {
            return;
        }

        $screen = get_current_screen();

        if ($screen === null || $screen->base !== 'post' || $screen->post_type !== DirectoryPostType::POST_TYPE) {
            return;
        }

        echo '<div class="notice notice-error"><p>' . esc_html(self::message()) . '</p></div>';
    }

    /**
     * Quick Edit: answer with the message, which WordPress shows in the row.
     *
     * Changes nothing, so it leaves the nonce and capability checks to core's
     * handler, which runs next when the name is fine.
     *
     * @return void
     */
    public function check_quick_edit(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $id = (int) ($_POST['post_ID'] ?? 0);
        $title = $_POST['post_title'] ?? null;
        // phpcs:enable

        if ($id <= 0 || !is_string($title) || get_post_type($id) !== DirectoryPostType::POST_TYPE || !self::is_blank(wp_unslash($title))) {
            return;
        }

        wp_die(esc_html(self::message()));
    }
}
