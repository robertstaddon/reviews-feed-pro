<?php

/**
 * WooCommerce Review Cache Handler
 *
 * Event-driven cache clearing for WooCommerce reviews.
 * Listens to WordPress comment hooks and clears only affected feed caches.
 *
 * @see documentation/WOOCOMMERCE_EVENT_DRIVEN_CACHE_ARCHITECTURE.md
 *
 * @package SmashBalloon\Reviews
 * @since 2.3.0
 */

namespace SmashBalloon\Reviews\Pro\Services;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Clear_Cache;
use SmashBalloon\Reviews\Common\SinglePostCache;
use Smashballoon\Stubs\Services\ServiceProvider;
use WP_Comment;

class WooCommerce_Review_Cache_Handler extends ServiceProvider
{
	/**
	 * Provider name constant
	 */
	const PROVIDER = 'woocommerce';

	/**
	 * Pending product IDs for debounced cache clearing
	 *
	 * @var array
	 */
	private $pending_product_ids = [];

	/**
	 * Pending reviews to sync (for debouncing)
	 *
	 * @var array
	 */
	private $pending_reviews_to_sync = [];

	/**
	 * Pending reviews to remove (for debouncing)
	 *
	 * @var array
	 */
	private $pending_reviews_to_remove = [];

	/**
	 * Register WordPress hooks for review lifecycle events
	 *
	 * Hooks are deferred until after WooCommerce loads to ensure proper timing.
	 *
	 * @since 2.3.0
	 */
	public function register(): void
	{
		// Defer hook registration until WooCommerce is fully loaded
		// This ensures WooCommerce functions are available when our hooks fire
		add_action('woocommerce_init', [ $this, 'register_review_hooks' ]);

		// Fallback: if WooCommerce is already loaded, register immediately
		if (did_action('woocommerce_init')) {
			$this->register_review_hooks();
		}
	}

	/**
	 * Register the actual review lifecycle hooks
	 *
	 * @since 2.3.0
	 */
	public function register_review_hooks(): void
	{
		// Prevent double registration
		static $registered = false;
		if ($registered) {
			return;
		}
		$registered = true;

		// New review added
		add_action('wp_insert_comment', [ $this, 'handle_review_insert' ], 10, 2);

		// Review edited
		add_action('edit_comment', [ $this, 'handle_review_edit' ], 10, 2);

		// Review status changed (approve/unapprove/spam/trash)
		add_action('transition_comment_status', [ $this, 'handle_status_transition' ], 10, 3);

		// Review permanently deleted
		add_action('deleted_comment', [ $this, 'handle_review_delete' ], 10, 2);
	}

	/**
	 * Handle new review insertion
	 *
	 * @param int        $comment_id Comment ID
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.3.0
	 */
	public function handle_review_insert($comment_id, $comment): void
	{
		// Ensure we have a WP_Comment object
		if (! $comment instanceof WP_Comment) {
			$comment = get_comment($comment_id);
		}

		if (! $comment || ! $this->is_woocommerce_review($comment)) {
			return;
		}

		// Only process approved reviews
		if ($comment->comment_approved !== '1') {
			return;
		}

		$product_id = (int) $comment->comment_post_ID;

		// Queue review for sync and cache clear
		$this->queue_review_sync($comment);
		$this->queue_cache_clear($product_id);
	}

	/**
	 * Handle review edit
	 *
	 * @param int   $comment_id Comment ID
	 * @param array $data       Comment data array
	 *
	 * @since 2.3.0
	 */
	public function handle_review_edit($comment_id, $data): void
	{
		$comment = get_comment($comment_id);

		if (! $comment || ! $this->is_woocommerce_review($comment)) {
			return;
		}

		// Only process if review is approved
		if ($comment->comment_approved !== '1') {
			return;
		}

		$product_id = (int) $comment->comment_post_ID;

		// Queue review for sync and cache clear
		$this->queue_review_sync($comment);
		$this->queue_cache_clear($product_id);
	}

	/**
	 * Handle status transition (approve/unapprove/trash/spam)
	 *
	 * @param string     $new_status New comment status
	 * @param string     $old_status Old comment status
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.3.0
	 */
	public function handle_status_transition($new_status, $old_status, $comment): void
	{
		if (! $comment instanceof WP_Comment) {
			return;
		}

		if (! $this->is_woocommerce_review($comment)) {
			return;
		}

		$product_id = (int) $comment->comment_post_ID;

		// Approved → Non-approved: Remove from SBR
		if ($old_status === 'approved' && $new_status !== 'approved') {
			$this->queue_review_remove($comment);
		}

		// Non-approved → Approved: Add to SBR
		if ($old_status !== 'approved' && $new_status === 'approved') {
			$this->queue_review_sync($comment);
		}

		// Always queue cache clear for status changes
		$this->queue_cache_clear($product_id);
	}

	/**
	 * Handle permanent deletion
	 *
	 * @param int        $comment_id Comment ID
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.3.0
	 */
	public function handle_review_delete($comment_id, $comment): void
	{
		if (! $comment instanceof WP_Comment) {
			return;
		}

		if (! $this->is_woocommerce_review($comment)) {
			return;
		}

		$product_id = (int) $comment->comment_post_ID;

		// Queue review for removal and cache clear
		$this->queue_review_remove($comment);
		$this->queue_cache_clear($product_id);
	}

	/**
	 * Check if comment is a WooCommerce product review
	 *
	 * @param WP_Comment $comment Comment object
	 * @return bool
	 *
	 * @since 2.3.0
	 */
	private function is_woocommerce_review(WP_Comment $comment): bool
	{
		// Check comment type is 'review'
		if ($comment->comment_type !== 'review') {
			return false;
		}

		// Verify the post is a WooCommerce product
		return function_exists('wc_get_product') && wc_get_product($comment->comment_post_ID) !== false;
	}

	/**
	 * Queue a product ID for cache clearing (debounced)
	 *
	 * @param int $product_id Product ID
	 *
	 * @since 2.3.0
	 */
	private function queue_cache_clear(int $product_id): void
	{
		$this->pending_product_ids[] = $product_id;

		// Schedule actual processing at shutdown (debounce)
		if (! has_action('shutdown', [ $this, 'flush_pending_operations' ])) {
			add_action('shutdown', [ $this, 'flush_pending_operations' ]);
		}
	}

	/**
	 * Queue a review for syncing to sbr_reviews_posts (debounced)
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.3.0
	 */
	private function queue_review_sync(WP_Comment $comment): void
	{
		$this->pending_reviews_to_sync[ $comment->comment_ID ] = $comment;

		// Schedule actual processing at shutdown (debounce)
		if (! has_action('shutdown', [ $this, 'flush_pending_operations' ])) {
			add_action('shutdown', [ $this, 'flush_pending_operations' ]);
		}
	}

	/**
	 * Queue a review for removal from sbr_reviews_posts (debounced)
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.3.0
	 */
	private function queue_review_remove(WP_Comment $comment): void
	{
		$this->pending_reviews_to_remove[ $comment->comment_ID ] = $comment;

		// Schedule actual processing at shutdown (debounce)
		if (! has_action('shutdown', [ $this, 'flush_pending_operations' ])) {
			add_action('shutdown', [ $this, 'flush_pending_operations' ]);
		}
	}

	/**
	 * Flush all pending operations (called at shutdown)
	 *
	 * This debounces multiple review changes into a single batch operation.
	 *
	 * @since 2.3.0
	 */
	public function flush_pending_operations(): void
	{
		// Process review syncs
		foreach ($this->pending_reviews_to_sync as $comment) {
			$this->sync_review_to_sbr($comment);
		}

		// Process review removals
		foreach ($this->pending_reviews_to_remove as $comment) {
			$this->remove_review_from_sbr($comment);
		}

		// Process cache clears
		$this->flush_pending_cache_clears();

		// Reset queues
		$this->pending_reviews_to_sync   = [];
		$this->pending_reviews_to_remove = [];
		$this->pending_product_ids       = [];
	}

	/**
	 * Flush pending cache clears for all queued product IDs
	 *
	 * @since 2.3.0
	 */
	private function flush_pending_cache_clears(): void
	{
		$unique_products = array_unique($this->pending_product_ids);

		if (empty($unique_products)) {
			return;
		}

		// Collect all affected feeds
		$all_feed_ids = [];

		foreach ($unique_products as $product_id) {
			$sources    = $this->find_sources_by_product_id($product_id);
			$source_ids = array_column($sources, 'account_id');
			$feed_ids   = $this->find_feeds_by_sources($source_ids);

			$all_feed_ids = array_merge($all_feed_ids, $feed_ids);
		}

		// Single cache clear for all affected feeds
		$unique_feed_ids = array_unique($all_feed_ids);

		if (! empty($unique_feed_ids)) {
			Clear_Cache::clear_feed_caches_by_id($unique_feed_ids);
		}
	}

	/**
	 * Find all SBR sources containing a product
	 *
	 * Searches for:
	 * 1. Single product sources (account_id = product_id)
	 * 2. Multi-product sources (product_id in info.product_ids array)
	 *
	 * @param int $product_id WooCommerce product ID
	 * @return array Array of sources with 'account_id' key
	 *
	 * @since 2.3.0
	 */
	private function find_sources_by_product_id(int $product_id): array
	{
		global $wpdb;

		$sources_table = $wpdb->prefix . SBR_SOURCES_TABLE;

		// Match single product sources OR multi-product sources containing this product
		// For multi-product: product_ids is stored as JSON array with integers (not strings)
		// Patterns use JSON array boundaries to prevent substring matches:
		// - Product ID 1 must NOT match product ID 11, 21, 111, etc.
		// - We match exact numbers bounded by JSON delimiters: [ ] , }
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a constant
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT account_id FROM {$sources_table}
				WHERE provider = %s
				AND (
					account_id = %s
					OR info LIKE %s
					OR info LIKE %s
					OR info LIKE %s
					OR info LIKE %s
					OR info LIKE %s
					OR info LIKE %s
				)",
				self::PROVIDER,
				(string) $product_id,
				'%[' . $product_id . ']%',        // Single element array: [188]
				'%[' . $product_id . ',%',        // Start of array: [111,2,3]
				'%,' . $product_id . ',%',        // Middle of array: [0,111,2]
				'%,' . $product_id . ']%',        // End of array: [0,111]
				'%"id":' . $product_id . '}%',    // Object with id only: {"id":111}
				'%"id":' . $product_id . ',%'     // Object with more fields: {"id":111,"name":...}
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $results ? $results : [];
	}

	/**
	 * Find all feeds using the given sources
	 *
	 * @param array $source_ids Array of source account_ids
	 * @return array Array of feed IDs
	 *
	 * @since 2.3.0
	 */
	private function find_feeds_by_sources(array $source_ids): array
	{
		if (empty($source_ids)) {
			return [];
		}

		global $wpdb;

		$feeds_table = $wpdb->prefix . SBR_FEEDS_TABLE;
		$feed_ids    = [];

		foreach ($source_ids as $source_id) {
			// Feed settings contains sources array as JSON, so search for the source_id string
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a constant
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$feeds_table} WHERE settings LIKE %s",
					'%' . $wpdb->esc_like($source_id) . '%'
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ($results) {
				$feed_ids = array_merge($feed_ids, $results);
			}
		}

		return array_unique($feed_ids);
	}

	/**
	 * Sync a WooCommerce review to sbr_reviews_posts table
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.3.0
	 */
	private function sync_review_to_sbr(WP_Comment $comment): void
	{
		$product_id = (int) $comment->comment_post_ID;
		$product    = wc_get_product($product_id);

		if (! $product) {
			return;
		}

		// Find sources that contain this product
		$sources = $this->find_sources_by_product_id($product_id);

		if (empty($sources)) {
			// Product is not in any SBR source, no need to cache
			return;
		}

		// Normalize the review
		$normalized = $this->normalize_single_review($comment, $product);

		// Store/update for each source that contains this product
		foreach ($sources as $source) {
			$cache = new SinglePostCache($normalized);
			$cache->set_provider_id($source['account_id']);

			// WooCommerce reviews don't have media
			$cache->set_storage_data('images_done', 1);

			// Try to resize avatar
			$cache->resize_avatar(150);

			// Insert or update
			$cache->update_or_insert(true);
		}
	}

	/**
	 * Remove a WooCommerce review from sbr_reviews_posts table
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.3.0
	 */
	private function remove_review_from_sbr(WP_Comment $comment): void
	{
		global $wpdb;

		$posts_table = $wpdb->prefix . SBR_POSTS_TABLE;

		// Delete review by post_id (comment_ID) and provider
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a constant
		$wpdb->delete(
			$posts_table,
			[
				'post_id'  => (string) $comment->comment_ID,
				'provider' => self::PROVIDER,
			],
			[ '%s', '%s' ]
		);
	}

	/**
	 * Normalize a single WooCommerce review to SBR format
	 *
	 * @param WP_Comment  $comment WooCommerce review comment
	 * @param \WC_Product $product WooCommerce product
	 * @return array Normalized review data
	 *
	 * @since 2.3.0
	 */
	private function normalize_single_review(WP_Comment $comment, $product): array
	{
		$product_id     = $product->get_id();
		$reviewer_id    = $comment->user_id ? $comment->user_id : 0;
		$reviewer_email = $comment->comment_author_email;

		// Get rating from comment meta
		$rating = get_comment_meta($comment->comment_ID, 'rating', true);
		$rating = $rating ? floatval($rating) : 0;

		return [
			'review_id' => (string) $comment->comment_ID,
			'text'      => $comment->comment_content,
			'title'     => '', // WooCommerce reviews don't have titles
			'rating'    => $rating,
			'time'      => strtotime($comment->comment_date_gmt),
			'reviewer'  => [
				'id'         => (string) $reviewer_id,
				'name'       => $comment->comment_author,
				'first_name' => get_user_meta($reviewer_id, 'first_name', true),
				'last_name'  => get_user_meta($reviewer_id, 'last_name', true),
				'avatar'     => $this->get_privacy_safe_avatar($reviewer_email, 150),
			],
			'provider'  => [
				'name' => self::PROVIDER,
			],
			'source'    => [
				'id'  => (string) $product_id,
				'url' => get_permalink($product_id) . '#comment-' . $comment->comment_ID,
			],
			'media'     => [], // WooCommerce core doesn't support review images
			'business'  => [
				'id' => (string) $product_id,
			],
		];
	}

	/**
	 * Generate a privacy-safe avatar URL
	 *
	 * Uses a salted hash of the email to prevent email address reverse-engineering.
	 *
	 * @param string $email The reviewer's email address
	 * @param int    $size  Avatar size in pixels
	 * @return string Avatar URL
	 *
	 * @since 2.3.0
	 */
	private function get_privacy_safe_avatar(string $email, int $size = 150): string
	{
		// Use WordPress AUTH_SALT for consistent but secure hashing
		$salt = defined('AUTH_SALT') ? AUTH_SALT : 'sbr_avatar_salt';

		// Create a salted hash that can't be reversed to the original email
		$privacy_hash = md5($salt . strtolower(trim($email)));

		// Use WordPress's default avatar (mystery person) with our privacy hash
		return add_query_arg(
			[
				'd' => 'mp',   // Mystery person default
				's' => $size,
				'r' => 'g',    // Rating: general
			],
			'https://www.gravatar.com/avatar/' . $privacy_hash
		);
	}
}
