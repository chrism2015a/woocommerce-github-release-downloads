=== WooCommerce GitHub Release Downloads ===
Contributors: chrism2015a
Tags: woocommerce, github, downloads, digital goods, releases
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell software on WooCommerce and deliver files from private GitHub or self-hosted GitLab releases with secure, expiring download links.

== Description ==

WooCommerce GitHub Release Downloads lets you attach a private GitHub repository — or a project on your self-hosted GitLab server — to any WooCommerce product. When a customer buys the product, they receive a secure download link for the release asset you choose — the token never leaves your server, and every link is HMAC-signed and expires after seven days.

= Features =

* Attach any GitHub repository (public or private) to a product via a dedicated "GitHub Releases" tab or the block editor sidebar panel.
* Self-hosted GitLab supported: paste the full project URL (e.g. `https://git.example.com/group/project`) and configure your instance URL and token.
* Pick which release asset customers receive (e.g. `my-app.zip`).
* When you publish a newer release containing the same asset name, customers automatically get the new file — no store changes needed.
* Download links are shown on the order view page, order details page, and in WooCommerce order emails, with the expiry date displayed.
* Signed, expiring download URLs served through your site — the API token is never exposed to customers.
* Daily release cache so API rate limits are not an issue.
* "Load assets" button to pull the latest assets without leaving the product screen.

= Setup =

1. Create a GitHub Personal Access Token with access to the private repository (classic token with `repo` scope, or a fine-grained token with "Contents: Read-only").
2. In WordPress admin go to WooCommerce → GitHub Releases (or Plugins → GitHub Release Downloads → Settings) and paste the token. For self-hosted GitLab, also set the instance URL and a token with `read_api` scope.
3. Edit a product → GitHub Releases tab → enter `owner/repository` (GitHub) or the full project URL (GitLab) and pick the asset.
4. Publish a release with that asset attached. Done!

== Installation ==

1. Upload the `woocommerce-github-release-downloads` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Configure your GitHub token under WooCommerce → GitHub Releases.

== Changelog ==

= 1.4.2 =
* Fixed "Invalid GitLab repository URL" errors when a product uses an `s3://` reference: the repository parsers now recognise S3 values and no longer treat them as GitLab URLs.
* S3 products no longer need the asset dropdown — the file name is taken from the `s3://` reference itself, and the classic product tab shows the saved file without querying GitHub.
* Simplified S3 download resolution: the presigned URL now points exactly at the configured object.

= 1.4.1 =
* Fixed "Load assets" in the block editor product sidebar failing for `s3://` references (the REST assets route now accepts S3 objects instead of querying GitHub).
* Sidebar field label updated to mention S3 references.

= 1.4.0 =
* New: S3-compatible delivery. Configure your S3 server (endpoint, region, access key, secret key) under WooCommerce → GitHub Releases, then reference files in products as `s3://bucket/path/to/file.zip`. Customers get short-lived presigned URLs and download straight from the S3 server — files never stream through your web server. Works with any S3-compatible instance (Silo, MinIO, Wasabi, Cloudflare R2, etc.); no AWS SDK required.
* The product "Repository" field now accepts `s3://` references alongside GitHub and GitLab values.

= 1.3.3 =
* Fixed GitLab releases whose file was attached by dragging it into the release notes (an `/uploads/...` link in the description). Those URLs require a logged-in browser session, so the plugin now resolves them via the project uploads API and streams the file through the authenticated API route. Verified against a GitLab 19.7 instance.
* GitLab release asset detection now also reads the `assets` block embedded in the release list response (links + sources), which newer GitLab versions include directly.

= 1.3.2 =
* Fixed "No release in this repository has any uploaded files yet" on GitLab when the file was attached to the release via the release form's upload field. Files uploaded that way appear in the release's `sources` list rather than as linked evidence assets; the plugin now falls back to `sources` (format "other") when a release has no linked assets.

= 1.3.1 =
* Fixed self-hosted GitLab repository URLs not being saved from the block editor: the product meta keys are now registered with `show_in_rest`, so the sidebar panel's REST-based saves are stored instead of silently dropped.
* GitLab repositories are now stored as the full project URL (including the instance host), which is required to build API calls and verify asset URLs at download time.

= 1.3.0 =
* New: self-hosted GitLab support. Products can use a full GitLab project URL (e.g. `https://git.example.com/group/project`); configure the instance URL and a `read_api` token under WooCommerce → GitHub Releases. Release assets are fetched via the GitLab releases/evidence API and streamed through the same signed, expiring download links.
* Download URLs now carry a signed `p` (provider) parameter; links without it fall back to automatic provider detection, so existing GitHub links keep working.
* Streaming code refactored into a shared helper; GitLab asset URLs are restricted to the configured instance so the token is never sent elsewhere.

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