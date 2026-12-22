<?php

declare(strict_types=1);

namespace Wicket\Directory\Data;

use Throwable;
use Wicket\Directory\Api\DirectoryRepository;

/**
 * Profile pictures and organization logos uploaded to this site through the
 * Account Centre plugin (wicket-wp-account-centre).
 *
 * The files are named after the person's or organization's UUID, or after the
 * person's WordPress user ID. No API request is made. Only an uploaded image
 * counts: the Account Centre's default picture gives ''.
 */
final class WordPressImages
{
    /**
     * WordPress user ID by person UUID; 0 when the person has no user.
     *
     * @var array<string, int>
     */
    private array $users = [];

    /**
     * Whether a failed lookup was logged. One line per request is enough.
     */
    private bool $logged = false;

    /**
     * Whether this site stores images: the Account Centre is active.
     *
     * @return bool
     */
    public static function available(): bool
    {
        return function_exists('WACC');
    }

    /**
     * Look up the WordPress users of a page of people with one query.
     *
     * A person's username is their UUID.
     *
     * @param list<string> $uuids Person UUIDs.
     *
     * @return void
     */
    public function prime(array $uuids): void
    {
        $uuids = array_values(array_diff(array_unique(array_filter($uuids)), array_keys($this->users)));

        if ($uuids === [] || !self::available()) {
            return;
        }

        $this->users += array_fill_keys($uuids, 0);

        // blog_id 0: on a multisite, users of the whole network. It also fills the user cache.
        foreach (get_users(['login__in' => $uuids, 'blog_id' => 0]) as $user) {
            $this->users[$user->user_login] = (int) $user->ID;
        }
    }

    /**
     * A person's uploaded profile picture.
     *
     * @param string $uuid Person UUID.
     *
     * @return string URL, or '' when there is none.
     */
    public function person(string $uuid): string
    {
        $this->prime([$uuid]);

        $user_id = $this->users[$uuid] ?? 0;

        // Without a user the Account Centre would fall back to the visitor's own picture.
        if ($user_id === 0) {
            return '';
        }

        return $this->lookup(static function () use ($user_id): mixed {
            $profile = WACC()->Profile();
            $url = $profile->getProfilePicture($user_id);

            return is_string($url) && $profile->isCustomProfilePicture($url) ? $url : '';
        });
    }

    /**
     * An organization's uploaded logo.
     *
     * @param string $uuid Organization UUID.
     *
     * @return string URL, or '' when there is none.
     */
    public function organization(string $uuid): string
    {
        if ($uuid === '' || !self::available()) {
            return '';
        }

        return $this->lookup(static fn (): mixed => WACC()->OrganizationProfile()->get_organization_logo($uuid));
    }

    /**
     * Run a lookup; a failure is logged and gives no image, so the card still renders.
     *
     * @param callable(): mixed $lookup Returns the URL.
     *
     * @return string
     */
    private function lookup(callable $lookup): string
    {
        try {
            $url = $lookup();

            return is_string($url) ? $url : '';
        } catch (Throwable $e) {
            if (!$this->logged) {
                $this->logged = true;
                Wicket()->log()->error('Could not read an image from the Account Centre: ' . $e->getMessage(), [
                    'source' => DirectoryRepository::LOG_SOURCE,
                ]);
            }

            return '';
        }
    }
}
