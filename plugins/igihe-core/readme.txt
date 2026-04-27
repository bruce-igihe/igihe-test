=== Igihe Core ===
Contributors: internal
Tags: migration, spip, core
Requires at least: 4.5
Tested up to: 6.9
Requires PHP: 5.6
Stable tag: 0.1.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

IGIHE Core provides feature management and SPIP-to-WordPress migration tooling for IGIHE sites.

== Description ==

Igihe Core is an internal plugin that powers core IGIHE functionality and the SPIP migration module.

Features:
- Feature toggles via an admin settings page.
- SPIP Migrator module with phase-based migration controls.
- SQL-first migrations for large datasets with progress tracking.
- Migration logs (activity/errors) and purge tools.
- Rubrique-to-post-type routing for articles with rule-based configuration.

SPIP Migrator Phases:
1. Users
2. Categories and Tags
3. Articles (including custom post types)
4. Media (attachments/hotlinking)
5. Comments

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it in your deployment.
2. Activate “Igihe Core” in the WordPress Plugins screen.
3. In the admin menu, open “IGIHE Core” and enable the SPIP Migrator feature.
4. Go to “IGIHE Core → SPIP Migration” to configure SPIP database settings and run migrations.

== Usage ==

1. Configure SPIP DB connection under “SPIP Migration” settings.
2. Use the migration control panel to run migrations in order:
   - Users
   - Categories
   - Tags
   - Articles by post type
   - Media
   - Comments
3. Use the “Refresh Status” button to update counts and progress.
4. Use “Purge” actions to remove migrated records when required.

== Notes ==

- Migration tracking uses meta keys: `spip_migrated`, `spip_id`, and `spip_migration_date`.
- Redis is used for migration state (progress, timers, failed records). If Redis is unavailable, state is stored in WordPress DB fallback tables.
- Media hotlinking requires Media Base URL and Image Base Directory settings.

== Changelog ==

= 0.1.8 =
* Documentation and version metadata alignment.

== Upgrade Notice ==

= 0.1.8 =
Documentation update and version alignment.
