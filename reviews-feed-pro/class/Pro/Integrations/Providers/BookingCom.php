<?php

/**
 * Booking.com provider integration
 *
 * @package SmashBalloon\Reviews\Pro\Integrations\Providers
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * Booking.com Provider
 *
 * Handles Booking.com hotel ID extraction and validation.
 * Review normalization is now handled by the Laravel proxy API.
 *
 * @since 1.0
 */
class BookingCom extends ServiceProvider
{
	/**
	 * Provider name
	 *
	 * @var string
	 */
	protected $name = 'booking';
	/**
	 * Provider friendly name
	 *
	 * @var string
	 */
	protected $friendly_name = 'Booking.com';

	/**
	 * Check if the URL needs resolution via the resolve endpoint
	 *
	 * @param string $input URL or hotel ID
	 * @return bool True if URL needs resolution (has slug but no numeric ID)
	 */
	public static function needsResolution(string $input): bool
	{
		$input = trim($input);

		// If it's already a numeric ID, no resolution needed
		if (is_numeric($input)) {
			return false;
		}

		// If we can extract a numeric ID, no resolution needed
		if (self::extractSourceId($input) !== null) {
			return false;
		}

		// Check if it looks like a valid Booking.com URL with a hotel slug
		// Format: https://www.booking.com/hotel/{country}/{slug}.html
		return (bool)preg_match('/booking\.com\/hotel\/[a-z]{2}\/[^\/]+/i', $input);
	}

	/**
	 * Extract hotel ID from Booking.com URL
	 *
	 * @param string $input URL or hotel ID
	 * @return string|null Hotel ID or null if invalid
	 */
	public static function extractSourceId(string $input): ?string
	{
		$input = trim($input);

		// If it's already a numeric ID, return it
		if (is_numeric($input)) {
			return $input;
		}

		// Booking.com URL formats:
		// https://www.booking.com/hotel/us/property-name.html?hotel_id=12345
		// Some URLs have hotel_id in query params

		// Try to extract hotel_id from query params (most reliable)
		if (preg_match('/[?&]hotel_id=(\d+)/', $input, $matches)) {
			return $matches[1];
		}

		// Try to extract from URL path if it contains numeric ID at the end
		// Format: /hotel/xx/name-123456.html or similar
		// Note: Stop at ? or .html to avoid matching query params like aid=304142
		if (preg_match('/booking\.com\/hotel\/[^\/]+\/[^?]*?(\d{6,})(?:\.|\?|$)/', $input, $matches)) {
			return $matches[1];
		}

		// Return null - caller should use needsResolution() to check if URL can be resolved
		return null;
	}

	/**
	 * Extract URL components for resolution
	 *
	 * Returns hotel name slug and country code from URL
	 *
	 * @param string $url Booking.com URL
	 * @return array|null Array with 'hotel_name' and 'country' or null if invalid
	 */
	public static function extractUrlComponents(string $url): ?array
	{
		// Extract country and slug from URL
		// Format: https://www.booking.com/hotel/ro/villa-falco-bianco.ro.html
		if (preg_match('/booking\.com\/hotel\/([a-z]{2})\/([^.?#\/]+)/i', $url, $matches)) {
			$country = strtolower($matches[1]);
			$slug = $matches[2];

			// Remove language suffix if present (e.g., -us, -gb)
			$slug = preg_replace('/-[a-z]{2}$/i', '', $slug);

			// Convert slug to readable name
			$hotelName = str_replace('-', ' ', $slug);
			$hotelName = ucwords($hotelName);

			return [
				'hotel_name' => $hotelName,
				'country' => $country,
				'slug' => $slug,
			];
		}

		return null;
	}

	/**
	 * Extract hotel slug/name from Booking.com URL
	 *
	 * @param string $url Booking.com URL
	 * @return string|null Formatted hotel name or null
	 */
	public static function extractHotelNameFromUrl(string $url): ?string
	{
		// Extract slug from URL
		// Format: https://www.booking.com/hotel/ro/vienna-house-easy-by-wyndham-bucharest-airport.en-gb.html
		if (preg_match('/booking\.com\/hotel\/[^\/]+\/([^.?#]+)/', $url, $matches)) {
			$slug = $matches[1];

			// Remove language suffix if present (e.g., .en-gb)
			$slug = preg_replace('/\.[a-z]{2}-[a-z]{2}$/', '', $slug);

			// Replace hyphens with spaces and capitalize each word
			$name = str_replace('-', ' ', $slug);
			$name = ucwords($name);

			return $name;
		}

		return null;
	}

	/**
	 * Alias for extractSourceId for backward compatibility
	 *
	 * @param string $url URL or hotel ID
	 * @return string|null
	 */
	public static function extract_hotel_id(string $url): ?string
	{
		return self::extractSourceId($url);
	}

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
	 * Build the source URL for a Booking.com hotel
	 *
	 * @param string $hotel_id
	 * @return string
	 */
	public function buildSourceUrl(string $hotel_id): string
	{
		return 'https://www.booking.com/hotel/' . $hotel_id;
	}
}
