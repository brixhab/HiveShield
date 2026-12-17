# HiveShield

**Moderation and abuse protection for HivePress classified websites.**

| | |
|---|---|
| **Author** | Brixhab |
| **Version** | 0.1.0 |
| **Requires** | WordPress 5.8+, PHP 7.4+, HivePress |
| **License** | GPL-2.0-or-later |
| **Text domain** | `hiveshield` |

---

## Overview

HiveShield is a companion plugin for WordPress sites that use [HivePress](https://hivepress.io) to run a classified or marketplace website. It gives site admins the tools to deal with bad actors:

1. **Block** a vendor or a WordPress user from the admin side.
2. **Keep them blocked.** A blocked person cannot log in, and cannot come back by deleting their account and registering again.
3. **Get alerted** when a listing is reported as spam, with a direct link to review the listing and block the vendor.

HiveShield is a standalone add-on. It does not modify HivePress or WordPress core files.

---

## Features

### 1. Admin-side blocking

- **Block / Unblock** row actions and bulk actions on the WordPress **Users** list and on the HivePress **Vendors** list (`Listings → Vendors`).
- A **HiveShield** status column on both lists, and a block/unblock section on each user's profile screen.
- A block form where you enter an internal **reason** and choose **permanent** or **temporary** (with an end date).
- Vendor and user are treated as one account: blocking either one blocks both.
- On block:
  - All login sessions are destroyed, so the person is logged out everywhere immediately.
  - Their vendor profile and listings are hidden. Each item's previous status is remembered, so unblocking restores everything exactly as it was.
  - Because login is refused, the person cannot send HivePress messages or take any other action.
- Administrators and your own account can never be blocked.

### 2. Block that survives account deletion

The blocklist lives in its own database table, separate from user records. Deleting a user account does **not** remove the block.

Identifiers are stored as **keyed one-way hashes** (HMAC-SHA256 with a secret generated for your site), never as plain text:

- **Email**, normalized: lowercase, `+alias` removed, and for Gmail the dots ignored, so `john.doe+1@gmail.com` matches `johndoe@gmail.com`.
- **Phone number**, if you tell HiveShield which user meta key stores it. Matched on the last 8 digits, so country codes and leading zeros don't matter.
- **Username**, stored too, but only enforced if you switch that on (a freed-up username can later be taken by an innocent person).

The blocklist is checked:

- **On the HivePress login form** (the blocked person sees a clear message, but only if they entered the correct password).
- **On the WordPress login form, REST API and application passwords.**
- **On the HivePress registration form and the WordPress registration form.**
- **As a safety net on every new account**, whatever route created it (social login, API, other plugins): a matching account is blocked immediately.
- **Whenever a phone number is saved**, if a phone meta key is configured.

A logged-in blocked user is logged out on their next request.

### 3. Spam report alerts

HivePress's built-in **Report listing** form only sends an email and stores nothing. HiveShield captures each report as it is sent, stores it, and builds a review queue:

- An **email alert** per report (or a daily digest) with the listing, vendor, reporter, report text, and a direct link into the queue.
- A **Reports** page listing every reported listing, with the vendor's status, report count, and details. Per listing you can **Dismiss**, **Hide listing**, or **Block vendor**.
- A pending-count badge on the HiveShield menu and in the admin bar.
- Blocking a vendor closes all their pending reports automatically.
- Requires **Reporting** to be enabled in HivePress settings.

### 4. Protection against report abuse

- Reports from the same user on the same listing are counted once while pending.
- Self-reports are ignored.
- HivePress already requires login and rate-limits the report form.

### 5. Settings

- Notification recipients, instant or daily digest delivery.
- **Auto-hide threshold:** hide a listing once N different users report it. Dismissing the reports restores it.
- Phone number meta key.
- Optional: enforce usernames, refuse disposable email domains, add a user to the blocklist if they delete their account while spam reports against them are pending.
- Custom login and registration messages.
- Choose whether data is deleted on uninstall.

### 6. Blocklist and activity log

- **Blocklist** page: every block with reason, duration, who set it, and an Unblock button. Works even for accounts that no longer exist. You can also add an email or phone number by hand.
- **Activity log**: who blocked, unblocked, hid or dismissed what, and every refused registration. Entries older than a year are pruned.

---

## Installation

1. Download `hiveshield.zip`.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip, then **Activate**.
3. Open **HiveShield → Settings** and set the notification email and any options.
4. Make sure **Reporting** is enabled under **HivePress → Settings → Listings**.

If HivePress is missing or PHP is older than 7.4, HiveShield stays inactive and shows an admin notice. On multisite, activate it per site.

---

## Usage

**Block someone:** Users (or Listings → Vendors) → hover the account → **Block**, or tick several and use the bulk action. Enter a reason, choose permanent or temporary, confirm.

**Unblock:** use **Unblock** on the same list, on the profile screen, or on the Blocklist page. Hidden listings return to their previous status.

**Handle a report:** open the email link or **HiveShield → Reports**, review the listing, then **Dismiss**, **Hide listing** or **Block vendor**.

---

## Privacy

- Blocklist identifiers are one-way hashes. The admin screens show only a masked label (for example `j***@gmail.com`) for entries added by hand, and the username of blocked accounts.
- IP addresses are **not** used. Mobile carriers often share IPs across many people, so IP bans would block innocent users.
- Mention in your privacy policy that data is kept to prevent abuse and spam.

---

## Limitations

- HiveShield makes repeat abuse harder, but it cannot stop someone who uses a completely new email address and phone number.
- Report capture relies on the way HivePress sends its listing-report email (verified against the current HivePress source). If a future HivePress version changes that, reports would stop being captured, and HiveShield would also stop suppressing the default email, so you would still be notified.
- The hash secret is stored in the `hiveshield_salt` option. If that option is lost, existing hashes can no longer be matched.

---

## For developers

Filters: `hiveshield_capability`, `hiveshield_user_identifiers`, `hiveshield_normalize_identifier`, `hiveshield_content_post_types`, `hiveshield_disposable_domains`, `hiveshield_alert_email`.

Actions: `hiveshield_user_blocked`, `hiveshield_user_unblocked`, `hiveshield_user_flagged`, `hiveshield_report_received`.

---

## File structure

```
hiveshield/
├── hiveshield.php                     Bootstrap, dependency checks
├── uninstall.php
├── README.md
├── readme.txt
├── includes/
│   ├── class-hiveshield-activator.php    Tables, salt, cron
│   ├── class-hiveshield-settings.php     Settings and settings page
│   ├── class-hiveshield-blocklist.php    Hashed blocklist, log (data layer)
│   ├── class-hiveshield-blocker.php      Block / unblock logic
│   ├── class-hiveshield-auth-guard.php   Login and registration checks
│   ├── class-hiveshield-reports.php      Report capture and handling
│   ├── class-hiveshield-notifier.php     Email alerts and digest
│   └── class-hiveshield-admin.php        Menus, list actions, pages
├── assets/
│   ├── css/admin.css
│   └── js/admin.js
└── languages/
```

---

## Changelog

### 0.1.0
- First release.

---

## Credits

Developed by **Brixhab**.
