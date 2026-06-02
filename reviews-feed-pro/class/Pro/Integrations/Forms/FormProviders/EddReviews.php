<?php

/**
 * EddReviews Plugin
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders;

if (! defined('ABSPATH')) {
	exit;
}
use SmashBalloon\Reviews\Pro\Integrations\Forms\ConnectedFormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Forms\SubmissionsManager;

class EddReviews extends FormProvider
{
	public const FORM_PLUGIN = 'edd-reviews/edd-reviews.php';
	public const FORM_REVIEW_EXTENSION = 'edd-reviews/edd-reviews.php';
	public const FORM_PLUGIN_ID = 'edd';
	public const FORM_PLUGIN_NAME = 'Easy Digital Downloads';
	public const SBR_EDD_INTEGRATION_TYPE = 'all';

	/**
	 * Is Plugin installed
	 *
	 * @return boolean
	 */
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

		$installed_plugins = get_plugins();

		return isset($installed_plugins[ self::FORM_PLUGIN ], $installed_plugins[ self::FORM_REVIEW_EXTENSION ]);
	}

	/**
	 * Is Plugin active
	 *
	 * @return boolean
	 */
	public function is_active($type = 'pro')
	{
		return is_plugin_active(self::FORM_PLUGIN)
			&& is_plugin_active(self::FORM_REVIEW_EXTENSION);
	}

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
			'link'				=> 'https://easydigitaldownloads.com/pricing/', // Link to the Pricing Page
			'version'			=> defined('EDD_VERSION') ? EDD_VERSION : 0,
			'is_active'			=> $is_active,
			'is_installed'		=> $is_installed
		];
	}

	/**
	 * Return Possible forms list to use for Reviews Plugin
	 * In this case, we will return the list of available Products
	 *
	 * @return array
	 */
	public function forms_list()
	{
		if (self::SBR_EDD_INTEGRATION_TYPE === 'all') {
			return [
				[
					'id' 			=> 'all',
					'name' 			=> __('EDD Reviews', 'reviews-feed'),
					'date' 			=> time(),
					'status' 		=> 'published',
					'plugin' 		=> 'edd',
					'pluginName' 	=> 'Easy Digital Downloads'
				]
			];
		}

		return self::get_edd_products();
	}

	/**
	 * Get a List of all EDD PRODUCTS
	 *
	 * @return array
	 */
	public static function get_edd_products()
	{
		$postForms = get_posts(
			[
				'post_type' => [
					'download'
				],
				'numberposts' => -1,
			]
		);

		$result = [];
		foreach ($postForms as $pForm) {
			$result[] = [
				'id'         => $pForm->ID,
				'name'       => $pForm->post_title,
				'date'       => $pForm->post_date,
				'status'     => $pForm->post_status,
				'plugin'     => 'edd',
				'pluginName' => 'Easy Digital Downloads'
			];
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
		$entries_table = $wpdb->prefix . 'comments';
		$meta_table = $wpdb->prefix . 'commentmeta';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safely constructed from $wpdb->prefix
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.*,
				(SELECT cm.meta_value FROM $meta_table cm WHERE cm.comment_id = c.comment_ID AND cm.meta_key = 'edd_rating') as rating,
				(SELECT cm.meta_value FROM $meta_table cm WHERE cm.comment_id = c.comment_ID AND cm.meta_key = 'edd_review_title') as review_title
				FROM $entries_table c
				WHERE c.comment_ID = %d
				AND c.comment_approved = 1
				AND c.comment_type = 'edd_review'",
				$entry_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$review['entry_id'] = $entry_id;
		$review['timestamp'] = strtotime($review['comment_date']);
		return self::transform_scheme($review, $form_id);
	}

	/**
	 * Get Reviews List
	 *
	 * @param array $form_ids
	 * @param int $page
	 * @return array
	 */
	public static function reviews_list($form_ids, $page = 0)
	{
		global $wpdb;

		$entries_table = $wpdb->prefix . 'comments';
		$meta_table = $wpdb->prefix . 'commentmeta';

		$where_ids_clause = '';

		if ($form_ids[0] !== 'all') {
			$form_ids = esc_sql($form_ids);
			if (empty($form_ids)) {
				return [];
			}
			$ids = "'" . implode('\', \'', $form_ids) . "'";
			$where_ids_clause = ' c.comment_post_ID IN (' . $ids . ') AND ';
		}

		$limit = absint(SBR_SUBMISSIONS_BULK_NUMBER);
		$offset = absint(max(0, $page * $limit));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and values are safely constructed/sanitized
		$db_data = $wpdb->get_results(
			"SELECT c.*,
				(SELECT cm.meta_value FROM $meta_table cm WHERE cm.comment_id = c.comment_ID AND cm.meta_key = 'edd_rating') as rating,
				(SELECT cm.meta_value FROM $meta_table cm WHERE cm.comment_id = c.comment_ID AND cm.meta_key = 'edd_review_title') as review_title
			FROM $entries_table c
			LEFT JOIN $meta_table cm ON c.comment_ID = cm.comment_id
			WHERE $where_ids_clause c.comment_approved = 1
			AND c.comment_type = 'edd_review'
			GROUP BY c.comment_ID
			LIMIT $limit
			OFFSET $offset;",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$results = [];
		foreach ($db_data as $key => $review) {
			$review['entry_id'] = $review['comment_ID'];
			$review['form_id'] = $review['comment_post_ID'];
			$review['timestamp'] = strtotime($review['comment_date']);
			$results[] = self::transform_scheme($review, $review['comment_post_ID']);
		}
		return $results;
	}

	/**
	 * Transform EddReviews Scheme
	 *
	 * @return array|boolean
	 */
	public static function transform_scheme($data, $form_id)
	{
		if (!is_array($data)) {
			return false;
		}
		$json_data = self::get_field_value($data);
		$form_id = $form_id === 'all'
			? absint($data['comment_post_ID'])
			: $form_id;

		return self::form_review_scheme('edd', $form_id, $json_data, $data);
	}

	/**
	 * Get Field Value
	 *
	 * @param array $data Raw comment data from database
	 * @return array
	 */
	public static function get_field_value($data)
	{
		return [
			'full_name' 	=> $data['comment_author'],
			'email' 		=> $data['comment_author_email'],
			'rating' 		=> intval($data['rating']),
			'title' 		=> $data['review_title'],
			'text' 			=> $data['comment_content']
		];
	}

	/**
	 * Listen to the EDD Reviews saving completed process
	 */
	public function catch_submissions_listener()
	{
		add_action('edd_reviews_after_insert_review', [$this, 'process_saved_data'], 10, 3);
	}

	/**
	 * Process the review saved data
	 *
	 * @param int $comment_id The ID of the review comment
	 * @param array $review_data The review data
	 * @param int $download_id The download ID
	 * @return void|boolean
	 */
	public function process_saved_data($review_id, $review_data)
	{

		$form_id = self::SBR_EDD_INTEGRATION_TYPE === 'all' ? 'all' : absint($review_data['comment_post_ID']);

		// Make sure the form is Connected & at least is used in a Collection
		$form = ConnectedFormsManager::get_single_form([
			'id'        => $form_id,
			'plugin'    => 'edd'
		]);

		$submission = self::get_single_submission($review_id, $form_id);

		if ($form !== false && $submission !== false) {
			$submission['form_id'] = absint($review_data['comment_post_ID']);
			SubmissionsManager::store_single_review($submission, $form);
		}
	}
}
