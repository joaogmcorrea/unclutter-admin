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

Unclutter Admin gathers the admin customizations usually done with a handful of separate plugins or loose code in `functions.php`. Every module saves automatically, without a "Save" button.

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
* Strong passwords and e-mail alerts. Optional, off by default: daily core file integrity check and breached password check.

**Two-factor authentication**

* Authenticator app (TOTP), recovery codes, "remember this device", mandatory per role with a grace period.

== External services ==

This plugin can connect to two external services. Both are off by default: nothing is sent on activation, only after an administrator turns the feature on or starts a check by hand.

**WordPress.org checksums API** (core integrity check, Security tab; off by default). Used to compare the WordPress core files with the official ones. The request goes to `https://api.wordpress.org/core/checksums/1.0/` through the core function `get_core_checksums()`, once a day while the daily check is on, and whenever an administrator clicks "Check now". It sends the WordPress version and locale; like every request made by WordPress, its user agent also carries the WordPress version and the site URL. Service by WordPress.org: [privacy policy](https://wordpress.org/about/privacy/). WordPress.org does not publish separate terms of service for this API.

**Have I Been Pwned – Pwned Passwords** (breached password check, Security tab; off by default). Used to refuse or warn about passwords found in known data breaches. When a user covered by the setting logs in or sets a password, the plugin sends the first 5 characters of the password's SHA-1 hash to `https://api.pwnedpasswords.com/range/` and compares the answer locally. The password, the full hash, the user and the site URL are never sent (k-anonymity). Service by Have I Been Pwned: [terms of use](https://haveibeenpwned.com/TermsOfUse), [privacy policy](https://haveibeenpwned.com/Privacy).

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

== Screenshots ==

1. Menu Editor: drag items between groups, rename, hide per role and change icons. The sidebar shows the result.
2. Images: WebP and AVIF versions with their own quality settings; the original file is never changed.
3. Logs: who did what and when, with filters and CSV export.
4. Security: brute-force protection per IP and the other login settings.
5. Two-factor step on the login screen, with recovery codes and "remember this device".

== Changelog ==

= {{VERSION}} =
* The interface is now in English by default. Sites running WordPress in Brazilian Portuguese keep the Portuguese interface.

= 1.3.1 =
* First release in the WordPress.org directory (formerly distributed on GitHub as "WP Admin Toolkit").
