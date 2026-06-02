<?php

/**
 * Class SB_Data_Manager
 *
 * @since X.X
*/

namespace SmashBalloon\Reviews\Pro;

use SmashBalloon\Reviews\Common\Customizer\DB;
//use CustomFacebookFeed\CFF_Resizer;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;
use SmashBalloon\Reviews\Pro\Integrations\Providers\Facebook;

if (!defined('ABSPATH')) {
	exit;
}

class SB_Data_Manager
{
	/**
	 * Key and salt to use for remote encryption.
	 *
	 * @var string
	 *
	 * @since X.X
	 */
	private $key_salt;

	/**
	 * Start manager
	 *
	 * @since X.X
	 */
	public function init()
	{
		$this->hooks();
	}
	/**
	 * Hook into certain features of the plugin and AJAX calls
	 *
	 * @since X.X
	 */
	public function hooks()
	{
		add_action('sbr_before_display_reviews', [$this, 'update_last_used']);
		add_action('sbr_before_display_reviews', [$this, 'check']);
		add_action('sb_reviews_twicedaily', [$this, 'maybe_delete_old_data']);
	}

	/**
	 * To avoid a database update every page load, the check
	 * is done once a day
	 *
	 * @since X.X
	 */
	public function update_last_used()
	{
		$statuses = $this->get_statuses();
		// if this hasn't been updated in the last hour
		if ($statuses['last_used'] < sbr_get_current_time() - 3600) {
			// update the last used time
			$statuses['last_used'] = sbr_get_current_time();
			$this->update_statuses($statuses);
		}
	}

	/**
	 * Update data manager status
	 *
	 * @param array $statuses
	 *
	 * @since X.X
	 */
	public function update_statuses($statuses)
	{
		$sbr_statuses_option = get_option('sbr_statuses', []);
		$sbr_statuses_option['data_manager'] = $statuses;
		update_option('sbr_statuses', $sbr_statuses_option);
	}

	/**
	 * Reset the data manager
	 *
	 * @since X.X
	 */
	public function reset()
	{
		$sbr_statuses_option = get_option('sbr_statuses', []);
		$sbr_statuses_option['data_manager'] = $this->defaults();
		update_option('sbr_statuses', $sbr_statuses_option);
	}

	/**
	 * Default values for manager
	 *
	 * @return array
	 *
	 * @since X.X
	 */
	public function defaults()
	{
		return array(
			'last_used' => sbr_get_current_time() - DAY_IN_SECONDS,
			'num_db_updates' => 0
		);
	}

	/**
	 * Data manager statuses
	 *
	 * @return array
	 *
	 * @since X.X
	 */
	public function get_statuses()
	{
		$sbr_statuses_option = get_option('sbr_statuses', []);
		$return = isset($sbr_statuses_option['data_manager']) ? $sbr_statuses_option['data_manager'] : $this->defaults();
		return $return;
	}

	/**
	 * Delete feed caches
	 *
	 *
	 * @since X.X
	 */
	public function delete_caches()
	{
		DB::clear_facebook_feed_posts();
		DB::clear_facebook_sources();
	}
}
