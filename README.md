# Unclutter Admin

One WordPress plugin to finish a client site's admin: menu editor, code snippets, WebP/AVIF images, activity logs, login security and two-factor authentication.

Unclutter Admin gathers the admin customizations usually done with a handful of separate plugins or loose code in `functions.php`. Every module saves automatically, with no "Save" button.

## Editions

The same code ships in two editions:

| Edition | Where | What's inside |
|---|---|---|
| **GitHub** | [Releases](https://github.com/joaogmcorrea/unclutter-admin/releases) (`unclutter-admin-X.Y.Z.zip`) | Every module, including Snippets |
| **WordPress.org** | Plugin directory (`unclutter-admin-wporg-X.Y.Z.zip` attached to some releases) | Every module except Snippets |

## Features

**Admin Panel**
- Cleaner admin interface.
- Your own logo in the admin bar.
- Hide admin bar items per role.

**Menu Editor**
- Reorder, rename, hide per role and change the icon of any admin menu item, including submenus.
- Custom links (internal admin pages or external URLs).
- "Smart" mode that groups the menu into SITE / STORE / BLOG / PLUGINS / SETTINGS (collapsible, optional A–Z per group; new plugins land in the right group by themselves), or a flat mode that keeps your own order.
- Keeps menu counters (badges) from WordPress and other plugins.

**Utilities**
- SVG upload with allowlist sanitization.
- Hide admin notices per role.
- Disable comments site-wide.
- Custom login URL.
- Restrict who can open the plugin's own settings.

**Snippets** (GitHub edition only)
- PHP, CSS and JS snippets by scope: everywhere, front end, admin, or run once.
- Syntax check, fatal-error protection, safe mode, and JSON import/export.

**Images**
- WebP/AVIF versions created next to the original (the original is never changed) and served with `<picture>`.
- EXIF removal, exclusions, animated GIF handling, bulk conversion with undo.

**Logs**
- User activity, sent e-mails (with body) and PHP errors, with filters, CSV export and retention.

**Security**
- Brute-force protection per IP, generic login errors, user enumeration blocking.
- Toggle XML-RPC and application passwords, block PHP in `uploads`.
- Strong passwords and e-mail alerts. Optional, off by default: daily core file integrity check and breached password check.

**Two-factor authentication**
- Authenticator app (TOTP), recovery codes, "remember this device", mandatory per role with a grace period.

## Requirements

- WordPress 6.0 or later (tested up to 7.2)
- PHP 7.4 or later
- Designed for single sites, not multisite networks.

## Installation

1. Download `unclutter-admin-X.Y.Z.zip` from the [latest release](https://github.com/joaogmcorrea/unclutter-admin/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload the zip.
3. Activate it and open **Unclutter Admin** in the admin menu to turn on the modules you want.

Every zip installs into the same `unclutter-admin/` folder, so uploading a newer zip updates the plugin in place.

### Coming from WP Admin Toolkit

Unclutter Admin is the new name of WP Admin Toolkit (up to 1.1.0). Settings carry over:

1. Upload and activate Unclutter Admin.
2. The old copy is deactivated automatically; menu renames, snippets and every other setting keep working.
3. Delete WP Admin Toolkit from the Plugins screen. Your settings are kept.

## External services

Only when the related feature is enabled:

- **Have I Been Pwned – Pwned Passwords** (breached password check, off by default). Sends only the first 5 characters of the password's SHA-1 hash to `api.pwnedpasswords.com` and compares the answer locally (k-anonymity). [Terms](https://haveibeenpwned.com/API/v3#AcceptableUse) · [Privacy](https://haveibeenpwned.com/Privacy)
- **WordPress.org checksums API** (core integrity check, off by default). Once a day while enabled, or when an administrator runs a check by hand, asks WordPress.org for the official checksums of the installed version and locale. Like every WordPress request, the user agent carries the site URL. [Privacy](https://wordpress.org/about/privacy/)

## Uninstalling

Deactivating keeps everything. Deleting the plugin removes its options, logs table and generated WebP/AVIF files, unless another copy of the plugin is still installed.

## Development

- `files/` holds the plugin itself (`files/unclutter-admin.php` is the main file).
- The interface is in English; `files/languages/` holds the bundled Brazilian Portuguese translation, updated with `bash _docs/traducao.sh`.
- `_docs/` holds the project docs (in Portuguese), the changelog and the packaging scripts:
  - `bash _docs/empacotar.sh X.Y.Z` builds the GitHub edition from tag `vX.Y.Z`.
  - `bash _docs/empacotar-wporg.sh X.Y.Z` builds the WordPress.org edition.
- `_dev/playground/` runs the plugin locally in [WordPress Playground](https://wordpress.org/playground/) (see its README).

## License

[GPL v2 or later](LICENSE). Made by [João Corrêa](https://joaocorrea.design).
