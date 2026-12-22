<?php

declare(strict_types=1);

namespace Wicket\Directory\Admin;

use Closure;
use RuntimeException;
use Throwable;
use Wicket\Directory\Api\ClientLimits;
use Wicket\Directory\Api\DirectoryRepository;

/**
 * Which MDP features the connected environment has turned on, for the
 * directory edit screen.
 *
 * `GET app_config` holds them in `admin_config.features`, a flat map such as
 * `{"people.honorificPrefix": true}`. A feature missing from the map is off:
 * that is how the MDP's own screens read it.
 *
 * Loaded on first use. A failed load is logged and remembered for the rest of
 * the request; enabled() then gives null (unknown), and the edit screen
 * restricts nothing.
 */
final class EnvironmentFeatures
{
    /**
     * A person's post-nominal (`honorific_suffix`), the card's Designation.
     */
    public const POST_NOMINAL = 'people.honorificSuffix';

    /**
     * Profile photos, for people and organizations.
     */
    public const PROFILE_PHOTOS = 'profilePhotos';

    /**
     * The photo field on a person's profile.
     */
    public const PERSON_PHOTO = 'people.profilePhotoWidget';

    /**
     * The photo field on an organization's profile.
     */
    public const ORGANIZATION_PHOTO = 'organizations.profilePhotoWidget';

    /**
     * Returns the `GET app_config` response.
     *
     * @var Closure(): mixed
     */
    private Closure $loader;

    /**
     * The feature map; null until loaded, or when the load failed.
     *
     * @var array<string, mixed>|null
     */
    private ?array $features = null;

    /**
     * Whether a load was attempted.
     */
    private bool $loaded = false;

    /**
     * @param (callable(): mixed)|null $loader Returns `GET app_config`. Defaults to the API client.
     *                                         Tests pass a fake.
     */
    public function __construct(?callable $loader = null)
    {
        $this->loader = $loader !== null
            ? Closure::fromCallable($loader)
            : static fn (): mixed => ClientLimits::wrap(wicket_api_client())->get('app_config');
    }

    /**
     * Whether any of these features is on.
     *
     * @param string ...$features Feature keys.
     *
     * @return bool|null Null when the features couldn't be loaded.
     */
    public function enabled(string ...$features): ?bool
    {
        $known = $this->features();

        if ($known === null) {
            return null;
        }

        foreach ($features as $feature) {
            if (($known[$feature] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The feature map. Loaded on first use.
     *
     * @return array<string, mixed>|null
     */
    private function features(): ?array
    {
        if ($this->loaded) {
            return $this->features;
        }

        $this->loaded = true;

        try {
            $response = ($this->loader)();
            $features = is_array($response) ? ($response['data']['attributes']['admin_config']['features'] ?? null) : null;

            if (!is_array($features)) {
                throw new RuntimeException('Unexpected response from app_config.');
            }

            $this->features = $features;
        } catch (Throwable $e) {
            // The base client is called without a check, so a missing one is an Error; catch both.
            Wicket()->log()->error('Could not load the environment\'s features for the directory edit screen: ' . $e->getMessage(), [
                'source' => DirectoryRepository::LOG_SOURCE,
            ]);
        }

        return $this->features;
    }
}
