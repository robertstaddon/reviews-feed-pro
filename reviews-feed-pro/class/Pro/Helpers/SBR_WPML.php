<?php

/**
 * WPML Integration
 *
 * @since 1.0.0
 */

namespace SmashBalloon\Reviews\Pro\Helpers;

use SmashBalloon\Reviews\Common\Util;

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

class SBR_WPML
{
	public static function should_do_wpml($settings, $localization)
	{
		if (empty($settings['sources'])) {
			return false;
		}
		$is_google = false;
		//Check if at least there is a Google Provider
		foreach ($settings['sources'] as $source) {
			if ($source['provider'] === 'google') {
				$is_google = true;
			}
		}
		return defined('ICL_SITEPRESS_VERSION') && $localization === 'wpml' && $is_google;
	}

	public static function get_current_language($localization)
	{
		if (!defined('ICL_SITEPRESS_VERSION') || $localization !== 'wpml') {
			return $localization;
		}
		$allowed_languages = Util::get_translation_languages();
		$current_lang = apply_filters('wpml_current_language', null);
		return isset($allowed_languages[$current_lang]) ? $current_lang : $localization;
	}

	public static function get_default_language($localization)
	{
		return apply_filters('wpml_default_language', null);
	}






}
