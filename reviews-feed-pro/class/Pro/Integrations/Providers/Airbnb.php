<?php

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * Airbnb Provider
 *
 * Handles Airbnb listing ID extraction and validation.
 * Review normalization is now handled by the Laravel proxy API.
 *
 * @since 1.0
 */
class Airbnb extends ServiceProvider
{
	/**
	 * Register the provider service
	 *
	 * Required by ServiceContainer. This provider doesn't need
	 * any hooks since all API logic is handled by the Laravel proxy.
	 *
	 * @return void
	 */
	public function register(): void
	{
		// No hooks needed - API calls handled by SBRelay
		// ID extraction methods are called statically from SBR_New_Providers_Manager
	}
	/**
	 * Provider name
	 *
	 * @var string
	 */
	protected $name = 'airbnb';

	/**
	 * Provider friendly name
	 *
	 * @var string
	 */
	protected $friendly_name = 'Airbnb';

	/**
	 * Get the provider name
	 *
	 * @return string
	 */
	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * Get the provider friendly name
	 *
	 * @return string
	 */
	public function getFriendlyName(): string
	{
		return $this->friendly_name;
	}

	/**
	 * Build the source URL for an Airbnb listing
	 *
	 * @param string $listing_id
	 * @return string
	 */
	public function buildSourceUrl(string $listing_id): string
	{
		return 'https://www.airbnb.com/rooms/' . $listing_id;
	}

	/**
	 * Extract listing ID from Airbnb URL or validate direct ID
	 *
	 * @param string $input URL or listing ID
	 * @return string|null Listing ID or null if invalid
	 */
	public static function extractSourceId(string $input): ?string
	{
		$input = trim($input);

		// If it's already a numeric ID, return it
		if (is_numeric($input) && strlen($input) > 5) {
			return $input;
		}

		// Airbnb URL formats:
		// https://www.airbnb.com/rooms/12345678
		// https://airbnb.com/rooms/12345678
		// www.airbnb.com/rooms/12345678
		if (preg_match('/(?:www\.)?airbnb\.com\/rooms\/(\d+)/', $input, $matches)) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Alias for extractSourceId for backward compatibility
	 *
	 * @param string $input URL or listing ID
	 * @return string|null
	 */
	public static function extract_listing_id(string $input): ?string
	{
		return self::extractSourceId($input);
	}
}
