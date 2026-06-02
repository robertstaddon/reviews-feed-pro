<?php

// phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh
// Note: Bulk update service with complex batch processing logic. Complexity is intentional.

/**
 * Class Bulk EDD Reviews Update
 *
 * Handles paginated fetching of EDD reviews in background.
 *
 * For multi-download sources, uses offset-based pagination across all downloads
 * in a single query, which is more efficient than per-download pagination.
 *
 * @since 2.5.0
 */

namespace SmashBalloon\Reviews\Pro\Services\BulkUpdate;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Pro\Integrations\Providers\EDD;
use Smashballoon\Stubs\Services\ServiceProvider;

class Bulk_EDD_Reviews_Update extends ServiceProvider
{
	/**
	 * Option name for storing bulk update state
	 */
	const OPT_NAME = 'sbr_bulk_edd';

	/**
	 * Provider name
	 */
	const PROVIDER = 'edd';

	/**
	 * Reviews per batch
	 */
	const PER_PAGE = 20;

	/**
	 * Maximum reviews to fetch total (prevents runaway fetching)
	 */
	const MAX_REVIEWS = 500;

	/**
	 * Lock timeout in seconds (prevent stale locks)
	 */
	const LOCK_TIMEOUT = 300;

	/**
	 * Single download ID or multi-download source ID
	 *
	 * @var string
	 */
	private $download_id;

	/**
	 * Multi-download source ID (edd_multi_xxx)
	 *
	 * @var string
	 */
	private $source_id;

	/**
	 * Download IDs for multi-download source
	 *
	 * @var array
	 */
	private $download_ids = [];

	/**
	 * Source type: 'single' or 'multi_download'
	 *
	 * @var string
	 */
	private $source_type = 'single';

	/**
	 * Account state information
	 *
	 * @var array
	 */
	private $account_info;

	/**
	 * Register the cron job
	 *
	 * @since 2.5.0
	 */
	public function register()
	{
		add_action('sbr_edd_bulk_cron', [ $this, 'init_bulk_task' ]);
	}

	/**
	 * Schedule the bulk update task
	 *
	 * @param array    $item Task data
	 * @param int|null $time Timestamp to schedule (default: 1 minute from now)
	 *
	 * @since 2.5.0
	 */
	public function schedule_task($item, $time = null)
	{
		$schedule_time = $time === null ? time() + 60 : $time; // Start in 1 minute
		wp_schedule_single_event($schedule_time, 'sbr_edd_bulk_cron', [$item]);
	}

	/**
	 * Initialize the bulk task
	 *
	 * Supports both single-download and multi-download sources:
	 * - Single: $item = ['download_id' => '123']
	 * - Multi:  $item = ['source_id' => 'edd_multi_xxx', 'download_ids' => [1,2,3], 'type' => 'multi_download']
	 *
	 * @param array $item Task data
	 *
	 * @since 2.5.0
	 */
	public function init_bulk_task($item)
	{
		// Check if this is a multi-download source
		if (! empty($item['type']) && $item['type'] === 'multi_download') {
			$this->source_type   = 'multi_download';
			$this->source_id     = sanitize_text_field($item['source_id']);
			$this->download_ids  = array_map('absint', $item['download_ids']);
			$this->download_id   = $this->source_id; // Use source_id as the identifier
		} else {
			// Single download source (backwards compatible)
			$this->source_type   = 'single';
			$this->download_id   = sanitize_text_field($item['download_id']);
			$this->source_id     = $this->download_id;
			$this->download_ids  = [ $this->download_id ];
		}

		// Acquire lock to prevent concurrent execution for the same source
		$lock_key = 'sbr_edd_bulk_lock_' . $this->source_id;
		if (get_transient($lock_key)) {
			// Another process is already running for this source
			return false;
		}
		set_transient($lock_key, time(), self::LOCK_TIMEOUT);

		if (! $this->should_make_call()) {
			delete_transient($lock_key);
			return false;
		}

		try {
			$this->start_bulk_task();
		} finally {
			// Release lock when done
			delete_transient($lock_key);
		}
	}

	/**
	 * Start the bulk update task
	 *
	 * @since 2.5.0
	 */
	public function start_bulk_task()
	{
		// Check if EDD is active
		$edd = new EDD();
		if (! $edd->is_edd_active()) {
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
	 * @since 2.5.0
	 */
	public function get_bulk_reviews()
	{
		if (! $this->should_make_call()) {
			return false;
		}

		$edd = new EDD();

		// Handle multi-download sources with offset-based pagination
		if ($this->source_type === 'multi_download') {
			return $this->get_bulk_reviews_multi($edd);
		}

		// Handle single-download sources with page-based pagination
		return $this->get_bulk_reviews_single($edd);
	}

	/**
	 * Fetch reviews for multi-download source using offset-based pagination
	 *
	 * @param EDD $edd EDD provider instance
	 * @return bool
	 *
	 * @since 2.5.0
	 */
	private function get_bulk_reviews_multi($edd)
	{
		$offset = isset($this->account_info['offset']) ? (int) $this->account_info['offset'] : 20;

		// Safety check: don't fetch beyond MAX_REVIEWS
		if ($offset >= self::MAX_REVIEWS) {
			$this->mark_as_done();
			return false;
		}

		// Fetch next batch of reviews across all downloads
		$reviews = $edd->fetch_reviews_multi($this->download_ids, self::PER_PAGE, $offset);

		// If no reviews returned, we're done
		if (empty($reviews)) {
			$this->mark_as_done();
			return true;
		}

		// Normalize and cache reviews
		$normalized_reviews = $edd->normalize_reviews_multi($reviews);
		if (! empty($normalized_reviews)) {
			$this->cache_bulk_reviews($normalized_reviews);
		}

		// Calculate next offset
		$next_offset  = $offset + self::PER_PAGE;
		$fetched_less = count($reviews) < self::PER_PAGE;
		$reached_max  = $next_offset >= self::MAX_REVIEWS;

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
	 * Fetch reviews for single-download source using page-based pagination
	 *
	 * @param EDD $edd EDD provider instance
	 * @return bool
	 *
	 * @since 2.5.0
	 */
	private function get_bulk_reviews_single($edd)
	{
		$page = isset($this->account_info['page']) ? (int) $this->account_info['page'] : 2;

		// Get download
		$download = get_post($this->download_id);
		if (! $download || $download->post_type !== 'download') {
			$this->mark_as_done();
			return false;
		}

		// Fetch reviews for current page
		$reviews = $edd->fetch_reviews((int) $this->download_id, $page, self::PER_PAGE);

		if (empty($reviews)) {
			$this->mark_as_done();
			return true;
		}

		// Normalize and cache reviews
		$normalized_reviews = $edd->normalize_reviews($reviews, $download);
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
	 * @since 2.5.0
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
	 * @since 2.5.0
	 */
	public function reschedule_task()
	{
		$task_data = $this->source_type === 'multi_download'
			? [
				'source_id'    => $this->source_id,
				'download_ids' => $this->download_ids,
				'type'         => 'multi_download'
			]
			: [
				'download_id' => $this->download_id
			];

		$this->schedule_task($task_data, time() + 5); // 5 seconds between pages
	}

	/**
	 * Check if we should make the call
	 *
	 * @return bool
	 *
	 * @since 2.5.0
	 */
	public function should_make_call()
	{
		$accounts_list = get_option(self::OPT_NAME, []);

		// Use source_id as the key
		$key = $this->source_id;

		if (empty($accounts_list[ $key ])) {
			// Initialize state based on source type
			if ($this->source_type === 'multi_download') {
				// Multi-download: use offset-based pagination
				$this->account_info = [
					'source_id'    => $this->source_id,
					'source_type'  => $this->source_type,
					'download_ids' => $this->download_ids,
					'provider'     => self::PROVIDER,
					'offset'       => 20, // Start after initial 20 reviews
					'is_done'      => false,
				];
			} else {
				// Single download: use page-based pagination
				$this->account_info = [
					'source_id'    => $this->source_id,
					'source_type'  => $this->source_type,
					'download_ids' => $this->download_ids,
					'provider'     => self::PROVIDER,
					'page'         => 2, // Start from page 2 (page 1 fetched during source creation)
					'is_done'      => false,
				];
			}
			$accounts_list[ $key ] = $this->account_info;
			update_option(self::OPT_NAME, $accounts_list);
		}

		$this->account_info = $accounts_list[ $key ];

		// Restore download_ids from account_info if available (for rescheduled tasks)
		if (! empty($this->account_info['download_ids']) && empty($this->download_ids)) {
			$this->download_ids = $this->account_info['download_ids'];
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
	 * @param array $new_values Values to update
	 *
	 * @since 2.5.0
	 */
	public function update_account($new_values)
	{
		$accounts_list = get_option(self::OPT_NAME, []);
		$key = $this->source_id;
		$updated_values = array_merge(
			$accounts_list[$key] ?? [],
			$new_values
		);
		$accounts_list[$key] = $updated_values;
		update_option(self::OPT_NAME, $accounts_list);
	}

	/**
	 * Mark download as done
	 *
	 * @since 2.5.0
	 */
	private function mark_as_done()
	{
		$this->update_account(['is_done' => true]);
	}

	/**
	 * Check if download needs bulk update
	 *
	 * @param string $download_id Download ID
	 * @return bool
	 *
	 * @since 2.5.0
	 */
	public function check_download_option($download_id)
	{
		$accounts_list = get_option(self::OPT_NAME, []);
		if (! empty($accounts_list[$download_id]) && $accounts_list[$download_id]['is_done'] === true) {
			return false;
		}
		return true;
	}

	/**
	 * Reset bulk update state for a specific source
	 *
	 * @param string $source_id Source ID (download ID or edd_multi_xxx)
	 *
	 * @since 2.5.0
	 */
	public static function reset_source(string $source_id): void
	{
		$accounts_list = get_option('sbr_bulk_edd', []);

		if (isset($accounts_list[ $source_id ])) {
			unset($accounts_list[ $source_id ]);
			update_option('sbr_bulk_edd', $accounts_list);
		}
	}

	/**
	 * Reset bulk update state for ALL EDD sources
	 *
	 * @param bool $schedule_updates Whether to immediately schedule bulk updates
	 *
	 * @since 2.5.0
	 */
	public static function reset_all_sources(bool $schedule_updates = true): void
	{
		$accounts_list = get_option('sbr_bulk_edd', []);

		if (! empty($accounts_list)) {
			// Reset each source to start from the beginning
			foreach ($accounts_list as $key => $account_info) {
				$source_type = $account_info['source_type'] ?? 'single';

				if ($source_type === 'multi_download') {
					// Multi-download: reset offset to 0 to re-fetch all reviews
					$accounts_list[ $key ]['offset']  = 0;
					$accounts_list[ $key ]['is_done'] = false;
				} else {
					// Single download: reset page to 1 to re-fetch all reviews
					$accounts_list[ $key ]['page']    = 1;
					$accounts_list[ $key ]['is_done'] = false;
				}
			}
			update_option('sbr_bulk_edd', $accounts_list);
		}

		// Optionally schedule bulk updates for all sources
		if ($schedule_updates) {
			self::schedule_needed_downloads();
		}
	}

	/**
	 * Get EDD downloads that need bulk update
	 *
	 * @return array
	 *
	 * @since 2.5.0
	 */
	public static function get_downloads_need_update()
	{
		$edd = new EDD();
		if (! $edd->is_edd_active()) {
			return [];
		}

		$accounts_list = get_option('sbr_bulk_edd', []);
		$needed_downloads = [];

		// Get all EDD sources
		$sources = SBR_Sources::sources_by_providers(['edd']);

		foreach ($sources as $source) {
			$account_id = $source['account_id'];

			// Check if already completed
			if (! empty($accounts_list[$account_id]) && $accounts_list[$account_id]['is_done']) {
				continue;
			}

			// Check if this is a multi-download source
			$is_multi = strpos($account_id, 'edd_multi_') === 0;

			if ($is_multi) {
				// Multi-download source: extract download_ids from info
				$info = ! empty($source['info']) ? json_decode($source['info'], true) : [];
				$download_ids = [];

				// Extract download IDs from the downloads array in info
				if (! empty($info['downloads']) && is_array($info['downloads'])) {
					foreach ($info['downloads'] as $download) {
						if (! empty($download['id'])) {
							$download_ids[] = absint($download['id']);
						}
					}
				}

				// Also check download_ids array directly
				if (empty($download_ids) && ! empty($info['download_ids'])) {
					$download_ids = array_map('absint', $info['download_ids']);
				}

				if (! empty($download_ids)) {
					$needed_downloads[] = [
						'source_id'    => $account_id,
						'download_ids' => $download_ids,
						'type'         => 'multi_download',
					];
				}
			} else {
				// Single-download source
				$needed_downloads[] = [
					'download_id' => $account_id
				];
			}
		}

		return $needed_downloads;
	}

	/**
	 * Schedule bulk updates for all EDD downloads that need it
	 *
	 * @return void
	 *
	 * @since 2.5.0
	 */
	public static function schedule_needed_downloads()
	{
		$bulk_downloads = self::get_downloads_need_update();
		$bulk_update = new Bulk_EDD_Reviews_Update();

		foreach ($bulk_downloads as $key => $download) {
			$wait_time = $key * 10; // 10 seconds between each download
			$time = time() + $wait_time;
			$bulk_update->schedule_task($download, $time);
		}
	}

	/**
	 * Refresh source info for all EDD sources
	 *
	 * @since 2.5.0
	 */
	// phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- Complex but necessary
	public static function refresh_all_source_info(): void
	{
		$edd_provider = new EDD();
		if (! $edd_provider->is_edd_active()) {
			return;
		}

		$db      = new DB();
		$sources = SBR_Sources::sources_by_providers([ 'edd' ]);

		foreach ($sources as $source) {
			$account_id = $source['account_id'];
			$info       = ! empty($source['info']) ? json_decode($source['info'], true) : [];

			if (empty($info)) {
				continue;
			}

			// Get download IDs from source info
			// Multi-download sources have 'download_ids', single-download sources have 'id'
			$download_ids = $info['download_ids'] ?? [];
			if (empty($download_ids) && ! empty($info['id'])) {
				// Single-download source
				$download_ids = [ absint($info['id']) ];
			}
			if (empty($download_ids) && ! empty($info['downloads'])) {
				foreach ($info['downloads'] as $download) {
					if (! empty($download['id'])) {
						$download_ids[] = absint($download['id']);
					}
				}
			}

			if (empty($download_ids)) {
				continue;
			}

			// Recalculate totals
			$total_reviews  = 0;
			$total_rating   = 0;

			foreach ($download_ids as $download_id) {
				$download = get_post($download_id);
				if (! $download || $download->post_type !== 'download') {
					continue;
				}

				$stats = $edd_provider->get_download_review_stats($download_id);
				$review_count   = $stats['review_count'];
				$average_rating = $stats['average_rating'];

				$total_reviews += $review_count;
				$total_rating  += $review_count * floatval($average_rating);

				// Update download info in the downloads array
				if (! empty($info['downloads'])) {
					foreach ($info['downloads'] as $key => $dl_info) {
						if (absint($dl_info['id']) === absint($download_id)) {
							$info['downloads'][ $key ]['review_count']   = $review_count;
							$info['downloads'][ $key ]['average_rating'] = floatval($average_rating);
						}
					}
				}

				// Also update direct_downloads if present
				if (! empty($info['direct_downloads'])) {
					foreach ($info['direct_downloads'] as $key => $dl_info) {
						if (absint($dl_info['id']) === absint($download_id)) {
							$info['direct_downloads'][ $key ]['review_count']   = $review_count;
							$info['direct_downloads'][ $key ]['average_rating'] = floatval($average_rating);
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
				[ 'id' => $account_id, 'provider' => 'edd' ]
			);
		}
	}

	/**
	 * Delete all source-collected EDD reviews from SBR table.
	 *
	 * Scope-safe: deletes ONLY source-collected reviews (the ones EDD::normalize_reviews
	 * inserts with business.id = download_id). Form-collected EDD reviews (via the
	 * edd-reviews plugin form, written by SubmissionsManager::transform_to_review)
	 * share the same `provider = 'edd'` value but leave `business = ''` — those are
	 * PRESERVED by the `business != ''` predicate.
	 *
	 * Without this guard a provider-wide delete would also nuke every form-collected
	 * EDD review, which is a destructive surprise for anyone running the legacy
	 * edd-reviews form-collector alongside the new source. The INDEX provider_business
	 * (provider(10), business(15)) defined in SinglePostCache::create_table()
	 * keeps the scoped delete point-selective rather than table-scan-wide.
	 *
	 * No callers in the current tree — exposed as parity with
	 * Bulk_WooCommerce_Reviews_Update::delete_all_reviews() for future admin-reset
	 * flows. Search for `delete_all_reviews()` before re-introducing.
	 *
	 * @since 2.5.0
	 */
	public static function delete_all_reviews(): void
	{
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider = %s AND business != %s",
				'edd',
				''
			)
		);
	}

	/**
	 * Remove deleted EDD reviews from SBR table
	 *
	 * @since 2.5.0
	 */
	public static function cleanup_deleted_reviews(): void
	{
		$edd_provider = new EDD();
		if (! $edd_provider->is_edd_active()) {
			return;
		}

		global $wpdb;

		$sources = SBR_Sources::sources_by_providers([ 'edd' ]);

		foreach ($sources as $source) {
			$account_id   = $source['account_id'];
			$info         = ! empty($source['info']) ? json_decode($source['info'], true) : [];
			// Multi-download sources have 'download_ids', single-download sources have 'id'
			$download_ids = $info['download_ids'] ?? [];
			if (empty($download_ids) && ! empty($info['id'])) {
				// Single-download source
				$download_ids = [ absint($info['id']) ];
			}

			if (empty($download_ids)) {
				continue;
			}

			// Get all valid (approved) comment IDs for these downloads
			$download_ids        = array_map('absint', $download_ids);
			$placeholders        = implode(',', array_fill(0, count($download_ids), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic placeholders with spread operator
			$valid_comment_ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments}
					 WHERE comment_post_ID IN ($placeholders)
					 AND comment_type = 'edd_review'
					 AND comment_approved = '1'",
					...$download_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// Get all review IDs in SBR for this source
			$sbr_review_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider_id = %s",
					$account_id
				)
			);

			// Find reviews to delete (in SBR but not in EDD)
			$to_delete = array_diff($sbr_review_ids, $valid_comment_ids);

			if (! empty($to_delete)) {
				$to_delete           = array_map('absint', array_values($to_delete));
				$delete_placeholders = implode(',', array_fill(0, count($to_delete), '%d'));
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic placeholders with spread operator
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->prefix}sbr_reviews_posts
						 WHERE provider_id = %s AND post_id IN ($delete_placeholders)",
						$account_id,
						...$to_delete
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
		}
	}

	/**
	 * Sync new EDD reviews that don't exist in SBR table
	 *
	 * @since 2.5.0
	 */
	// phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- Complex but necessary
	public static function sync_new_reviews(): void
	{
		$edd_provider = new EDD();
		if (! $edd_provider->is_edd_active()) {
			return;
		}

		global $wpdb;

		$sources = SBR_Sources::sources_by_providers([ 'edd' ]);

		foreach ($sources as $source) {
			$account_id   = $source['account_id'];
			$info         = ! empty($source['info']) ? json_decode($source['info'], true) : [];
			// Multi-download sources have 'download_ids', single-download sources have 'id'
			$download_ids = $info['download_ids'] ?? [];
			if (empty($download_ids) && ! empty($info['id'])) {
				// Single-download source
				$download_ids = [ absint($info['id']) ];
			}

			if (empty($download_ids)) {
				continue;
			}

			// Get all approved comment IDs for these downloads
			$placeholders = implode(',', array_fill(0, count($download_ids), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$edd_comment_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments}
					 WHERE comment_post_ID IN ($placeholders)
					 AND comment_type = 'edd_review'
					 AND comment_approved = '1'",
					...$download_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if (empty($edd_comment_ids)) {
				continue;
			}

			// Get existing review IDs in SBR for this source
			$sbr_review_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider_id = %s",
					$account_id
				)
			);

			// Find new reviews (in EDD but not in SBR)
			$new_comment_ids = array_diff($edd_comment_ids, $sbr_review_ids);

			if (empty($new_comment_ids)) {
				continue;
			}

			// Fetch and cache new reviews
			$comment_placeholders = implode(',', array_fill(0, count($new_comment_ids), '%d'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$new_comments = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.*,
						(SELECT meta_value FROM {$wpdb->commentmeta}
						 WHERE comment_id = c.comment_ID AND meta_key = 'edd_rating') as rating,
						(SELECT meta_value FROM {$wpdb->commentmeta}
						 WHERE comment_id = c.comment_ID AND meta_key = 'edd_review_title') as review_title
					 FROM {$wpdb->comments} c
					 WHERE c.comment_ID IN ($comment_placeholders)",
					...array_values($new_comment_ids)
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if (empty($new_comments)) {
				continue;
			}

			// Normalize and cache each new review
			$normalized_reviews = $edd_provider->normalize_reviews_multi($new_comments);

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
}
