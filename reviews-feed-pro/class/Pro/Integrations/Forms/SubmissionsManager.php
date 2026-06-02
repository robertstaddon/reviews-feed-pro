<?php

/**
 * Forms SubmissionsManager
 *
 * Add Reviews to the Submissions List
 * Catch Connected Forms Submission actions in (WPForms, Formidable...) & Add reviews
 * Bulk History to add reviews for legacy forms newly connected in collections
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Util;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\EddReviews;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\FormidableForms;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\WpForms;
use Smashballoon\Stubs\Services\ServiceProvider;

class SubmissionsManager extends ServiceProvider
{
	/**
	 * @var array
	 */
	public $form;

	/**
	 * Registers the Cron For storing Submissions
	 * In reviews system for connected forms
	 *
	 * @since 1.6
	 */
	public function register()
	{
		add_action("sbr_reviews_form_submissions_cron", [$this, 'init_bulk_storage']);
	}

	/**
	 * Schedule the bulk storing
	 *
	 * @param $item array
	 *
	 * @since 1.6
	 */
	public function schedule_task($item, $time = null)
	{
		$schedule_time = $time === null ? time() + 2 : $time;
		wp_schedule_single_event($schedule_time, "sbr_reviews_form_submissions_cron", [$item]);
	}

	/**
	 * Init the Bulk Storage
	 *
	 * @param $item array
	 *
	 * @since 1.6
	 */
	public function init_bulk_storage($item)
	{
		$this->form = Util::object_to_array($item);
		if (ConnectedFormsManager::check_form_bulk($this->form) === false) {
			return false;
		}
		$this->start_bulk_storage();
	}

	/**
	 * Start the bulk histroy
	 *
	 * @since 1.6
	 */
	public function start_bulk_storage()
	{
		$reviews_store = $this->get_form_reviews();
		foreach ($reviews_store as $review) {
			if (!empty($this->form['id']) && $this->form['id'] === 'all') {
				$this->form['id'] = $review['form_id'];
			}
			self::store_single_review($review, $this->form);
		}
		$reviews_number = count($reviews_store);
		$this->update_form_bulk($reviews_number);
	}

	/**
	 * Update Connect Form Bulk Storage Infpo
	 * In Case there is more that
	 *
	 * @param $count Number of stored reviews
	 *
	 * @since 1.6
	 */
	public function update_form_bulk($count)
	{
		if ($count < SBR_SUBMISSIONS_BULK_NUMBER) {
			$this->form['bulk']['is_done'] = true;
		} else {
			$this->form['bulk']['page'] = intval($this->form['bulk']['page']) + 1;
			$this->reschedule_task();
		}
		$this->form = ConnectedFormsManager::update_form($this->form);
	}


	/**
	 * ReSchedule the bulk history task
	 *
	 * @since 1.5
	 */
	public function reschedule_task()
	{
		$this->schedule_task($this->form);
	}

	/**
	 * Store single review
	 * Build the Auto Approved & Archived Collections
	 *
	 * @return void
	 */
	public static function store_single_review($review, $form)
	{
		$storage_review = self::review_storage_scheme($review, $form);
		self::db_update_or_insert($storage_review, $form);
	}

	/**
	 * Store single review
	 * Build the Auto Approved & Archived Collections
	 *
	 * @return array
	 */
	public static function review_storage_scheme($review, $form)
	{
		$collections = !empty($form['collections']) ? $form['collections'] : [];
		$auto_approved = FormRulesManager::get_auto_approve_collections($collections, $review);
		$auto_archived = FormRulesManager::get_auto_archive_collections($collections, $review);


		$review['used_in'] 		= $auto_approved;
		$review['archived_in'] 	= $auto_archived;
		$review['deleted_in'] 	= [];
		return $review;
	}


	/**
	 * Store Submitted Reviews in our System
	 * When connecting it a form to a new Collection
	 * Get the reviews list
	 *
	 * @return array
	 */
	public function get_form_reviews()
	{
		$reviews = [];
		switch ($this->form['plugin']) {
			case 'wpforms':
				$reviews = WpForms::reviews_list(
					[
						$this->form['id']
					],
					$this->form['bulk']['page'] ?? 0
				);
				break;
			case 'formidable':
				$reviews = FormidableForms::reviews_list(
					[
						$this->form['id']
					],
					$this->form['bulk']['page'] ?? 0
				);
				break;
			case 'edd':
				$reviews = EddReviews::reviews_list(
					[
						$this->form['id']
					],
					$this->form['bulk']['page'] ?? 0
				);
				break;
		}
		return $reviews;
	}

	/**
	 * DB Store or Update Review
	 * Check if the review submission exists
	 *
	 * @return void
	 */
	public static function db_update_or_insert($review, $form)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$submission_id 		= sanitize_text_field($review['submission_id']);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table name is safely constructed with esc_sql
		$sql = $wpdb->prepare(
			"SELECT * FROM $table_name
			WHERE submission_id = %s",
			$submission_id
		);
		$existing = $wpdb->get_results($sql, ARRAY_A);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		$where 			= self::get_db_where($review, $form);
		$where_format 	= self::get_db_where_format();

		$data 			= self::get_db_store_data($review, $form);
		$format 		= self::get_db_store_data_format();

		if (!empty($existing[0])) {
			$wpdb->update($table_name, $data, $where, $format, $where_format);
		} else {
			$wpdb->insert($table_name, $data, $format);
		}
		self::check_submission_usage_collection($review);
	}

	/**
	 * Check if the Submissions should be added to a used IN collection
	 * OR Archibed IN
	 *
	 * @return void
	 */
	public static function check_submission_usage_collection($review)
	{
		if (!empty($review['used_in']) && is_array($review['used_in'])) {
			$used_array = $review['used_in'];
			foreach ($used_array as $key => $collection_id) {
				$collection 			= FormRulesManager::get_collection_data($collection_id);
				CollectionSubmissionReviews::transform_and_store_review($collection, $review);
			}
		}
	}


	/**
	 * DB Get Store Data
	 *
	 * @return array
	 */
	public static function get_db_store_data($review, $form)
	{
		return [
			'plugin'			=> sanitize_text_field($form['plugin']),
			'submission_id'		=> sanitize_text_field($review['submission_id']),
			'form_id'			=> !empty($review['form_id'])
				? $review['form_id']
				: absint($form['id']),
			'rating' 			=> absint($review['rating']),
			'content' 			=> sanitize_text_field($review['content']),
			'date' 				=> date('Y-m-d H:i:s', $review['date']),
			'json_data' 		=> wp_json_encode($review['json_data']),
			'used_in' 			=> wp_json_encode($review['used_in']),
			'archived_in' 		=> wp_json_encode($review['archived_in']),
			'deleted_in' 		=> wp_json_encode($review['deleted_in'])
		];
	}

	/**
	 * DB Get Store Data
	 *
	 * @return array
	 */
	public static function get_db_store_data_format()
	{
		return [
			'%s', // Form Name
			'%s', // SubmissionId
			'%d', // FormID
			'%d', // Rating Number
			'%s', // Content
			'%s', // Date
			'%s', // Data JSON
			'%s', // Used In JSON
			'%s', // Archived In JSON
			'%s' // Deleted In JSON
		];
	}

	/**
	 * DB Get Where Data
	 *
	 * @return array
	 */
	public static function get_db_where($review, $form)
	{
		return [
			'submission_id' => sanitize_text_field($review['submission_id']),
			'plugin' 		=> sanitize_text_field($form['plugin']),
			'form_id'		=> !empty($review['form_id'])
				? $review['form_id']
				: $form['id']
		];
	}

	/**
	 * DB Get Where Data
	 *
	 * @return array
	 */
	public static function get_db_where_format()
	{
		return [
			'%s', // Submission Id
			'%s', // form plugin name
			'%d' // form id
		];
	}

	/**
	 * DB Get Store Data
	 *
	 * @return array|boolean
	 */
	public static function transform_to_review($submission, $collection)
	{
		$data = !is_array($submission['json_data']) ? json_decode($submission['json_data'], true) : $submission['json_data'];
		if (empty($data)) {
			return false;
		}

		$full_name = $data['full_name'];
		$name_array = explode(' ', $full_name);
		$first_name = !empty($name_array[0]) ? $name_array[0] : '';
		$last_name = !empty($name_array[1]) ? $name_array[1] : '';

		$review = [
			'reviewer'			=> [
				'name'			=> $full_name,
				'first_name' 	=> $first_name,
				'last_name' 	=> $last_name,
				'avatar'	=> get_avatar_url($data['email'])
			],
			'time' 				=> is_numeric($submission['date']) ? $submission['date'] :  strtotime($submission['date']),
			'rating' 			=> $submission['rating'],
			'title' 			=> isset($data['title']) ? $data['title'] : substr($submission['content'], 0, 40),
			'text'				=> $submission['content'],
			'provider_id' 		=> $collection['account_id'],
			'review_id'			=> $submission['submission_id'],
			'provider'		=> [
				'name' 	=> $submission['plugin'],
				'id' 	=> $submission['form_id']
			],
			'source'		=> [
				'id' 	=> $collection['account_id'],
				'url' 	=> ''
			],
			'media'			=> !empty($data['media']) ? $data['media'] : [],
		];

		$review['json_data'] = $review;

		return $review;
	}

	/**
	 * Delete Collection Posts when disconnecting a form
	 *
	 * @return void
	 */
	public static function delete_post_from_collection($form_id, $collection_id)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . SBR_POSTS_TABLE);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed with esc_sql
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table_name
				WHERE provider_id = %s
				AND  post_id LIKE %s
				",
				$collection_id,
				$form_id  . '%'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
