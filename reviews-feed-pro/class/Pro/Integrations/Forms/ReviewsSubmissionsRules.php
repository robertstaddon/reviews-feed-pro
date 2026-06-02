<?php

/**
 * Forms ReviewsSubmissionsRules
 *
 * Handle each review rule depending on the Collection Connected form
 * Update the list of collections where the rule is either
 * Auto Approved, Auto Archived or Deleted
 *
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\PostAggregator;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\EddReviews;

class ReviewsSubmissionsRules
{
	/**
	 * Update Reviews Depending
	 * on the new Applied rules
	 *
	 * @return void
	 */
	public static function update_review_rules($collection)
	{
		$sub_form_ids 		= self::get_query_form_ids($collection);
		self::apply_auto_approved_rules($collection, $sub_form_ids);
		self::apply_auto_archived_rules($collection, $sub_form_ids);
	}

	/**
	 * Apply Auto Approve Rules
	 *
	 * @param $collection Collection Data
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 * @param $collection_id collection ID
	 *
	 * @return void
	 */
	public static function apply_auto_approved_rules($collection, $sub_form_ids)
	{
		$collection_id 		= $collection['account_id'];
		$approve_rules 		= $collection['form_rules']['autoApprove'];
		$passes_rules 		= FormRulesManager::sql_passes_rule($approve_rules);
		$misses_rules 		= FormRulesManager::sql_misses_rule($approve_rules);

		if ($passes_rules !== false) {
			self::add_auto_approved($sub_form_ids, $collection_id, $passes_rules);
		}
		if ($misses_rules !== false) {
			self::remove_auto_approved($sub_form_ids, $collection_id, $misses_rules);
		}
	}

	/**
	 * Apply Auto Archive Rules
	 *
	 * @param $collection Collection Data
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function apply_auto_archived_rules($collection, $sub_form_ids)
	{
		$collection_id 			= $collection['account_id'];
		$archived_rules 		= $collection['form_rules']['autoArchive'];

		$passes_archived_rules = FormRulesManager::sql_passes_rule($archived_rules, 'archive');

		if ($passes_archived_rules !== false) {
			self::add_auto_archived($sub_form_ids, $collection_id, $passes_archived_rules);
		}
	}

	/**
	 * Add Auto Auto Approved
	 * on the new Applied rules
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function add_auto_approved($sub_form_ids, $collection_id, $custom_sql = '', $type = 'bulk')
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;

		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
					SET used_in = JSON_ARRAY_APPEND(used_in,'$', %s)
					$where_clause
					AND NOT JSON_CONTAINS(used_in, json_quote(%s))
					AND NOT JSON_CONTAINS(archived_in, json_quote(%s))
					AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
					$custom_sql",
				$collection_id,
				$ids,
				$collection_id,
				$collection_id,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ($type === 'bulk') {
			self::add_submissions_to_collection($sub_form_ids, $custom_sql, $collection_id, $type);
		}
	}

	/**
	 * Add Submissions Depending on the Rule to the Collections
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function add_submissions_to_collection($sub_form_ids, $custom_sql, $collection_id, $type)
	{
		$collection 			= FormRulesManager::get_collection_data($collection_id);
		$added_submissions 		= self::get_submissions_by_rule($sub_form_ids, $custom_sql, $type);
		if (!empty($added_submissions)) {
			foreach ($added_submissions as $key => $review) {
				CollectionSubmissionReviews::transform_and_store_review($collection, $review);
			}
			//Update the Collection Rating
			SBR_Sources::update_collection_ratings($collection['account_id']);
		}
	}

	/**
	 * Remove Submissions fom the Auto Approved
	 * Depending on rules
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function remove_auto_approved($sub_form_ids, $collection_id, $custom_sql = '', $type = 'bulk', $remove_submission = true)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;
		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
					SET used_in = JSON_REMOVE(used_in, JSON_UNQUOTE(JSON_SEARCH(used_in, 'one', %s)))
					$where_clause AND JSON_LENGTH(used_in) != 0 AND used_in != '' AND JSON_LENGTH(JSON_SEARCH(used_in, 'one', %s)) != 0
					$custom_sql",
				$collection_id,
				$ids,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ($remove_submission === true && $type === 'bulk') {
			self::remove_submissions_from_collection($sub_form_ids, $custom_sql, $collection_id, $type);
		}
	}

	/**
	 * Remove Submissions Depending on the Rule to the Collections
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function remove_submissions_from_collection($sub_form_ids, $custom_sql, $collection_id, $type)
	{
		$collection 			= FormRulesManager::get_collection_data($collection_id);
		$removed_submissions 	= self::get_submissions_by_rule($sub_form_ids, $custom_sql, $type);
		if (!empty($removed_submissions)) {
			foreach ($removed_submissions as $key => $review) {
				PostAggregator::delete_review($collection['account_id'], $review['submission_id'], $review['plugin']);
			}
			//Update the Collection Rating
			SBR_Sources::update_collection_ratings($collection['account_id']);
		}
	}

	/**
	 * Add Auto Archived
	 * on the new Applied rules
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function add_auto_archived($sub_form_ids, $collection_id, $custom_sql = '', $type = 'bulk')
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;
		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
				SET archived_in = JSON_ARRAY_APPEND(archived_in,'$', %s)
				$where_clause
				AND NOT JSON_CONTAINS(archived_in, json_quote(%s))
				AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
				$custom_sql",
				$collection_id,
				$ids,
				$collection_id,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::remove_auto_approved($sub_form_ids, $collection_id, $custom_sql, $type);
	}

	/**
	 * Add Auto Auto Archived
	 * on the new Applied rules
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function remove_auto_archived($sub_form_ids, $collection_id, $custom_sql = '', $type = 'bulk')
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;
		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
					SET archived_in = JSON_REMOVE(archived_in, JSON_UNQUOTE(JSON_SEARCH(archived_in, 'one', %s)))
					$where_clause AND JSON_LENGTH(archived_in) != 0 AND archived_in != '' AND JSON_LENGTH(JSON_SEARCH(archived_in, 'one', %s)) != 0
					$custom_sql",
				$collection_id,
				$ids,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Add Deleted In
	 * on the new Applied rules
	 *
	 * @param $sub_form_ids Submission Reviews Form ID ex : wpforms-XX-XX
	 *
	 * @return void
	 */
	public static function deleted_submission_from_collection($sub_form_ids, $collection_id, $custom_sql = '', $type = 'bulk')
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;
		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
				SET deleted_in = JSON_ARRAY_APPEND(deleted_in,'$', %s),
				archived_in = JSON_REMOVE(archived_in, JSON_UNQUOTE(JSON_SEARCH(archived_in, 'one', %s)))
				$where_clause
				AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
				$custom_sql",
				$collection_id,
				$collection_id,
				$ids,
				$collection_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Build SQL query regex
	 *
	 * @return string
	 */
	public static function get_regex_ids($sub_form_ids)
	{
		$sub_form_ids = esc_sql($sub_form_ids);
		return "^" . implode('|^', $sub_form_ids);
	}

	/**
	 * Build SQL query Foemd IDS
	 *
	 * @return array
	 */
	public static function get_query_form_ids($collection)
	{
		$forms 				= self::check_edd_all($collection['connected_forms']);
		$sub_form_ids 		= array_map(static function ($item) {
			return $item['plugin'] . '-' . $item['id'] . '-';
		}, $forms);
		return $sub_form_ids;
	}

	/**
	 * Check if ALL EDD Products are connected then
	 * Parse Product IDs instead of 'all'
	 *
	 * @param array $forms
	 */
	public static function check_edd_all($forms)
	{
		$edd_exists = array_filter($forms, function ($form) {
			return isset($form['id'], $form['plugin'])
				&& $form['id'] === 'all'
				&& $form['plugin'] === 'edd';
		});

		if (count($edd_exists) === 0) {
			return $forms;
		}
		$edd_products = EddReviews::get_edd_products();

		return array_merge($forms, $edd_products);
	}

	/**
	 * Get Submitted Reviews List By submissions_Ids
	 *
	 * @param array $submission_ids Array of submission IDs.
	 *
	 * @return array
	 */
	public static function get_submissions_by_ids($submission_ids)
	{
		if (empty($submission_ids) || !is_array($submission_ids)) {
			return [];
		}

		global $wpdb;
		$table_name = $wpdb->prefix . SBR_FORM_SUBMISSIONS;

		// Sanitize submission IDs as strings
		$submission_ids = array_map('sanitize_text_field', $submission_ids);
		$placeholders = implode(',', array_fill(0, count($submission_ids), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table name and placeholders are safely constructed
		$query = $wpdb->prepare(
			"SELECT * FROM {$table_name} WHERE submission_id IN ({$placeholders})",
			$submission_ids
		);

		$results = $wpdb->get_results($query, ARRAY_A);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		return $results;
	}


	/**
	 * Get Submitted Reviews List By Cust
	 *
	 * @param $submission_ids
	 *
	 * @return array
	 */
	public static function get_submissions_by_rule($sub_form_ids, $custom_sql, $type)
	{
		global $wpdb;
		$table_name 		= esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);
		$ids 				= $type === 'bulk' ? self::get_regex_ids($sub_form_ids) : $sub_form_ids;

		$where_clause		= $type === 'bulk' ? "WHERE submission_id REGEXP %s" : "WHERE submission_id = %s";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and where clause are safely constructed above
		$results =
		$wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				FROM $table_name
				$where_clause
				AND NOT JSON_CONTAINS(deleted_in, json_quote(%s))
				$custom_sql
				",
				$ids,
				$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $results;
	}

}
