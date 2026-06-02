<?php

/**
 * Forms CollectionSubmissionReviews
 *
 * Gets the list of reviews from the connected forms
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\PostAggregator;
use SmashBalloon\Reviews\Common\Util;
use SmashBalloon\Reviews\Pro\MediaFinder;
use SmashBalloon\Reviews\Pro\SinglePostCache;
use Smashballoon\Stubs\Services\ServiceProvider;

class CollectionSubmissionReviews extends ServiceProvider
{
	private static $limit = 100;

	/**
	 * Registers Ajax Calls
	 *
	 * @since 1.6
	 */
	public function register()
	{
		if (is_admin()) {
			add_action("wp_ajax_sbr_feed_submissions_list", [$this, 'submissions_list']);
			add_action("wp_ajax_sbr_feed_add_remove_submissions", [$this, 'add_remove_collection_submissions']);
			add_action("wp_ajax_sbr_feed_archive_submissions", [$this, 'archive_collection_submissions']);
			add_action("wp_ajax_sbr_feed_delete_submissions", [$this, 'delete_collection_submissions']);
		}
	}

	/**
	 * Ajax Get Submissions List
	 * Get The Archived List too
	 *
	 * @return void
	 */
	public function submissions_list()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		$response = [];

		if (!empty($_POST['collectionAccountID'])) {
			$account_id 		= sanitize_text_field($_POST['collectionAccountID']);
			$page 				= !empty($_POST['submissionPage']) ? absint($_POST['submissionPage']) : 0;
			$archive_page 		= !empty($_POST['archivedPage']) ? absint($_POST['archivedPage']) : 0;
			$collection_page 	= !empty($_POST['collectionPageNumber']) ? absint($_POST['collectionPageNumber']) : 0;

			$response			= self::get_collection_all_info($account_id, $page, $archive_page, $collection_page);
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON output for AJAX response
		echo sbr_json_encode($response);
		wp_die();
	}


	/**
	 * Get All the collection Information
	 * Submissions | Archived Submission
	 * Counts & More
	 * @return array
	 */
	public static function get_collection_all_info($account_id, $page, $archive_page, $collection_page)
	{
		$collection = FormRulesManager::get_collection_data($account_id);

		if (!empty($collection['connected_forms'])) {
			$submissions_list 	= self::query_submissions_list($collection, $page);
			$submissions_count 	= self::query_submissions_count($collection);

			$archived_list 		= self::query_archived_list($collection, $archive_page);
			$archived_count 	= self::query_archived_count($collection);
		}

		$posts_list = PostAggregator::get_source_posts_list($account_id, $collection_page);

		return [
			'submissionsCount'   => $submissions_count ?? 0,
			'submissionsList'   => $submissions_list ?? [],
			'archivedCount'   	=> $archived_count ?? 0,
			'archivedList'   	=> $archived_list  ?? [],
			'postsList'   		=> $posts_list,
			'currentCollection'   => SBR_Sources::get_single_source_info([
				'id' => $account_id,
				'provider'	=> 'collection'
			])
		];
	}


	/**
	 * Ajax To Add or Remove submissions
	 * Inside Collections
	 *
	 * @return void
	 */
	public function add_remove_collection_submissions()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}


		if (
			!empty($_POST['collectionAccountID']) &&
			!empty($_POST['type']) &&
			!empty($_POST['IDS'])
		) {
			$account_id		 		= sanitize_text_field($_POST['collectionAccountID']);
			$action_type			= sanitize_text_field($_POST['type']);
			$selected_submissions 	= json_decode(stripslashes($_POST['IDS']));

			$collection 			= FormRulesManager::get_collection_data($account_id);

			$stored_submissions 	= ReviewsSubmissionsRules::get_submissions_by_ids($selected_submissions);


			if (!empty($stored_submissions)) {
				foreach ($stored_submissions as $key => $review) {
					if ($action_type === 'addToCollection') {
						self::query_insert_submitted_review($collection, $review);
					} elseif ($action_type === 'removeFromCollection') {
						self::query_remove_submitted_review($collection, $review);
					}
				}
				//Update the Collection Rating
				SBR_Sources::update_collection_ratings($collection['account_id']);
			}
		}

		$this->submissions_list();
	}

	/**
	 * Ajax To Archive submissions
	 * Inside Collections
	 *
	 * @return void
	 */
	public function archive_collection_submissions()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}


		if (
			!empty($_POST['collectionAccountID']) &&
			!empty($_POST['IDS'])
		) {
			$account_id		 		= sanitize_text_field($_POST['collectionAccountID']);
			$selected_submissions 	= json_decode(stripslashes($_POST['IDS']));

			$type		 			= !empty($_POST['type']) ? sanitize_text_field($_POST['type']) : 'archive';

			$collection 			= FormRulesManager::get_collection_data($account_id);
			$stored_submissions 	= ReviewsSubmissionsRules::get_submissions_by_ids($selected_submissions);

			if (!empty($stored_submissions)) {
				foreach ($stored_submissions as $key => $review) {
					if ($type === 'archive') {
						self::query_archive_submitted_review($collection, $review);
					} elseif ($type === 'unarchive') {
						self::query_unarchive_submitted_review($collection, $review);
					}
				}
				//Update the Collection Rating
				SBR_Sources::update_collection_ratings($collection['account_id']);
			}
		}

		$this->submissions_list();
	}

	/**
	 * Ajax To Delete submissions
	 * Inside Collections
	 *
	 * @return void
	 */
	public function delete_collection_submissions()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}


		if (
			!empty($_POST['collectionAccountID']) &&
			!empty($_POST['IDS'])
		) {
			$account_id		 		= sanitize_text_field($_POST['collectionAccountID']);
			$selected_submissions 	= json_decode(stripslashes($_POST['IDS']));


			$collection 			= FormRulesManager::get_collection_data($account_id);
			$stored_submissions 	= ReviewsSubmissionsRules::get_submissions_by_ids($selected_submissions);

			if (!empty($stored_submissions)) {
				foreach ($stored_submissions as $key => $review) {
					self::query_delete_submitted_review($collection, $review);
				}
				//Update the Collection Rating
				SBR_Sources::update_collection_ratings($collection['account_id']);
			}
		}

		$this->submissions_list();
	}

	/**
	 * Get Submissions List
	 *
	 * @return array
	 */
	public static function query_submissions_list($collection, $page)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		$collection_id 		= $collection['account_id'];
		$sub_form_ids 		= ReviewsSubmissionsRules::get_query_form_ids($collection);
		$ids 				= ReviewsSubmissionsRules::get_regex_ids($sub_form_ids);

		$offset = absint($page * self::$limit);
		$limit  = absint(self::$limit);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely escaped above
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table_name
					WHERE submission_id REGEXP %s
					AND NOT JSON_CONTAINS(archived_in, json_quote(%s))
					AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
					ORDER BY date desc
					LIMIT %d
					OFFSET %d",
				$ids,
				$collection_id,
				$collection_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $results;
	}

	/**
	 * Get Submissions List Count
	 *
	 * @return int
	 */
	public static function query_submissions_count($collection)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		$collection_id 		= $collection['account_id'];
		$sub_form_ids 		= ReviewsSubmissionsRules::get_query_form_ids($collection);
		$ids 				= ReviewsSubmissionsRules::get_regex_ids($sub_form_ids);


		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely escaped above
		$count =  $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table_name
					WHERE submission_id REGEXP %s
					AND NOT JSON_CONTAINS(archived_in, json_quote(%s))
					AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))",
				$ids,
				$collection_id,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return intval($count);
	}

	/**
	 * Get Archived List
	 *
	 * @return array
	 */
	public static function query_archived_list($collection, $page)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		$collection_id 		= $collection['account_id'];
		$sub_form_ids 		= ReviewsSubmissionsRules::get_query_form_ids($collection);
		$ids 				= ReviewsSubmissionsRules::get_regex_ids($sub_form_ids);

		$offset = absint($page * self::$limit);
		$limit  = absint(self::$limit);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely escaped above
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table_name
					WHERE submission_id REGEXP %s
					AND JSON_CONTAINS(archived_in, json_quote(%s))
					AND NOT JSON_CONTAINS(used_in, json_quote(%s))
					AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
					ORDER BY date desc
					LIMIT %d
					OFFSET %d",
				$ids,
				$collection_id,
				$collection_id,
				$collection_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $results;
	}

	/**
	 * Get Archived List Count
	 *
	 * @return array
	 */
	public static function query_archived_count($collection)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		$collection_id 		= $collection['account_id'];
		$sub_form_ids 		= ReviewsSubmissionsRules::get_query_form_ids($collection);
		$ids 				= ReviewsSubmissionsRules::get_regex_ids($sub_form_ids);


		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely escaped above
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table_name
					WHERE submission_id REGEXP %s
					AND JSON_CONTAINS(archived_in, json_quote(%s))
					AND NOT JSON_CONTAINS(used_in, json_quote(%s))
					AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))",
				$ids,
				$collection_id,
				$collection_id,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $count;
	}


	/**
	 * Query to Insert A Submission Review
	 *
	 * @return void
	 */
	public static function query_insert_submitted_review($collection, $submission)
	{
		// Add Collection to the UsedIn List in a Review
		ReviewsSubmissionsRules::add_auto_approved($submission['submission_id'], $collection['account_id'], '', 'single');

		//Transfrom & Store the Review in the Collection List
		self::transform_and_store_review($collection, $submission);
	}

	/**
	 * Query to Insert A Submission Review
	 *
	 * @return void
	 */
	public static function transform_and_store_review($collection, $submission)
	{
		$review_store = SubmissionsManager::transform_to_review($submission, $collection);
		$single_post_cache = new SinglePostCache($review_store, new MediaFinder($review_store['source']));
		$single_post_cache->set_provider_id($collection['account_id']);
		$single_post_cache->check_api_media();
		$single_post_cache->update_or_insert(true);

		if (isset($review_store['media']) && Util::should_store_local_images()) {
			$aggregator = new PostAggregator();
			$single_post_cache->resize_images(array(640, 150));
			$single_post_data = $single_post_cache->get_post_data();
			$single_post_storage_data = $single_post_cache->get_storage_data();
			$single_post_data = $aggregator->add_local_image_urls($single_post_data, $single_post_storage_data);
			$single_post_cache->update(
				[
					array('images_done', 1, '%d'),
					array('json_data', wp_json_encode($single_post_data), '%s')
				]
			);
		}
	}

	/**
	 * Query to Remove A Submission Review
	 *
	 * @return void
	 */
	public static function query_remove_submitted_review($collection, $submission)
	{
		ReviewsSubmissionsRules::remove_auto_approved($submission['submission_id'], $collection['account_id'], '', 'single', false);
		PostAggregator::delete_review($collection['account_id'], $submission['submission_id'], $submission['plugin']);
	}



	/**
	 * Query to Archive A Submission Review
	 *
	 * @return void
	 */
	public static function query_archive_submitted_review($collection, $submission)
	{
		ReviewsSubmissionsRules::add_auto_archived($submission['submission_id'], $collection['account_id'], '', 'single');
	}

	/**
	 * Query to UnArchive A Submission Review
	 *
	 * @return void
	 */
	public static function query_unarchive_submitted_review($collection, $submission)
	{
		ReviewsSubmissionsRules::remove_auto_archived($submission['submission_id'], $collection['account_id'], '', 'single');
	}

	/**
	 * Query to Delete A Submission Review
	 *
	 * @return void
	 */
	public static function query_delete_submitted_review($collection, $submission)
	{
		ReviewsSubmissionsRules::deleted_submission_from_collection($submission['submission_id'], $collection['account_id'], '', 'single');
	}

}
