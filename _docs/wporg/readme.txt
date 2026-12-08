=== Unclutter Admin ===
Contributors: joaogcorrea
Tags: admin menu, admin, security, two-factor, webp
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: {{VERSION}}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One plugin to finish a client site's admin: menu editor, image optimization, activity logs, login security and two-factor authentication.

== Description ==

Unclutter Admin gathers the admin customizations usually done with a handful of separate plugins or loose code in `functions.php`. Every module saves automatically, without a "Save" button. The interface is in Brazilian Portuguese.

**Admin Panel**

* Cleaner admin interface (fixed layout adjustments).
* Your own logo in the admin bar.
* Hide admin bar items per role.

**Menu Editor**

* Reorder, rename, hide per role and change the icon of any admin menu item, including submenus.
* Custom links (internal admin pages or external URLs).
* "Smart" mode that groups the menu into STORE / BLOG / SITE / PLUGINS / SETTINGS, sorted A–Z inside each group, or a flat mode that keeps your own order.
* Keeps menu counters (badges) from WordPress and other plugins.

**Utilities**

* SVG upload with allowlist sanitization.
* Hide admin notices per role.
* Disable comments site-wide.
* Custom login URL.
* Restrict who can open the plugin's own settings.

**Images**

* WebP/AVIF versions created alongside the original (the original is never changed) and served with `<picture>`.
* EXIF removal, exclusions, animated GIF handling, bulk conversion with undo.

**Logs**

* User activity, sent e-mails (with body) and PHP errors, with filters, CSV export and retention.

**Security**

* Brute-force protection per IP, generic login errors, user enumeration blocking.
* Toggle XML-RPC and application passwords, block PHP in `uploads`.
* Core file integrity check, strong passwords, breached password check, e-mail alerts.

**Two-factor authentication**

* Authenticator app (TOTP), recovery codes, "remember this device", mandatory per role with a grace period.

== External services ==

This plugin connects to two external services, only when the related feature is enabled:

**Have I Been Pwned – Pwned Passwords** (breached password check, Security tab; off by default, used only after an administrator turns it on). When a user sets or uses a password, the plugin sends the first 5 characters of the password's SHA-1 hash to `https://api.pwnedpasswords.com/range/` and compares the answer locally. The password itself and the full hash never leave the site (k-anonymity). Service by Have I Been Pwned: [terms](https://haveibeenpwned.com/API/v3#AcceptableUse), [privacy](https://haveibeenpwned.com/Privacy).

**WordPress.org checksums API** (core integrity check, Security tab). Once a day, the plugin asks WordPress.org for the official checksums of the installed WordPress version and locale through the core function `get_core_checksums()`. Only the version and locale are sent. Service by WordPress.org: [privacy](https://wordpress.org/about/privacy/).

== Installation ==

1. Upload the plugin through **Plugins → Add New → Upload Plugin**, or search for "Unclutter Admin".
2. Activate it.
3. Open **Unclutter Admin** in the admin menu and turn on the modules you want.

== Frequently Asked Questions ==

= Does it change my original images? =

No. WebP/AVIF files are created next to the original, which stays untouched. Undo removes the generated files.

= What happens to my settings if I delete the plugin? =

Deleting the plugin removes its options, logs table and generated images. Deactivating keeps everything.

= Does it work on multisite? =

It is designed for single sites. The custom login URL, uninstall, access restriction and two-factor were not built for a network.

== Changelog ==

= {{VERSION}} =
* First release in the WordPress.org directory (formerly distributed on GitHub as "WP Admin Toolkit").
