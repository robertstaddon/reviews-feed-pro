<?php

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * AliExpress Provider
 *
 * Handles AliExpress product ID extraction and validation.
 * Review normalization is now handled by the Laravel proxy API.
 *
 * @since 1.0
 */
class AliExpress extends ServiceProvider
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
	protected $name = 'aliexpress';

	/**
	 * Provider friendly name
	 *
	 * @var string
	 */
	protected $friendly_name = 'AliExpress';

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
	 * Build the source URL for an AliExpress product
	 *
	 * @param string $item_id
	 * @return string
	 */
	public function buildSourceUrl(string $item_id): string
	{
		return 'https://www.aliexpress.com/item/' . $item_id . '.html';
	}

	/**
	 * Extract item ID from AliExpress URL or validate direct ID
	 *
	 * @param string $input URL or item ID
	 * @return string|null Item ID or null if invalid
	 */
	public static function extractSourceId(string $input): ?string
	{
		$input = trim($input);

		// If it's already a numeric ID, return it
		if (is_numeric($input) && strlen($input) > 10) {
			return $input;
		}

		// AliExpress URL formats:
		// https://www.aliexpress.com/item/1005010027246941.html
		// https://www.aliexpress.com/item/1005010027246941.html?param=value
		// The item ID is typically 13-19 digits long

		// Extract from /item/XXXXXXXXXX.html pattern
		if (preg_match('/\/item\/(\d{10,})\.html/i', $input, $matches)) {
			return $matches[1];
		}

		// Some URLs might not have .html extension
		if (preg_match('/\/item\/(\d{10,})/i', $input, $matches)) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Alias for extractSourceId for backward compatibility
	 *
	 * @param string $input URL or item ID
	 * @return string|null
	 */
	public static function extract_item_id(string $input): ?string
	{
		return self::extractSourceId($input);
	}
}
