<?php

/**
 * Summary of namespace SmashBalloon\Reviews\Pro\Utils
 */

namespace SmashBalloon\Reviews\Pro\Utils;

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;

/**
 * Summary of FreeRetriever
 */
class FreeRetriever	extends \SmashBalloon\Reviews\Common\Utils\FreeRetriever
{
	/**
	 * Should Make API Call
	 * Return true in case we can make API Call
	 * Logic 1 : Current Provider has API Key
	 * Logic 2 : NO API Key + First time retrieving Reviews
	 *
	 * @return boolean
	 */
	public function check_api_call($provider, $provider_id)
	{
		//Return True if its Not Google/Yelp
		if (!in_array($provider, self::$providers)) {
			return true;
		}

		//Return true Provider has API Key
		if (!empty($this->api_keys[$provider])) {
			return true;
		}
		//Check only one update
		$should_limit = $this->limit_review_api_call($provider, $provider_id);
		return $should_limit === false;
	}

	/**
	 * Should Make API Call
	 *
	 * @return boolean
	*/
	public function limit_review_api_call($provider, $provider_id)
	{

		//Yelp Sources Number
		$yelp_sources = !empty($this->settings['providerInfo']['yelp']['sourcesNumber'])
			? $this->settings['providerInfo']['yelp']['sourcesNumber']
			: 0;

		//Google Sources Number
		$google_sources = !empty($this->settings['providerInfo']['google']['sourcesNumber'])
			? $this->settings['providerInfo']['google']['sourcesNumber']
			: 0;
		//Reviews Already Fetched for this Source
		$already_fetched = SBR_Sources::already_fetched_week($provider, $provider_id);
		if ($already_fetched) {
			return true;
		}

		return false;
	}
}
