<?php

/*
Plugin Name: Reviews Feed Pro
Plugin URI: https://smashballoon.com/reviews-feed
Description: Reviews Feeds  allows you to display completely customizable Reviews feeds from many different providers.
Version: 2.6.0
Author: Smash Balloon
Author URI: https://smashballoon.com/
Text Domain: reviews-feed
Domain Path: /languages
*/

/*
Copyright 2024  Smash Balloon  (email: hey@smashballoon.com)
This program is paid software; you may not redistribute it under any
circumstances without the expressed written consent of the plugin author.
This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
*/

if (! defined('ABSPATH')) {
	exit;
}

$sbr_download_id = 1369549; // 1722768, 1722779, 1722784
$sbr_download_name = "Reviews Feed Pro";  // Updated automatically by the bundler

if (!defined('SBRVER')) {
	define('SBRVER', '2.6.0');
}
if (! defined('SBR_PLUGIN_NAME')) {
	define('SBR_PLUGIN_NAME', $sbr_download_name); // *!* Update Plugin Name at top of file*!*
}
if (! defined('SBR_PRODUCT_ID')) {
	define('SBR_PRODUCT_ID', $sbr_download_id); // 1722768, 1722779, 1722784
}
if (!defined('SBR_PLUGIN_BASENAME')) {
	define('SBR_PLUGIN_BASENAME', plugin_basename(__FILE__));
}

if (!defined('SBR_PRO')) {
	define('SBR_PRO', true);
}

if (!defined('SBR_PLUGIN_DIR')) {
	define('SBR_PLUGIN_DIR', plugin_dir_path(__FILE__));
}

//Form Submission
if (!defined('SBR_FORM_SUBMISSIONS')) {
	define('SBR_FORM_SUBMISSIONS', 'sbr_form_submissions');
}
if (!defined('SBR_SUBMISSIONS_BULK_NUMBER')) {
	define('SBR_SUBMISSIONS_BULK_NUMBER', 100);
}
if (defined('SBR_LITE')) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- OTH check requires no nonce
	if (isset($_POST['oth'])) {
		return;
	} else {
		wp_die("Please deactivate the free version of the Reviews Feed plugin before activating this version.<br /><br />Back to the WordPress <a href='" . esc_url(get_admin_url(null, 'plugins.php')) . "'>Plugins page</a>.");
	}
}

require_once trailingslashit(SBR_PLUGIN_DIR) . 'bootstrap.php';


if (! class_exists('\ReviewsFeed\EDD_SL_Plugin_Updater')) {
	// load custom updater
	include dirname(__FILE__) . '/EDD_SL_Plugin_Updater.php';
}
function sb_reviews_plugin_updater()
{
	// retrieve license key from the DB
	$settings = get_option('sbr_settings', array());
	if (! is_array($settings)) {
		$settings = array();
	}

	$sbr_license_key = ! empty($settings['license_key']) ? trim($settings['license_key']) : '';

	// setup the updater
	$edd_updater = new ReviewsFeed\EDD_SL_Plugin_Updater(
		SBR_STORE_URL,
		__FILE__,
		array(
			'version'   => SBRVER,                   // current version number
			'license'   => $sbr_license_key,        // license key
			'item_name' => SBR_PLUGIN_NAME,         // name of this plugin
			'author'    => 'Smash Balloon'          // author of this plugin
		)
	);
}
add_action('admin_init', 'sb_reviews_plugin_updater', 0);
