<?php

/**
 * EDD Review Cache Handler
 *
 * Event-driven cache clearing for EDD reviews.
 * Listens to WordPress comment hooks and EDD Reviews hooks
 * to sync reviews and clear affected feed caches.
 *
 * @package SmashBalloon\Reviews
 * @since 2.5.0
 */

namespace SmashBalloon\Reviews\Pro\Services;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Clear_Cache;
use SmashBalloon\Reviews\Common\SinglePostCache;
use SmashBalloon\Reviews\Pro\Integrations\Providers\EDD;
use Smashballoon\Stubs\Services\ServiceProvider;
use WP_Comment;

class EDD_Review_Cache_Handler extends ServiceProvider
{
	/**
	 * Provider name constant
	 */
	const PROVIDER = 'edd';

	/**
	 * Pending download IDs for debounced cache clearing
	 *
	 * @var array
	 */
	private $pending_download_ids = [];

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
	 * @since 2.5.0
	 */
	public function register(): void
	{
		// Hook into EDD Reviews specific hook for new reviews
		add_action('edd_reviews_after_insert_review', [ $this, 'handle_edd_review_insert' ], 10, 2);

		// Standard WordPress comment hooks as fallbacks
		add_action('wp_insert_comment', [ $this, 'handle_review_insert' ], 10, 2);
		add_action('edit_comment', [ $this, 'handle_review_edit' ], 10, 2);
		add_action('transition_comment_status', [ $this, 'handle_status_transition' ], 10, 3);
		add_action('deleted_comment', [ $this, 'handle_review_delete' ], 10, 2);
	}

	/**
	 * Handle EDD Reviews specific insert hook
	 *
	 * This hook is fired by the EDD Reviews extension after a review is saved.
	 *
	 * @param int   $review_id   Comment/review ID
	 * @param array $review_data Review data array
	 *
	 * @since 2.5.0
	 */
	public function handle_edd_review_insert($review_id, $review_data): void
	{
		$comment = get_comment($review_id);

		if (! $comment) {
			return;
		}

		// Only process approved reviews
		if ($comment->comment_approved !== '1') {
			return;
		}

		$download_id = (int) $comment->comment_post_ID;

		// Queue review for sync and cache clear
		$this->queue_review_sync($comment);
		$this->queue_cache_clear($download_id);
	}

	/**
	 * Handle new review insertion via standard WordPress hook
	 *
	 * @param int        $comment_id Comment ID
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.5.0
	 */
	public function handle_review_insert($comment_id, $comment): void
	{
		// Ensure we have a WP_Comment object
		if (! $comment instanceof WP_Comment) {
			$comment = get_comment($comment_id);
		}

		if (! $comment || ! $this->is_edd_review($comment)) {
			return;
		}

		// Only process approved reviews
		if ($comment->comment_approved !== '1') {
			return;
		}

		$download_id = (int) $comment->comment_post_ID;

		// Queue review for sync and cache clear
		$this->queue_review_sync($comment);
		$this->queue_cache_clear($download_id);
	}

	/**
	 * Handle review edit
	 *
	 * @param int   $comment_id Comment ID
	 * @param array $data       Comment data array
	 *
	 * @since 2.5.0
	 */
	public function handle_review_edit($comment_id, $data): void
	{
		$comment = get_comment($comment_id);

		if (! $comment || ! $this->is_edd_review($comment)) {
			return;
		}

		// Only process if review is approved
		if ($comment->comment_approved !== '1') {
			return;
		}

		$download_id = (int) $comment->comment_post_ID;

		// Queue review for sync and cache clear
		$this->queue_review_sync($comment);
		$this->queue_cache_clear($download_id);
	}

	/**
	 * Handle status transition (approve/unapprove/trash/spam)
	 *
	 * @param string     $new_status New comment status
	 * @param string     $old_status Old comment status
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.5.0
	 */
	public function handle_status_transition($new_status, $old_status, $comment): void
	{
		if (! $comment instanceof WP_Comment) {
			return;
		}

		if (! $this->is_edd_review($comment)) {
			return;
		}

		$download_id = (int) $comment->comment_post_ID;

		// Approved → Non-approved: Remove from SBR
		if ($old_status === 'approved' && $new_status !== 'approved') {
			$this->queue_review_remove($comment);
		}

		// Non-approved → Approved: Add to SBR
		if ($old_status !== 'approved' && $new_status === 'approved') {
			$this->queue_review_sync($comment);
		}

		// Always queue cache clear for status changes
		$this->queue_cache_clear($download_id);
	}

	/**
	 * Handle permanent deletion
	 *
	 * @param int        $comment_id Comment ID
	 * @param WP_Comment $comment    Comment object
	 *
	 * @since 2.5.0
	 */
	public function handle_review_delete($comment_id, $comment): void
	{
		if (! $comment instanceof WP_Comment) {
			return;
		}

		if (! $this->is_edd_review($comment)) {
			return;
		}

		$download_id = (int) $comment->comment_post_ID;

		// Queue review for removal and cache clear
		$this->queue_review_remove($comment);
		$this->queue_cache_clear($download_id);
	}

	/**
	 * Check if comment is an EDD review
	 *
	 * @param WP_Comment $comment Comment object
	 * @return bool
	 *
	 * @since 2.5.0
	 */
	private function is_edd_review(WP_Comment $comment): bool
	{
		// Check comment type is 'edd_review'
		if ($comment->comment_type !== 'edd_review') {
			return false;
		}

		// Verify the post is an EDD download
		$post = get_post($comment->comment_post_ID);
		return $post && $post->post_type === 'download';
	}

	/**
	 * Queue a download ID for cache clearing (debounced)
	 *
	 * @param int $download_id Download ID
	 *
	 * @since 2.5.0
	 */
	private function queue_cache_clear(int $download_id): void
	{
		$this->pending_download_ids[] = $download_id;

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
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * @since 2.5.0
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
		$this->pending_download_ids      = [];
	}

	/**
	 * Flush pending cache clears for all queued download IDs
	 *
	 * @since 2.5.0
	 */
	private function flush_pending_cache_clears(): void
	{
		$unique_downloads = array_unique($this->pending_download_ids);

		if (empty($unique_downloads)) {
			return;
		}

		// Collect all affected feeds
		$all_feed_ids = [];

		foreach ($unique_downloads as $download_id) {
			$sources    = $this->find_sources_by_download_id($download_id);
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
	 * Find all SBR sources containing a download
	 *
	 * Searches for:
	 * 1. Single download sources (account_id = download_id)
	 * 2. Multi-download sources (download_id in info.download_ids array)
	 *
	 * @param int $download_id EDD download ID
	 * @return array Array of sources with 'account_id' key
	 *
	 * @since 2.5.0
	 */
	private function find_sources_by_download_id(int $download_id): array
	{
		global $wpdb;

		$sources_table = $wpdb->prefix . SBR_SOURCES_TABLE;

		// Match single download sources OR multi-download sources containing this download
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
				(string) $download_id,
				'%[' . $download_id . ']%',        // Single element array: [188]
				'%[' . $download_id . ',%',        // Start of array: [111,2,3]
				'%,' . $download_id . ',%',        // Middle of array: [0,111,2]
				'%,' . $download_id . ']%',        // End of array: [0,111]
				'%"id":' . $download_id . '}%',    // Object with id only: {"id":111}
				'%"id":' . $download_id . ',%'     // Object with more fields: {"id":111,"name":...}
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
	 * @since 2.5.0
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
	 * Sync an EDD review to sbr_reviews_posts table
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.5.0
	 */
	private function sync_review_to_sbr(WP_Comment $comment): void
	{
		$download_id = (int) $comment->comment_post_ID;
		$download    = get_post($download_id);

		if (! $download || $download->post_type !== 'download') {
			return;
		}

		// Find sources that contain this download
		$sources = $this->find_sources_by_download_id($download_id);

		if (empty($sources)) {
			// Download is not in any SBR source, no need to cache
			return;
		}

		// Normalize the review
		$normalized = $this->normalize_single_review($comment, $download);

		// Store/update for each source that contains this download
		foreach ($sources as $source) {
			$cache = new SinglePostCache($normalized);
			$cache->set_provider_id($source['account_id']);

			// EDD reviews don't have media
			$cache->set_storage_data('images_done', 1);

			// Try to resize avatar
			$cache->resize_avatar(150);

			// Insert or update
			$cache->update_or_insert(true);
		}
	}

	/**
	 * Remove an EDD review from sbr_reviews_posts table
	 *
	 * @param WP_Comment $comment Comment object
	 *
	 * @since 2.5.0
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
	 * Normalize a single EDD review to SBR format
	 *
	 * @param WP_Comment $comment  EDD review comment
	 * @param \WP_Post   $download EDD download post
	 * @return array Normalized review data
	 *
	 * @since 2.5.0
	 */
	private function normalize_single_review(WP_Comment $comment, $download): array
	{
		$download_id    = $download->ID;
		$reviewer_id    = $comment->user_id ? (int) $comment->user_id : 0;
		$reviewer_email = $comment->comment_author_email;

		// Get rating and title from comment meta
		$rating = get_comment_meta($comment->comment_ID, 'edd_rating', true);
		$rating = $rating ? floatval($rating) : 0;

		$title = get_comment_meta($comment->comment_ID, 'edd_review_title', true);
		$title = $title ? sanitize_text_field($title) : '';

		// Get reviewer name - guest reviews (user_id = 0) return false from get_user_meta
		$first_name = '';
		$last_name = '';
		if ($reviewer_id > 0) {
			$first_name = get_user_meta($reviewer_id, 'first_name', true) ?: '';
			$last_name = get_user_meta($reviewer_id, 'last_name', true) ?: '';
		}

		return [
			'review_id' => (string) $comment->comment_ID,
			'text'      => $comment->comment_content,
			'title'     => $title, // EDD has review titles!
			'rating'    => $rating,
			'time'      => strtotime($comment->comment_date_gmt),
			'reviewer'  => [
				'id'         => (string) $reviewer_id,
				'name'       => $comment->comment_author,
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'avatar'     => $this->get_privacy_safe_avatar($reviewer_email, 150),
			],
			'provider'  => [
				'name' => self::PROVIDER,
			],
			'source'    => [
				'id'  => (string) $download_id,
				'url' => get_permalink($download_id) . '#comment-' . $comment->comment_ID,
			],
			'media'     => [], // EDD Reviews doesn't support review images
			'business'  => [
				'id' => (string) $download_id,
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
	 * @since 2.5.0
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
