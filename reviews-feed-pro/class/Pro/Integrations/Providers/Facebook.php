<?php

namespace SmashBalloon\Reviews\Pro\Integrations\Providers;

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Error_Reporter;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;
use SmashBalloon\Reviews\Common\Customizer\DB;

class Facebook
{
	protected $name = 'facebook';
	protected $uses_connect = true;
	protected $friendly_name = 'Facebook';
	public $source;

	/**
	* Used to Add Manual Facebook Source
	*
	* @since 1.0
	*/
	public static function get_reviews_list($page_id, $access_token)
	{
		$encryption = new Data_Encryption();

		$graph_url = 'https://graph.facebook.com/' . $page_id . '/ratings?fields=open_graph_story{id},created_time,rating,review_text,reviewer{name,id,picture},recommendation_type&limit=200&access_token=' . $encryption->maybe_decrypt($access_token);
		$response = self::remote_request($graph_url);
		self::log_facebook_error($response, $page_id, $graph_url);
		do_action('sbr_api_connect_response', $response, $graph_url);
		if (!$response || isset($response['error'])) {
			return [
				'data' => [
					'error' => $response['error']
				]
			];
		}
		$reviews = [];
		if (isset($response['data'])) {
			foreach ($response['data'] as $item) {
				$reviews[] = [
					'review_id' 	=> $item['open_graph_story']['id'] ?? '',
					'text' 			=> $item['review_text'] ?? '',
					'rating' 		=> $item['recommendation_type'],
					'time' 			=> strtotime($item['created_time']),
					'reviewer' 		=> [
							'id' 		=> $item['reviewer']['id'],
							'name' 		=> $item['reviewer']['name'],
							'avatar' 	=> $item['reviewer']['picture']['data']['url']
					],
					'provider' 		=> [
						'name' 		=> 'facebook'
					]
				];
			}
		}
		return [
			'data' => [
				'reviews' => $reviews
			]
		];
	}


	/**
	* Used to Add Manual Facebook Source
	*
	* @since 1.0
	*/
	public static function get_source_header($page_id, $access_token, $encrypt = true)
	{
		$encryption = new Data_Encryption();
		$graph_url = 'https://graph.facebook.com/v4.0/' . $page_id . '?fields=id,name,overall_star_rating,rating_count,link&access_token=' . $encryption->maybe_decrypt($access_token);
		$response = self::remote_request($graph_url);
		self::log_facebook_error($response, $page_id, $graph_url);
		do_action('sbr_api_connect_response', $response, $graph_url);
		if (!$response || isset($response['error'])) {
			return [
				'data' => [
					'error' => $response['error']
				]
			];
		}
		$review_url = $response['link'];
		if (strpos($review_url, 'reviews') === false) {
			$review_url = $review_url . "/reviews";
		}

		$source_info = [
			'data'	=> [
				'info' => [
					'id'  			=> $response['id'],
					'name' 			=> $response['name'],
					'rating' 		=> isset($response['overall_star_rating']) ? $response['overall_star_rating'] : 0,
					'total_rating' 	=> isset($response['rating_count']) ? $response['rating_count'] : 0,
					'url' 			=> $response['link'],
					'review_url' 	=> $review_url,
					'provider' 		=> 'facebook',
					'access_token' 	=> $encrypt ? $encryption->maybe_encrypt($access_token) : $access_token
				]
			]
		];
		return $source_info;
	}




	/**
	* Used to Add Manual Facebook Source
	*
	* @since 1.0
	*/
	public static function connect_manual_source($page_id, $access_token)
	{
		$response = Facebook::get_source_header($page_id, $access_token);
		if (!$response || isset($response['data']['error'])) {
			wp_send_json_error(['error' => true]);
			wp_die();
		}

		SBR_Sources::update_or_insert($response['data']['info']);
		wp_send_json_success(
			[
				'sourcesCount' => SBR_Sources::get_sources_count(),
				'sourcesList' => SBR_Sources::get_sources_list()
			]
		);
		wp_die();
	}

	/**
	* Used to Add Manual Facebook Source
	*
	* @since 1.0
	*/
	public static function remote_request($url, $args = [])
	{
		$args['timeout'] = 60;
		$response = wp_remote_get($url, $args);
		if (is_wp_error($response)) {
			return false;
		}
		$data = wp_remote_retrieve_body($response);
		return json_decode($data, true);
	}

	/**
	* Used to Add Manual Facebook Source
	*
	* @since 1.0
	*/
	public static function get_facebook_info($type, $request)
	{
		if ($type === 'sources') {
			return self::get_source_header($request['account_id'], $request['access_token']);
		} elseif ($type === 'reviews') {
			return self::get_reviews_list($request['account_id'], $request['access_token']);
		}
	}

	/**
	 * Log Facebook Error
	 *
	 * @return void
	 *
	 * @since X.X.X
	 */
	public static function log_facebook_error($response, $page_id, $graph_url)
	{
		if (!isset($response) || !isset($response['error'])) {
			return;
		}
		$reporter = new Error_Reporter();
		delete_option('sbr_dismiss_critical_notice');
		$access_token_refresh_errors = [10, 4, 200] ;
		$api_error_code = $response['error']['code'];
		$ppca_error = false;
		if (strpos($response['error']['message'], 'Public Content Access') !== false) {
			$ppca_error = true;
		}

		if (in_array((int)$api_error_code, $access_token_refresh_errors, true) && !$ppca_error) {
			$pieces = explode('access_token=', $graph_url);

			$accesstoken_parts = isset($pieces[1]) ? explode('&', $pieces[1]) : 'none';
			$accesstoken = $accesstoken_parts[0];

			$error = array(
				'accesstoken' => $accesstoken,
				'post_id' => get_the_ID(),
				'errorno' => $api_error_code
			);
			$reporter->add_error('accesstoken', $error, $page_id);
		} else {
			$reporter->add_error('api', $response, $page_id);
		}
	}


	/**
	* Logic to Convert all the Facebook Data Stored in the Database
	*
	* @since 1.0
	*/
	public static function encrypt_facebook_stored_data()
	{
		$encryption = new Data_Encryption();

		//Updating and Encrypting all Facebook Sources
		$fb_sources = DB::get_facebook_sources();
		foreach ($fb_sources as $key => $fbsource) {
			$fbsource['access_token'] = $encryption->maybe_encrypt($fbsource['access_token']);
			$fbsource['info'] = $encryption->maybe_encrypt($fbsource['info']);
			$fbsource['id'] = $fbsource['account_id'];
			SBR_Sources::update_or_insert($fbsource);
		}

		//Updating and Encrypting all Facebook Single Posts
		$fb_posts = DB::get_facebook_cached_posts();
		foreach ($fb_posts as $key => $fbpost) {
			$fbpost['json_data'] = $encryption->maybe_encrypt($fbpost['json_data']);
			$fbpost['post_content'] = $encryption->maybe_encrypt($fbpost['post_content']);
			$where = [
				'id' => $fbpost['id'],
				'provider' => 'facebook'
			];
			DB::single_post_update($fbpost, $where);
		}
	}

}
