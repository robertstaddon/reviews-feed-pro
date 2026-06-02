<?php

/**
 * WooCommerce Provider
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\SinglePostCache;
use SmashBalloon\Reviews\Common\Utils\AjaxUtil;
use Smashballoon\Stubs\Services\ServiceProvider;

class WooCommerce extends ServiceProvider
{
	protected $name = 'woocommerce';
	protected $friendly_name = 'WooCommerce';
	protected $uses_connect = false;

	/**
	 * Register WooCommerce provider
	 */
	public function register()
	{
		add_action('rest_api_init', [$this, 'registerRestEndpoint']);
		add_filter('sbr_supported_providers', [$this, 'registerProvider']);
	}

	/**
	 * Check if WooCommerce is active
	 *
	 * @return bool
	 */
	public function is_woocommerce_active()
	{
		return class_exists('WooCommerce') || function_exists('WC');
	}

	/**
	 * Register REST API endpoint for WooCommerce reviews
	 */
	public function registerRestEndpoint()
	{
		register_rest_route(SBR_REST_DOMAIN, '/reviews/woocommerce', array(
			'methods' => 'GET',
			'callback' => [$this, 'getAllReviews'],
			'permission_callback' => [$this, 'check_rest_permission']
		));
	}

	/**
	 * Check REST API permission
	 *
	 * Requires user to be logged in with appropriate capabilities.
	 *
	 * @return bool|\WP_Error True if permission granted, WP_Error otherwise
	 */
	public function check_rest_permission()
	{
		if (! is_user_logged_in()) {
			return new \WP_Error(
				'rest_forbidden',
				__('You must be logged in to access this endpoint.', 'reviews-feed'),
				array( 'status' => 401 )
			);
		}

		if (! current_user_can('manage_options') && ! current_user_can('manage_reviews_feed_options')) {
			return new \WP_Error(
				'rest_forbidden',
				__('You do not have permission to access this endpoint.', 'reviews-feed'),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Generate a privacy-safe avatar URL
	 *
	 * Uses a salted hash of the email to prevent email address reverse-engineering
	 * from Gravatar MD5 hashes while still providing consistent avatars for users.
	 *
	 * @param string $email The reviewer's email address
	 * @param int    $size  Avatar size in pixels
	 * @return string Avatar URL
	 */
	protected function get_privacy_safe_avatar($email, $size = 150)
	{
		// Use WordPress AUTH_SALT for consistent but secure hashing
		$salt = defined('AUTH_SALT') ? AUTH_SALT : 'sbr_avatar_salt';

		// Create a salted hash that can't be reversed to the original email
		$privacy_hash = md5($salt . strtolower(trim($email)));

		// Use WordPress's default avatar (mystery person) with our privacy hash as identifier
		// This ensures consistent avatars per user without exposing email
		return add_query_arg(
			array(
				'd'    => 'mp',  // Mystery person default
				's'    => $size,
				'r'    => 'g',   // Rating: general
			),
			'https://www.gravatar.com/avatar/' . $privacy_hash
		);
	}

	/**
	 * Register WooCommerce as a provider
	 *
	 * @param array $providers
	 * @return array
	 */
	public function registerProvider($providers)
	{
		$is_active = $this->is_woocommerce_active();

		$providers[] = [
			'name' => $this->name,
			'endpoint' => $is_active ? get_rest_url(null, SBR_REST_DOMAIN . '/reviews/woocommerce') : '',
			'uses_connect' => $this->uses_connect,
			'friendly_name' => $this->friendly_name,
			'pluginRequired' => ! $is_active,
			'pluginRequiredMessage' => __('Enable WooCommerce plugin to use it as a source', 'reviews-feed'),
		];

		return $providers;
	}

	/**
	 * Get all reviews for a WooCommerce product
	 *
	 * @param \WP_REST_Request $request
	 * @return void
	 */
	public function getAllReviews($request)
	{
		if (!$this->is_woocommerce_active()) {
			AjaxUtil::send_json_error('WooCommerce is not active', 400);
			return;
		}

		$product_id = $request->get_param('product_id');

		if (empty($product_id)) {
			AjaxUtil::send_json_error('Product ID is required', 400);
			return;
		}

		// Validate product exists and is a WooCommerce product
		$product = wc_get_product($product_id);
		if (!$product) {
			AjaxUtil::send_json_error('Invalid product ID', 404);
			return;
		}

		$reviews = $this->fetch_reviews($product_id);
		$normalized_reviews = $this->normalize_reviews($reviews, $product);

		// Cache the reviews
		$this->cache_reviews($normalized_reviews, $product_id);

		wp_send_json([
			'success' => true,
			'data' => [
				'reviews' => $normalized_reviews,
				'info' => $this->get_source_info($product)
			]
		]);
	}

	/**
	 * Fetch reviews from WordPress database
	 *
	 * @param int $product_id
	 * @param int $page Page number (1-based)
	 * @param int $per_page Reviews per page
	 * @return array
	 */
	public function fetch_reviews($product_id, $page = 1, $per_page = 20)
	{
		global $wpdb;

		// Calculate offset (page 1 = offset 0, page 2 = offset 20, etc.)
		$offset = ($page - 1) * $per_page;

		$query = "
            SELECT c.*, cm.meta_value as rating
            FROM {$wpdb->comments} c
            LEFT JOIN {$wpdb->commentmeta} cm ON c.comment_ID = cm.comment_id AND cm.meta_key = 'rating'
            WHERE c.comment_type = 'review'
            AND c.comment_approved = '1'
            AND c.comment_post_ID = %d
            ORDER BY c.comment_date_gmt DESC
            LIMIT %d OFFSET %d
        ";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names from $wpdb are safe
		$reviews = $wpdb->get_results($wpdb->prepare($query, $product_id, $per_page, $offset));

		return $reviews ? $reviews : [];
	}

	/**
	 * Fetch reviews from multiple WooCommerce products in a single query
	 *
	 * This method fetches reviews across all specified products, ordered by date.
	 * It's more efficient than fetching from each product separately when you
	 * need a limited number of reviews across multiple products.
	 *
	 * @param array $product_ids Array of WooCommerce product IDs
	 * @param int   $limit       Maximum number of reviews to fetch (default: 20)
	 * @param int   $offset      Number of reviews to skip (default: 0)
	 * @return array Array of review objects
	 *
	 * @since 2.3.0
	 */
	public function fetch_reviews_multi($product_ids, $limit = 20, $offset = 0)
	{
		global $wpdb;

		if (empty($product_ids)) {
			return [];
		}

		// Sanitize product IDs
		$product_ids = array_map('absint', $product_ids);
		$product_ids = array_filter($product_ids); // Remove any zeros

		if (empty($product_ids)) {
			return [];
		}

		// Build placeholders for IN clause
		$placeholders = implode(',', array_fill(0, count($product_ids), '%d'));

		$query = "
			SELECT c.*, cm.meta_value as rating
			FROM {$wpdb->comments} c
			LEFT JOIN {$wpdb->commentmeta} cm ON c.comment_ID = cm.comment_id AND cm.meta_key = 'rating'
			WHERE c.comment_type = 'review'
			AND c.comment_approved = '1'
			AND c.comment_post_ID IN ($placeholders)
			ORDER BY c.comment_date_gmt DESC
			LIMIT %d OFFSET %d
		";

		// Build args: all product IDs + limit + offset
		$args = array_merge($product_ids, [ $limit, $offset ]);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are dynamically generated but safe
		$reviews = $wpdb->get_results($wpdb->prepare($query, ...$args));

		return $reviews ? $reviews : [];
	}

	/**
	 * Normalize reviews from multiple products
	 *
	 * Similar to normalize_reviews() but handles reviews from multiple products
	 * by looking up the product for each review individually.
	 *
	 * @param array $reviews Array of review objects from fetch_reviews_multi()
	 * @return array Array of normalized review data
	 *
	 * @since 2.3.0
	 */
	public function normalize_reviews_multi($reviews)
	{
		$normalized = [];
		$product_cache = []; // Cache product objects to avoid repeated lookups

		foreach ($reviews as $review) {
			$product_id = $review->comment_post_ID;

			// Get product from cache or fetch it
			if (! isset($product_cache[ $product_id ])) {
				$product_cache[ $product_id ] = wc_get_product($product_id);
			}

			$product = $product_cache[ $product_id ];

			// Skip if product doesn't exist
			if (! $product) {
				continue;
			}

			$reviewer_id    = $review->user_id ? $review->user_id : 0;
			$reviewer_email = $review->comment_author_email;

			$normalized[] = [
				'review_id' => (string) $review->comment_ID,
				'text'      => $review->comment_content,
				'title'     => '', // WooCommerce reviews don't have titles
				'rating'    => floatval($review->rating),
				'time'      => strtotime($review->comment_date_gmt),
				'reviewer'  => [
					'id'         => (string) $reviewer_id,
					'name'       => $review->comment_author,
					'first_name' => get_user_meta($reviewer_id, 'first_name', true),
					'last_name'  => get_user_meta($reviewer_id, 'last_name', true),
					'avatar'     => $this->get_privacy_safe_avatar($reviewer_email, 150),
				],
				'provider'  => [
					'name' => $this->name,
				],
				'source'    => [
					'id'  => (string) $product_id,
					'url' => get_permalink($product_id) . '#comment-' . $review->comment_ID,
				],
				'media'     => [], // WooCommerce core doesn't support review images
			];
		}

		return $normalized;
	}

	/**
	 * Get source information for the product
	 *
	 * @param \WC_Product $product
	 * @return array
	 */
	public function get_source_info($product)
	{
		$product_id = $product->get_id();
		$average_rating = $product->get_average_rating();
		$review_count = $product->get_review_count();

		return [
			'id' => $product_id,
			'name' => $product->get_name(),
			'url' => get_permalink($product_id),
			'image' => wp_get_attachment_url($product->get_image_id()),
			'rating' => floatval($average_rating),
			'review_count' => intval($review_count),
			'provider' => $this->name
		];
	}

	/**
	 * Get aggregated source information for multi-product sources
	 *
	 * Refreshes product data and recalculates aggregate statistics.
	 * Used when fetching header/source info for feed display.
	 *
	 * @param array  $product_ids Array of product IDs.
	 * @param string $account_id  Source ID (wc_multi_xxx).
	 * @param array  $info        Existing source info (for fallback name).
	 * @return array Aggregated source info.
	 */
	public function get_multi_source_info(array $product_ids, string $account_id, array $info): array
	{
		$total_review_count  = 0;
		$weighted_rating_sum = 0;
		$products_info       = [];

		foreach ($product_ids as $product_id) {
			$product = wc_get_product($product_id);
			if (! $product) {
				// Skip deleted products silently - they'll be excluded from aggregate
				continue;
			}

			$review_count   = $product->get_review_count();
			$average_rating = floatval($product->get_average_rating());

			$products_info[] = [
				'id'             => $product_id,
				'name'           => $product->get_name(),
				'review_count'   => $review_count,
				'average_rating' => $average_rating,
			];

			$total_review_count += $review_count;
			// Use weighted sum: each product's rating contributes proportionally to its review count
			$weighted_rating_sum += $average_rating * $review_count;
		}

		// Calculate weighted average: sum(rating * count) / total_count
		$average_rating = $total_review_count > 0
			? round($weighted_rating_sum / $total_review_count, 1)
			: 0;

		// Use existing source name or fallback
		$source_name = $info['source_name'] ?? $info['name'] ?? __('WooCommerce Products', 'reviews-feed');

		return [
			'id'              => $account_id,
			'name'            => $source_name,
			'url'             => '', // No single URL for multi-product source
			'rating'          => $average_rating,
			'review_count'    => $total_review_count,
			'total_rating'    => $total_review_count,
			'products'        => $products_info,
			'product_count'   => count($products_info), // Required for customizer "X Products" badge
			'direct_products' => $info['direct_products'] ?? [], // Preserve original product selection
			'categories'      => $info['categories'] ?? [], // Preserve category filters
			'tags'            => $info['tags'] ?? [], // Preserve tag filters
			'provider'        => $this->name,
		];
	}

	/**
	 * Normalize reviews to standard format
	 *
	 * @param array $reviews
	 * @param \WC_Product $product
	 * @return array
	 */
	public function normalize_reviews($reviews, $product)
	{
		$normalized = [];
		$product_id = $product->get_id();

		foreach ($reviews as $review) {
			$reviewer_id = $review->user_id ? $review->user_id : 0;
			$reviewer_email = $review->comment_author_email;

			$normalized[] = [
				'review_id' => (string) $review->comment_ID,
				'text' => $review->comment_content,
				'title' => '', // WooCommerce reviews don't have titles
				'rating' => floatval($review->rating), // WooCommerce uses 1-5 scale
				'time' => strtotime($review->comment_date_gmt),
				'reviewer' => [
					'id' => (string) $reviewer_id,
					'name' => $review->comment_author,
					'first_name' => get_user_meta($reviewer_id, 'first_name', true),
					'last_name' => get_user_meta($reviewer_id, 'last_name', true),
					'avatar' => $this->get_privacy_safe_avatar($reviewer_email, 150)
				],
				'provider' => [
					'name' => $this->name
				],
				'source' => [
					'id' => (string) $product_id,
					'url' => get_permalink($product_id) . '#comment-' . $review->comment_ID
				],
				'media' => [] // WooCommerce core doesn't support review images
			];
		}

		return $normalized;
	}

	/**
	 * Cache reviews using SinglePostCache
	 *
	 * @param array $reviews
	 * @param int $product_id
	 * @return void
	 */
	protected function cache_reviews($reviews, $product_id)
	{
		foreach ($reviews as $review) {
			$cache = new SinglePostCache($review);
			$cache->set_provider_id((string) $product_id);

			// WooCommerce reviews don't have media
			$cache->set_storage_data('images_done', 1);

			if (!$cache->db_record_exists()) {
				$cache->resize_avatar(150);
				$cache->store();
			} else {
				$cache->update_single();
			}
		}
	}

	/**
	 * Get all WooCommerce products for source selection
	 *
	 * Returns product data including:
	 * - id: Product ID
	 * - name: Product name
	 * - sku: Product SKU
	 * - price: Raw price value
	 * - price_html: Formatted price with currency
	 * - image: Thumbnail image URL
	 * - review_count: Number of reviews
	 * - average_rating: Average star rating
	 *
	 * Note: Returns ALL products, not just those with reviews. Users can select
	 * products without reviews - reviews will appear automatically once added.
	 *
	 * @param string $search Optional search term to filter products by name/SKU.
	 *
	 * @return array Array of product data
	 */
	public function get_sb_woocommerce_products($search = '')
	{
		if (! $this->is_woocommerce_active()) {
			return [];
		}

		$args = [
			'post_type'      => 'product',
			'posts_per_page' => 100, // Limit to 100 products for performance
			'post_status'    => 'publish',
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

		// Add search parameter if provided
		if (! empty($search)) {
			$args['s']              = $search;
			$args['posts_per_page'] = 50; // Limit search results for performance
		}

		$products = get_posts($args);
		$products_data = [];

		foreach ($products as $product_post) {
			$product = wc_get_product($product_post->ID);
			if ($product) {
				$image_id  = $product->get_image_id();
				$image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';

				$products_data[] = [
					'id'             => $product->get_id(),
					'name'           => $product->get_name(),
					'slug'           => $product->get_slug(),
					'sku'            => $product->get_sku(),
					'price'          => $product->get_price(),
					'price_html'     => $product->get_price_html(),
					'image'          => $image_url,
					'review_count'   => $product->get_review_count(),
					'average_rating' => $product->get_average_rating(),
				];
			}
		}

		return $products_data;
	}

	/**
	 * Extract product ID from WooCommerce URL
	 *
	 * @param string $url
	 * @return int|null
	 */
	public static function extract_product_id($url)
	{
		// Remove whitespace
		$url = trim($url);

		// Parse URL
		$url_parts = parse_url($url);

		if (!$url_parts) {
			return null;
		}

		// Method 1: Check for product ID in query parameter (?p=123)
		if (isset($url_parts['query'])) {
			parse_str($url_parts['query'], $query);
			if (isset($query['p'])) {
				$product_id = absint($query['p']);
				$product = wc_get_product($product_id);
				return $product ? $product_id : null;
			}
			// Also check for 'product_id' parameter
			if (isset($query['product_id'])) {
				$product_id = absint($query['product_id']);
				$product = wc_get_product($product_id);
				return $product ? $product_id : null;
			}
		}

		// Method 2: Extract from path (pretty permalinks)
		if (isset($url_parts['path'])) {
			$path = trim($url_parts['path'], '/');
			$segments = explode('/', $path);

			// Get the last segment (product slug)
			$slug = end($segments);

			// Remove any file extensions
			$slug = preg_replace('/\.(html|htm|php)$/', '', $slug);

			// Try to get product by slug
			$post = get_page_by_path($slug, OBJECT, 'product');

			if ($post) {
				$product = wc_get_product($post->ID);
				return $product ? $post->ID : null;
			}

			// Try previous segment if last segment didn't work
			if (count($segments) > 1) {
				$prev_slug = $segments[count($segments) - 2];
				$post = get_page_by_path($prev_slug, OBJECT, 'product');

				if ($post) {
					$product = wc_get_product($post->ID);
					return $product ? $post->ID : null;
				}
			}
		}

		return null;
	}
}
