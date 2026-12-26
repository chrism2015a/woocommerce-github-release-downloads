=== WooCommerce GitHub Release Downloads ===
Contributors: chrism2015a
Tags: woocommerce, github, downloads, digital goods, releases
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.2.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell software on WooCommerce and deliver files from private GitHub releases with secure, expiring download links.

== Description ==

WooCommerce GitHub Release Downloads lets you attach a private GitHub repository to any WooCommerce product. When a customer buys the product, they receive a secure download link for the release asset you choose — the token never leaves your server, and every link is HMAC-signed and expires after one hour.

= Features =

* Attach any GitHub repository (public or private) to a product via a dedicated "GitHub Releases" tab.
* Pick which release asset customers receive (e.g. `my-app.zip`).
* When you publish a newer GitHub release containing the same asset name, customers automatically get the new file — no store changes needed.
* Download links are shown on the order view page, order details page, and in WooCommerce order emails.
* Signed, expiring (1 hour) download URLs served through your site — the GitHub token is never exposed to customers.
* Daily release cache so GitHub API rate limits are not an issue.
* "Refresh asset list" button to pull the latest assets without leaving the product screen.

= Setup =

1. Create a GitHub Personal Access Token with access to the private repository (classic token with `repo` scope, or a fine-grained token with "Contents: Read-only").
2. In WordPress admin go to WooCommerce → GitHub Releases (or Plugins → GitHub Release Downloads → Settings) and paste the token.
3. Edit a product → GitHub Releases tab → enter `owner/repository` and pick the asset.
4. Publish a GitHub release with that asset attached. Done!

== Installation ==

1. Upload the `woocommerce-github-release-downloads` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Configure your GitHub token under WooCommerce → GitHub Releases.

== Changelog ==

= 1.2.5 =
* Fixed "Invalid download link" (403) on hosts that normalise or re-encode query parameters (e.g. converting %2F to /) before PHP receives them, which changed the string being signature-verified. Download URLs are now built with explicit encoding, and verification falls back to checking the raw query string exactly as received.

= 1.2.4 =
* Download links now expire after 7 days instead of 1 hour, so links copied into emails remain usable for a week.
* The order page shows "Link valid until <date>" under each download button.

= 1.2.3 =
* Fixed download links returning HTTP 400 on hosts that block or rewrite admin-ajax.php requests without an `action` parameter. Signed download URLs now use the standard WordPress `action=wc_grd_download` parameter (previously a non-standard `key` parameter), and signature validation tolerates the router parameter.
* Hardened download parameter handling (unslashing before validation, guarding missing parameters).

= 1.2.2 =
* Fixed downloads producing an empty/zero-byte file: the streamed GitHub response was read with wp_remote_retrieve_body(), which returns an empty string for streamed requests. The file is now buffered to a temporary file and echoed in chunks with a proper Content-Length.
* The download handler now resolves the asset from the newest release that actually has uploaded files, matching the behaviour of the asset picker.
* Asset IDs are included in cached release data so the download endpoint can resolve files reliably.

= 1.2.1 =
* Plugin author changed to Mottershead IT Services.

= 1.2.0 =
* New block-editor sidebar panel "GitHub Releases" in the product editor (right-hand settings sidebar), since the classic product data tab does not appear in the block-based product editor.
* Asset list now loads via the REST API with clear error messages, and falls back to the newest release that actually has uploaded files (releases created without attached assets are skipped).
* Repository field saves reliably; no page reloads required.

= 1.1.1 =
* Fixed the repository field being mangled while typing: it used WooCommerce's price-input CSS class, whose JavaScript stripped non-numeric characters from the value (e.g. "chrism2015a/bambuddy-live-print" became "2015").
* Replaced the page-reload "Refresh asset list" button with an AJAX "Load assets" button that fills the asset dropdown without leaving the product screen, with clear error messages for bad tokens or repository names.

= 1.1.0 =
* The "GitHub Releases" product tab is now shown for all product types, including virtual and downloadable products (software products are usually virtual). Previously it was hidden by the hide_if_virtual/hide_if_downloadable classes.
* Product meta keys are now registered with register_post_meta so they persist correctly in the block editor.

= 1.0.1 =
* Added a dedicated settings page under WooCommerce → GitHub Releases (the token field was previously registered into WooCommerce's native settings screen, which was hard to find).
* Added a "Settings" link on the Plugins screen.
* Added in-page usage instructions on the settings page.

= 1.0.0 =
* Initial release.