<?php

/**
 * Formidable Forms Plugin
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Pro\Integrations\Forms\ConnectedFormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Forms\SubmissionsManager;

class FormidableForms extends FormProvider
{
	public const FORM_PLUGIN = 'formidable-pro/formidable-pro.php';
	public const FREE_FORM_PLUGIN = 'formidable/formidable.php';
	public const FORM_PLUGIN_ID = 'formidable';
	public const FORM_PLUGIN_NAME = 'Formidable Forms';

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
			'link'				=> 'https://formidableforms.com/pricing/', // Link to the Pricing Page
			'version'			=> get_option('frmpro_db_version') ? get_option('frmpro_db_version') : 0,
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
		global $wpdb;
		$result = [];

		if (class_exists('FrmDb')) {
			$forms_table 	= $wpdb->prefix . 'frm_forms';
			$forms = \FrmDb::get_results($forms_table, [], 'id, form_key, name, created_at, status');

			foreach ($forms as $fForm) {
				if (strpos($fForm->form_key, 'review') !== false) {
					array_push(
						$result,
						[
							'id' 			=> absint($fForm->id),
							'name' 			=> $fForm->name,
							'date' 			=> $fForm->created_at,
							'status' 		=> $fForm->status,
							'plugin' 		=> 'formidable',
							'pluginName' 	=> 'Formidable'
						]
					);
				}
			}
		}
		return $result;
	}

	/**
	 * Query Form Field Meta Value
	 * Depending on FieldID
	 *
	 * @return array
	 */
	public static function query_meta_values($submission, $field)
	{
		global $wpdb;
		$metas_table 	= $wpdb->prefix . 'frm_item_metas';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
		$meta = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value
				FROM $metas_table
				WHERE item_id = %d
				AND field_id = %d
				",
				absint($submission['entry_id']),
				absint($field['field_id'])
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return !empty($meta) ? $meta : '';
	}

	/**
	 * Query Form Fields
	 * Depending on submissions id
	 *
	 * @return array
	 */
	public static function query_fields($submission)
	{
		global $wpdb;
		$fields_table 	= $wpdb->prefix . 'frm_fields';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
		$fields = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT field_key, id as field_id, form_id
				FROM $fields_table
				WHERE form_id = %d",
				absint($submission['form_id'])
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if (empty($fields)) {
			return [];
		}

		$result = [];
		foreach ($fields as $field) {
			$result[] =  [
				'field_key' => $field['field_key'],
				'value' => self::query_meta_values($submission, $field)
			];
		}

		return $result;
	}

	/**
	 * Get The Formidable Forms submissions List
	 * Depending on FormIDS
	 *
	 * @param array $form_ids Array of form IDs.
	 * @param int   $page     Page number.
	 * @return array
	 */
	public static function submissions_list_query($form_ids, $page)
	{
		global $wpdb;
		$items_table = $wpdb->prefix . 'frm_items';

		if (empty($form_ids) || !is_array($form_ids)) {
			return [];
		}

		// Sanitize form IDs as integers
		$form_ids = array_map('absint', $form_ids);
		$placeholders = implode(',', array_fill(0, count($form_ids), '%d'));

		$limit = absint(SBR_SUBMISSIONS_BULK_NUMBER);
		$offset = absint(max(0, $page * $limit));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table name and placeholders are safely constructed
		$query = $wpdb->prepare(
			"SELECT id as entry_id, name, item_key, form_id FROM {$items_table} WHERE form_id IN ({$placeholders}) LIMIT %d OFFSET %d",
			array_merge($form_ids, array($limit, $offset))
		);

		$submissions = $wpdb->get_results($query, ARRAY_A);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		if (empty($submissions)) {
			return [];
		}
		$result = [];
		foreach ($submissions as $submission) {
			$submission['fields'] = self::query_fields($submission);
			$result[] = $submission;
		}
		return $result;
	}

	/**
	 * Get Single Submitted Review
	 *
	 * @return array|boolean
	 */
	public static function get_single_submission($entry_id, $form_id)
	{
		global $wpdb;
		$items_table 	= $wpdb->prefix . 'frm_items';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id as entry_id, name, item_key, form_id
				FROM $items_table
				WHERE form_id = %d AND id = %d",
				absint($form_id),
				absint($entry_id)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if (empty($review)) {
			return false;
		}
		$result = $review;
		$result['fields'] = self::query_fields($review);
		return $result;
	}

	/**
	 * Reviews List from a List of Form IDs
	 *
	 * @param array $form_ids Array of form IDs.
	 * @param int   $page     Page number.
	 * @return array
	 */
	public static function reviews_list($form_ids, $page = 0)
	{
		if (empty($form_ids) || !is_array($form_ids)) {
			return [];
		}

		$submissions = self::submissions_list_query($form_ids, $page);

		$results = [];
		foreach ($submissions as $key => $review) {
			$transform_review = self::transform_scheme($review, $review['form_id']);
			if ($transform_review !== false) {
				$results[] = $transform_review;
			}
		}

		return $results;
	}

	/**
	 * Transform Formidable Scheme
	 *
	 * @return array|boolean
	 */
	public static function transform_scheme($data, $form_id)
	{
		$json_data = [];
		$fields = is_array($data["fields"]) ? $data["fields"] : [];

		if (is_array($fields)) {
			$json_data = self::get_field_value($fields);
		} else {
			return false;
		}

		return self::form_review_scheme('formidable', $form_id, $json_data, $data);
	}

	/**
	 * Get Formidable Field Value
	 *
	 * @return array
	 */
	public static function get_field_value($fields)
	{
		$json_data = [];
		foreach ($fields as $key => $s_field) {
			$field_key = $s_field['field_key'];
			switch (true) {
				case strpos($field_key, 'name') !== false:
					$json_data['full_name'] = self::get_review_name($s_field['value']);
					break;
				case strpos($field_key, 'mail') !== false:
					$json_data['email'] = $s_field['value'];
					break;
				case strpos($field_key, 'rating') !== false:
					$json_data['rating'] = intval($s_field['value']);
					break;
				case strpos($field_key, 'title') !== false:
					$json_data['title'] = $s_field['value'];
					break;
				case strpos($field_key, 'content') !== false:
					$json_data['text'] = $s_field['value'];
					break;
				case strpos($field_key, 'image') !== false:
					$media = self::extract_attached_imaged($s_field['value']);
					if (!empty($media) && $media !== false) {
						$json_data['media'] = $media;
					}
					break;
			}
		}

		return $json_data;
	}

	/**
	 * Listen to the Formidable saving completed process
	 *
	 */
	public function catch_submissions_listener()
	{
		add_action('frm_process_entry', [$this, 'process_saved_data'], 10, 4);
	}

	/**
	 * Process the form saved data
	 *
	 * @return void|boolean
	 */
	public function process_saved_data($params, $errors, $form, $args)
	{
		global $frm_vars; //Current Submitted Form info

		if (
			!empty($params['action']) &&
			!empty($params['posted_form_id']) &&
			!empty($params['id']) &&
			$params['action'] === 'create'
		) {
			$form_id = absint($params['posted_form_id']);
			//Make sure the form is Connected & at least is used in a Collection
			$form = ConnectedFormsManager::get_single_form([
				'id' 			=> $form_id,
				'plugin' 		=> 'formidable'
			]);

			$submission = self::get_single_submission($params['id'], $form_id);

			if ($form !== false && $submission !== false) {
				$transform_review = self::transform_scheme($submission, $submission['form_id']);
				SubmissionsManager::store_single_review($transform_review, $form);
			}
		}
	}

	/**
	 * Get Review Name
	 * Check if the
	 *
	 * @param array|string $value
	 * @return string
	 */
	public static function get_review_name($value)
	{
		if (
			!is_serialized($value)
			|| 'a:' !== substr($value, 0, 2)
		) {
			return $value;
		}

		if (is_callable('FrmSerializedStringParserHelper::get')) {
			$parsed = \FrmSerializedStringParserHelper::get()->parse($value);

			if (is_array($parsed)) {
				$first_name = !empty($parsed['first']) ? $parsed['first'] : '';
				$last_name = !empty($parsed['last']) ? $parsed['last'] : '';
				return $first_name . ' ' . $last_name;
			}
		}

		return $value;
	}

	public static function extract_attached_imaged($value)
	{
		if (
			!is_serialized($value)
			|| 'a:' !== substr($value, 0, 2)
		) {
			return [];
		}

		$images_list = [];
		if (is_callable('FrmSerializedStringParserHelper::get')) {
			$parsed_images = \FrmSerializedStringParserHelper::get()->parse($value);
			if (is_array($parsed_images)) {
				foreach ($parsed_images as $key => $id) {
					$is_image = wp_attachment_is_image($id);
					if ($is_image) {
						$url      = \FrmProFileField::get_file_url($id, 'full');
						array_push(
							$images_list,
							[
								'type' 	=> 'image',
								'url'  	=> $url
							]
						);
					}
				}
			}
		}
		return $images_list;
	}
}
