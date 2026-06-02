<?php

namespace SmashBalloon\Reviews\Pro;

use SmashBalloon\Reviews\Common\Util;
use SmashBalloon\Reviews\Common\Integrations\SBR_GDPR;

class Parser extends \SmashBalloon\Reviews\Common\Parser{
	public function get_reviewer_avatar_url($post)
	{
		$doing_gdpr = SBR_GDPR::doing_gdpr();
		if (
			!empty($post['reviewer']['avatar_local'])
			&& self::check_local_image($post['reviewer']['avatar_local'])
		) {
			return $post['reviewer']['avatar_local'];
		} else {
			if (
				!empty($post['reviewer']['avatar'])
				&& !$doing_gdpr
			) {
				return $post['reviewer']['avatar'];
			}
		}
		return SB_COMMON_ASSETS . 'sb-customizer/assets/images/avatar.jpg';
	}

	public function get_author_remote_avatar($post)
	{
		if (
			!empty($post['reviewer']['avatar_local'])
			&& self::check_local_image($post['reviewer']['avatar_local'])
			&& Util::should_store_local_images()
		) {
			return $post['reviewer']['avatar_local'];
		}
		return !empty($post['reviewer']['avatar'])
			? $post['reviewer']['avatar']
			: SB_COMMON_ASSETS . 'sb-customizer/assets/images/avatar.jpg';
	}

	public function get_media($post)
	{
		if (!empty($post['media'])) {
			return $post['media'];
		}
		return array();
	}



	public function get_media_url($media, $resolution = 150)
	{
		if (
			!empty($media['local'][$resolution])
			&& self::check_local_image($media['local'][$resolution])
			&& Util::should_store_local_images()
		) {
			return $media['local'][$resolution];
		}
		if (!empty($media['url'])) {
			return $media['url'];
		}
		return '';
	}

	public static function check_local_image($local_avatar)
	{
		if (empty($local_avatar)) {
			return false;
		}

		$folder = Util::get_upload_folder_name();
		$avatar_name = explode('/', $local_avatar);
		$avatar_name = is_array($avatar_name) ? end($avatar_name) : false;
		return $avatar_name !== false && file_exists($folder . $avatar_name);
	}
}
