<?php

/**
 * Class Bulk External Reviews Update
 *
 * Handles paginated fetching of reviews from external providers
 * (Airbnb, Booking.com, AliExpress) in background via WordPress cron.
 *
 * @since 2.3.0
 */

namespace SmashBalloon\Reviews\Pro\Services\BulkUpdate;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\SinglePostCache;
use SmashBalloon\Reviews\Pro\Integrations\Providers\Airbnb;
use SmashBalloon\Reviews\Pro\Integrations\Providers\AliExpress;
use SmashBalloon\Reviews\Pro\Integrations\Providers\BookingCom;
use Smashballoon\Stubs\Services\ServiceProvider;

class Bulk_External_Reviews_Update extends ServiceProvider
{
	/**
	 * Option name for storing bulk update state
	 *
	 * @var string
	 */
	public $opt_name = 'sbr_bulk_external';

	/**
	 * Current source ID being processed
	 *
	 * @var string
	 */
	public $source_id;

	/**
	 * Current provider name
	 *
	 * @var string
	 */
	public $provider;

	/**
	 * Current account/source info from state
	 *
	 * @var array
	 */
	public $account_info;

	/**
	 * Maximum pages to fetch per source (matching Google implementation)
	 */
	const MAX_PAGES = 2;

	/**
	 * Delay between page fetches in seconds
	 */
	const DELAY_BETWEEN_PAGES = 5;

	/**
	 * Delay between different sources in seconds
	 */
	const DELAY_BETWEEN_SOURCES = 300;

	/**
	 * Provider-specific pagination configurations
	 *
	 * @var array
	 */
	protected $provider_configs = [
		'airbnb' => [
			'param_name' => 'offset',
			'per_page' => 50,
			'page_calc' => 'offset', // offset = (page - 1) * per_page
			'provider_class' => Airbnb::class,
			'id_param' => 'propertyId',
		],
		'booking' => [
			'param_name' => 'page_number',
			'per_page' => 25,
			'page_calc' => 'zero_based', // page numbers start from 0 (apidojo API)
			'provider_class' => BookingCom::class,
			'id_param' => 'hotel_id',
		],
		'aliexpress' => [
			'param_name' => 'page',
			'per_page' => 20,
			'page_calc' => 'page', // direct page number
			'provider_class' => AliExpress::class,
			'id_param' => 'itemId',
		],
	];

	/**
	 * Register the cron job
	 *
	 * @since 2.3.0
	 */
	public function register()
	{
		add_action('sbr_external_reviews_bulk_cron', [$this, 'init_bulk_task']);
	}

	/**
	 * Schedule the bulk update task
	 *
	 * @param array $item Contains source_id and provider
	 * @param int|null $time Scheduled time (default: 60 seconds from now)
	 *
	 * @since 2.3.0
	 */
	public function schedule_task($item, $time = null)
	{
		$schedule_time = $time === null ? time() + 60 : $time;
		wp_schedule_single_event($schedule_time, 'sbr_external_reviews_bulk_cron', [$item]);
	}

	/**
	 * Initialize the bulk task
	 *
	 * @param array $item Contains source_id and provider
	 *
	 * @since 2.3.0
	 */
	public function init_bulk_task($item)
	{
		$this->source_id = sanitize_text_field($item['source_id']);
		$this->provider = sanitize_text_field($item['provider']);

		if (!isset($this->provider_configs[$this->provider])) {
			return false;
		}

		if (!$this->should_make_call()) {
			return false;
		}

		$this->start_bulk_task();
	}

	/**
	 * Start the bulk update task
	 *
	 * @since 2.3.0
	 */
	public function start_bulk_task()
	{
		$db = new DB();
		$sources = $db->source_query([
			'id' => $this->source_id
		]);

		if (empty($sources[0])) {
			$this->mark_as_done();
			return false;
		}

		$this->get_bulk_reviews();
	}

	/**
	 * Fetch and cache the next page of reviews
	 *
	 * Laravel proxy now returns normalized data with 'reviews' and 'info' keys.
	 *
	 * @since 2.3.0
	 */
	public function get_bulk_reviews()
	{
		if (!$this->should_make_call()) {
			return false;
		}

		$config = $this->provider_configs[$this->provider];
		$relay = new SBRelay();

		if (!$relay->isConfigured()) {
			$this->mark_as_done();
			return false;
		}

		// Build API parameters with pagination
		$params = $this->build_api_params($config);

		try {
			$response = $relay->callProvider($this->provider, $params, 'reviews', 'GET');

			// Proxy now returns normalized data with 'reviews' key
			$normalized_reviews = $response['reviews'] ?? [];

			if (!empty($normalized_reviews)) {
				// Cache reviews - already normalized by proxy
				$this->cache_reviews($normalized_reviews);

				$next_page = $this->account_info['page'] + 1;
				$is_done = $next_page > self::MAX_PAGES || count($normalized_reviews) < $config['per_page'];

				// Update state
				$this->update_account([
					'page' => $next_page,
					'is_done' => $is_done,
					'last_fetch' => current_time('mysql'),
					'reviews_fetched' => ($this->account_info['reviews_fetched'] ?? 0) + count($normalized_reviews)
				]);

				// Schedule next page if not done
				if (!$is_done) {
					$this->reschedule_task();
				}

				// Clear plugin cache
				SBR_Feed_Saver_Manager::clear_plugin_cache();
			} else {
				// No more reviews, mark as done
				$this->mark_as_done();
			}
		} catch (\Exception $e) {
			// On error, retry once then mark as done
			if (empty($this->account_info['retry'])) {
				$this->update_account(['retry' => true]);
				$this->reschedule_task();
			} else {
				$this->mark_as_done();
			}
		}
	}

	/**
	 * Build API parameters with pagination
	 *
	 * @param array $config Provider configuration
	 * @return array
	 */
	protected function build_api_params(array $config): array
	{
		$params = [
			$config['id_param'] => $this->source_id,
		];

		$page = $this->account_info['page'];

		// Calculate pagination parameter value
		if ($config['page_calc'] === 'offset') {
			// Offset-based pagination (Airbnb)
			$params[$config['param_name']] = ($page - 1) * $config['per_page'];
			$params['limit'] = $config['per_page'];
		} elseif ($config['page_calc'] === 'zero_based') {
			// Zero-based page numbers (Booking apidojo API)
			// Our internal page starts at 2, so subtract 1 to get 0-based index
			$params[$config['param_name']] = $page - 1;
		} else {
			// Page-based pagination (AliExpress)
			$params[$config['param_name']] = $page;
		}

		// Add provider-specific parameters
		if ($this->provider === 'booking') {
			$params['locale'] = 'en-gb';
			$params['sort_type'] = 'SORT_MOST_RELEVANT';
		} elseif ($this->provider === 'aliexpress') {
			$params['filter'] = 'allReviews';
		}

		return $params;
	}

	/**
	 * Cache reviews using SinglePostCache
	 *
	 * @param array $reviews Normalized reviews
	 */
	protected function cache_reviews(array $reviews): void
	{
		$providers_no_media = sbr_get_no_media_providers();

		foreach ($reviews as $review) {
			$cache = new SinglePostCache($review);
			$cache->set_provider_id($this->source_id);

			// Set images_done flag for providers without media
			if (in_array($this->provider, $providers_no_media, true)) {
				$cache->set_storage_data('images_done', 1);
			}

			$cache->resize_avatar(150);

			if (!$cache->db_record_exists()) {
				$cache->store();
			} else {
				$cache->update_single();
			}
		}
	}

	/**
	 * Reschedule the task for next page
	 *
	 * @since 2.3.0
	 */
	public function reschedule_task()
	{
		$this->schedule_task([
			'source_id' => $this->source_id,
			'provider' => $this->provider
		], time() + self::DELAY_BETWEEN_PAGES);
	}

	/**
	 * Check if we should make the API call
	 *
	 * @return bool
	 *
	 * @since 2.3.0
	 */
	public function should_make_call(): bool
	{
		$accounts_list = get_option($this->opt_name, []);
		$key = $this->get_account_key();

		if (empty($accounts_list[$key])) {
			$this->account_info = [
				'source_id' => $this->source_id,
				'provider' => $this->provider,
				'page' => 2, // Start from page 2 (page 1 fetched during source creation)
				'is_done' => false,
				'retry' => false,
				'reviews_fetched' => 0,
				'started' => current_time('mysql'),
			];
			$accounts_list[$key] = $this->account_info;
			update_option($this->opt_name, $accounts_list);
		}

		$this->account_info = $accounts_list[$key];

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
	 * @since 2.3.0
	 */
	public function update_account(array $new_values): void
	{
		$accounts_list = get_option($this->opt_name, []);
		$key = $this->get_account_key();

		$updated_values = array_merge(
			$accounts_list[$key] ?? [],
			$new_values
		);
		$accounts_list[$key] = $updated_values;
		update_option($this->opt_name, $accounts_list);
	}

	/**
	 * Mark source as done
	 *
	 * @since 2.3.0
	 */
	protected function mark_as_done(): void
	{
		$this->update_account([
			'is_done' => true,
			'completed' => current_time('mysql')
		]);
	}

	/**
	 * Get unique key for this source
	 *
	 * @return string
	 */
	protected function get_account_key(): string
	{
		return $this->provider . '_' . $this->source_id;
	}

	/**
	 * Check if source needs bulk update
	 *
	 * @param string $source_id
	 * @param string $provider
	 * @return bool
	 *
	 * @since 2.3.0
	 */
	public function check_source_needs_update(string $source_id, string $provider): bool
	{
		$accounts_list = get_option($this->opt_name, []);
		$key = $provider . '_' . $source_id;

		if (!empty($accounts_list[$key]) && $accounts_list[$key]['is_done'] === true) {
			return false;
		}
		return true;
	}

	/**
	 * Get all external provider sources that need bulk update
	 *
	 * @return array
	 *
	 * @since 2.3.0
	 */
	public static function get_sources_need_update(): array
	{
		$accounts_list = get_option('sbr_bulk_external', []);
		$needed_sources = [];
		$providers = ['airbnb', 'booking', 'aliexpress'];

		// Get all sources for external providers
		$sources = SBR_Sources::sources_by_providers($providers);

		foreach ($sources as $source) {
			$source_id = $source['account_id'];
			$provider = $source['provider'];
			$key = $provider . '_' . $source_id;

			// Only add sources that haven't completed bulk update
			if (empty($accounts_list[$key]) || !$accounts_list[$key]['is_done']) {
				$needed_sources[] = [
					'source_id' => $source_id,
					'provider' => $provider
				];
			}
		}

		return $needed_sources;
	}

	/**
	 * Schedule bulk updates for all external provider sources that need it
	 *
	 * @return void
	 *
	 * @since 2.3.0
	 */
	public static function schedule_needed_sources(): void
	{
		$bulk_sources = self::get_sources_need_update();
		$bulk_update = new Bulk_External_Reviews_Update();

		foreach ($bulk_sources as $key => $source) {
			$wait_time = $key * self::DELAY_BETWEEN_SOURCES;
			$time = time() + $wait_time;
			$bulk_update->schedule_task($source, $time);
		}
	}

	/**
	 * Reset bulk update state for a specific source
	 * Useful when user wants to re-fetch all reviews
	 *
	 * @param string $source_id
	 * @param string $provider
	 *
	 * @since 2.3.0
	 */
	public static function reset_source(string $source_id, string $provider): void
	{
		$accounts_list = get_option('sbr_bulk_external', []);
		$key = $provider . '_' . $source_id;

		if (isset($accounts_list[$key])) {
			unset($accounts_list[$key]);
			update_option('sbr_bulk_external', $accounts_list);
		}
	}

	/**
	 * Get bulk update status for a source
	 *
	 * @param string $source_id
	 * @param string $provider
	 * @return array|null
	 *
	 * @since 2.3.0
	 */
	public static function get_source_status(string $source_id, string $provider): ?array
	{
		$accounts_list = get_option('sbr_bulk_external', []);
		$key = $provider . '_' . $source_id;

		return $accounts_list[$key] ?? null;
	}

	/**
	 * Delete all external provider reviews from SBR table
	 *
	 * Removes all reviews for external providers (Airbnb, Booking, AliExpress)
	 * to allow fresh re-fetch.
	 *
	 * @since 2.3.0
	 */
	public static function delete_all_reviews(): void
	{
		global $wpdb;

		$external_providers = [ 'airbnb', 'booking', 'aliexpress' ];
		$placeholders       = implode(',', array_fill(0, count($external_providers), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders dynamically generated for IN clause
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}sbr_reviews_posts WHERE provider IN ($placeholders)",
				...$external_providers
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Reset bulk update state for ALL external provider sources
	 *
	 * Called when "Clear All Caches" is triggered to allow re-fetching
	 * of new reviews from external providers (Airbnb, Booking, AliExpress).
	 *
	 * Instead of deleting the option, this resets each source's page to 1
	 * so that ALL reviews (including new ones) are re-fetched from the beginning.
	 *
	 * @param bool $schedule_updates Whether to immediately schedule bulk updates
	 *
	 * @since 2.3.0
	 */
	public static function reset_all_sources(bool $schedule_updates = true): void
	{
		$accounts_list = get_option('sbr_bulk_external', []);

		if (! empty($accounts_list)) {
			// Reset each source to start from the beginning (page 1)
			foreach ($accounts_list as $key => $account_info) {
				$accounts_list[ $key ]['page']    = 1;
				$accounts_list[ $key ]['is_done'] = false;
				$accounts_list[ $key ]['retry']   = false;
			}
			update_option('sbr_bulk_external', $accounts_list);
		}

		// Optionally schedule bulk updates for all sources
		if ($schedule_updates) {
			self::schedule_needed_sources();
		}
	}
}
