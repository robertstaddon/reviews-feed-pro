<?php

/**
 * Class Bulk Reviews Update Pro
 *
 * @since 1.5
 */

namespace SmashBalloon\Reviews\Pro\Services\BulkUpdate;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\Services\SettingsManagerService;
use SmashBalloon\Reviews\Common\Customizer\DB;
use Smashballoon\Stubs\Services\ServiceProvider;

class Bulk_Reviews_Update extends ServiceProvider
{
	/**
	 * @var string
	 */
	public $opt_name = 'sbr_bulk_sources';

	/**
	 * @var string
	 */
	public $account_id;

	/**
	 * @var string
	 */
	public $account_provider;

	/**
	 * @var array
	 */
	public $account_info;

	/**
	 * @var string
	 */
	public $endpoint;

	/**
	 * @var array
	 */
	public $settings;

	/**
	 * @var SBRelay
	 */
	public $relay;

	/**
	 * @var array<string, mixed>|false
	 */
	public $provider;

	/**
	 * @var string
	 */
	public $cron_name;

	/**
	 * Registers the Cron Job for the Bulk
	 * Reviews history caction
	 *
	 * @since 1.5
	 */
	public function register()
	{
		add_action("sbr_reviews_bulk_cron", [$this, 'init_bulk_task']);
	}

	/**
	 * Schedule the bulk history task
	 *
	 * @param $item array
	 *
	 * @since 1.5
	 */
	public function schedule_task($item, $time = null)
	{
		$schedule_time = $time === null ? time() : $time;
		wp_schedule_single_event($schedule_time, "sbr_reviews_bulk_cron", [$item]);
	}

	/**
	 * Init the Bulk history
	 *
	 * @param $item array
	 *
	 * @since 1.5
	 */
	public function init_bulk_task($item)
	{
		$this->account_id 				= sanitize_text_field($item['source_account_id']);
		$this->account_provider 		= sanitize_text_field($item['source_provider']);
		if (!$this->should_make_call()) {
			return false;
		}
		$this->start_bulk_task();
	}

	/**
	 * Start the bulk histroy
	 *
	 * @since 1.5
	 */
	public function start_bulk_task()
	{
		$db = new DB();
		$providers = $db->source_query([
			'id'	=> $this->account_id
		]);
		$this->provider = !empty($providers[0]) ? $providers[0] : false;

		if ($this->provider !== false) {
			$this->endpoint 				= 'reviews/' . $this->account_provider;
			$settings_manager 				= new SettingsManagerService();
			$this->relay    				= new SBRelay($settings_manager);
			$this->settings    				= $settings_manager->get_settings();
			$this->provider['id'] 			= $this->provider['account_id'];
			$this->get_bulk_reviews();
		}
	}

	/**
	 * Get Bulk Reviews
	 * HTTP call & save the response
	 *
	 * @since 1.5
	 */
	public function get_bulk_reviews()
	{
		if (!$this->should_make_call()) {
			return false;
		}

		// Use source_id if available (preferred - eliminates URL encoding issues)
		// Otherwise fall back to place_id for backward compatibility with older sources
		$source_info = !empty($this->provider['info']) ? json_decode($this->provider['info'], true) : [];
		if (!empty($source_info['relay_source_id'])) {
			$args = [
				'source_id' => (int) $source_info['relay_source_id'],
				'provider'  => $this->account_info['provider'],
				'page'      => $this->account_info['page'],
				'api_key'   => $this->get_provider_key(),
				'bulk'      => true
			];
		} else {
			$args = [
				'place_id' => $this->account_info['account_id'],
				'provider' => $this->account_info['provider'],
				'page'     => $this->account_info['page'],
				'api_key'  => $this->get_provider_key(),
				'bulk'     => true
			];
		}

		if ($this->account_provider === 'google' && !empty($this->settings['localization'])) {
			$args['language'] = $this->settings['localization'];
		}

		$response = $this->relay->call($this->endpoint, $args, 'GET', true);
		$is_reviews = !empty($response['data']['reviews']);

		if ($is_reviews) {
			$next_page = $this->account_info['page'] + 1;
			$is_done = $next_page > 2;

			$reviews = $response['data']['reviews'];
			SBR_Feed_Saver_Manager::cache_single_posts_from_set($reviews, $this->provider);

			$this->update_account([
				'page' => $next_page,
				'is_done'	=> $is_done
			]);

			if (!$is_done) {
				$this->reschedule_task();
			}
			SBR_Feed_Saver_Manager::clear_plugin_cache();
		} elseif ($this->account_info['retry'] === false) {
			$this->reschedule_task();
			$this->update_account([
				'retry' => true
			]);
		} else {
			// Second consecutive empty response after retry — give up cleanly so
			// the source doesn't show "Unable to retrieve reviews history"
			// indefinitely. Without this branch the option stays at
			// {retry: true, is_done: false} forever — no UI action in the plugin
			// resets it, and no future cron tick would advance past this state.
			// Marking is_done=true ends the bulk-history loop. The hourly
			// sbr_feed_update cron continues to fetch the latest reviews via the
			// non-bulk /reviews/<provider> endpoint independently.
			$this->update_account([
				'is_done' => true
			]);
		}
	}

	/**
	 * ReSchedule the bulk history task
	 *
	 * @param $item array
	 *
	 * @since 1.5
	 */
	public function reschedule_task()
	{
		$this->schedule_task([
			'source_account_id' => $this->account_info['account_id'],
			'source_provider'	=> $this->account_info['provider']
		]);
	}
	/**
	 * Check the HTTP call
	 *
	 * @return boolean
	 *
	 * @since 1.5*
	 */
	public function should_make_call()
	{
		$accounts_list = get_option($this->opt_name, []);

		if (empty($accounts_list[$this->account_id])) {
			$this->account_info = [
				'account_id' => $this->account_id,
				'provider'	=> $this->account_provider,
				'retry'		=> false,
				'is_done' => false,
				'page'		=> 1
			];
			$accounts_list[$this->account_id] = $this->account_info;
			update_option($this->opt_name, $accounts_list);
		}

		$this->account_info = $accounts_list[$this->account_id];
		$this->cron_name = $this->create_cron_name();

		if ($this->account_info['is_done'] === true) {
			return false;
		}

		return true;
	}

	/**
	 * Udpate current Account option
	 *
	 * @param $page int, $is_done boolean
	 *
	 * @since 1.5
	 */
	public function update_account($new_values)
	{
		$accounts_list = get_option($this->opt_name, []);
		$updated_values = array_merge(
			$accounts_list[$this->account_id],
			$new_values
		);
		$accounts_list[$this->account_id] = $updated_values;
		update_option($this->opt_name, $accounts_list);
	}


	/**
	 * Create bulk CronName
	 * depending on the current account id
	 *
	 * @return string
	 *
	 * @since 1.5
	 */
	public function create_cron_name()
	{
		$accountid = preg_replace('/[^A-Za-z0-9\-]/', '', $this->account_info['account_id']);
		return $accountid . '_' . $this->account_info['provider'] . 'bulk';
	}

	/**
	 * Get Provider API key
	 * Depending on the current account provider
	 *
	 * @return string
	 *
	 * @since 1.5*
	 */
	public function get_provider_key()
	{
		$api_keys = get_option('sbr_apikeys', []);
		if (empty($api_keys[$this->account_provider])) {
			return null;
		}
		return $api_keys[$this->account_provider];
	}


	/**
	 * Check Option
	 *
	 * @param $account_id string
	 *
	 * @return boolean
	 *
	 * @since 1.5
	 */
	public function check_account_option($account_id)
	{
		$accounts_list = get_option($this->opt_name, []);
		if (!empty($accounts_list[$account_id]) && $accounts_list[$account_id]['is_done'] === true) {
			return false;
		}
		return true;
	}

	/**
	 * Get Sources that needs the Bulk History Update
	 *
	 * @return array
	 *
	 * @since 1.5
	 */
	public static function get_sources_need_history()
	{
		$api_keys 		= get_option('sbr_apikeys', []);
		$accounts_list 	= get_option('sbr_bulk_sources', []);
		$needed_sources = [];
		$providers 		= ['google','yelp'];
		$allowed_providers = [];

		foreach ($providers as $provider) {
			if (!empty($api_keys[$provider])) {
				array_push(
					$allowed_providers,
					$provider
				);
			}
		}

		if (!empty($allowed_providers)) {
			$sources 		= SBR_Sources::sources_by_providers($allowed_providers);
			foreach ($sources as $single_source) {
				$account_id = $single_source['account_id'];
				//Only add sources that were not in Bulk History
				if (empty($accounts_list[$account_id]) || !$accounts_list[$account_id]['is_done']) {
					array_push(
						$needed_sources,
						[
							'source_account_id' => $account_id,
							'source_provider'	=> $single_source['provider']
						]
					);
				}
			}
		}
		return $needed_sources;
	}

	/**
	 * Check and Schedule All needed Sources
	 *
	 * @return void
	 *
	 * @since 1.5
	 */
	public static function schedule_needed_sources_history()
	{
		$bulk_sources = Bulk_Reviews_Update::get_sources_need_history();
		$bulk_reviews = new Bulk_Reviews_Update();
		foreach ($bulk_sources as $key => $source) {
			$wait_time = $key * 300; // 5 mins between each process
			$time = time() + $wait_time;
			$bulk_reviews->schedule_task($source, $time);
		}
	}
}
