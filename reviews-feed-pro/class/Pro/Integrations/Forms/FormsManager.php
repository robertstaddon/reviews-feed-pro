<?php

/**
 * Forms Plugins Manager
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Container;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\EddReviews;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\FormidableForms;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\WpForms;
use Smashballoon\Stubs\Services\ServiceProvider;
use SmashBalloon\Reviews\Common\Util;

class FormsManager extends ServiceProvider
{
	public $forms;

	/**
	 * Register Forms Manager Hooks
	 * @return void
	 */
	public function __construct()
	{
		$this->forms[] = WpForms::class;
		$this->forms[] = FormidableForms::class;
		$this->forms[] = EddReviews::class;
	}

	/**
	 * Register Forms Manager Hooks
	 * @return void
	 */
	public function register()
	{
		$this->register_hooks();
	}

	/**
	 * Register FormsManager Hooks
	 * @return void
	 */
	public function register_hooks()
	{
		if (is_admin()) {
			add_action('admin_enqueue_scripts', [$this, 'admin_enqueues']);
			add_action('wp_ajax_sbr_feed_disconnect_form', [$this, 'disconnect_form']);
			add_action('wp_ajax_sbr_feed_connect_new_form', [$this, 'connect_new_form']);
			add_action('wp_ajax_sbr_feed_update_form_rules', [$this, 'update_form_rules']);
		}

		foreach ($this->forms as $form) {
			Container::getInstance()->get($form)->register_listeners();
		}
	}

	/**
	 * Admin JS Enqueues
	 * @return void
	 */
	public function admin_enqueues()
	{
		wp_enqueue_script(
			'sbr-admin-forms-integration',
			SBR_PLUGIN_URL . 'assets/admin/js/forms-integration.js',
			['jquery'],
			SBRVER
		);
	}

	/**
	 * Check Installed Form Plugin
	 *
	 * @return array
	 */
	public function get_form_plugins_data()
	{
		$data = [];
		foreach ($this->forms as $form) {
			array_push(
				$data,
				Container::getInstance()->get($form)->data()
			);
		}
		return $data;
	}

	/**
	 * Connect new Form to a Collection
	 *
	 * @return void
	 */
	public function connect_new_form()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!empty($_POST['collectionID']) && !empty($_POST['collectionAccountID'])) {
			$account_id = sanitize_text_field($_POST['collectionAccountID']);
			$form_info = json_decode(stripslashes($_POST['formInfo']), true);
			$form_data = SBR_Feed_Saver_Manager::sanitize_settings($form_info);

			if (!empty($form_data['id'])) {
				$this->add_form($account_id, $form_data);
			}

			self::get_current_collection_response($account_id);
		}
		wp_die();
	}


	/**
	 * DisConnect Form to a Collection
	 *
	 * @return void
	 */
	public function disconnect_form()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!empty($_POST['collectionAccountID'])) {
			$account_id = sanitize_text_field($_POST['collectionAccountID']);
			$form_info = json_decode(stripslashes($_POST['formInfo']), true);
			$form_data = SBR_Feed_Saver_Manager::sanitize_settings($form_info);

			if (!empty($form_data['id'])) {
				$this->remove_form($account_id, $form_info);
			}

			self::get_current_collection_response($account_id);
		}
		wp_die();
	}

	/**
	 * Add Form
	 *
	 * @return void
	 */
	public function add_form($account_id, $form_info)
	{
		$data = $this->get_form_data($account_id, $form_info);
		if ($data !== false) {
			if (is_null($data['form_key'])) {
				$data['connected_forms'][] = $form_info;
				ConnectedFormsManager::add_form($form_info, $account_id);
			}

			$this->update_collection($account_id, $data);
		}
	}

	/**
	 * Connect or Disconnect Form to a Collection
	 *
	 * @return void
	 */
	public function remove_form($account_id, $form_info)
	{
		$data = $this->get_form_data($account_id, $form_info);
		if ($data !== false) {
			if (!is_null($data['form_key'])) {
				array_splice(
					$data['connected_forms'],
					$data['form_key'],
					1
				);
				ConnectedFormsManager::remove_form($form_info, $account_id);
			}
			$this->update_collection($account_id, $data);
		}
	}

	/**
	 * Add Form
	 *
	 * @return void
	 */
	public function update_collection($account_id, $data)
	{
		$data['collection_info']['connected_forms'] = $data['connected_forms'];
		$update_data = [
			'id' 				=> $account_id,
			'provider' 			=> 'collection',
			'last_updated' 		=> date('Y-m-d H:i:s'),
			'info' 				=> json_encode($data['collection_info'])
		];
		SBR_Sources::update($update_data);
	}


	/**
	 * Check if Form is Connected
	 *
	 * @return boolean|array
	 */
	public function get_form_data($account_id, $form_info)
	{
		$form_info = Util::object_to_array($form_info);

		$collection = SBR_Sources::get_single_source_info([
			'id' => $account_id,
			'provider'	=> 'collection'
		]);

		if (!empty($collection)) {
			$info = json_decode($collection['info'], true);
			$connected_forms = !empty($info['connected_forms']) ? $info['connected_forms'] : [];
			$form_key = $this->check_connected_form($connected_forms, $form_info);

			return [
				'collection_info' 	=> $info,
				'connected_forms' 	=> $connected_forms,
				'form_key' 			=> $form_key
			];
		} else {
			return false;
		}
	}



	/**
	 * Check if Form is Connected
	 *
	 * @return int
	 */
	public function check_connected_form($connected_forms, $form_info)
	{
		$form_key = null;
		foreach ($connected_forms as $key => $s_form) {
			//Check if the form is already connected to the collections
			$s_form = Util::object_to_array($s_form);

			if (
				!empty($s_form['plugin']) && !empty($s_form['id']) &&
				$s_form['plugin'] === $form_info['plugin'] &&
				$s_form['id'] === $form_info['id']
			) {
				$form_key = $key;
				break;
			}
		}
		return $form_key;
	}



	/**
	 * Update & Apply Collection form Rules
	 *
	 * @return void
	 */
	public function update_form_rules()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (
			!empty($_POST['formRules']) &&
			!empty($_POST['collectionAccountID'])
		) {
			$account_id = sanitize_text_field($_POST['collectionAccountID']);

			$collection = SBR_Sources::get_single_source_info([
				'id' => $account_id,
				'provider'	=> 'collection'
			]);

			if (!empty($collection)) {
				$form_rules = json_decode(stripslashes($_POST['formRules']), true);

				$info = json_decode($collection['info'], true);
				$info['form_rules'] = $form_rules;

				$collection['info'] = $info;

				ReviewsSubmissionsRules::update_review_rules($collection['info']);


				$update_data = [
					'id' 				=> $account_id,
					'provider' 			=> 'collection',
					'last_updated' 		=> date('Y-m-d H:i:s'),
					'info' 				=>  json_encode($info)
				];
				SBR_Sources::update($update_data);
			}

			self::get_current_collection_response($account_id);
		}
		wp_die();
	}


	/**
	 * Update & Apply Collection form Rules
	 *
	 * @return void
	 */
	public static function get_current_collection_response($account_id)
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		$response = [];

		$page 				= !empty($_POST['submissionPage']) ? absint($_POST['submissionPage']) : 0;
		$archive_page 		= !empty($_POST['archivedPage']) ? absint($_POST['archivedPage']) : 0;
		$collection_page 	= !empty($_POST['collectionPageNumber']) ? absint($_POST['collectionPageNumber']) : 0;

		$response			= CollectionSubmissionReviews::get_collection_all_info($account_id, $page, $archive_page, $collection_page);
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sbr_json_encode returns safe JSON
		echo sbr_json_encode($response);
		wp_die();
	}

}
