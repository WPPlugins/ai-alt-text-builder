=== AI Alt Text Builder ===
Contributors: rankpilotai
Tags: alt text, images, media library, accessibility, seo
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate SEO-friendly ALT text for Media Library images in one click, with scoring, bulk generation and language options.

== Description ==
AI Alt Text Builder generates concise, descriptive ALT text for images in the Media Library using RankPilotAI.  
This helps you improve both accessibility and image SEO in a few clicks.

== Highlights ==

- One-click “Generate with AI” button on Media Library items and the attachment edit screen  
- Automatically saves to `_wp_attachment_image_alt`  
- Built-in ALT-length score badge (0–100) and a sortable Media Library column  
- Bulk generation from the Media screen actions  
- Language selector (English, Deutsch, Français, Español, Türkçe, or custom)  
- Model choice (GPT-4o-mini, GPT-4.1, GPT-4o)  
- Token-based usage via RankPilotAI (free tier available)

== External services ==

This plugin connects to RankPilotAI’s API to generate ALT text and to fetch token status.

=== What is sent and when ===

- On explicit user actions only (Generate button or Bulk): image URL, file name, current ALT (if any), selected model, selected language, site URL and domain, plugin slug, and your Site Token.  
- On token-status checks in the settings page: Site Token, site URL and domain, and a minimal request context.

=== Why it is sent ===

- To generate the requested ALT text and return it to your Media Library item  
- To authorize usage and show your remaining balance

=== Endpoints ===

- https://rankpilotai.com/wp-json/rankpilotai/v1/alt-text  
- https://rankpilotai.com/wp-json/rankpilotai/v1/alt-batch  
- https://rankpilotai.com/wp-json/rankpilotai/v1/token-info  

=== Provider ===

RankPilotAI (Terms of Service: https://rankpilotai.com/terms-and-conditions, Privacy Policy: https://rankpilotai.com/privacy-policy)

== Installation ==
1. Upload and activate the plugin.
2. Go to **AI Alt Text Builder → Site Key Management** and paste your **Site Key** from RankPilotAI.
3. (Optional) Pick your model & language in **Alt-Text Settings** and save.
4. Open **Media → Library** or an **attachment** and click **Generate with AI**.

== Frequently Asked Questions ==
= Is there a free plan? =
Yes. A limited free tier is available. Higher tiers provide more tokens and additional models.

= Does it overwrite my existing ALT texts? =
Only when you click **Generate** for a given image (or run a bulk action). It writes to WordPress’ standard `_wp_attachment_image_alt` field.

= What languages are supported? =
English, German, French, Spanish, Turkish — plus **Other/Custom**. Enter any language name and we’ll pass it to the generator.

= Will it change image file names or titles? =
No. It only sets the ALT text and stores a score `_aatb_score` meta (for the badge/column).

= Does it work with other media/SEO plugins? =
Yes. ALT text is a core WordPress field, so other plugins and themes will read it normally.

== Screenshots ==
1. Media modal with **Generate with AI**
2. Attachment edit screen — button + score badge
3. Settings → **Site Key** & **Usage Overview**
4. Settings → **Alt-Text Language** & **Model**

== Changelog ==

= 1.0.1 =
* Tweak: Updated short description and plugin listing copy. No functional changes.

= 2.1.0 =
* Normalized Usage Overview: **Remaining = Plan Limit − Global Usage** (matches account dashboard)
* Language selector + prompt improvements
* Stability & compatibility tweaks on admin screens

= 2.0.0 =
* New settings UI, bulk actions polish, sortable “Alt Score” column
* Model selection by plan; token UI improvements

= 1.0.0 =
* Initial public release: one-click ALT generation + score badge

== Upgrade Notice ==
*2.1.0* — Usage numbers now mirror your RankPilotAI dashboard; please review your plan limit and remaining tokens after upgrade.
