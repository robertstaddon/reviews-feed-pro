<?php

/**
 * License Manager Service
 */

namespace SmashBalloon\Reviews\Pro\Integrations;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\AuthorizationStatusCheck;
use SmashBalloon\Reviews\Common\Exceptions\RelayResponseException;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\Services\SettingsManagerService;
use SmashBalloon\Reviews\Common\Utils\AjaxUtil;
use Smashballoon\Stubs\Services\ServiceProvider;

class LicenseManagerService extends ServiceProvider
{
	private $relay;
	private $settings;
	private $status;


	public function __construct(SBRelay $relay, SettingsManagerService $settings, AuthorizationStatusCheck $status)
	{
		$this->relay = $relay;
		$this->settings = $settings;
		$this->status = $status;
	}

	public function register()
	{
		add_action('wp_ajax_sbr_activate_license', [$this, 'ajax_activate_license']);
		add_action('wp_ajax_sbr_deactivate_license', [$this, 'ajax_deactivate_license']);
		add_action('wp_ajax_sbr_test_connection', [$this, 'ajax_test_connection']);
	}

	public function ajax_activate_license()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!isset($_POST['license_key'])) {
			AjaxUtil::send_json_error('license_key, site_key are required.', 401);
		}

		$license_key = sanitize_text_field($_POST['license_key']);

		$data = [
			'license_key' => $license_key,
			'url'   => get_home_url(),
			'action' => 'activate',
			'item_name' => SBR_PLUGIN_NAME,
			'item_id' => SBR_PRODUCT_ID
		];

		// Refresh token from sbr_settings before authenticated call. RegisterWebsiteRoutine
		// or silent_reactivation may have rotated the token via update_option AFTER this
		// SBRelay was constructed, leaving the in-memory $access_token stale. Without this
		// the first call sends an empty/old Bearer → 401 → customer must click twice.
		$this->relay->refresh_access_token_from_settings();

		try {
			$response = $this->relay->call('auth/license', $data, 'POST', true);

			// One-shot retry on invalidToken: SBRelay::call's check_token_validity has
			// already rotated the token via reverify_token_via_register if the relay
			// rejected our Bearer (e.g. server-side cleanup, deployment 401, stale
			// local copy). The original response is the pre-rotation 401 — the next
			// call now uses the fresh token from sbr_settings. Without this retry,
			// customers post-migration / post-rotation must click Activate twice.
			// Bounded: at most one retry per request, no recursion.
			$is_invalid_token = is_array($response)
				&& isset($response['id'])
				&& $response['id'] === 'invalidToken';
			if ($is_invalid_token) {
				$this->relay->refresh_access_token_from_settings();
				$response = $this->relay->call('auth/license', $data, 'POST', true);
			}

			$this->settings->update_settings([
				'license_status' => isset($response['data']['license']) ? $response['data']['license'] : '',
				'license_info' => isset($response['data']['api_data']) ? $response['data']['api_data'] : '',
				'license_key' => $license_key
			]);

			$this->status->update_status([
				'last_cron_update' => time(),
				'license_info' => isset($response['data']['api_data']) ? $response['data']['api_data'] : '',
				'license_tier' => isset($response['data']['api_data']['price_id']) ? $response['data']['api_data']['price_id'] : 0
			]);

			$plugin_status = new AuthorizationStatusCheck();

			wp_send_json(
				array_merge(
					$response,
					[
						'license_status' => isset($response['data']['license']) ? $response['data']['license'] : '',
						'license_info' => isset($response['data']['api_data']) ? $response['data']['api_data'] : '',
						'license_key' => $license_key,
						'pluginStatus' => $plugin_status->get_statuses()

					]
				)
			);
		} catch (RelayResponseException $exception) {
			AjaxUtil::send_json_error($exception->getMessage(), $exception->getCode());
		}
	}

	public function ajax_deactivate_license()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!isset($_POST['license_key'])) {
			AjaxUtil::send_json_error('license_key, site_key are required.', 401);
		}

		$license_key = sanitize_text_field($_POST['license_key']);

		$data = [
			'license_key' => $license_key,
			'url' => get_home_url(),
			'action' => 'deactivate',
			'item_name' => SBR_PLUGIN_NAME,
			'item_id' => SBR_PRODUCT_ID
		];

		// Refresh token from sbr_settings before authenticated call. RegisterWebsiteRoutine
		// or silent_reactivation may have rotated the token via update_option AFTER this
		// SBRelay was constructed, leaving the in-memory $access_token stale. Without this
		// the first call sends an empty/old Bearer → 401 → customer must click twice.
		$this->relay->refresh_access_token_from_settings();

		try {
			$response = $this->relay->call('auth/license', $data, 'POST', true);

			// One-shot retry on invalidToken — symmetric with ajax_activate_license.
			// Bounded to a single retry: the retry path doesn't re-evaluate the
			// invalidToken flag, so even a persistent 401 returns the second response
			// to the caller as-is. SBRelay's reverify_attempted instance flag prevents
			// the underlying /auth/register from firing twice within this request.
			$is_invalid_token = is_array($response)
				&& isset($response['id'])
				&& $response['id'] === 'invalidToken';
			if ($is_invalid_token) {
				$this->relay->refresh_access_token_from_settings();
				$response = $this->relay->call('auth/license', $data, 'POST', true);
			}

			if (
				!empty($response['success'])
				&& $response['success'] === true
				&& !empty($response['data']['license'])
				&& $response['data']['license'] === 'deactivated'
			) {
				 $this->settings->update_settings(
					 [
					 'license_status' =>  '',
					 'license_info' => '',
					 // license_key intentionally preserved on deactivate so the customer
					 // can re-Activate without re-pasting the key. The relay-side
					 // deactivate already freed the slot; the local key is a UX-only
					 // convenience for the next reactivation click.
					 ]
				 );

				$this->status->update_status([
					'last_cron_update' => time(),
					'license_info' => '',
					'license_tier' => 0
				]);
			}

			wp_send_json($response);
		} catch (RelayResponseException $exception) {
			AjaxUtil::send_json_error($exception->getMessage(), $exception->getCode());
		}
	}

	/**
	 * "Test Connection" AJAX handler — honest health check.
	 *
	 * Pre-fix this method posted `license_key=xxx` (literal string) and an
	 * empty action to `/auth/license` with NO Authorization header, then
	 * reported `success: true` whenever the HTTP transport itself didn't
	 * fail. That meant 401 invalidToken, 422 validation error and 500
	 * server errors all rendered as "Connection successful" in the UI.
	 * Customers with stale tokens / migrated URLs / dead licenses saw a
	 * green checkmark while their site was actually broken — the recurring
	 * "license active in UI but reviews don't load" pattern documented in
	 * the SMASH-1274 incident postmortem.
	 *
	 * The replacement calls a thin `/auth/ping` endpoint (added in sb-relay
	 * PR #84) that goes through the `authorize` middleware. A 200 response
	 * means: relay reachable + bearer token recognized in `users.token` +
	 * request URL matches one of the user's registered websites. Any of
	 * those failing returns a structured error the UI can show specifically
	 * (network down vs auth invalid vs URL mismatch).
	 *
	 * Patch A reverify still applies — if the local token is stale but
	 * recoverable, SBRelay::call() will rotate it silently before this
	 * function sees the response, so a transient 401 won't show as a fail
	 * to the customer.
	 *
	 * Response shape (UI consumes `checks` for granular display while
	 * `success` stays compatible with old UI that only reads it):
	 *   {
	 *     success: bool,
	 *     checks: {
	 *       reachable: bool,           // false = network/DNS/SSL failure
	 *       auth_valid: bool,          // false = token unknown OR URL mismatch
	 *       url_match: bool,           // false specifically when discriminator==url_mismatch
	 *     },
	 *     reason: string|null,         // machine-readable: 'unreachable' / 'invalid_token' / 'url_mismatch' / null
	 *     message: string,             // i18n-ready human display
	 *   }
	 */
	public function ajax_test_connection()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error(['message' => __('Unauthorized', 'reviews-feed')], 403);
		}

		// Default `url_match` to TRUE so the unreachable / invalid_token
		// paths never falsely accuse the customer of a URL mismatch they
		// don't have. The `url_mismatch` branch explicitly flips it to
		// false (that's the only case where the relay actually told us
		// the URL was wrong); every other failure leaves it true so the
		// UI guides the customer toward the real problem (network, token
		// reconnect) instead of a phantom URL mismatch chase.
		$result = [
			'success' => false,
			'checks' => [
				'reachable'  => false,
				'auth_valid' => false,
				'url_match'  => true,
			],
			'reason'  => null,
			'message' => '',
		];

		try {
			$response = $this->relay->call(
				'auth/ping',
				['url' => get_home_url()],
				'GET',
				true
			);
		} catch (RelayResponseException $exception) {
			// Relay returned a structured error (4xx/5xx) — bearer reached
			// the server but auth/url check failed. We CAN reach the relay,
			// but the response says no. RelayResponseException in this codebase
			// extends BaseException and carries no parsed response body, so
			// discriminator-based handling cannot run from this catch — that
			// classification belongs to the non-throwing response-shape branch
			// below (where SBRelay::call actually surfaces $body['data']).
			// Here we conservatively report a generic auth failure.
			$result['checks']['reachable'] = true;
			$result['reason'] = 'invalid_token';
			$result['message'] = __(
				'Authentication failed. Try reloading the page or reconnecting the site.',
				'reviews-feed'
			);
			wp_send_json($result);
		} catch (\Throwable $e) {
			// Transport / DNS / SSL — relay not reachable from this host.
			$result['reason'] = 'unreachable';
			$result['message'] = __(
				'Could not reach Reviews Feed servers. Check the site\'s outbound network connection and try again.',
				'reviews-feed'
			);
			wp_send_json($result);
		}

		// SBRelay::call returned a parsed response (200 with success body
		// flag, OR a 4xx/5xx that didn't throw because the body was a
		// well-formed error). Walk both shapes.
		// Accept the `pong` flag at the TOP level (current /auth/ping shape:
		// `{success:true, pong:true, user_id:N}`) AND under `data` (the
		// envelope other endpoints like /auth/license use). Without the
		// fallback, if the relay's response wrapper is later refactored to
		// nest under `data`, the handler would falsely classify a healthy
		// connection as unreachable on the customer's side.
		// Extract `data` ONCE with an is_array guard so a relay payload like
		// `{success:true, data:null}` (or any non-array `data`) doesn't
		// trigger PHP 8 "array offset on null" warnings on the nested reads.
		$data = is_array($response) && isset($response['data']) && is_array($response['data'])
			? $response['data']
			: [];

		$ok = is_array($response)
			&& !empty($response['success'])
			&& (
				!empty($response['pong'])
				|| !empty($data['pong'])
			);
		if ($ok) {
			$result['success'] = true;
			$result['checks']['reachable']  = true;
			$result['checks']['auth_valid'] = true;
			$result['checks']['url_match']  = true;
			$result['message'] = __('Connection successful', 'reviews-feed');
			wp_send_json($result);
		}

		// SBRelay::call doesn't actually throw on transport failure — when
		// `wp_remote_get`/`wp_remote_post` returns a `WP_Error` the inner
		// flow logs an error and ends up returning a sparse array (often
		// just `['endpoint' => ...]`) rather than throwing. Without
		// distinguishing that from a structured relay error envelope,
		// network/DNS/SSL failures get reported as `invalid_token` —
		// misleading the customer and the support team. Detect the relay's
		// own error shape (which carries `id` and/or `discriminator`); if
		// neither is present, treat the call as unreachable instead.
		// Both reads use the pre-extracted `$data` array so a non-array
		// `$response['data']` doesn't blow up the nested read with a
		// PHP 8 warning.
		$discriminator = is_array($response)
			? ($response['discriminator'] ?? ($data['discriminator'] ?? null))
			: null;
		$error_id = is_array($response)
			? ($response['id'] ?? ($data['id'] ?? null))
			: null;

		if (! $discriminator && ! $error_id) {
			$result['reason'] = 'unreachable';
			$result['message'] = __(
				'Could not reach Reviews Feed servers. Check the site\'s outbound network connection and try again.',
				'reviews-feed'
			);
			wp_send_json($result);
		}

		// Structured relay error — surface granular outcomes. The two
		// `checks` flags ride independently:
		//   - `auth_valid` is always false here (we got an `invalidToken`
		//     family error).
		//   - `url_match` is false ONLY when the discriminator pinpoints
		//     a URL mismatch; on a plain `invalidToken` (token unknown to
		//     the relay) the URL check was never even performed, so
		//     reporting url_match=false would mislead the customer into
		//     thinking BOTH things are wrong. Setting url_match=true in
		//     that branch keeps the UI honest: the URL probably matches,
		//     they just need a fresh token via reconnect.
		$result['checks']['reachable'] = true;
		if ($discriminator === 'url_mismatch') {
			$result['checks']['url_match'] = false;
			$result['reason'] = 'url_mismatch';
			$result['message'] = __(
				'Site URL does not match the registered domain. If you migrated this site, reconnect it from the License Key panel.',
				'reviews-feed'
			);
		} else {
			$result['checks']['url_match'] = true;
			$result['reason'] = 'invalid_token';
			$result['message'] = __(
				'Authentication failed. Try reloading the page or reconnecting the site.',
				'reviews-feed'
			);
		}
		wp_send_json($result);
	}
}
