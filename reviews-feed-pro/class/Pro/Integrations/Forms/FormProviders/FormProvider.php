<?php

/**
 * Form Provider Interface
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders;

use SmashBalloon\Reviews\Pro\Integrations\Forms\ConnectedFormsManager;

class FormProvider
{
	public const FORM_PLUGIN = '';
	public const FREE_FORM_PLUGIN = '';

	/**
	 * Register Catch Listerners
	 *
	 */
	public function register_listeners()
	{
		if ($this->is_installed() && $this->is_active()) {
			$this->catch_submissions_listener();
		}
	}


	/**
	 * Is Plugin installed
	 *
	 * @param $type string
	 *
	 * @return boolean
	 */
	public function is_installed($type = 'pro')
	{
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin = $type === 'pro'
				? static::FORM_PLUGIN
				: static::FREE_FORM_PLUGIN;

		$installed_plugins = get_plugins();
		return isset($installed_plugins[$plugin]);
	}

	/**
	 * Is Plugin active
	 *
	 * @param $type string
	 *
	 * @return boolean
	 */
	public function is_active($type = 'pro')
	{
		$plugin = $type === 'pro'
				? static::FORM_PLUGIN
				: static::FREE_FORM_PLUGIN;
		return is_plugin_active($plugin);
	}


	/**
	 * Returns Plugin info (id, name, version,...)
	 * @return array
	 */
	public function plugin_info()
	{
		return [];
	}

	/**
	 * All the info needed for a form Plugin + Forms List
	 * @return array
	 */
	public function data()
	{
		$data = [
			'info' 				=> $this->plugin_info(),
			'freeVersion'		=> $this->check_free_version(),
		];

		//In case of plugin is not installed or not activated = return only basic info
		if (!$this->is_installed() || !$this->is_active()) {
			return $data;
		}

		$data = array_merge(
			$data,
			[
				'formsList' 	=> $this->forms_list(),
			]
		);

		return $data;
	}

	/**
	 * Return Possible forms list to use for Reviews Plugin
	 * @return array
	 */
	public function forms_list()
	{
		return [];
	}

	/**
	 * Catch Submissions Listeners
	 */
	public function catch_submissions_listener()
	{
	}

	/**
	 * Transform Form Review Scheme
	 *
	 * @return array
	 */
	public static function form_review_scheme($plugin, $form_id, $json_data, $data)
	{
		$submission_id = $plugin . '-' . $form_id . '-' . $data['entry_id'];
		$review = [
			'submission_id'		=> $submission_id,
			'plugin' 			=> $plugin,
			'form_id'			=> $form_id,
			'content'			=> $json_data['text'] ?? '',
			'rating'			=> $json_data['rating'] ?? 5,
			'date'				=> $data['timestamp'] ?? current_time('timestamp'),
			'json_data'			=> $json_data
		];

		return $review;
	}


	/**
	 * Check if Free version is installed & activated
	 */
	public function check_free_version()
	{
		return $this->is_installed('free') && $this->is_active('free');
	}

}
