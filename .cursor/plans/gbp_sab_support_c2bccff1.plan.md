---
name: GBP SAB Support
overview: Add Google Business Profile (GBP) OAuth as a second Google connection path in Reviews Feed Pro, bypassing the Places API so service-area businesses without physical addresses can connect. Reviews are fetched directly from WordPress via the Business Profile APIs, following the same architecture Facebook uses for Graph API.
todos:
  - id: gcp-setup
    content: Document wp-config constants and Google Cloud OAuth/API setup requirements
    status: pending
  - id: gbp-provider
    content: Create GoogleBusinessProfile OAuth, Client, and Provider classes with review normalization
    status: pending
  - id: feed-routing
    content: Route gbp_oauth Google sources in Feed.php; update delete-source and bulk-update handling
    status: pending
  - id: admin-ui
    content: Build Settings tab UI (connect button, location picker, connected sources list) + customizer notice
    status: pending
  - id: ajax-hooks
    content: Register AJAX handlers and OAuth callback in new GoogleBusinessProfileService
    status: pending
  - id: testing
    content: Test SAB connection, review display, token refresh, and coexistence with Places sources
    status: pending
isProject: false
---

# Google Business Profile (SAB) Support Plan

## Problem and constraint

Today, Google sources in this plugin always go through Smash Balloon’s relay with a **Place ID**:

```722:755:reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php
				default:
					$relay_args['place_id'] = isset($data['providerIdUrl']) ? self::get_place_id($data['providerIdUrl']) : 'XXX';
					$relay_args['check_api_key'] = true;
					break;
			// ...
				case 'google':
					$google = new Google($relay);
					$settings = wp_parse_args(get_option('sbr_settings', []), sbr_plugin_settings_defaults());
					$relay_args['language'] = $settings['localization'];
					$info = $google->getSourcesInfo($relay_args);
```

Service-area businesses (SABs) are often **not indexed in Places API**, so this path fails with `invalidLocation`. Maps URLs like the one in the email also fail because [`get_place_id()`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php) naively takes the last URL segment (e.g. `@30.2134616,-85.7366054,11z`), not a Place ID.

**Scope chosen:** plugin-only fork with direct GBP API calls (Facebook-style), plus a WordPress-native admin UI (no relay or customizer rebuild).

---

## Architecture

```mermaid
sequenceDiagram
    participant Admin as WP_Admin_UI
    participant OAuth as GoogleBusinessProfileOAuth
    participant GBP as Google_Business_Profile_APIs
    participant DB as wp_sbr_sources
    participant Feed as Feed.php

    Admin->>OAuth: Connect_with_Google
    OAuth->>GBP: OAuth_authorize
    GBP->>OAuth: auth_code
    OAuth->>GBP: exchange_for_tokens
    OAuth->>GBP: GET_accounts
    OAuth->>GBP: GET_locations
    OAuth->>Admin: location_picker
    Admin->>DB: save_source_gbp_oauth
    Feed->>DB: load_source
    Feed->>GBP: GET_reviews_with_refresh_token
    Feed->>DB: cache_reviews
```

**Two Google connection modes coexist:**

| Mode | Identifier stored in `account_id` | Review fetch path |
|------|-----------------------------------|-------------------|
| Existing (Places) | Place ID (`ChIJ...`) | Relay `reviews/google` via [`RemoteRequest`](reviews-feed-pro/class/Common/RemoteRequest.php) |
| New (GBP OAuth) | GBP location resource name (`locations/{id}`) | Direct API via new provider class |

Discriminator in source `info` JSON: `"connection_type": "gbp_oauth"`.

---

## Prerequisites (your Google Cloud project)

Before coding, set up a Google Cloud project:

1. Enable APIs:
   - [My Business Account Management API](https://developers.google.com/my-business/reference/accountmanagement/rest)
   - [My Business Business Information API](https://developers.google.com/my-business/reference/businessinformation/rest)
   - [Google My Business API v4](https://developers.google.com/my-business/reference/rest) (reviews endpoint)
2. Create OAuth 2.0 **Web application** credentials.
3. Add authorized redirect URI: `https://yoursite.com/wp-admin/admin.php?page=sbr-settings&tab=google-business`
4. Request **Business Profile API access** from Google (required for production; basic tier may suffice initially).
5. OAuth scope: `https://www.googleapis.com/auth/business.manage`

Store credentials in `wp-config.php` (recommended):

```php
define('SBR_GBP_OAUTH_CLIENT_ID', '...');
define('SBR_GBP_OAUTH_CLIENT_SECRET', '...');
```

---

## Implementation phases

### Phase 1 — Core GBP provider (PHP)

Create new classes under `class/Pro/Integrations/GoogleBusinessProfile/`:

| File | Responsibility |
|------|----------------|
| `GoogleBusinessProfileOAuth.php` | Build auth URL, handle callback, exchange/refresh tokens, nonce/state validation |
| `GoogleBusinessProfileClient.php` | HTTP wrapper for GBP endpoints with automatic token refresh |
| `GoogleBusinessProfileProvider.php` | Mirror [`Facebook.php`](reviews-feed-pro/class/Pro/Integrations/Providers/Facebook.php): `get_source_header()`, `get_reviews_list()`, normalize to existing review schema |
| `GoogleBusinessProfileLocations.php` | `listAccounts()` + `listLocations($accountId)` for the location picker |

**API calls (as described in the feature request):**

- List accounts: `GET https://mybusinessaccountmanagement.googleapis.com/v1/accounts`
- List locations: `GET https://mybusinessbusinessinformation.googleapis.com/v1/{account}/locations?readMask=name,title,storefrontAddress,serviceArea,metadata`
- Fetch reviews: `GET https://mybusiness.googleapis.com/v4/{account}/locations/{locationId}/reviews` (paginate with `pageToken`)

**Token storage:** reuse existing [`Data_Encryption`](reviews-feed-pro/class/Common/Helpers/Data_Encryption.php) (same as Facebook). Store encrypted refresh token in `access_token` column; store `gbp_account_id`, `gbp_location_id`, `connection_type` in `info` JSON.

**Review normalization** must match the shape expected by [`SinglePostCache`](reviews-feed-pro/class/Common/SinglePostCache.php) / [`Parser`](reviews-feed-pro/class/Common/Parser.php):

```php
[
  'review_id' => ...,
  'text'      => ...,
  'rating'    => (int),
  'time'      => strtotime(...),
  'reviewer'  => ['id' => ..., 'name' => ..., 'avatar' => ...],
  'provider'  => ['name' => 'google'],
]
```

Register a new service in [`class/Pro/ServiceContainer.php`](reviews-feed-pro/class/Pro/ServiceContainer.php) to wire AJAX handlers and OAuth callback.

---

### Phase 2 — Feed routing (PHP)

Update [`Feed.php`](reviews-feed-pro/class/Common/Feed.php) (~line 729) to branch Google sources like Facebook:

```php
if ($request['provider'] === 'google' && !empty($request['info']['connection_type']) && $request['info']['connection_type'] === 'gbp_oauth') {
    $new_data = GoogleBusinessProfileProvider::get_gbp_info($type, $request);
} elseif ($request['provider'] === 'facebook') {
    // existing
} else {
    // existing RemoteRequest path (Places / relay)
}
```

Also update:

- [`SBR_Feed_Saver_Manager::delete_souce()`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php) — skip relay `source/remove` when `connection_type === gbp_oauth`; delete locally only
- [`Bulk_Reviews_Update`](reviews-feed-pro/class/Pro/Services/BulkUpdate/Bulk_Reviews_Update.php) — either add GBP pagination or exclude GBP sources from relay bulk cron (MVP: exclude with clear admin notice)
- [`FreeRetriever`](reviews-feed-pro/class/Common/Utils/FreeRetriever.php) — GBP OAuth sources should not count against free-tier Places relay limits (they bypass relay entirely)

---

### Phase 3 — WordPress-native admin UI

Add a new settings section (not in the minified customizer bundle):

**Files to add/modify:**

- New tab or section in [`SBR_General_Tab.php`](reviews-feed-pro/class/Common/Settings/Tabs/SBR_General_Tab.php): `google_business_section`
- New view: `assets/admin/views/settings/google-business.php`
- New JS: `assets/js/sbr-google-business.js` (connect button, location picker modal, AJAX)
- New CSS: minimal styles for location picker table/modal
- Enqueue assets in [`SBR_Settings_Builder.php`](reviews-feed-pro/class/Common/Settings/SBR_Settings_Builder.php)

**UI flow:**

1. **Credentials status** — show whether `SBR_GBP_OAUTH_CLIENT_ID/SECRET` are configured
2. **Connect with Google** button — redirects to Google OAuth consent
3. **OAuth callback** — handled on settings tab; exchanges code, fetches accounts/locations
4. **Location picker** — table of all GBP locations (including SABs with service areas, no storefront address); user selects one
5. **Connected sources list** — shows GBP-connected sources with disconnect action
6. **Customizer bridge** — inject a small admin notice on `admin.php?page=sbr` via [`SBR_Feed_Builder`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Builder.php) builder data or `admin_notices`: *"Service-area business? Connect via Settings → Google Business Profile"*

**AJAX actions** (register in new service class):

| Action | Purpose |
|--------|---------|
| `sbr_gbp_connect_location` | Save selected location as a `google` source |
| `sbr_gbp_disconnect` | Remove GBP OAuth source |
| `sbr_gbp_refresh_locations` | Re-fetch location list for picker |

Pattern to follow: [`add_facebook_souce()`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php) + [`Util::maybe_source_connection_data()`](reviews-feed-pro/class/Common/Util.php).

---

### Phase 4 — Error handling and token lifecycle

- **Token refresh:** before each API call, check expiry; refresh with stored refresh token; update encrypted token in DB
- **Revoked access:** surface admin notice (reuse [`Error_Reporter`](reviews-feed-pro/class/Common/Error_Reporter.php) patterns from Facebook)
- **Permission errors:** user must be owner/manager of the GBP listing — show actionable message
- **Rate limits:** respect Google quota; add simple transient-based backoff on 429 responses

---

### Phase 5 — Known limitations (document in UI)

| Feature | GBP OAuth source | Places source |
|---------|------------------|---------------|
| SAB / no address | Works | Fails |
| Free tier (no API key) | Works (uses site owner's OAuth) | Uses relay free retriever |
| Bulk history import | Phase 2+ (implement GBP pagination) | Works via relay |
| Reviewer photos ([`MediaFinder`](reviews-feed-pro/class/Pro/MediaFinder.php)) | Unavailable without Place ID (skip gracefully) | Works |
| Write-a-review link ([`Parser::convert_to_google_review_url()`](reviews-feed-pro/class/Common/Parser.php)) | Use Maps listing URL from GBP metadata if available | Uses Place ID |

---

## Files changed (summary)

**New (~6 files):**
- `class/Pro/Integrations/GoogleBusinessProfile/GoogleBusinessProfileOAuth.php`
- `class/Pro/Integrations/GoogleBusinessProfile/GoogleBusinessProfileClient.php`
- `class/Pro/Integrations/GoogleBusinessProfile/GoogleBusinessProfileProvider.php`
- `class/Pro/Integrations/GoogleBusinessProfile/GoogleBusinessProfileService.php` (registers hooks/AJAX)
- `assets/admin/views/settings/google-business.php`
- `assets/js/sbr-google-business.js`

**Modified (~6 files):**
- [`bootstrap.php`](reviews-feed-pro/bootstrap.php) — optional constants
- [`class/Pro/ServiceContainer.php`](reviews-feed-pro/class/Pro/ServiceContainer.php) — register service
- [`class/Common/Feed.php`](reviews-feed-pro/class/Common/Feed.php) — GBP routing
- [`class/Common/Builder/SBR_Feed_Saver_Manager.php`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php) — delete-source branch
- [`class/Common/Settings/Tabs/SBR_General_Tab.php`](reviews-feed-pro/class/Common/Settings/Tabs/SBR_General_Tab.php) — new section
- [`class/Common/Builder/SBR_Feed_Builder.php`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Builder.php) — customizer notice/link

**Optional improvement (same PR or follow-up):**
- Improve [`get_place_id()`](reviews-feed-pro/class/Common/Builder/SBR_Feed_Saver_Manager.php) to detect `!1s` / `place_id=` query params in Maps URLs (helps some non-SAB cases, but does **not** fix SAB)

---

## Testing plan

1. **OAuth flow** — connect Google account, verify location list includes SAB listings without storefront addresses
2. **Connect SAB** — connect "Essential Element Carpet Cleaning" (or any SAB test listing you manage)
3. **Review fetch** — confirm reviews appear in feed builder preview and frontend shortcode
4. **Token refresh** — simulate expired access token; confirm silent refresh works
5. **Coexistence** — existing Place ID Google sources continue working via relay
6. **Delete source** — GBP source removes locally without relay call
7. **Disconnect/reconnect** — OAuth re-auth after token revocation shows clear error

---

## Risk notes

- **Google API approval** is the main external dependency; development can proceed with a test project, but production use requires Google granting Business Profile API access.
- **User must own/manage the GBP listing** — this is intentional (same as Trustindex/competitors); you cannot connect arbitrary businesses by URL alone.
- **Customizer bundle is untouched** — users connect GBP sources via Settings, then select them in the existing feed builder source picker (connected sources already appear in `sourcesList`).
