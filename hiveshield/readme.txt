=== HiveShield ===
Contributors: brixhab
Tags: hivepress, classifieds, moderation, block user, spam
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Moderation for HivePress classified sites: block vendors and users, keep them blocked after account deletion, and get alerted about spam-reported listings.

== Description ==

HiveShield adds moderation tools to a WordPress site that runs HivePress.

* Block or unblock any user or HivePress vendor from the admin (row action, bulk action, or user profile).
* A blocked person cannot log in, is logged out everywhere, and their vendor profile and listings are hidden.
* The block survives account deletion. Email addresses (and optionally phone numbers and usernames) are stored as keyed one-way hashes in their own table, and checked on login and registration.
* Spam reports made with the HivePress "Report listing" form are stored in a review queue, and you get an email alert with a direct link to review the listing and block the vendor.
* Optional: auto-hide a listing after a number of reports, daily digest, disposable email blocking, temporary blocks, activity log.

Requires HivePress.

== Installation ==

1. Upload the plugin zip in Plugins > Add New > Upload Plugin, then activate it.
2. Open HiveShield > Settings.
3. Make sure "Reporting" is enabled in HivePress > Settings > Listings.

== Changelog ==

= 0.1.0 =
* First release.
