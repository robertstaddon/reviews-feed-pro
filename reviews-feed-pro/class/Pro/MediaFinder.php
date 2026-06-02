<?php

/**
 * Class MediaFinder
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Pro;

class MediaFinder {
	/**
	 * Per-request memoization for media-search results.
	 *
	 * Why this exists: SMASH-1360 Phase 2 (round 2). Phase 9 QA on demo-wp2
	 * captured the customizer-side direct-to-Google scraping amplifier — for
	 * a page with 3 shortcodes sharing reviewers, each `search()` call hit
	 * `https://www.google.com/maps/contrib/{reviewer_id}/place/{place_id}`
	 * directly via `wp_remote_get`, producing 25 calls / 10 unique URLs =
	 * **2.5× duplication ratio**. Each AFI reviewer fetched 3 times (once per
	 * feed), each Googleplex reviewer 2 times.
	 *
	 * Unlike `RemoteRequest::fetch()`, these requests bypass the relay
	 * entirely (direct hits to google.com from the WP host), so the relay-side
	 * M4 cache from PR #84 cannot help. The dedupe must happen at the plugin
	 * boundary.
	 *
	 * Contract:
	 *   - Key = sha256(provider | primary_url) — same `(provider, contrib URL)`
	 *     within one PHP request returns the cached media array.
	 *   - Memoizes the FINAL `search()` result (the parsed media array), not
	 *     the raw HTTP response. Cheaper to store, faster to return.
	 *   - Bounded at 200 keys — typical page has up to ~50 reviewers (10 per
	 *     source × 5 sources × 1-3 feeds with overlap). Halves on overflow.
	 *   - Per-PHP-request scope. No cross-request persistence — that's a
	 *     separate fix (e.g., relay-proxied contrib endpoint).
	 *
	 * @var array<string, array>
	 */
	private static $searchMemo = [];

	/** Bound for the memo to prevent unbounded growth in long-running PHP-FPM workers. */
	private const SEARCH_MEMO_MAX_KEYS = 200;

	private $post;

	private $source;

	private $provider;

	private $primary_url;
	private $full_text_url;

	public function __construct($source)
	{
		$this->source = !empty($source['info']) ? json_decode($source['info'], true) : $source;
		$this->full_text_url = null;
	}

	public function set_post($post)
	{
		$this->post = $post;
	}

	public function set_provider($provider)
	{
		$this->provider = $provider;
	}

	public function construct_url_from_post_and_source()
	{
		switch ($this->provider) {
			case 'yelp':
				$slug = $this->parse_yelp_source_slug();
				$user_id = $this->parse_yelp_reviewer_id();
				$this->full_text_url  = $this->parse_yelp_single_review_url($slug);
				if ($user_id) {
					$maybe_image_page = 'https://www.yelp.com/biz_photos/' . $slug . '?userid=' . $user_id;
					$this->primary_url = $maybe_image_page;
				}
				break;
			case 'tripadvisor':
				$this->primary_url = $this->parse_tripadvisor_source_url();
				break;
			case 'google':
				$this->primary_url = $this->parse_google_source_url();
				break;
		}
	}

	public function search()
	{
		// SMASH-1360 Phase 2 (round 2): per-request memo on the FINAL parsed
		// media array. Same `(provider, primary_url)` within one PHP request
		// returns the cached result without re-firing `wp_remote_get` to
		// `google.com/maps/contrib/...`. Catches the cross-shortcode
		// duplication captured on demo-wp2 (25 calls / 10 unique reviewers).
		$memo_key = $this->search_memo_key();
		if ($memo_key !== null && isset(self::$searchMemo[$memo_key])) {
			return self::$searchMemo[$memo_key];
		}

		$response = $this->make_request();
		if (is_wp_error($response)) {
			return array();
		}

		$html = wp_remote_retrieve_body($response);
		$media = $this->find_media($html);

		if ($memo_key !== null) {
			// Defensive cap — typical page has <50 reviewers across all
			// shortcodes; 200 is a generous upper bound for cron flows that
			// might iterate many feeds. Halves the memo on overflow rather
			// than blanket-flushing (preserves recently-fetched entries).
			if (count(self::$searchMemo) >= self::SEARCH_MEMO_MAX_KEYS) {
				self::$searchMemo = array_slice(
					self::$searchMemo,
					(int) (self::SEARCH_MEMO_MAX_KEYS / 2),
					null,
					true
				);
			}
			self::$searchMemo[$memo_key] = $media;
		}

		return $media;
	}

	/**
	 * Build the memo key for the current MediaFinder state. Returns null when
	 * `primary_url` is empty (would have been an error anyway) — those bypass
	 * the memo and go through the existing make_request error-return path.
	 *
	 * Public so unit tests can pin the contract.
	 */
	public function search_memo_key(): ?string
	{
		if (empty($this->primary_url) || !is_string($this->primary_url)) {
			return null;
		}
		$provider = is_string($this->provider) ? $this->provider : '';

		return hash('sha256', $provider . '|' . $this->primary_url);
	}

	/**
	 * Test-only helper to flush the static memo between tests. PHPUnit doesn't
	 * reset class-level static state automatically.
	 *
	 * @internal
	 */
	public static function flush_search_memo(): void
	{
		self::$searchMemo = [];
	}

	public function make_request()
	{
		if (empty($this->primary_url)) {
			return new \WP_Error('999', 'No URL set');
		}
		$args = array(
			'timeout' => 5,
		);

		if ($this->provider === 'yelp') {
			$args['user-agent'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
		}

		return wp_remote_get($this->primary_url, $args);
	}

	public function find_media($html)
	{
		$return = array();

		libxml_use_internal_errors(true);
		//parsing begins here:
		$doc = new \DOMDocument();
		if (! empty($html)) {
			@$doc->loadHTML($html);

			switch ($this->provider) {
				case 'yelp':
					$return = $this->scrape_yelp_photos($doc);
					break;
				case 'tripadvisor':
					$return = $this->scrape_tripadvisor_photos($doc);
					break;
				case 'google':
					$return = $this->scrape_google_photos($html);
					break;
			}
		}
		libxml_clear_errors();
		libxml_use_internal_errors(false);

		return $return;
	}

	public function find_between($string, $start, $end)
	{
		$start = preg_quote($start, '/');
		$end   = preg_quote($end, '/');

		$format = '/(%s)(.*?)(%s)/';

		$pattern = sprintf($format, $start, $end);
		preg_match_all($pattern, $string, $matches);
		return $matches[2];
	}

	public function remove_google_profile_img($photos)
	{
		$images = [];
		$occurrence = array_count_values($photos);
		foreach ($occurrence as $img_link => $occ_value) {
			if ($occ_value < 3) {
				array_push($images, $img_link);
			}
		}
		return array_unique($images);
	}


	public function scrape_google_photos($html)
	{
		$return = [];
		$images_array = $this->find_between($html, '[\"https://lh5.googleusercontent.com/p/', '\\');
		if (sizeof($images_array) > 1) {
			$images_array = $this->remove_google_profile_img($images_array);
			foreach ($images_array as $s_img) {
				$return[] = [
					'type' => 'image',
					'url' => 'https://lh5.googleusercontent.com/p/' . $s_img
				];
			}
		}
		return $return;
	}


	public function scrape_tripadvisor_photos($doc)
	{
		$return = [];
		$divs = $doc->getElementsByTagName('div');
		for ($i = 0; $i < $divs->length; $i++) {
			$div = $divs->item($i);
			$maybe_review_id = $div->getAttribute('id');
			$maybe_class = $div->getAttribute('class');
			$review_id = $this->parse_tripadvisor_review_id();
			if ($review_id && (string) $maybe_review_id === 'review_' . $review_id && $maybe_class === 'reviewSelector') {
				$sub_doc = new \DOMDocument();
				@$sub_doc->loadHTML($div->C14N());
				$imgs = $sub_doc->getElementsByTagName('img');
				for ($ii = 0; $ii < $imgs->length; $ii++) {
					$img = $imgs->item($ii);
					$maybe_media_id = $img->getAttribute('data-mediaid');
					if (! empty($maybe_media_id)) {
						$photo_source = $img->getAttribute('src');
						if (strpos($photo_source, 'https://media-cdn.tripadvisor.com/') === 0) {
							$return[] = array(
								'type' => 'image',
								'url'  => str_replace('/photo-l/', '/photo-o/', $photo_source) // get the full size image
							);
						}
					}
				}
			}
		}
		return $return;
	}

	public function scrape_yelp_photos($doc)
	{
		$return = [];
		$lists = $doc->getElementsByTagName('li');
		for ($i = 0; $i < $lists->length; $i++) {
			$list = $lists->item($i);
			$maybe_photo_id = $list->getAttribute('data-photo-id');

			if (! empty($maybe_photo_id)) {
				$photo_source = 'https://s3-media0.fl.yelpcdn.com/bphoto/' . sanitize_text_field($maybe_photo_id) . '/o.jpg';
				$return[] = array(
					'type' => 'image',
					'url'  => $photo_source
				);
			}
		}
		return $return;
	}

	public function parse_yelp_source_slug()
	{
		$res = explode('/', $this->source['url']);

		$raw_slug = ! empty($res[ 4 ]) ? $res[ 4 ] : '';

		return explode('?', $raw_slug)[0];
	}

	public function parse_yelp_reviewer_id()
	{
		return ! empty($this->post['reviewer']['id']) ? $this->post['reviewer']['id'] : false;
	}

	public function parse_yelp_single_review_url($source_slug)
	{
		return empty($this->post['review_id']) ? null : "https://www.yelp.com/biz/" . $source_slug . "?hrid=" . $this->post['review_id'];
	}


	public function parse_tripadvisor_review_id()
	{
		return ! empty($this->post['review_id']) ? $this->post['review_id'] : false;
	}

	public function parse_tripadvisor_source_url()
	{
		return ! empty($this->source['url']) ? $this->source['url'] : false;
	}


	public function parse_google_source_url()
	{
		$review = $this->post;
		if (empty($review['reviewer']['id']) || empty($review['source']['id'])) {
			return null;
		}
		return 'https://www.google.com/maps/contrib/' . $review['reviewer']['id'] . '/place/' . $review['source']['id'];
	}



	public function get_full_yelp_review_text()
	{
		if (empty($this->full_text_url)) {
			return null;
		}
		$args = [
			'timeout' 		=> 5,
			'user-agent' 	=> 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
		];
		$response = wp_remote_get($this->full_text_url, $args);
		if (is_wp_error($response)) {
			return null;
		}

		$html = wp_remote_retrieve_body($response);
		$full_text =  $this->scrap_full_yelp_review_text($html);
		return !empty($full_text) && !empty($this->post['text']) && strpos($full_text, rtrim($this->post['text'], '.')) !== false ? $full_text : null;
	}

	public function scrap_full_yelp_review_text($html)
	{
		libxml_use_internal_errors(true);
		$doc = new \DOMDocument();
		if (empty($html)) {
			return null;
		}

		@$doc->loadHTML($html);
		$elements = $doc->getElementsByTagName('li');

		for ($i = 0; $i < $elements->length; $i++) {
			$element = $elements->item($i);

			if (strpos($doc->saveXML($element), $this->post['reviewer']['id']) !== false) {
				$sub_doc = new \DOMDocument();
				@$sub_doc->loadHTML($element->C14N());
				$spans = $sub_doc->getElementsByTagName('span');

				for ($j = 0; $j < $spans->length; $j++) {
					if ($spans->item($j) && $spans->item($j)->getAttribute('lang')) {
						$text = $sub_doc->savehtml($spans->item($j));
						$text = str_replace(["<br/>", "<br>"], "\n", $text);
						return strip_tags($text);
					}
				}
			}
		}
		return null;
	}
}
