<?php

/**
 * Class FeedCache Pro
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Pro;

class FeedCache extends \SmashBalloon\Reviews\Common\FeedCache
{
	/**
	 * @var array
	 */
	private $wpml_data;


	/**
	 * Set WPML INFO
	 *
	 * @since 6.0
	 */
	public function set_wpml($wpml_data)
	{
		$this->wpml_data = $wpml_data;
		$this->feed_id .= $this->maybe_wpml_suffix();
	}

	/**
	 * Add suffix for WPML
	 *
	 * @return string
	 *
	 * @since 6.0
	 */
	private function maybe_wpml_suffix()
	{
		$additional_suffix = '';
		//Get & Set WPML
		if (is_array($this->wpml_data) && isset($this->wpml_data['init'])  && $this->wpml_data['init'] === true) {
			$additional_suffix .= '_' . $this->wpml_data['lang'];
		}
		return $additional_suffix;
	}

	/**
	 * Add suffix to cache keys used in the customizer
	 *
	 * @return string
	 *
	 * @since 6.0
	 */
	private function maybe_customizer_suffix()
	{
		$additional_suffix = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Used only for cache key generation
		$in_customizer     = ! empty($_POST['previewSettings']) || ( isset($_GET['page']) && $_GET['page'] === 'sbr' );

		//Get & Set WPML
		if (is_array($this->wpml_data) && isset($this->wpml_data['init'])  && $this->wpml_data['init'] === true) {
			$additional_suffix .= '_' . $this->wpml_data['lang'];
		}

		if ($in_customizer) {
			$additional_suffix .= '_CUSTOMIZER';

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Used only for cache key generation
			if (! empty($_POST['moderationShoppableMode'])) {
				$additional_suffix .= '_MODMODE';
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Used only for cache key generation
				$offset             = ! empty($_POST['moderationShoppableModeOffset']) ? intval($_POST['moderationShoppableModeOffset']) : '';
				$additional_suffix .= $offset;
			}
		}

		return $additional_suffix;
	}

}
