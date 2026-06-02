<?php

// phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh
// Note: Provider integration class with complex multi-source handling. Complexity is intentional.

/**
 * Easy Digital Downloads (EDD) Provider
 *
 * Provides EDD reviews as a first-class source for Reviews Feed.
 * Requires EDD core plugin and EDD Reviews extension.
 *
 * @package SmashBalloon\Reviews
 * @since 2.5.0
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\SinglePostCache;
use SmashBalloon\Reviews\Common\Utils\AjaxUtil;
use Smashballoon\Stubs\Services\ServiceProvider;

class EDD extends ServiceProvider
{
	/**
	 * Provider identifier
	 *
	 * @var string
	 */
	protected $name = 'edd';

	/**
	 * Human-readable provider name
	 *
	 * @var string
	 */
	protected $friendly_name = 'Easy Digital Downloads';

	/**
	 * Whether this provider uses OAuth connect flow
	 *
	 * @var bool
	 */
	protected $uses_connect = false;

	/**
	 * Register EDD provider
	 *
	 * Hooks into WordPress to register REST endpoint and provider.
	 */
	public function register()
	{
		add_action('rest_api_init', [$this, 'registerRestEndpoint']);
		add_filter('sbr_supported_providers', [$this, 'registerProvider']);
	}

	/**
	 * Check if EDD is active and has reviews capability
	 *
	 * Returns true if EDD core is active AND either:
	 * - EDD Reviews extension is installed, OR
	 * - EDD reviews exist in the database (comment_type = 'edd_review')
	 *
	 * @return bool True if EDD with reviews capability is available
	 */
	public function is_edd_active()
	{
		if (! function_exists('is_plugin_active')) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Check for EDD core
		$edd_active = is_plugin_active('easy-digital-downloads/easy-digital-downloads.php')
			|| function_exists('EDD')
			|| defined('EDD_VERSION');

		if (! $edd_active) {
			return false;
		}

		// Check for EDD Reviews extension (multiple possible paths)
		$edd_reviews_active = is_plugin_active('edd-reviews/edd-reviews.php')
			|| is_plugin_active('easy-digital-downloads-reviews/edd-reviews.php')
			|| class_exists('EDD_Reviews');

		if ($edd_reviews_active) {
			return true;
		}

		// Fallback: Check if EDD reviews exist in database (with transient caching)
		// This handles cases where reviews were imported or extension was removed
		$transient_key = 'sbr_edd_has_reviews';
		$has_reviews   = get_transient($transient_key);

		if (false === $has_reviews) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$has_reviews = $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type = 'edd_review' LIMIT 1"
			);
			// Cache for 5 minutes - short enough to reflect changes, long enough to help performance
			set_transient($transient_key, $has_reviews, 5 * MINUTE_IN_SECONDS);
		}

		return $has_reviews > 0;
	}

	/**
	 * Check if only EDD core is active (without Reviews extension)
	 *
	 * Used to provide a more helpful error message.
	 *
	 * @return bool True if EDD is active but Reviews extension is not
	 */
	public function is_edd_core_only_active()
	{
		if (! function_exists('is_plugin_active')) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$edd_active = is_plugin_active('easy-digital-downloads/easy-digital-downloads.php')
			|| function_exists('EDD')
			|| defined('EDD_VERSION');

		$edd_reviews_active = is_plugin_active('edd-reviews/edd-reviews.php');

		return $edd_active && ! $edd_reviews_active;
	}

	/**
	 * Strict gate for the "Add Source" UI: EDD core AND the Reviews extension
	 * must both be active. Unlike is_edd_active(), this does NOT fall back to
	 * "DB has orphan edd_review rows" — the source-creation flow needs the
	 * live extension to capture new reviews, otherwise the integration would
	 * silently stop syncing.
	 *
	 * Static so it can be called from Util::get_providers() without
	 * instantiating the provider (which is what feeds the customizer modal).
	 *
	 * @return bool True only when both EDD core and EDD Reviews extension are active
	 */
	public static function is_active_static()
	{
		if (! function_exists('is_plugin_active')) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$core_active = is_plugin_active('easy-digital-downloads/easy-digital-downloads.php')
			|| function_exists('EDD')
			|| defined('EDD_VERSION');

		if (! $core_active) {
			return false;
		}

		return is_plugin_active('edd-reviews/edd-reviews.php')
			|| is_plugin_active('easy-digital-downloads-reviews/edd-reviews.php')
			|| class_exists('EDD_Reviews');
	}

	/**
	 * Tooltip / disabled-tile message used when the EDD provider can't be
	 * selected. Branched by which prerequisite is missing so the customer
	 * is told exactly what to install.
	 *
	 * Pairs with is_active_static(); both must be called from the same
	 * definition site (Util::get_providers() and EDD::registerProvider()) so
	 * the UI stays consistent.
	 *
	 * @return string Translatable message for the disabled-tile tooltip
	 */
	public static function plugin_required_message()
	{
		if (! function_exists('is_plugin_active')) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$core_active = is_plugin_active('easy-digital-downloads/easy-digital-downloads.php')
			|| function_exists('EDD')
			|| defined('EDD_VERSION');

		if ($core_active) {
			return __('EDD Reviews extension is required. Install and activate EDD Reviews to use it as a source.', 'reviews-feed');
		}

		return __('Enable Easy Digital Downloads plugin to use it as a source', 'reviews-feed');
	}

	/**
	 * Register REST API endpoint for EDD reviews
	 */
	public function registerRestEndpoint()
	{
		register_rest_route(SBR_REST_DOMAIN, '/reviews/edd', array(
			'methods'             => 'GET',
			'callback'            => [$this, 'getAllReviews'],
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
		return add_query_arg(
			array(
				'd' => 'mp',  // Mystery person default
				's' => $size,
				'r' => 'g',   // Rating: general
			),
			'https://www.gravatar.com/avatar/' . $privacy_hash
		);
	}

	/**
	 * Register EDD as a provider
	 *
	 * @param array $providers Existing providers array
	 * @return array Modified providers array
	 */
	public function registerProvider($providers)
	{
		$is_active = self::is_active_static();

		$providers[] = [
			'name'                  => $this->name,
			'endpoint'              => $is_active ? get_rest_url(null, SBR_REST_DOMAIN . '/reviews/edd') : '',
			'uses_connect'          => $this->uses_connect,
			'friendly_name'         => $this->friendly_name,
			'pluginRequired'        => ! $is_active,
			'pluginRequiredMessage' => self::plugin_required_message(),
		];

		return $providers;
	}

	/**
	 * Get all reviews for an EDD download
	 *
	 * REST API callback for /reviews/edd endpoint.
	 *
	 * @param \WP_REST_Request $request REST request object
	 * @return void
	 */
	public function getAllReviews($request)
	{
		// Display-side gate: lenient on purpose. After a downgrade the
		// EDD Reviews extension can be inactive while edd_review rows
		// remain in wp_comments — this read-only endpoint should keep
		// returning them, mirroring Feed.php and Bulk_EDD_Reviews_Update.
		// The strict gate lives on the source-mutation paths (see
		// SBR_New_Providers_Manager).
		if (! $this->is_edd_active()) {
			AjaxUtil::send_json_error('EDD or EDD Reviews is not active', 400);
			return;
		}

		$download_id = $request->get_param('download_id');

		if (empty($download_id)) {
			AjaxUtil::send_json_error('Download ID is required', 400);
			return;
		}

		// Validate download exists and is an EDD download
		$download = get_post($download_id);
		if (! $download || $download->post_type !== 'download') {
			AjaxUtil::send_json_error('Invalid download ID', 404);
			return;
		}

		$reviews = $this->fetch_reviews($download_id);
		$normalized_reviews = $this->normalize_reviews($reviews, $download);

		// Cache the reviews
		$this->cache_reviews($normalized_reviews, $download_id);

		wp_send_json([
			'success' => true,
			'data'    => [
				'reviews' => $normalized_reviews,
				'info'    => $this->get_source_info($download)
			]
		]);
	}

	/**
	 * Fetch reviews from WordPress database for a single download
	 *
	 * @param int $download_id EDD download ID
	 * @param int $page        Page number (1-based)
	 * @param int $per_page    Reviews per page
	 * @return array Array of review objects
	 */
	public function fetch_reviews($download_id, $page = 1, $per_page = 20)
	{
		global $wpdb;

		// Calculate offset (page 1 = offset 0, page 2 = offset 20, etc.)
		$offset = ($page - 1) * $per_page;

		// EDD Reviews uses 'edd_review' comment type and 'edd_rating' meta key
		// EDD also has 'edd_review_title' which WooCommerce doesn't have!
		$query = "
			SELECT c.*,
				(SELECT meta_value FROM {$wpdb->commentmeta}
				 WHERE comment_id = c.comment_ID AND meta_key = 'edd_rating') as rating,
				(SELECT meta_value FROM {$wpdb->commentmeta}
				 WHERE comment_id = c.comment_ID AND meta_key = 'edd_review_title') as review_title
			FROM {$wpdb->comments} c
			WHERE c.comment_type = 'edd_review'
			AND c.comment_approved = '1'
			AND c.comment_post_ID = %d
			ORDER BY c.comment_date_gmt DESC
			LIMIT %d OFFSET %d
		";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query uses placeholders correctly
		$reviews = $wpdb->get_results($wpdb->prepare($query, $download_id, $per_page, $offset));

		return $reviews ? $reviews : [];
	}

	/**
	 * Fetch reviews from multiple EDD downloads in a single query
	 *
	 * This method fetches reviews across all specified downloads, ordered by date.
	 * More efficient than fetching from each download separately.
	 *
	 * @param array $download_ids Array of EDD download IDs
	 * @param int   $limit        Maximum number of reviews to fetch (default: 20)
	 * @param int   $offset       Number of reviews to skip (default: 0)
	 * @return array Array of review objects
	 */
	public function fetch_reviews_multi($download_ids, $limit = 20, $offset = 0)
	{
		global $wpdb;

		if (empty($download_ids)) {
			return [];
		}

		// Sanitize download IDs
		$download_ids = array_map('absint', $download_ids);
		$download_ids = array_filter($download_ids); // Remove any zeros

		if (empty($download_ids)) {
			return [];
		}

		// Build placeholders for IN clause
		$placeholders = implode(',', array_fill(0, count($download_ids), '%d'));

		$query = "
			SELECT c.*,
				(SELECT meta_value FROM {$wpdb->commentmeta}
				 WHERE comment_id = c.comment_ID AND meta_key = 'edd_rating') as rating,
				(SELECT meta_value FROM {$wpdb->commentmeta}
				 WHERE comment_id = c.comment_ID AND meta_key = 'edd_review_title') as review_title
			FROM {$wpdb->comments} c
			WHERE c.comment_type = 'edd_review'
			AND c.comment_approved = '1'
			AND c.comment_post_ID IN ($placeholders)
			ORDER BY c.comment_date_gmt DESC
			LIMIT %d OFFSET %d
		";

		// Build args: all download IDs + limit + offset
		$args = array_merge($download_ids, [ $limit, $offset ]);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are dynamically generated but safe
		$reviews = $wpdb->get_results($wpdb->prepare($query, ...$args));

		return $reviews ? $reviews : [];
	}

	/**
	 * Normalize reviews from multiple downloads
	 *
	 * Transforms database review objects into the standard Reviews Feed format.
	 * Handles reviews from multiple downloads by looking up each download.
	 *
	 * @param array $reviews Array of review objects from fetch_reviews_multi()
	 * @return array Array of normalized review data
	 */
	public function normalize_reviews_multi($reviews)
	{
		$normalized = [];
		$download_cache = []; // Cache download objects to avoid repeated lookups

		// Batch fetch user metadata to avoid N+1 queries
		$user_ids = array_filter(array_unique(array_map(function ($review) {
			return $review->user_id ? (int) $review->user_id : 0;
		}, $reviews)));

		$user_meta_cache = [];
		if (! empty($user_ids)) {
			// Prime WordPress user meta cache with a single query for all users
			// This prevents N+1 queries when get_user_meta() is called in the loop
			update_meta_cache('user', array_values($user_ids));

			// Build local cache from the now-primed WordPress cache
			foreach ($user_ids as $user_id) {
				if ($user_id > 0) {
					$user_meta_cache[ $user_id ] = [
						'first_name' => get_user_meta($user_id, 'first_name', true),
						'last_name'  => get_user_meta($user_id, 'last_name', true),
					];
				}
			}
		}

		foreach ($reviews as $review) {
			$download_id = $review->comment_post_ID;

			// Get download from cache or fetch it
			if (! isset($download_cache[ $download_id ])) {
				$download_cache[ $download_id ] = get_post($download_id);
			}

			$download = $download_cache[ $download_id ];

			// Skip if download doesn't exist or isn't the right type
			if (! $download || $download->post_type !== 'download') {
				continue;
			}

			$reviewer_id    = $review->user_id ? (int) $review->user_id : 0;
			$reviewer_email = $review->comment_author_email;

			// Use cached user meta or empty strings for guest reviewers
			$first_name = '';
			$last_name  = '';
			if ($reviewer_id > 0 && isset($user_meta_cache[ $reviewer_id ])) {
				$first_name = $user_meta_cache[ $reviewer_id ]['first_name'];
				$last_name  = $user_meta_cache[ $reviewer_id ]['last_name'];
			}

			$normalized[] = [
				'review_id' => (string) $review->comment_ID,
				'text'      => $review->comment_content,
				'title'     => $review->review_title ?? '', // EDD has review titles!
				'rating'    => floatval($review->rating),
				'time'      => strtotime($review->comment_date_gmt),
				'reviewer'  => [
					'id'         => (string) $reviewer_id,
					'name'       => $review->comment_author,
					'first_name' => $first_name,
					'last_name'  => $last_name,
					'avatar'     => $this->get_privacy_safe_avatar($reviewer_email, 150),
				],
				'provider'  => [
					'name' => $this->name,
				],
				'source'    => [
					'id'  => (string) $download_id,
					'url' => get_permalink($download_id) . '#comment-' . $review->comment_ID,
				],
				'media'     => [], // EDD Reviews doesn't support review images
				'business'  => [
					'id' => (string) $download_id,
				],
			];
		}

		return $normalized;
	}

	/**
	 * Get source information for a download
	 *
	 * @param \WP_Post $download EDD download post object
	 * @return array Source information array
	 */
	public function get_source_info($download)
	{
		$download_id = $download->ID;

		// Calculate review statistics
		$stats = $this->get_download_review_stats($download_id);

		// Get download thumbnail
		$image_id = get_post_thumbnail_id($download_id);
		$image_url = $image_id ? wp_get_attachment_url($image_id) : '';

		return [
			'id'             => $download_id,
			'name'           => $download->post_title,
			'url'            => get_permalink($download_id),
			'image'          => $image_url,
			'rating'         => $stats['average_rating'],
			'average_rating' => $stats['average_rating'],
			'review_count'   => $stats['review_count'],
			'provider'       => $this->name
		];
	}

	/**
	 * Get review statistics for a download
	 *
	 * @param int $download_id EDD download ID
	 * @return array Array with 'review_count' and 'average_rating'
	 */
	public function get_download_review_stats($download_id)
	{
		global $wpdb;

		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(c.comment_ID) as review_count,
					AVG(CAST(cm.meta_value AS DECIMAL(2,1))) as average_rating
				FROM {$wpdb->comments} c
				LEFT JOIN {$wpdb->commentmeta} cm
					ON c.comment_ID = cm.comment_id AND cm.meta_key = 'edd_rating'
				WHERE c.comment_type = 'edd_review'
				AND c.comment_approved = '1'
				AND c.comment_post_ID = %d",
				$download_id
			)
		);

		return [
			'review_count'   => (int) ($stats->review_count ?? 0),
			'average_rating' => round(floatval($stats->average_rating ?? 0), 1),
		];
	}

	/**
	 * Get aggregated source information for multi-download sources
	 *
	 * Refreshes download data and recalculates aggregate statistics.
	 *
	 * @param array  $download_ids Array of download IDs
	 * @param string $account_id   Source ID (edd_multi_xxx)
	 * @param array  $info         Existing source info (for fallback name)
	 * @return array Aggregated source info
	 */
	public function get_multi_source_info(array $download_ids, string $account_id, array $info): array
	{
		$total_review_count  = 0;
		$weighted_rating_sum = 0;
		$downloads_info      = [];

		foreach ($download_ids as $download_id) {
			$download = get_post($download_id);
			if (! $download || $download->post_type !== 'download') {
				// Skip deleted downloads silently
				continue;
			}

			$stats = $this->get_download_review_stats($download_id);
			$review_count   = $stats['review_count'];
			$average_rating = $stats['average_rating'];

			// Get download thumbnail
			$image_id = get_post_thumbnail_id($download_id);
			$image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';

			$downloads_info[] = [
				'id'             => $download_id,
				'name'           => $download->post_title,
				'image'          => $image_url,
				'review_count'   => $review_count,
				'average_rating' => $average_rating,
			];

			$total_review_count += $review_count;
			// Use weighted sum: each download's rating contributes proportionally to its review count
			$weighted_rating_sum += $average_rating * $review_count;
		}

		// Calculate weighted average: sum(rating * count) / total_count
		$average_rating = $total_review_count > 0
			? round($weighted_rating_sum / $total_review_count, 1)
			: 0;

		// Use existing source name or fallback
		$source_name = $info['source_name'] ?? $info['name'] ?? __('EDD Downloads', 'reviews-feed');

		return [
			'id'               => $account_id,
			'name'             => $source_name,
			'url'              => '', // No single URL for multi-download source
			'rating'           => $average_rating,
			'average_rating'   => $average_rating, // Alias for consistency
			'review_count'     => $total_review_count,
			'total_rating'     => $total_review_count,
			'downloads'        => $downloads_info,
			'download_count'   => count($downloads_info), // Required for customizer "X Downloads" badge
			'direct_downloads' => $info['direct_downloads'] ?? [], // Preserve original download selection
			'categories'       => $info['categories'] ?? [], // Preserve category filters
			'tags'             => $info['tags'] ?? [], // Preserve tag filters
			'provider'         => $this->name,
		];
	}

	/**
	 * Normalize reviews to standard format for a single download
	 *
	 * @param array    $reviews  Array of review objects
	 * @param \WP_Post $download EDD download post object
	 * @return array Array of normalized review data
	 */
	public function normalize_reviews($reviews, $download)
	{
		$normalized = [];
		$download_id = $download->ID;

		foreach ($reviews as $review) {
			$reviewer_id = $review->user_id ? (int) $review->user_id : 0;
			$reviewer_email = $review->comment_author_email;

			// Get user metadata only for registered users (avoid false for guests)
			$first_name = '';
			$last_name = '';
			if ($reviewer_id > 0) {
				$first_name = get_user_meta($reviewer_id, 'first_name', true) ?: '';
				$last_name = get_user_meta($reviewer_id, 'last_name', true) ?: '';
			}

			$normalized[] = [
				'review_id' => (string) $review->comment_ID,
				'text'      => $review->comment_content,
				'title'     => $review->review_title ?? '', // EDD has review titles!
				'rating'    => floatval($review->rating), // EDD uses 1-5 scale
				'time'      => strtotime($review->comment_date_gmt),
				'reviewer'  => [
					'id'         => (string) $reviewer_id,
					'name'       => $review->comment_author,
					'first_name' => $first_name,
					'last_name'  => $last_name,
					'avatar'     => $this->get_privacy_safe_avatar($reviewer_email, 150)
				],
				'provider'  => [
					'name' => $this->name
				],
				'source'    => [
					'id'  => (string) $download_id,
					'url' => get_permalink($download_id) . '#comment-' . $review->comment_ID
				],
				'media'     => [], // EDD Reviews doesn't support review images
				'business'  => [
					'id' => (string) $download_id,
				],
			];
		}

		return $normalized;
	}

	/**
	 * Cache reviews using SinglePostCache
	 *
	 * @param array $reviews     Array of normalized review data
	 * @param int   $download_id EDD download ID
	 * @return void
	 */
	protected function cache_reviews($reviews, $download_id)
	{
		foreach ($reviews as $review) {
			$cache = new SinglePostCache($review);
			$cache->set_provider_id((string) $download_id);

			// EDD reviews don't have media
			$cache->set_storage_data('images_done', 1);

			if (! $cache->db_record_exists()) {
				$cache->resize_avatar(150);
				$cache->store();
			} else {
				$cache->update_single();
			}
		}
	}

	/**
	 * Get all EDD downloads for source selection
	 *
	 * Returns download data including:
	 * - id: Download ID
	 * - name: Download name
	 * - price: Raw price value
	 * - price_html: Formatted price with currency
	 * - image: Thumbnail image URL
	 * - review_count: Number of reviews
	 * - average_rating: Average star rating
	 *
	 * @param string $search Optional search term to filter downloads by name
	 * @return array Array of download data
	 */
	public function get_sb_edd_downloads($search = '')
	{
		if (! $this->is_edd_active()) {
			return [];
		}

		$args = [
			'post_type'      => 'download',
			'posts_per_page' => 100, // Limit to 100 downloads for performance
			'post_status'    => 'publish',
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

		// Add search parameter if provided
		if (! empty($search)) {
			$args['s']              = $search;
			$args['posts_per_page'] = 50; // Limit search results for performance
		}

		$downloads = get_posts($args);
		$downloads_data = [];

		foreach ($downloads as $download) {
			$stats = $this->get_download_review_stats($download->ID);

			// Get download thumbnail
			$image_id  = get_post_thumbnail_id($download->ID);
			$image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';

			// Get price (EDD stores price differently)
			$price = $this->get_download_price($download->ID);
			$price_html = $this->get_download_price_html($download->ID);

			$downloads_data[] = [
				'id'             => $download->ID,
				'name'           => $download->post_title,
				'slug'           => $download->post_name,
				'price'          => $price,
				'price_html'     => $price_html,
				'image'          => $image_url,
				'review_count'   => $stats['review_count'],
				'average_rating' => $stats['average_rating'],
			];
		}

		return $downloads_data;
	}

	/**
	 * Get download price
	 *
	 * @param int $download_id Download ID
	 * @return float|string Price value
	 */
	protected function get_download_price($download_id)
	{
		// EDD stores price in edd_price meta
		$price = get_post_meta($download_id, 'edd_price', true);

		// Handle variable pricing
		if (empty($price)) {
			$variable_prices = get_post_meta($download_id, 'edd_variable_prices', true);
			if (is_array($variable_prices) && ! empty($variable_prices)) {
				// Return the first (usually lowest) price
				$first_price = reset($variable_prices);
				$price = $first_price['amount'] ?? 0;
			}
		}

		return floatval($price);
	}

	/**
	 * Get download price HTML
	 *
	 * @param int $download_id Download ID
	 * @return string Formatted price HTML
	 */
	protected function get_download_price_html($download_id)
	{
		if (function_exists('edd_price')) {
			// Use EDD's built-in function if available
			ob_start();
			edd_price($download_id);
			return ob_get_clean();
		}

		// Fallback: format manually
		$price = $this->get_download_price($download_id);

		if ($price <= 0) {
			return __('Free', 'reviews-feed');
		}

		// Use EDD currency settings if available
		$currency = function_exists('edd_get_currency') ? edd_get_currency() : 'USD';
		$symbol   = function_exists('edd_currency_symbol') ? edd_currency_symbol($currency) : '$';

		return $symbol . number_format($price, 2);
	}

	/**
	 * Get EDD download categories
	 *
	 * @return array Array of category data
	 */
	public function get_download_categories()
	{
		$categories = get_terms([
			'taxonomy'   => 'download_category',
			'hide_empty' => true,
			'orderby'    => 'name',
			'order'      => 'ASC',
		]);

		if (is_wp_error($categories) || empty($categories)) {
			return [];
		}

		$result = [];

		foreach ($categories as $category) {
			$download_count = absint($category->count);
			$review_count   = $this->get_category_review_count($category->term_id);

			$result[] = [
				'id'             => $category->term_id,
				'name'           => $category->name,
				'slug'           => $category->slug,
				'download_count' => $download_count,
				'review_count'   => $review_count,
			];
		}

		return $result;
	}

	/**
	 * Get total review count for downloads in a category
	 *
	 * @param int $category_id Category term ID
	 * @return int Total review count
	 */
	public function get_category_review_count($category_id)
	{
		global $wpdb;

		// Get all download IDs in this category
		$download_ids = get_posts([
			'post_type'      => 'download',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'tax_query'      => [
				[
					'taxonomy' => 'download_category',
					'field'    => 'term_id',
					'terms'    => $category_id,
				],
			],
		]);

		if (empty($download_ids)) {
			return 0;
		}

		// Count approved reviews for these downloads
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$placeholders = implode(',', array_fill(0, count($download_ids), '%d'));
		$query = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->comments}
			WHERE comment_type = 'edd_review'
			AND comment_approved = '1'
			AND comment_post_ID IN ($placeholders)",
			...$download_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is already prepared above
		return (int) $wpdb->get_var($query);
	}

	/**
	 * Get EDD download tags
	 *
	 * @return array Array of tag data
	 */
	public function get_download_tags()
	{
		$tags = get_terms([
			'taxonomy'   => 'download_tag',
			'hide_empty' => true,
			'orderby'    => 'name',
			'order'      => 'ASC',
		]);

		if (is_wp_error($tags) || empty($tags)) {
			return [];
		}

		$result = [];

		foreach ($tags as $tag) {
			$download_count = absint($tag->count);
			$review_count   = $this->get_tag_review_count($tag->term_id);

			$result[] = [
				'id'             => $tag->term_id,
				'name'           => $tag->name,
				'slug'           => $tag->slug,
				'download_count' => $download_count,
				'review_count'   => $review_count,
			];
		}

		return $result;
	}

	/**
	 * Get total review count for downloads with a tag
	 *
	 * @param int $tag_id Tag term ID
	 * @return int Total review count
	 */
	public function get_tag_review_count($tag_id)
	{
		global $wpdb;

		// Get all download IDs with this tag
		$download_ids = get_posts([
			'post_type'      => 'download',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'tax_query'      => [
				[
					'taxonomy' => 'download_tag',
					'field'    => 'term_id',
					'terms'    => $tag_id,
				],
			],
		]);

		if (empty($download_ids)) {
			return 0;
		}

		// Count approved reviews for these downloads
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$placeholders = implode(',', array_fill(0, count($download_ids), '%d'));
		$query = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->comments}
			WHERE comment_type = 'edd_review'
			AND comment_approved = '1'
			AND comment_post_ID IN ($placeholders)",
			...$download_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is already prepared above
		return (int) $wpdb->get_var($query);
	}

	/**
	 * Get all download IDs in specified categories
	 *
	 * @param array $category_ids Array of category term IDs
	 * @return array Array of download IDs
	 */
	public function get_downloads_by_categories($category_ids)
	{
		if (empty($category_ids)) {
			return [];
		}

		$category_ids = array_map('absint', $category_ids);
		$category_ids = array_filter($category_ids);

		if (empty($category_ids)) {
			return [];
		}

		$download_ids = get_posts([
			'post_type'      => 'download',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'tax_query'      => [
				[
					'taxonomy' => 'download_category',
					'field'    => 'term_id',
					'terms'    => $category_ids,
				],
			],
		]);

		return $download_ids;
	}

	/**
	 * Get all download IDs with specified tags
	 *
	 * @param array $tag_ids Array of tag term IDs
	 * @return array Array of download IDs
	 */
	public function get_downloads_by_tags($tag_ids)
	{
		if (empty($tag_ids)) {
			return [];
		}

		$tag_ids = array_map('absint', $tag_ids);
		$tag_ids = array_filter($tag_ids);

		if (empty($tag_ids)) {
			return [];
		}

		$download_ids = get_posts([
			'post_type'      => 'download',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'tax_query'      => [
				[
					'taxonomy' => 'download_tag',
					'field'    => 'term_id',
					'terms'    => $tag_ids,
				],
			],
		]);

		return $download_ids;
	}

	/**
	 * Extract download ID from EDD URL
	 *
	 * Handles various EDD URL formats:
	 * - Pretty permalinks: /downloads/my-download/
	 * - Query parameter: ?download=123 or ?p=123
	 * - Admin edit URL: /wp-admin/post.php?post=123&action=edit
	 *
	 * @param string $url URL to parse
	 * @return int|null Download ID or null if not found
	 */
	public static function extract_download_id($url)
	{
		// Remove whitespace
		$url = trim($url);

		// Parse URL
		$url_parts = wp_parse_url($url);

		if (! $url_parts) {
			return null;
		}

		// Method 1: Check for download ID in query parameter (?p=123 or ?download=123)
		if (isset($url_parts['query'])) {
			parse_str($url_parts['query'], $query);

			if (isset($query['p'])) {
				$download_id = absint($query['p']);
				$download = get_post($download_id);
				return ($download && $download->post_type === 'download') ? $download_id : null;
			}

			if (isset($query['download'])) {
				$download_id = absint($query['download']);
				$download = get_post($download_id);
				return ($download && $download->post_type === 'download') ? $download_id : null;
			}

			// Admin edit URL: ?post=123&action=edit
			if (isset($query['post'])) {
				$download_id = absint($query['post']);
				$download = get_post($download_id);
				return ($download && $download->post_type === 'download') ? $download_id : null;
			}
		}

		// Method 2: Extract from path (pretty permalinks)
		if (isset($url_parts['path'])) {
			$path = trim($url_parts['path'], '/');
			$segments = explode('/', $path);

			// Get the last segment (download slug)
			$slug = end($segments);

			// Remove any file extensions
			$slug = preg_replace('/\.(html|htm|php)$/', '', $slug);

			// Try to get download by slug
			$post = get_page_by_path($slug, OBJECT, 'download');

			if ($post && $post->post_type === 'download') {
				return $post->ID;
			}

			// Try previous segment if last segment didn't work
			if (count($segments) > 1) {
				$prev_slug = $segments[ count($segments) - 2 ];
				$post = get_page_by_path($prev_slug, OBJECT, 'download');

				if ($post && $post->post_type === 'download') {
					return $post->ID;
				}
			}
		}

		return null;
	}
}
