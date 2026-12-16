===AI Kids Studio Core===
Contributors: ai-kids-studio
Tags: animation, studio, rest-api, children, arabic
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backend core for the AI Kids Studio animation platform.

== Description ==

Registers custom post types (characters, backgrounds, animations, episodes,
scenes, render jobs) and exposes a full REST API under
`/wp-json/ai-kids-studio/v1/`.

Features:
* Arabic story planner with optional AI (OpenAI-compatible) backend.
* Deterministic fallback planner — works with zero AI configuration.
* Scene validator — only uses animation clips that are actually registered.
* Render job management with optional external Render Worker support.
* Secure Application Password authentication.
* GLB / glTF upload support.
* Explicit CORS allow-list.

== Installation ==

1. Upload the `ai-kids-studio-core` folder to `/wp-content/plugins/`.
2. Activate through the **Plugins** menu.
3. Configure via **Episodes → Studio Settings**.

== Changelog ==

= 1.0.0 =
* Initial release.
