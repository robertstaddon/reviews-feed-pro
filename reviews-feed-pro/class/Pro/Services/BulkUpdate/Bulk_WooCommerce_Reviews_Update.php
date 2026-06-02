<?php

/**
 * Class Bulk WooCommerce Reviews Update
 *
 * Handles paginated fetching of WooCommerce reviews in background.
 *
 * For multi-product sources, uses offset-based pagination across all products
 * in a single query, which is more efficient than per-product pagination.
 *
 * @since 2.2.0
 * @since 2.3.0 Refactored to use offset-based pagination for multi-product sources
 */

namespace SmashBalloon\Reviews\Pro\Services\BulkUpdate;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Pro\Integrations\Providers\WooCommerce;
use Smashballoon\Stubs\Services\ServiceProvider;

class Bulk_WooCommerce_Reviews_Update extends ServiceProvider
{
	/**
	 * @var string
	 */
	public $opt_name = 'sbr_bulk_woocommerce';

	/**
	 * @var string Single product ID or multi-product source ID
	 */
	public $product_id;

	/**
	 * @var string Multi-product source ID (wc_multi_xxx)
	 */
	public $source_id;

	/**
	 * @var array Product IDs for multi-product source
	 */
	public $product_ids = [];

	/**
	 * @var string Source type: 'single' or 'multi_product'
	 */
	public $source_type = 'single';

	/**
	 * @var string
	 */
	public $provider = 'woocommerce';

	/**
	 * @var array
	 */
	public $account_info;

	/**
	 * Reviews per batch
	 */
	const PER_PAGE = 20;

	/**
	 * Maximum reviews to fetch total (prevents runaway fetching)
	 */
	const MAX_REVIEWS = 500;

	/**
	 * Register the cron job
	 *
	 * @since 2.2.0
	 */
	public function register()
	{
		add_action('sbr_woocommerce_bulk_cron', [ $this, 'init_bulk_task' ]);
	}

	/**
	 * Schedule the bulk update task
	 *
	 * @param array $item
	 * @param int|null $time
	 *
	 * @since 2.2.0
	 */
	public function schedule_task($item, $time = null)
	{
		$schedule_time = $time === null ? time() + 60 : $time; // Start in 1 minute
		wp_schedule_single_event($schedule_time, "sbr_woocommerce_bulk_cron", [$item]);
	}

	/**
	 * Initialize the bulk task
	 *
	 * Supports both single-product and multi-product sources:
	 * - Single: $item = ['product_id' => '123']
	 * - Multi:  $item = ['source_id' => 'wc_multi_xxx', 'product_ids' => [1,2,3], 'type' => 'multi_product']
	 *
	 * @param array $item
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Added multi-product support
	 */
	public function init_bulk_task($item)
	{
		// Check if this is a multi-product source
		if (!empty($item['type']) && $item['type'] === 'multi_product') {
			$this->source_type = 'multi_product';
			$this->source_id = sanitize_text_field($item['source_id']);
			$this->product_ids = array_map('absint', $item['product_ids']);
			$this->product_id = $this->source_id; // Use source_id as the identifier
		} else {
			// Single product source (backwards compatible)
			$this->source_type = 'single';
			$this->product_id = sanitize_text_field($item['product_id']);
			$this->source_id = $this->product_id;
			$this->product_ids = [$this->product_id];
		}

		if (!$this->should_make_call()) {
			return false;
		}

		$this->start_bulk_task();
	}

	/**
	 * Start the bulk update task
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Added multi-product support
	 */
	public function start_bulk_task()
	{
		// Check if WooCommerce is active
		if (!class_exists('WooCommerce')) {
			return false;
		}

		$db = new DB();
		$sources = $db->source_query([
			'id' => $this->source_id
		]);

		if (empty($sources[0])) {
			return false;
		}

		$this->get_bulk_reviews();
	}

	/**
	 * Fetch and cache the next batch of reviews
	 *
	 * For multi-product sources, uses offset-based pagination to fetch reviews
	 * across all products in a single query. This is more efficient than the
	 * previous per-product pagination approach.
	 *
	 * For single-product sources, maintains backwards compatibility with
	 * page-based pagination.
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Refactored to use offset-based pagination for multi-product
	 */
	public function get_bulk_reviews()
	{
		if (! $this->should_make_call()) {
			return false;
		}

		$woocommerce = new WooCommerce();

		// Handle multi-product sources with offset-based pagination
		if ($this->source_type === 'multi_product') {
			return $this->get_bulk_reviews_multi($woocommerce);
		}

		// Handle single-product sources with page-based pagination (backwards compatible)
		return $this->get_bulk_reviews_single($woocommerce);
	}

	/**
	 * Fetch reviews for multi-product source using offset-based pagination
	 *
	 * @param WooCommerce $woocommerce WooCommerce provider instance
	 * @return bool
	 *
	 * @since 2.3.0
	 */
	private function get_bulk_reviews_multi($woocommerce)
	{
		$offset = isset($this->account_info['offset']) ? (int) $this->account_info['offset'] : 20;

		// Safety check: don't fetch beyond MAX_REVIEWS
		if ($offset >= self::MAX_REVIEWS) {
			$this->mark_as_done();
			return false;
		}

		// Fetch next batch of reviews across all products
		$reviews = $woocommerce->fetch_reviews_multi($this->product_ids, self::PER_PAGE, $offset);

		// If no reviews returned, we're done
		if (empty($reviews)) {
			$this->mark_as_done();
			return true;
		}

		// Normalize and cache reviews
		$normalized_reviews = $woocommerce->normalize_reviews_multi($reviews);
		if (!empty($normalized_reviews)) {
			$this->cache_bulk_reviews($normalized_reviews);
		}

		// Calculate next offset
		$next_offset     = $offset + self::PER_PAGE;
		$fetched_less    = count($reviews) < self::PER_PAGE;
		$reached_max     = $next_offset >= self::MAX_REVIEWS;

		if ($fetched_less || $reached_max) {
			// No more reviews or reached max limit
			$this->update_account([
				'offset'  => $next_offset,
				'is_done' => true,
			]);
		} else {
			// More reviews to fetch
			$this->update_account([
				'offset'  => $next_offset,
				'is_done' => false,
			]);
			$this->reschedule_task();
		}

		// Clear plugin cache
		SBR_Feed_Saver_Manager::clear_plugin_cache();

		return true;
	}

	/**
	 * Fetch reviews for single-product source using page-based pagination
	 *
	 * Maintains backwards compatibility with existing single-product sources.
	 *
	 * @param WooCommerce $woocommerce WooCommerce provider instance
	 * @return bool
	 *
	 * @since 2.3.0
	 */
	private function get_bulk_reviews_single($woocommerce)
	{
		$page = isset($this->account_info['page']) ? (int) $this->account_info['page'] : 2;

		// Get product
		$product = wc_get_product($this->product_id);
		if (! $product) {
			$this->mark_as_done();
			return false;
		}

		// Fetch reviews for current page
		$reviews = $woocommerce->fetch_reviews((int) $this->product_id, $page, self::PER_PAGE);

		if (empty($reviews)) {
			$this->mark_as_done();
			return true;
		}

		// Normalize and cache reviews
		$normalized_reviews = $woocommerce->normalize_reviews($reviews, $product);
		$this->cache_bulk_reviews($normalized_reviews);

		// Calculate next page
		$next_page    = $page + 1;
		$fetched_less = count($reviews) < self::PER_PAGE;
		$max_pages    = (int) ceil(self::MAX_REVIEWS / self::PER_PAGE);

		if ($fetched_less || $next_page > $max_pages) {
			$this->update_account([
				'page'    => $next_page,
				'is_done' => true,
			]);
		} else {
			$this->update_account([
				'page'    => $next_page,
				'is_done' => false,
			]);
			$this->reschedule_task();
		}

		// Clear plugin cache
		SBR_Feed_Saver_Manager::clear_plugin_cache();

		return true;
	}

	/**
	 * Cache reviews from bulk update
	 *
	 * @param array $normalized_reviews Array of normalized review data
	 *
	 * @since 2.3.0
	 */
	private function cache_bulk_reviews($normalized_reviews)
	{
		foreach ($normalized_reviews as $review) {
			$cache = new \SmashBalloon\Reviews\Common\SinglePostCache($review);
			$cache->set_provider_id($this->source_id);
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
	 * Reschedule the task for next page
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Added multi-product support
	 */
	public function reschedule_task()
	{
		$task_data = $this->source_type === 'multi_product'
			? [
				'source_id' => $this->source_id,
				'product_ids' => $this->product_ids,
				'type' => 'multi_product'
			]
			: [
				'product_id' => $this->product_id
			];

		$this->schedule_task($task_data, time() + 5); // 5 seconds between pages
	}

	/**
	 * Check if we should make the call
	 *
	 * Initializes account state for new sources and checks if bulk update is needed.
	 * Uses different state structures for single vs multi-product sources:
	 * - Single: tracks 'page' (page-based pagination)
	 * - Multi:  tracks 'offset' (offset-based pagination across all products)
	 *
	 * @return bool
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Updated for offset-based pagination on multi-product sources
	 */
	public function should_make_call()
	{
		$accounts_list = get_option($this->opt_name, []);

		// Use source_id as the key (which equals product_id for single-product)
		$key = $this->source_id;

		if (empty($accounts_list[ $key ])) {
			// Initialize state based on source type
			if ($this->source_type === 'multi_product') {
				// Multi-product: use offset-based pagination
				$this->account_info = [
					'source_id'   => $this->source_id,
					'source_type' => $this->source_type,
					'product_ids' => $this->product_ids,
					'provider'    => $this->provider,
					'offset'      => 20, // Start after initial 20 reviews
					'is_done'     => false,
				];
			} else {
				// Single product: use page-based pagination
				$this->account_info = [
					'source_id'   => $this->source_id,
					'source_type' => $this->source_type,
					'product_ids' => $this->product_ids,
					'provider'    => $this->provider,
					'page'        => 2, // Start from page 2 (page 1 fetched during source creation)
					'is_done'     => false,
				];
			}
			$accounts_list[ $key ] = $this->account_info;
			update_option($this->opt_name, $accounts_list);
		}

		$this->account_info = $accounts_list[ $key ];

		// Restore product_ids from account_info if available (for rescheduled tasks)
		if (! empty($this->account_info['product_ids']) && empty($this->product_ids)) {
			$this->product_ids = $this->account_info['product_ids'];
		}
		if (! empty($this->account_info['source_type'])) {
			$this->source_type = $this->account_info['source_type'];
		}

		if ($this->account_info['is_done'] === true) {
			return false;
		}

		return true;
	}

	/**
	 * Update account information
	 *
	 * @param array $new_values
	 *
	 * @since 2.2.0
	 * @since 2.3.0 Use source_id as key for multi-product support
	 */
	public function update_account($new_values)
	{
		$accounts_list = get_option($this->opt_name, []);
		$key = $this->source_id;
		$updated_values = array_merge(
			$accounts_list[$key] ?? [],
			$new_values
		);
		$accounts_list[$key] = $updated_values;
		update_option($this->opt_name, $accounts_list);
	}

	/**
	 * Mark product as done
	 *
	 * @since 2.2.0
	 */
	private function mark_as_done()
	{
		$this->update_account(['is_done' => true]);
	}

	/**
	 * Check if product needs bulk update
	 *
	 * @param string $product_id
	 * @return bool
	 *
	 * @since 2.2.0
	 */
	public function check_product_option($product_id)
	{
		$accounts_list = get_option($this->opt_name, []);
		if (!empty($accounts_list[$product_id]) && $accounts_list[$product_id]['is_done'] === true) {
			return false;
		}
		return true;
	}

	/**
	 * Reset bulk update state for a specific source
	 *
	 * Useful when user wants to re-fetch all reviews for a source.
	 *
	 * @param string $source_id Source ID (product ID or wc_multi_xxx)
	 *
	 * @since 2.3.0
	 */
	public static function reset_source(string $source_id): void
	{
		$accounts_list = get_option('sbr_bulk_woocommerce', []);

		if (isset($accounts_list[ $source_id ])) {
			unset($accounts_list[ $source_id ]);
			update_option('sbr_bulk_woocommerce', $accounts_list);
		}
	}

	/**
	 * Reset bulk update state for ALL WooCommerce sources
	 *
	 * Called when "Clear All Caches" is triggered to allow re-fetching
	 * of new reviews that may have been added since the last update.
	 *
	 * Instead of deleting the option, this resets each source's offset/page to 0/1
	 * so that ALL reviews (including new ones) are re-fetched from the beginning.
	 *
	 * @param bool $schedule_updates Whether to immediately schedule bulk updates
	 *
	 * @since 2.3.0
	 */
	public static function reset_all_sources(bool $schedule_updates = true): void
	{
		$accounts_list = get_option('sbr_bulk_woocommerce', []);

		if (! empty($accounts_list)) {
			// Reset each source to start from the beginning
			foreach ($accounts_list as $key => $account_info) {
				$source_type = $account_info['source_type'] ?? 'single';

				if ($source_type === 'multi_product') {
					// Multi-product: reset offset to 0 to re-fetch all reviews
					$accounts_list[ $key ]['offset']  = 0;
					$accounts_list[ $key ]['is_done'] = false;
				} else {
					// Single product: reset page to 1 to re-fetch all reviews
					$accounts_list[ $key ]['page']    = 1;
					$accounts_list[ $key ]['is_done'] = false;
				}
			}
			update_option('sbr_bulk_woocommerce', $accounts_list);
		}

		// Optionally schedule bulk updates for all sources
		if ($schedule_updates) {
			self::schedule_needed_products();
		}
	}

	/**
	 * Get WooCommerce products that need bulk update
	 *
	 * Handles both single-product and multi-product sources:
	 * - Single: account_id is the WooCommerce product ID
	 * - Multi: account_id is 'wc_multi_xxx', product_ids in source info
	 *
	 * @return array
	 *
	 * @since 2.2.0
	 */
	public static function get_products_need_update()
	{
		if (!class_exists('WooCommerce')) {
			return [];
		}

		$accounts_list = get_option('sbr_bulk_woocommerce', []);
		$needed_products = [];

		// Get all WooCommerce sources
		$sources = SBR_Sources::sources_by_providers(['woocommerce']);

		foreach ($sources as $source) {
			$account_id = $source['account_id'];

			// Check if already completed
			if (!empty($accounts_list[$account_id]) && $accounts_list[$account_id]['is_done']) {
				continue;
			}

			// Check if this is a multi-product source
			$is_multi = strpos($account_id, 'wc_multi_') === 0;

			if ($is_multi) {
				// Multi-product source: extract product_ids from info
				$info = !empty($source['info']) ? json_decode($source['info'], true) : [];
				$product_ids = [];

				// Extract product IDs from the products array in info
				if (!empty($info['products']) && is_array($info['products'])) {
					foreach ($info['products'] as $product) {
						if (!empty($product['id'])) {
							$product_ids[] = absint($product['id']);
						}
					}
				}

				if (!empty($product_ids)) {
					$needed_products[] = [
						'source_id'   => $account_id,
						'product_ids' => $product_ids,
						'type'        => 'multi_product',
					];
				}
			} else {
				// Single-product source
				$needed_products[] = [
					'product_id' => $account_id
				];
			}
		}

		return $needed_products;
	}

	/**
	 * Schedule bulk updates for all WooCommerce products that need it
	 *
	 * @return void
	 *
	 * @since 2.2.0
	 */
	public static function schedule_needed_products()
	{
		$bulk_products = self::get_products_need_update();
		$bulk_update = new Bulk_WooCommerce_Reviews_Update();

		foreach ($bulk_products as $key => $product) {
			$wait_time = $key * 10; // 10 seconds between each product
			$time = time() + $wait_time;
			$bulk_update->schedule_task($product, $time);
		}
	}

	/**
	 * Refresh source info for all WooCommerce sources
	 *
	 * Updates the review_count, total_rating, and average_rating fields
	 * in the source info based on current WooCommerce product data.
	 *
	 * Called when "Clear All Caches" is triggered to ensure source info
	 * reflects the current state of WooCommerce reviews.
	 *
	 * @since 2.3.0
	 */
	// phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- Complex but necessary for source info refresh
	public static function refresh_all_source_info(): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		$db      = new DB();
		$sources = SBR_Sources::sources_by_providers([ 'woocommerce' ]);

		foreach ($sources as $source) {
			$account_id = $source['account_id'];
			$info       = ! empty($source['info']) ? json_decode($source['info'], true) : [];

			if (empty($info)) {
				continue;
			}

			// Get product IDs from source info
			$product_ids = $info['product_ids'] ?? [];
			if (empty($product_ids) && ! empty($info['products'])) {
				foreach ($info['products'] as $product) {
					if (! empty($product['id'])) {
						$product_ids[] = absint($product['id']);
					}
				}
			}

			if (empty($product_ids)) {
				continue;
			}

			// Recalculate totals from WooCommerce
			$total_reviews  = 0;
			$total_rating   = 0;
			$updated_products = [];

			foreach ($product_ids as $product_id) {
				$product = wc_get_product($product_id);
				if (! $product) {
					continue;
				}

				$review_count   = $product->get_review_count();
				$average_rating = $product->get_average_rating();

				$total_reviews += $review_count;
				$total_rating  += $review_count * floatval($average_rating);

				// Update product info in the products array
				foreach ($info['products'] as $key => $prod_info) {
					if (absint($prod_info['id']) === absint($product_id)) {
						$info['products'][ $key ]['review_count']   = $review_count;
						$info['products'][ $key ]['average_rating'] = floatval($average_rating);
					}
				}

				// Also update direct_products if present
				if (! empty($info['direct_products'])) {
					foreach ($info['direct_products'] as $key => $prod_info) {
						if (absint($prod_info['id']) === absint($product_id)) {
							$info['direct_products'][ $key ]['review_count']   = $review_count;
							$info['direct_products'][ $key ]['average_rating'] = floatval($average_rating);
						}
					}
				}
			}

			// Calculate overall average rating
			$average_rating = $total_reviews > 0 ? round($total_rating / $total_reviews, 2) : 0;

			// Update totals in info
			$info['total_rating']   = $total_reviews;
			$info['review_count']   = $total_reviews;
			$info['average_rating'] = $average_rating;

			// Update source in database
			$db->source_update(
				[ 'info' => wp_json_encode($info) ],
				[ 'id' => $account_id, 'provider' => 'woocommerce' ]
			);
		}
	}

	/**
	 * Delete all WooCommerce reviews from SBR table
	 *
	 * Removes all reviews for WooCommerce sources to allow fresh re-fetch.
	 *
	 * @since 2.3.0
	 */
	public static function delete_all_reviews(): void
	{
		global $wpdb;

		$wpdb->query(
			"DELETE FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider = 'woocommerce'"
		);
	}

	/**
	 * Remove deleted WooCommerce reviews from SBR table
	 *
	 * Cleans up reviews that have been trashed or deleted in WooCommerce
	 * but still exist in the sbr_reviews_posts table.
	 *
	 * @since 2.3.0
	 */
	public static function cleanup_deleted_reviews(): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		global $wpdb;

		$sources = SBR_Sources::sources_by_providers([ 'woocommerce' ]);

		foreach ($sources as $source) {
			$account_id  = $source['account_id'];
			$info        = ! empty($source['info']) ? json_decode($source['info'], true) : [];
			$product_ids = $info['product_ids'] ?? [];

			if (empty($product_ids)) {
				continue;
			}

			// Get all valid (approved) comment IDs for these products
			$product_ids_string = implode(',', array_map('absint', $product_ids));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs are sanitized via absint
			$valid_comment_ids  = $wpdb->get_col(
				"SELECT comment_ID FROM {$wpdb->comments}
				 WHERE comment_post_ID IN ($product_ids_string)
				 AND comment_type = 'review'
				 AND comment_approved = '1'"
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// Get all review IDs in SBR for this source
			$sbr_review_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider_id = %s",
					$account_id
				)
			);

			// Find reviews to delete (in SBR but not in WooCommerce)
			$to_delete = array_diff($sbr_review_ids, $valid_comment_ids);

			if (! empty($to_delete)) {
				$to_delete_string = implode(',', array_map('absint', $to_delete));
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs are sanitized via absint
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->prefix}sbr_reviews_posts
						 WHERE provider_id = %s AND post_id IN ($to_delete_string)",
						$account_id
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}

	/**
	 * Sync new WooCommerce reviews that don't exist in SBR table
	 *
	 * Immediately adds any new reviews that were added in WooCommerce
	 * but don't yet exist in the sbr_reviews_posts table.
	 *
	 * This provides instant sync for the common case (a few new reviews)
	 * while the background cron handles bulk pagination for large datasets.
	 *
	 * @since 2.3.0
	 */
	// phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- Complex but necessary for syncing new reviews
	public static function sync_new_reviews(): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		global $wpdb;

		$sources     = SBR_Sources::sources_by_providers([ 'woocommerce' ]);
		$woocommerce = new WooCommerce();

		foreach ($sources as $source) {
			$account_id  = $source['account_id'];
			$info        = ! empty($source['info']) ? json_decode($source['info'], true) : [];
			$product_ids = $info['product_ids'] ?? [];

			if (empty($product_ids)) {
				continue;
			}

			// Get all approved comment IDs for these products
			$placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wc_comment_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments}
					 WHERE comment_post_ID IN ($placeholders)
					 AND comment_type = 'review'
					 AND comment_approved = '1'",
					...$product_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if (empty($wc_comment_ids)) {
				continue;
			}

			// Get existing review IDs in SBR for this source
			$sbr_review_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider_id = %s",
					$account_id
				)
			);

			// Find new reviews (in WooCommerce but not in SBR)
			$new_comment_ids = array_diff($wc_comment_ids, $sbr_review_ids);

			if (empty($new_comment_ids)) {
				continue;
			}

			// Fetch and cache new reviews
			$comment_placeholders = implode(',', array_fill(0, count($new_comment_ids), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			// Note: Using default OBJECT return type as normalize_reviews_multi expects objects
			$new_comments = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.*, m.meta_value as rating
					 FROM {$wpdb->comments} c
					 LEFT JOIN {$wpdb->commentmeta} m ON c.comment_ID = m.comment_id AND m.meta_key = 'rating'
					 WHERE c.comment_ID IN ($comment_placeholders)",
					...array_values($new_comment_ids)
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if (empty($new_comments)) {
				continue;
			}

			// Normalize and cache each new review
			$normalized_reviews = $woocommerce->normalize_reviews_multi($new_comments);

			foreach ($normalized_reviews as $review) {
				$cache = new \SmashBalloon\Reviews\Common\SinglePostCache($review);
				$cache->set_provider_id($account_id);
				$cache->set_storage_data('images_done', 1);

				if (! $cache->db_record_exists()) {
					$cache->resize_avatar(150);
					$cache->store();
				}
			}
		}
	}

	/**
	 * Refresh existing WooCommerce reviews with current content
	 *
	 * Updates json_data and post_content for existing reviews
	 * in case the review text was edited in WooCommerce.
	 *
	 * @since 2.3.0
	 */
	// phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- Complex but necessary for refreshing reviews
	public static function refresh_existing_reviews(): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		global $wpdb;

		$sources = SBR_Sources::sources_by_providers([ 'woocommerce' ]);

		foreach ($sources as $source) {
			$account_id  = $source['account_id'];
			$info        = ! empty($source['info']) ? json_decode($source['info'], true) : [];
			$product_ids = $info['product_ids'] ?? [];

			if (empty($product_ids)) {
				continue;
			}

			// Get existing SBR reviews for this source
			$sbr_reviews = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, post_id, json_data FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider_id = %s",
					$account_id
				),
				ARRAY_A
			);

			if (empty($sbr_reviews)) {
				continue;
			}

			// Get current WooCommerce comment data
			$comment_ids        = array_column($sbr_reviews, 'post_id');
			$comment_ids_string = implode(',', array_map('absint', $comment_ids));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs are sanitized via absint
			$wc_comments        = $wpdb->get_results(
				"SELECT c.comment_ID, c.comment_content, c.comment_date, c.comment_author,
				        m.meta_value as rating
				 FROM {$wpdb->comments} c
				 LEFT JOIN {$wpdb->commentmeta} m ON c.comment_ID = m.comment_id AND m.meta_key = 'rating'
				 WHERE c.comment_ID IN ($comment_ids_string)",
				OBJECT_K
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// Update each review with current content
			foreach ($sbr_reviews as $sbr_review) {
				$comment_id = $sbr_review['post_id'];
				if (! isset($wc_comments[ $comment_id ])) {
					continue;
				}

				$wc_comment  = $wc_comments[ $comment_id ];
				$json_data   = json_decode($sbr_review['json_data'], true);
				$new_text    = wp_strip_all_tags($wc_comment->comment_content);
				$new_rating  = (int) $wc_comment->rating;

				// Check if content changed
				$old_text   = $json_data['text'] ?? '';
				$old_rating = $json_data['rating'] ?? 0;

				if ($new_text === $old_text && $new_rating === $old_rating) {
					continue; // No changes
				}

				// Update json_data
				$json_data['text']   = $new_text;
				$json_data['rating'] = $new_rating;

				$wpdb->update(
					$wpdb->prefix . 'sbr_reviews_posts',
					[
						'json_data'    => wp_json_encode($json_data),
						'post_content' => $new_text,
						'rating'       => $new_rating,
					],
					[ 'id' => $sbr_review['id'] ],
					[ '%s', '%s', '%d' ],
					[ '%d' ]
				);
			}
		}
	}
}
