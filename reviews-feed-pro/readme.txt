=== Reviews Feed Pro ===
Author: Smash Balloon
Contributors: smashballoon
Support Website: https://smashballoon/reviews-feed/
Requires at least: 4.1
Tested up to: 6.9
Stable tag: 2.6.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Reviews Feeds  allows you to display completely customizable Reviews feeds from many different providers.

== Description ==
Display **completely customizable**, **responsive** and **search engine crawlable** versions of your customer reviews on your website. Completely match the look and feel of your site with tons of customization options!

= Features =
* **Completely Customizable** - by default inherits your theme's styles
* Review feed content is **crawlable by search engines** adding SEO value to your site
* **Completely responsive and mobile optimized** - works on any screen size
* Display reviews from Google, Yelp, Facebook, and TripAdvisor

For simple step-by-step directions on how to set up the Reviews Feed Pro plugin please refer to our [setup guide](http://smashballoon.com/reviews-feed/docs/setup/ 'Reviews Feed Pro setup guide').


== Installation ==
1. Install the Reviews Feed Pro plugin by uploading the files to your web server (in the /wp-content/plugins/ directory).
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Navigate to the 'Reviews Feed' settings page to configure your Reviews and create a new feed.
4. Use the shortcode [reviews-feed feed=1] in your page, post or widget to display your feed.


For simple step-by-step directions on how to set up the Reviews Feed Pro plugin please refer to our [setup guide](http://smashballoon.com/reviews-feed/docs/setup/ 'Reviews Feed Pro setup guide').


== Changelog ==
= 2.6.0 =
* New: Easy Digital Downloads is now a first-class review source. Pick any of your EDD downloads, group several into a multi-product source, or build a feed straight from a category or tag — same wizard you already use for Google, Yelp, and the rest.
* New: EDD source icons render in the same provider-icon row as your other sources, so customers can tell at a glance which review came from your store.
* Tweak: Cleaner small-icon notice graphics — admin notification thumbnails now keep their aspect ratio instead of being stretched into a square.
* Tweak: Notification icons load reliably across the admin area; the small "Reviews Feed" thumbnails that occasionally appeared as broken images now resolve to the correct file.
* Tweak: After a Pro downgrade or after deactivating the EDD Reviews extension, your existing feeds keep displaying the reviews they already collected — both on the frontend and in the admin preview. New EDD sources can no longer be created in that state (the picker tile correctly disables itself with a clear "extension required" message). If you need to remove or replace an EDD source after a downgrade, delete it and recreate when the extension is reactivated.

= 2.5.5 =
* Fix: Background cron update optimizations — feed processing batches more efficiently, reducing Google Places API requests on sites with multiple feeds.
* Fix: Connection stability under transient server conditions such as cache events, brief deploys, and high-traffic parallel requests.
* Fix: Site URL recognition across proxy formats (Cloudflare, AWS, Nginx), www variations, and trailing-dot domain forms for consistent connectivity behind any hosting setup.
* Fix: License activation and deactivation reliability with automatic authentication token refresh on the first attempt.
* Tweak: Test Connection diagnostic clarity — distinguishes connectivity, network, and authentication states for clearer status reporting.
* Tweak: Update external links.

= 2.5.4 =
* Fix: Resolved a registration loop on multilingual sites (WPML, Polylang) where WordPress's home URL emitted different language paths across requests.
* Fix: Hardened the registration retry limiter so it correctly stops repeated requests even when the plugin successfully registers in a loop.

= 2.5.3 =
* Fix: Resolved a loop where sites that switched between http and https (for example after enabling SSL via their host) kept re-registering on every page load.
* Tweak: Added a safeguard that limits how often the plugin can retry registration when something goes wrong, so it never floods your site or our servers.

= 2.5.2 =
* Fix: Deactivating your license works again — no more "License cannot be deactivated" error.
* Fix: When your site URL changes, the plugin re-registers your license on the new URL automatically.
* Fix: Google reviews from authors with non-Latin names (Japanese, Korean, Arabic, Cyrillic, etc.) no longer disappear.
* Fix: Source address now shows under the business name for Google, Yelp, TripAdvisor, and Facebook.
* Fix: Total ratings no longer dips during a provider outage — falls back to last good count.
* Fix: Plugin self-heals on next admin load if settings get corrupted by a backup/migration tool.
* Fix: Email verification no longer loops when the email was already verified.
* Fix: Clicking an expired email verification link no longer throws an error.
* Fix: Email verification completes even if your WordPress session has expired.
* Tweak: Hardened security on the email verification flow.
* Tweak: License deactivation errors now explain the real cause (e.g. license key mismatch).

= 2.5.0 =
* New: Review Alerts - Display eye-catching review notification popups on your website to showcase customer feedback and build social proof.
* New: 4 Review Alert themes including Minimal, Minimal Dark, Light and Dark variants.
* New: Customizable display settings for Review Alerts including position, timing, initial delay, and cycle interval.
* New: Page targeting for Review Alerts - display on all pages, specific pages only, or exclude certain pages.
* New: WooCommerce page detection for intelligent Review Alert targeting.
* New: "See All Reviews" expandable view in Review Alerts loads reviews on click for better performance.
* Tweak: Added security fix with rel="noreferrer" on external links.
* Tweak: Accessibility improvements for interactive elements.
* Fix: Resolved PHP 8.1+ deprecation warning when feed settings were not an array.

= 2.4.6 =
* New: Added deactivation feedback survey to help improve the plugin.
* Fix: Improved block editor performance by eliminating unnecessary database queries on page load.

= 2.4.5 =
* Fix: Resolved international character encoding issues (æ, ø, å, etc.) in source names causing API errors.
* Fix: Improved HTML entity decoding in review content display.
* Tweak: Enhanced source identification reliability for API communications.

= 2.4.4 =
* Fix: Resolved Borlabs Cookie 3.x compatibility issue preventing consent detection.
* Fix: Improved website registration token handling for better reliability.

= 2.4.3 =
* Tweak: Improved API key handling for all review providers.
* Tweak: Saved API keys are now used when adding new sources.
* Tweak: Enhanced API communication reliability.

= 2.4.2 =
* Tweak: Plugin hardening and miscellaneous fixes.

= 2.4.1 =
* Tweak: Add official support for WordPress 6.9.

= 2.4.0 =
* New: Display reviews from your WooCommerce store as a first-class source. Select individual products, categories, or tags to showcase product reviews anywhere on your site.
* New: Full PHP 8.4 compatibility with all deprecation warnings resolved.
* New: Feed location tracking to see which pages use each feed before deletion.
* New: Pagination for feeds and sources lists in the admin for better management of large numbers of items.
* New: Weighted average calculation for multi-product WooCommerce sources review score.
* Tweak: Plugin hardening and miscellaneous fixes.
* Fix: Improved SQL query patterns to prevent incorrect product ID matching.
* Fix: Fixed spelling errors in code.
* Fix: Various bug fixes and performance improvements.

= 2.3.0 =
New - GDPR integration for Google and Yelp reviews photos.
New - Added two row carousel layout.
New - Added support for TripAdvisor languages.
New - Added support for Google sources addresses.
New - Added custom breakpoints for carousel layout.
Tweak - Improved caching behavior to ensure correct review data loads.
Tweak - Sire tokens and license system enhancements.
Fix - Fixed review images not displaying after clearing the cache.
Fix - Fixed issue that removed all posts when clearing resized images.
Fix - Plugin hardening and miscellaneous fixes.

= 2.2.0 =
* New - Display user reviews from your Easy Digital Download customers. Boost your social proof and increase conversions by displaying product reviews from [EDD](https://easydigitaldownloads.com/?utm_campaign=reviews-pro&utm_source=changelog&utm_medium=sbReviewsAnnouncement).
* Fix - Fixed an issue with the Google review translations.
* Fix - Fixed the issue that would cause the _load_textdomain_just_in_time deprecation warning.

= 2.1.0 =
* New - Added integration with the new Google Places API.

= 2.0 =
* New - Get Google and Yelp Reviews without an API key. Get weekly feed updates for Google and Yelp reviews without an API key for a limited number of sources. You can still add an API key for more frequent updates and unlimited sources.
* New - Display user reviews from form submissions on your site. Reviews submitted with either [WPForms](https://wpforms.com/?utm_campaign=reviews-free&utm_source=changelog&utm_medium=sbReviewsAnnouncement) or [Formidable Forms](https://formidableforms.com/?utm_campaign=reviews-free&utm_source=changelog&utm_medium=sbReviewsAnnouncement) can now be displayed with the Reviews Feed plugin.
* Tweak - Added additional logging to troubleshoot certain feed issues.
* Fix - Improved the reliability of the bulk history retrieving when connecting a new source.
* Fix - Additional plugin hardening.

= 1.5.0 =
* New: Get up to 100 historical reviews for a Yelp and Google Source. A one time request will be made to grab up to 100 of the most recent reviews for your sources.
* Important: The minimum PHP version is now 7.4.
* Fix: Plugin hardening.
* Fix: Fixed an issue causing the cache to not work properly. Feeds and headers would not update.
* Fix: Miscellaneous fixes and enhancements.

= 1.4.2 =
* Fix: Fixed an issue that would cause feed sources to update more frequently than intended when many feeds were created.

= 1.4.1 =
* Fix: Fixed an issue causing feeds to update more frequently than expected.

= 1.4 =
* New: Collections feature.
* Tweak: Added load more button in sources list.
* Fix: Fixed issue with the header stats not being updated.
* Fix: Miscellaneous fixes and enhancements.

= 1.3.1 =
* Tweak: Added more functionality that protects your Facebook data.

= 1.3 =
* New: Added support for showing reviews in different languages based on WPML (WordPress Multi-lingual Plugin https://wpml.org/) features. Configure this on the Language & Translation tab for the Settings page.
* New: Add a minimum and maximum character length setting to hide short or long reviews if needed. In the feed customizer, visit the Settings tab, Filters sub-tab to configure this setting.
* Tweak: A source is automatically selected when it's added in the feed creation process.
* Fix: Fixed an issue that would cause reviews to be shorter than expected.
* Fix: Fixed the text for expanding reviews.
* Fix: Fixed issues and PHP warnings that affected sites using PHP 8.1+.

= 1.2 =
* New: Added TrustPilot to our list of review providers! If you have a Plus or Elite license, you can now display reviews from any TrustPilot page.
* New: Added WordPress.org as a supported review provider! Elite license holders can show reviews from any plugin or theme in the WordPress.org repository.
* Fix: Fixed an issue causing duplicate reviews to show for Google sources under certain circumstances.
* Fix: Fixed an occasional issue of shortened text showing as a blank review with an asterisk to expand.
* Fix: Fixed the default URL to leave a review not working under some circumstances.

= 1.1 =
* New: Added support for Google locales to allow fetching reviews in any supported translation. Go to the Settings page -> Lanague & Translation tab to set a global language for your Google reviews.
* Fix: Fixed a bug with local image creating and storing that would cause the images to be recreated every time the feed refreshed.

= 1.0.1 =
* Fix: Facebook reviews were not filtering by star rating correctly.
* Fix: Connecting a TripAdvisor source would not work if using the full URL and the ID of the place was greater than 6 digits.
* Fix: Fixed some conflicts with other Smash Balloon products that would cause some visual issues with buttons and icons.
* Fix: Removing a source from the plugin will also remove it from the Reviews API to allow changing sources without an API Key if needed.

= 1.0 =
* Launched the Reviews Feed Pro plugin