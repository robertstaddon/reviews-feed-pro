<?php

/**
 * WpForms Plugin
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Pro\Integrations\Forms\ConnectedFormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Forms\SubmissionsManager;

class WpForms extends FormProvider
{
	public const FORM_PLUGIN = 'wpforms/wpforms.php';
	public const FREE_FORM_PLUGIN = 'wpforms-lite/wpforms.php';
	public const FORM_PLUGIN_ID = 'wpforms';
	public const FORM_PLUGIN_NAME = 'WPForms';

	/**
	 * Returns Plugin info (id, name, version,...)
	 * @return array
	 */
	public function plugin_info()
	{
		$is_active 		= $this->is_active();
		$is_installed 	= $this->is_installed();
		return [
			'id' 				=> self::FORM_PLUGIN_ID,
			'name' 				=> self::FORM_PLUGIN_NAME,
			'link'				=> 'https://wpforms.com/pricing/', // Link to the Pricing Page
			'version'			=> defined('WPFORMS_VERSION') ? WPFORMS_VERSION : 0,
			'is_active'			=> $is_active,
			'is_installed'		=> $is_installed
		];
	}

	/**
	 * Return Possible forms list to use for Reviews Plugin
	 *
	 * @return array
	 */
	public function forms_list()
	{
		$postForms = get_posts(
			[
				'post_type' => [
					'wpforms'
				],
				'numberposts' => -1,
			]
		);

		$result = [];
		foreach ($postForms as $pForm) {
			array_push(
				$result,
				[
					'id' 			=> $pForm->ID,
					'name' 			=> $pForm->post_title,
					'date' 			=> $pForm->post_date,
					'status' 		=> $pForm->post_status,
					'plugin' 		=> 'wpforms',
					'pluginName' 	=> 'WPForms'
				]
			);
		}
		return $result;
	}


	/**
	 * Transform WpForms Scheme
	 *
	 * @return array|boolean
	 */
	public static function transform_scheme($data, $form_id)
	{
		$json_data = [];
		$fields = json_decode($data["fields"], true);

		if (is_array($fields)) {
			$json_data = self::get_field_value($fields);
		} else {
			return false;
		}
		return self::form_review_scheme('wpforms', $form_id, $json_data, $data);
	}


	/**
	 * Get WP Form Field Value
	 *
	 * @return array
	 */
	public static function get_field_value($fields)
	{
		$json_data = [];
		foreach ($fields as $key => $s_field) {
			switch ($s_field['type']) {
				case 'name':
					$json_data['full_name'] = $s_field['value'];
					break;
				case 'email':
					$json_data['email'] = $s_field['value'];
					break;
				case 'rating':
					$json_data['rating'] = intval($s_field['value']);
					break;
				case 'text':
					$json_data['title'] = $s_field['value'];
					break;
				case 'textarea':
					$json_data['text'] = $s_field['value'];
					break;
				case 'file-upload':
					$media = self::extract_attached_imaged($s_field['value_raw']);
					if (!empty($media) && $media !== false) {
						$json_data['media'] = $media;
					}
					break;
			}
		}

		return $json_data;
	}

	public static function extract_attached_imaged($images = [])
	{
		if (empty($images)) {
			return false;
		}
		$images_list = [];
		foreach ($images as $img) {
			//Make sure the attached media is an image
			if (
				!empty($img['value'])
				&& strpos($img['type'], 'image') !== false
			) {
				array_push(
					$images_list,
					[
						'type' 	=> 'image',
						'url'  	=> $img['value']
					]
				);
			}
		}
		return $images_list;
	}


	/**
	 * Reviews List from a List of Form IDs
	 *
	 * @return array
	 */
	public static function reviews_list($form_ids, $page = 0)
	{
		global $wpdb;

		$entries_table = $wpdb->prefix . 'wpforms_entries';

		if (empty($form_ids)) {
			return [];
		}

		// Sanitize form IDs as integers
		$form_ids = array_map('absint', $form_ids);
		$placeholders = implode(',', array_fill(0, count($form_ids), '%d'));

		$limit = absint(SBR_SUBMISSIONS_BULK_NUMBER);
		$offset = absint(max(0, $page * $limit));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table name and placeholders are safely constructed
		$query = $wpdb->prepare(
			"SELECT * FROM {$entries_table} WHERE form_id IN ({$placeholders}) LIMIT %d OFFSET %d",
			array_merge($form_ids, array($limit, $offset))
		);

		$db_data = $wpdb->get_results($query, ARRAY_A);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared


		$results = [];
		foreach ($db_data as $key => $review) {
			$transform_review = self::transform_scheme($review, $review['form_id']);
			if ($transform_review !== false) {
				$results[] = $transform_review;
			}
		}

		return $results;
	}


	/**
	 * Get Single Submitted Review
	 *
	 * @return array|boolean
	 */
	public static function get_single_submission($entry_id, $form_id)
	{
		global $wpdb;
		$entries_table 	= $wpdb->prefix . 'wpforms_entries';
		$entry_id 		= esc_sql($entry_id);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT *
				FROM $entries_table
				WHERE form_id = %d AND entry_id = %d",
				$form_id,
				$entry_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return !empty($review) ? self::transform_scheme($review, $form_id) : false;
	}


	/**
	 * Listen to the WpFroms saving completed process
	 *
	 */
	public function catch_submissions_listener()
	{
		add_action('wpforms_process_entry_saved', [$this, 'process_saved_data'], 10, 4);
	}

	/**
	 * Process the form saved data
	 *
	 * @return void|boolean
	 */
	public function process_saved_data($fields, $entry, $form_data, $entry_id)
	{
		if (
			!empty($entry['id']) &&
			!empty($entry['submit']) &&
			$entry['submit'] === 'wpforms-submit'
		) {
			$form_id = absint($entry['id']);
			//Make sure the form is Connected & at least is used in a Collection
			$form = ConnectedFormsManager::get_single_form([
				'id' 			=> $form_id,
				'plugin' 		=> 'wpforms'
			]);

			$submission = self::get_single_submission($entry_id, $form_id);


			if ($form !== false && $submission !== false) {
				SubmissionsManager::store_single_review($submission, $form);
			}
		}
	}


}
