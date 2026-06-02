<?php

/**
 * Forms Rules Manager
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;

class FormRulesManager
{
	/**
	 * Check Collection Auto Approve Rules
	 * In case of No rule is applied then return FALSE
	 * Returns TRUE in case of both rules are met
	 * In case of only one rule is applied the one that
	 * is not applied will return TRUE
	 *
	 * @return boolean
	 */
	public static function auto_approve_rules($rules, $review)
	{
		if (!self::check_auto_approve($rules)) {
			return false;
		}
		return 	self::passes_rating_rule($rules['autoApprove'], $review) &&
				self::passes_chars_rule($rules['autoApprove'], $review);
	}

	/**
	 * Check Collection Auto Archive Rules
	 * In case of No rule is applied then return FALSE
	 * Returns TRUE in case of both rules are met
	 * In case of only one rule is applied the one that
	 * is not applied will return TRUE
	 *
	 * @return boolean
	 */
	public static function auto_archive_rules($rules, $review)
	{
		if (!self::check_auto_archive($rules)) {
			return false;
		}

		return 	self::passes_archive_rating_rule($rules['autoArchive'], $review) &&
				self::passes_chars_rule($rules['autoArchive'], $review);
	}

	/**
	 * Checks if at lease One Auto Approve rule is applied
	 * then we can apply the rule for Reviews Submissions
	 *
	 * @return boolean
	 */
	public static function check_auto_approve($rules)
	{
		$is_rating 	= !empty($rules['autoApprove']['rating']);
		$is_chars 	= !empty($rules['autoApprove']['characters']['type']) &&
					  !empty($rules['autoApprove']['characters']['number']);
		return $is_rating || $is_chars;
	}

	/**
	 * Checks if at lease One Auto Archived rule is applied
	 * then we can apply the rule for Reviews Submissions
	 *
	 * @return boolean
	 */
	public static function check_auto_archive($rules)
	{
		$is_rating 	= !empty($rules['autoArchive']['rating']);
		$is_chars 	= !empty($rules['autoArchive']['characters']['type']) &&
					  !empty($rules['autoArchive']['characters']['number']);
		return $is_rating || $is_chars;
	}

	/**
	 * Check if Review Passes the Rating Rules
	 * Returns TRUE if the condition is met
	 * OR if the rating rule is not applied
	 *
	 * @return boolean
	 */
	public static function passes_rating_rule($rule, $review)
	{
		if (empty($rule['rating'])) {
			return true;
		}
		return $rule['rating'] <= $review['rating'];
	}

	/**
	 * Check if Review Passes the Archive Rating Rules
	 * Returns TRUE if the condition is met
	 * OR if the rating rule is not applied
	 *
	 * @return boolean
	 */
	public static function passes_archive_rating_rule($rule, $review)
	{
		if (empty($rule['rating'])) {
			return true;
		}
		return $rule['rating'] >= $review['rating'];
	}

	/**
	 * Check if Review Passes the Chars Rules
	 * Returns TRUE if the condition is met
	 * OR if the chars length rule is not applied
	 *
	 * @return boolean
	 */
	public static function passes_chars_rule($rule, $review)
	{
		if (empty($rule['characters']['type']) || empty($rule['characters']['number'])) {
			return true;
		}

		$type 				= $rule['characters']['type']; //Longer or Shorter
		$max_chars 			= intval($rule['characters']['number']);
		$review_length 		= !empty($review['content']) ? strlen($review['content']) : 0;

		return $type === 'longer' ? $review_length >= $max_chars : $review_length <= $max_chars;
	}

	/**
	 * Build an Array of the Auro Approved collections
	 *
	 * @return array
	 */
	public static function get_auto_approve_collections($collections, $review)
	{
		$result = [];
		foreach ($collections as $account_id) {
			$collection = self::get_collection_data($account_id);
			if (
				!empty($collection['form_rules']) &&
				self::auto_approve_rules($collection['form_rules'], $review) &&
				!in_array($collection['account_id'], $result)
			) {
				$result[] = $collection['account_id'];
			}
		}
		return $result;
	}

	/**
	 * Build an Array of the Auro Archived collections
	 *
	 * @return array
	 */
	public static function get_auto_archive_collections($collections, $review)
	{
		$result = [];
		foreach ($collections as $account_id) {
			$collection = self::get_collection_data($account_id);
			if (
				!empty($collection['form_rules']) &&
				self::auto_archive_rules($collection['form_rules'], $review) &&
				!in_array($collection['account_id'], $result)
			) {
				$result[] = $collection['account_id'];
			}
		}
		return $result;
	}

	/**
	 * Build an Array of the Auro Archived collections
	 *
	 * @return array
	 */
	public static function get_collection_data($account_id)
	{
		$collection = SBR_Sources::get_single_source_info([
					'id'	=> $account_id,
					'provider' => 'collection'
		]);

		return !empty($collection['info']) ? json_decode($collection['info'], true) : [];
	}



	/**
	 * Create the SQL query for the Rating & Chars Limit rules
	 * depending only on the rules enabled
	 *
	 * @return string|boolean
	 */
	public static function sql_passes_rule($rule, $type = 'approve')
	{
		$sql_query 	= '';
		$is_rating 	= !empty($rule['rating']);
		$is_chars 	= !empty($rule['characters']['type']) && !empty($rule['characters']['number']);

		if (!$is_rating && !$is_chars) {
			return false;
		}

		//Rating Sql query
		if ($is_rating) {
			$rating_operator = $type === 'approve' ? ' >= ' : ' <= ';
			$sql_query .= ' AND rating' . $rating_operator . esc_sql($rule['rating']);
		}

		//Chars Length Sql query
		if ($is_chars) {
			$operator = $rule['characters']['type'] === 'longer' ? ' >= ' : ' < ';
			$sql_query .= ' AND LENGTH(content)' . $operator . esc_sql($rule['characters']['number']);
		}

		return $sql_query;
	}

	/**
	 * Create the SQL query for the Rating rule
	 *
	 * @return string|boolean
	 */
	public static function sql_misses_rule($rule)
	{
		$sql_query = '';
		$is_rating 	= !empty($rule['rating']);
		$is_chars 	= !empty($rule['characters']['type']) && !empty($rule['characters']['number']);

		if (!$is_rating && !$is_chars) {
			return false;
		}

		//Rating Sql query
		if ($is_rating) {
			$sql_query .= 'rating < ' . esc_sql($rule['rating']);
		}

		//Chars Length Sql query
		if ($is_chars) {
			$operator = $rule['characters']['type'] === 'longer' ? ' < ' : ' >= ';
			$sql_query .= $is_rating ? ' OR ' : ''; // Add OR Operator if the rating is enabled
			$sql_query .= 'LENGTH(content) ' . $operator . esc_sql($rule['characters']['number']);
		}

		return ' AND (' . $sql_query . ')';
	}


}
