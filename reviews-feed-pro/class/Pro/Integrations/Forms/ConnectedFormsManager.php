<?php

/**
 * Forms ConnectedFormsManager
 *
 * Create WP Option to manage the Connected Forms on Collections
 * Each form will store also all the collection ids that are using it
 * All The Connected forms will be included in a system to catch all
 * the new added reviews and store them in our separate system
 *
 */

namespace SmashBalloon\Reviews\Pro\Integrations\Forms;

use SmashBalloon\Reviews\Common\Util;
use Smashballoon\Stubs\Services\ServiceProvider;

class ConnectedFormsManager
{
	/**
	 * Connect Forms Option Name
	 *
	 * @var string
	 */
	private static $connected_forms_opt = 'sb_connected_forms';

	/**
	 * Get Connected Forms List
	 *
	 * @return array
	 */
	public static function get_forms()
	{
		return get_option(self::$connected_forms_opt, []);
	}

	/**
	 * Check if a Form is already connected
	 * And used in a collection
	 * Return false | element key
	 *
	 * @return boolean|int
	 */
	public static function check_form($form)
	{
		$form 		= Util::object_to_array($form);
		$forms 		= self::get_forms();
		$key_found 	= false;

		foreach ($forms as $key => $elem) {
			$elem = Util::object_to_array($elem);
			if (
				$form['plugin'] === $elem['plugin'] &&
				$form['id'] === $elem['id']
			) {
				$key_found = $key;
				break;
			}
		}
		return $key_found;
	}

	/**
	 * Add new form to the List
	 * If the Form is already exists
	 * Then we will update it & include the new Collection using it
	 *
	 * @return array
	 */
	public static function add_form($form, $collection_id)
	{
		$forms 		= self::get_forms();
		$form_key 	= self::check_form($form);
		$form 		= $form_key !== false ? $forms[$form_key] : $form;
		$form 		= self::add_remove_collection($form, $collection_id, 'add');

		if ($form_key === false) {
			array_push(
				$forms,
				$form
			);
			$submissions_manager = new SubmissionsManager();
			$submissions_manager->schedule_task($form);
		} else {
			$forms[$form_key] = $form;
		}

		update_option(
			self::$connected_forms_opt,
			$forms
		);

		return $forms;
	}

	/**
	 * Remove form to the List
	 * If the Form is not used in any collection we remove it
	 * If it still used in other collections,
	 * then we just remove the current Collection from the list
	 *
	 * @return array
	 */
	public static function remove_form($form, $collection_id)
	{
		$forms 		= self::get_forms();
		$form_key 	= self::check_form($form);
		$form 		= $form_key !== false ? $forms[$form_key] : $form;
		$form 		= self::add_remove_collection($form, $collection_id, 'remove');

		if (count($form['collections']) === 0) {
			unset($forms[$form_key]);
		} else {
			$forms[$form_key] = $form;
		}
		$form_id = $form['plugin'] . '-' . $form['id'] . '-';
		SubmissionsManager::delete_post_from_collection($form_id, $collection_id);
		update_option(
			self::$connected_forms_opt,
			$forms
		);

		return $forms;
	}


	/**
	 * Add Remove Collection
	 *
	 * @return array
	 */
	public static function add_remove_collection($form, $collection_id, $action = 'add')
	{
		$form = self::form_scheme($form);
		$check_collection = self::check_collection($form, $collection_id);

		if (!$check_collection && $action === 'add') {
			$form['collections'][] = $collection_id;
		} elseif ($check_collection && $action === 'remove') {
			$cl_key = array_search(
				$collection_id,
				$form['collections']
			);

			if ($cl_key !== false) {
				array_splice(
					$form['collections'],
					$cl_key,
					1
				);
			}
		}

		return $form;
	}


	/**
	 * Transform to stored Form Scheme
	 *
	 * @return array
	 */
	public static function form_scheme($form)
	{
		$collections = !empty($form['collections']) ? $form['collections'] : [];
		return [
			'id' 			=> $form['id'],
			'plugin' 		=> $form['plugin'],
			'collections' 	=> $collections,
			'bulk'			=> [
				'page' 		=> 0,
				'is_done' 	=> false
			]
		];
	}

	/**
	 * Check Collection Connected to Form
	 *
	 * @return boolean
	 */
	public static function check_collection($form, $collection_id)
	{
		if (empty($form['collections'])) {
			return false;
		}
		return in_array($collection_id, $form['collections']);
	}

	/**
	 * Get Forms That needs adding
	 * Bulk Reviews action
	 *
	 * @return boolean
	 */
	public static function get_bulk_forms()
	{
		$forms = get_option(self::$connected_forms_opt, []);
		return array_filter($forms, function ($form) {
			return !empty($form['bulk']) && $form['bulk']['is_done'] === false;
		});
	}

	/**
	 * Should Make Bulk storing for the new connect form
	 *
	 * @return boolean
	 */
	public static function check_form_bulk($form)
	{
		$forms 		= self::get_forms();
		$form_key 	= self::check_form($form);
		$form 		= $form_key !== false ? $forms[$form_key] : $form;

		return $form_key !== false && !empty($form['bulk']) && $form['bulk']['is_done'] === false && !empty($form['collections']);
	}

	/**
	 * Update Form
	 *
	 * @return array
	 */
	public static function update_form($form)
	{
		$forms 		= self::get_forms();
		$form_key 	= self::check_form($form);
		if ($form_key !== false) {
			$forms[$form_key] = $form;
		}
		update_option(
			self::$connected_forms_opt,
			$forms
		);
		return $form;
	}


	/**
	 * Check if a Form is already connected
	 * And used in a collection
	 * Return false | element key
	 *
	 * @return boolean|array
	 */
	public static function get_single_form($form)
	{
		$form 		= Util::object_to_array($form);
		$forms 		= self::get_forms();
		$connected 	= [];

		foreach ($forms as $key => $elem) {
			$elem = Util::object_to_array($elem);
			if (
				$form['plugin'] === $elem['plugin'] &&
				$form['id'] === $elem['id']
			) {
				$connected = $elem;
				break;
			}
		}
		return !empty($connected) && !empty($connected['collections']) ? $connected : false;
	}
}
