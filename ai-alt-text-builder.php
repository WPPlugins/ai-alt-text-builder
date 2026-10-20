<?php
/*
Plugin Name: AI Alt Text Builder
Plugin URI:  https://rankpilotai.com/
Description: Generate SEO-friendly ALT text for Media Library images in one click, with scoring, bulk generation and language options.
Version:     1.0.23
Author:      RankPilotAI
Author URI:  https://rankpilotai.com
Text Domain: ai-alt-text-builder
Domain Path: /languages
Requires at least: 5.8
Tested up to:      7.1
Requires PHP:      8.0
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html
*/
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'AATB_VERSION',       '1.0.23' );
define( 'AATB_PATH',          plugin_dir_path( __FILE__ ) );
define( 'AATB_URL',           plugin_dir_url ( __FILE__ ) );
define( 'AATB_SETTINGS_SLUG', 'aatb_settings' );

require_once AATB_PATH . 'includes/rp-http.php';   // HTTP helper (CA bundle + retries)
require_once AATB_PATH . 'includes/helper-functions.php';
require_once AATB_PATH . 'includes/activity-log.php';
require_once AATB_PATH . 'admin/settings-page.php';

/**
 * Activation defaults
 */
register_activation_hook( __FILE__, function () {
	$opt = get_option( AATB_SETTINGS_SLUG, [] );
	if ( ! is_array( $opt ) ) {
		$opt = [];
	}

	if ( ! array_key_exists( 'site_token', $opt ) )    $opt['site_token'] = '';
	if ( ! array_key_exists( 'trial_token', $opt ) )   $opt['trial_token'] = '';
	if ( ! array_key_exists( 'trial_remaining', $opt ) ) $opt['trial_remaining'] = 0;
	if ( ! array_key_exists( 'openai_key', $opt ) )    $opt['openai_key'] = '';
	if ( ! array_key_exists( 'auto_generate', $opt ) ) $opt['auto_generate'] = '';

	if ( empty( $opt['lang_choice'] ) )  $opt['lang_choice']  = 'en';
	if ( empty( $opt['model_choice'] ) ) $opt['model_choice'] = 'gpt-4.1-mini';

	update_option( AATB_SETTINGS_SLUG, $opt );
	AATB_Activity_Log::install();
} );
register_deactivation_hook( __FILE__, [ 'AATB_Activity_Log', 'deactivate' ] );

/** Short "mode · tier" text for the activity log. */
function aatb_log_context( string $mode ): string {
	if ( 'byok' === $mode ) return 'BYOK';
	$opt   = get_option( AATB_SETTINGS_SLUG, [] );
	$label = ( 'pro' === $mode && '' !== aatb_institution_slug( (string) ( $opt['site_token'] ?? '' ) ) ) ? 'Institutional' : ucfirst( $mode );
	return $label . ' · ' . ucfirst( aatb_model_tier( (string) ( $opt['model_choice'] ?? 'gpt-4.1-mini' ) ) );
}

/*───────────────────────────────────────────────────────────────
 *  Alt length score helper
 *───────────────────────────────────────────────────────────────*/
function aatb_length_score( string $alt ): int {
	$l = mb_strlen( trim( $alt ) );
	return match ( true ) {
		$l === 0  => 0,
		$l <= 125 => 100,
		$l <= 150 => 80,
		$l <= 175 => 60,
		$l <= 200 => 20,
		default   => 0,
	};
}

/*───────────────────────────────────────────────────────────────
 *  Alt text quality label (field + Media Library column)
 *  Empty = missing, under 10 characters = too short,
 *  up to 125 = good, over 125 = too long.
 *───────────────────────────────────────────────────────────────*/
function aatb_alt_quality( string $alt ): array {
	$len = mb_strlen( trim( $alt ) );
	if ( 0 === $len ) {
		return [ 'key' => 'missing', 'label' => __( 'Missing', 'ai-alt-text-builder' ), 'len' => 0 ];
	}
	if ( $len < 10 ) {
		return [ 'key' => 'short', 'label' => __( 'Too short', 'ai-alt-text-builder' ), 'len' => $len ];
	}
	if ( $len <= 125 ) {
		return [ 'key' => 'good', 'label' => __( 'Good', 'ai-alt-text-builder' ), 'len' => $len ];
	}
	return [ 'key' => 'long', 'label' => __( 'Too long', 'ai-alt-text-builder' ), 'len' => $len ];
}

/** Quality badge: coloured dot + label (+ character count when asked). */
function aatb_quality_html( string $alt, bool $with_count = false, string $id_attr = '' ): string {
	$q = aatb_alt_quality( $alt );
	return '<span class="aatb-quality aatb-q-' . esc_attr( $q['key'] ) . '"' . ( $id_attr ? ' id="' . esc_attr( $id_attr ) . '"' : '' ) . '>'
		. '<span class="aatb-dot" aria-hidden="true"></span><span class="aatb-q-label">' . esc_html( $q['label'] ) . '</span>'
		. ( $with_count && $q['len'] ? '<span class="aatb-count">' . esc_html( $q['len'] . ' / 125' ) . '</span>' : '' )
		. '</span>';
}

/** Generate control under the alt text field (same markup admin.js builds on the attachment screen). */
function aatb_control_html( int $id, string $alt ): string {
	$label = '' === trim( $alt ) ? __( 'Generate alt text', 'ai-alt-text-builder' ) : __( 'Regenerate', 'ai-alt-text-builder' );
	$sid   = 'aatb-status-' . $id;
	return '<div class="aatb-ctl" data-id="' . esc_attr( (string) $id ) . '">'
		. '<button type="button" class="button aatb-gen" data-id="' . esc_attr( (string) $id ) . '" aria-describedby="' . esc_attr( $sid ) . '">'
		. '<span class="aatb-gen-icon" aria-hidden="true">&#10022;</span><span class="aatb-gen-label">' . esc_html( $label ) . '</span></button>'
		. '<span class="aatb-status" id="' . esc_attr( $sid ) . '" role="status" aria-live="polite"></span>'
		. aatb_quality_html( $alt, true, 'aatb-quality-' . $id )
		. '</div>';
}

/** Result line of a finished bulk job: the list notice and the grid status show the same words. */
function aatb_bulk_result_text( int $done, int $fail, bool $stopped ): string {
	if ( $done > 0 && 0 === $fail ) {
		/* translators: %d: number of images that received alt text. */
		$text = sprintf( _n( '%d alt text saved.', '%d alt texts saved.', $done, 'ai-alt-text-builder' ), $done );
	} elseif ( $done > 0 ) {
		/* translators: 1: images that received alt text, 2: images that failed. */
		$text = sprintf( _n( '%1$d alt text saved, %2$d failed.', '%1$d alt texts saved, %2$d failed.', $done, 'ai-alt-text-builder' ), $done, $fail );
	} elseif ( $stopped ) {
		$text = __( 'Bulk generation stopped. No alt text was changed.', 'ai-alt-text-builder' );
	} else {
		/* translators: %d: number of images that could not be processed. */
		$text = sprintf( _n( 'Alt text could not be generated for %d image.', 'Alt text could not be generated for %d images.', $fail, 'ai-alt-text-builder' ), $fail );
	}
	if ( $stopped && $done > 0 ) {
		$text .= ' ' . __( 'Stopped before the end of the selection.', 'ai-alt-text-builder' );
	}
	return $text;
}

// === Model cost & remaining helpers (Token Guard) ===
if ( ! function_exists('aatb_model_cost') ) {
    function aatb_model_cost(string $model): int {
        $m = strtolower(trim($model));
        // Same mapping as Snippet: 4o=5, 4.1=3, mini=1
        return match ($m) {
            'gpt-4o'      => 5,
            'gpt-4.1'     => 3,
            'gpt-4.1-mini' => 1,
            default       => 1, // safe default
        };
    }
}

if ( ! function_exists('aatb_model_tier') ) {
    function aatb_model_tier(string $model): string {
        $m = strtolower(trim($model));
        // Tiering consistent with Snippet
        return match ($m) {
            'gpt-4o'      => 'premium',
            'gpt-4.1'     => 'balanced',
            default => 'economical',
        };
    }
}

if ( ! function_exists('aatb_model_alias_pack') ) {
    function aatb_model_alias_pack(string $model): array {
        $m = strtolower(trim($model));
        switch ($m) {
            // BALANCED
            case 'gpt-4.1':
            case 'gpt-4-1':
            case 'gpt_4_1':
            case 'gpt41':
            case 'gpt4.1':
                return [
                    'canonical' => 'gpt-4.1',
                    'engine'    => 'gpt-4.1',
                    'family'    => 'gpt41',
                    'aliases'   => ['gpt-4.1','gpt-4-1','gpt_4_1','gpt41','gpt4.1'],
                ];

            // PREMIUM
            case 'gpt-4o':
            case 'gpt4o':
            case 'o4':
            case '4o':
                return [
                    'canonical' => 'gpt-4o',
                    'engine'    => 'gpt-4o',
                    'family'    => 'gpt4o',
                    'aliases'   => ['gpt-4o','gpt4o','o4','4o'],
                ];

            // ECONOMY (DEFAULT)
            default:
                return [
                    'canonical' => 'gpt-4.1-mini',
                    'engine'    => 'gpt-4.1-mini',
                    'family'    => 'gpt4omini',
                    'aliases'   => ['gpt-4.1-mini','gpt-4o-mini','gpt4o-mini','4o-mini','mini'],
                ];
        }
    }
}

/** Vision-capable models */
function aatb_vision_models(): array {
    return [ 'gpt-4.1-mini', 'gpt-4o', 'gpt-4.1' ];
}

/** Base prompt (custom text is appended if provided) */
function aatb_base_prompt( string $lang ): string {
	return 'You are an assistant that writes short, SEO-friendly ALT text for images in **'.$lang.'**.
Rules:
- Max 125 characters (hard limit).
- Focus: object (≈70%), material/texture (≈20%), dominant color (≈10%).
- No AI disclaimers. Avoid camera/brand names unless custom directives explicitly require them.
- If custom directives are provided, they OVERRIDE the above rules (except the 125-character limit).
Output:
- Return ONLY JSON: {"alt_text":"..."}';
}

final class AATB_Plugin {

	private static $ins;
	public static function get_instance() {
		return self::$ins ?: self::$ins = new self;
	}
	private function __construct() { $this->hooks(); }

	/* ……………………… HOOKS ……………………… */
	private function hooks() {
		add_action( 'admin_menu',            [ $this, 'menu'   ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_filter( 'attachment_fields_to_edit', [ $this, 'ui'   ], 10, 2 );
		add_filter( 'attachment_fields_to_save', [ $this, 'save' ], 10, 2 );
		add_filter( 'manage_upload_columns',      [ $this, 'add_col' ] );
		add_filter( 'manage_upload_sortable_columns', [ $this, 'sortable_col' ] );
		add_action( 'manage_media_custom_column', [ $this, 'col'     ], 10, 2 );
		add_action( 'wp_ajax_aatb_generate_alt',  [ $this, 'ajax' ] );
		add_filter( 'bulk_actions-upload',        [ $this, 'bulk_items'  ] );
		add_filter( 'handle_bulk_actions-upload', [ $this, 'bulk_handle' ], 10, 3 );
		add_action( 'admin_notices',              [ $this, 'bulk_notice' ] );
		add_action( 'restrict_manage_posts',      [ $this, 'filter_dd'   ] );
		add_filter( 'posts_clauses',              [ $this, 'filter_query' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename(__FILE__), [ $this, 'plugin_links' ] );
        add_action( 'wp_ajax_aatb_bulk_step', [ $this, 'bulk_step_ajax' ] );
        add_action( 'wp_ajax_aatb_bulk_cancel', [ $this, 'bulk_cancel_ajax' ] );
        add_action( 'wp_ajax_aatb_bulk_start', [ $this, 'bulk_start_ajax' ] );
        add_action( 'wp_ajax_aatb_bulk_finish', [ $this, 'bulk_finish_ajax' ] );
        add_action( 'wp_ajax_aatb_trial_register', [ $this, 'trial_register_ajax' ] );
        add_action( 'wp_ajax_aatb_save_byok_key', [ $this, 'save_byok_key_ajax' ] );
        add_action( 'wp_ajax_aatb_remove_byok_key', [ $this, 'remove_byok_key_ajax' ] );
        add_action( 'wp_ajax_aatb_remove_trial', [ $this, 'remove_trial_ajax' ] );
        add_action( 'add_attachment', [ $this, 'auto_generate_on_upload' ] );
	}

	/* ……………………… MENU ……………………… */
	public function menu() {
    add_menu_page(
        'AI Alt Text Builder',
        'AI Alt Text Builder',
        'manage_options',
        'ai-alt-text-builder',
        'aatb_render_settings_page',
        plugin_dir_url(__FILE__) . 'admin/assets/img/ai-alt-text-builder.svg',
        25
    );
}

	/* ……………………… ASSETS ……………………… */
	public function assets( $hook ) {
		$need = in_array( $hook, [ 'upload.php', 'media.php' ], true )
      || ( strpos( (string) $hook, 'ai-alt-text-builder' ) !== false )
      || ( $hook === 'post.php' && function_exists('get_current_screen') && ( get_current_screen()->post_type ?? '' ) === 'attachment' )
      // The media modal renders our button through attachment_fields_to_edit on any
      // screen that loads it, so follow the modal instead of listing screens.
      || wp_script_is( 'media-editor', 'enqueued' );
		if ( ! $need ) return;

		wp_enqueue_style ( 'aatb-css', AATB_URL . 'admin/assets/css/admin.css', [], AATB_VERSION );
		// Dynamic menu icon color fix without admin_head <style>
$path = AATB_PATH . 'admin/assets/img/ai-alt-text-builder.svg';
$url  = AATB_URL  . 'admin/assets/img/ai-alt-text-builder.svg';
$ver  = file_exists($path) ? filemtime($path) : AATB_VERSION;
$icon = esc_url( $url . '?v=' . $ver );

$menu_css = '
#adminmenu #toplevel_page_ai-alt-text-builder .wp-menu-image img{display:none!important;}
#adminmenu #toplevel_page_ai-alt-text-builder .wp-menu-image{
  color:#a7aaad!important;background-color:currentColor!important;
  -webkit-mask:url("'.$icon.'") center/18px 18px no-repeat;
          mask:url("'.$icon.'") center/18px 18px no-repeat;
}
#adminmenu li#toplevel_page_ai-alt-text-builder:hover>a .wp-menu-image,
#adminmenu li#toplevel_page_ai-alt-text-builder.wp-has-current-submenu>a .wp-menu-image,
#adminmenu li#toplevel_page_ai-alt-text-builder.current>a .wp-menu-image{color:inherit!important;}
';
wp_add_inline_style( 'aatb-css', $menu_css );
		wp_enqueue_script( 'aatb-js',  AATB_URL . 'admin/assets/js/admin.js',
		                    [ 'jquery', 'wp-a11y' ], AATB_VERSION, true );
		// Media Library grid: "Generate alt text (N)" in the Bulk select toolbar.
		if ( 'upload.php' === $hook && wp_script_is( 'media-grid', 'enqueued' ) ) {
			wp_enqueue_script( 'aatb-grid', AATB_URL . 'admin/assets/js/grid.js',
			                    [ 'jquery', 'media-grid', 'aatb-js' ], AATB_VERSION, true );
		}
		$mode = function_exists( 'aatb_active_mode' ) ? aatb_active_mode() : 'none';
		// An institutional plan counts images, not tokens, so the bulk confirmation says so.
		if ( 'pro' === $mode && '' !== aatb_institution_slug( (string) ( get_option( AATB_SETTINGS_SLUG, [] )['site_token'] ?? '' ) ) ) {
			/* translators: 1: selected images that already have alt text, 2: selected images. */
			$replace_ask = __( 'Selected images that already have alt text: %1$d of %2$d. Generating replaces their alt text (the Activity log keeps the previous text) and counts each image against your institution\'s plan. Continue?', 'ai-alt-text-builder' );
		} else {
			/* translators: 1: selected images that already have alt text, 2: selected images. */
			$replace_ask = __( 'Selected images that already have alt text: %1$d of %2$d. Generating replaces their alt text (the Activity log keeps the previous text) and uses tokens from your plan for every image. Continue?', 'ai-alt-text-builder' );
		}
		wp_localize_script( 'aatb-js', 'AATB_Ajax', [
			'url'        => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'aatb_ajax' ),
			'mode'       => $mode,
			'show_score' => $mode !== 'byok',
			'pricing'    => 'https://rankpilotai.com/ai-alt-text-builder-pricing/',
			'i18n'       => [
				'generate'      => __( 'Generate alt text', 'ai-alt-text-builder' ),
				'regenerate'    => __( 'Regenerate', 'ai-alt-text-builder' ),
				'generating'    => __( 'Generating…', 'ai-alt-text-builder' ),
				'generatingAlt' => __( 'Generating alt text…', 'ai-alt-text-builder' ),
				'saved'         => __( 'Saved', 'ai-alt-text-builder' ),
				/* translators: %d: number of trial generations left. */
				'left'          => __( '%d left', 'ai-alt-text-builder' ),
				'error'         => __( 'Could not generate alt text.', 'ai-alt-text-builder' ),
				'requestFailed' => __( 'Request failed. Please try again.', 'ai-alt-text-builder' ),
				'missing'       => __( 'Missing', 'ai-alt-text-builder' ),
				'short'         => __( 'Too short', 'ai-alt-text-builder' ),
				'good'          => __( 'Good', 'ai-alt-text-builder' ),
				'long'          => __( 'Too long', 'ai-alt-text-builder' ),
				/* translators: %d: number of selected images. */
				'bulkLabel'     => __( 'Generate alt text (%d)', 'ai-alt-text-builder' ),
				/* translators: 1: images processed so far, 2: images selected. */
				'bulkProgress'  => __( '%1$d / %2$d', 'ai-alt-text-builder' ),
				'stop'          => __( 'Stop', 'ai-alt-text-builder' ),
				'stopping'      => __( 'Stopping…', 'ai-alt-text-builder' ),
				'proOnly'       => __( 'Bulk generation is a Pro feature.', 'ai-alt-text-builder' ),
				'selectImages'  => __( 'Select at least one image.', 'ai-alt-text-builder' ),
				'pluginName'    => __( 'AI Alt Text Builder', 'ai-alt-text-builder' ),
				'upgrade'       => __( 'Upgrade to Pro', 'ai-alt-text-builder' ),
				'replaceAsk'    => $replace_ask,
			],
		] );
	}

	/* ……………………… UI ……………………… */
	public function ui( $fields, $post ) {
		if ( ! isset( $fields['image_alt'] ) && ! isset( $fields['alt'] ) )
			return $fields;

		$alt  = (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
		$html = aatb_control_html( (int) $post->ID, $alt );

		$key = isset( $fields['image_alt'] ) ? 'image_alt' : 'alt';
		$fields[ $key ]['html'] = ( $fields[ $key ]['html'] ?? '' ) . $html;
		return $fields;
	}

	/* ……………………… SAVE ……………………… */
	public function save( $post, $att ) {
		if ( isset( $att['alt'] ) ) {
	if ( ! current_user_can( 'edit_post', (int) $post['ID'] ) ) {
		return $post;
	}
	$alt = sanitize_text_field( wp_unslash( $att['alt'] ) );
	update_post_meta( $post['ID'], '_wp_attachment_image_alt', $alt );
	update_post_meta( $post['ID'], '_aatb_score', aatb_length_score( $alt ) );
}
		return $post;
	}

	/* ……………………… LIST COLUMN ……………………… */
	public function add_col( $c ) {
	$c['aatb_score'] = esc_html__( 'Alt Text', 'ai-alt-text-builder' );
	return $c;
}

	public function sortable_col( $c ) {
		$c['aatb_score'] = 'aatb_score';
		return $c;
	}

	public function col( $col, $id ) {
		if ( $col !== 'aatb_score' ) return;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- aatb_quality_html() escapes every attribute and text node.
		echo aatb_quality_html( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	/* ……………………… AJAX ……………………… */
	public function ajax() {
		if ( ! current_user_can( 'upload_files' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );

		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id )
			wp_send_json_error( [ 'msg' => 'invalid id' ] );
		if ( ! current_user_can( 'edit_post', $id ) )
			wp_send_json_error( [ 'msg' => __( 'You are not allowed to edit this image.', 'ai-alt-text-builder' ) ] );

		$mode = aatb_active_mode();
		$prev = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$had  = '' !== trim( $prev );

		try {
			switch ( $mode ) {
				case 'pro':
					$data = $this->generate_via_rankpilot( $id );
					break;
				case 'trial':
					$data = $this->generate_via_trial( $id );
					break;
				case 'byok':
					$data = $this->generate_via_byok( $id );
					break;
				default:
					wp_send_json_error( [ 'msg' => 'Please configure AI Alt Text Builder in Settings.', 'setup' => true ] );
					return;
			}
			$data['mode'] = $mode;
			// The replaced text goes into the log, so it can be put back.
			AATB_Activity_Log::add( $had ? 'regenerate' : 'generate', $id, AATB_Activity_Log::previous( aatb_log_context( $mode ), $prev ) );
			wp_send_json_success( $data );
		} catch ( \Exception $e ) {
			AATB_Activity_Log::add( 'generate_failed', $id, aatb_log_context( $mode ) . ' · ' . $e->getMessage() );
			wp_send_json_error( [ 'msg' => $e->getMessage() ] );
		}
	}

	/* ———————————————————————————————————————————
	 *  RankPilotAI API bridge
	 * ——————————————————————————————————————————— */
	/**
	 * Vision models accept a narrow set of raster formats. WordPress 7.1 lets the
	 * browser convert and generate files before upload, so the Media Library can
	 * hold types the API will reject. Fail early instead of spending a token.
	 */
	private function assert_supported_image( int $attach_id ): void {
		$mime      = (string) get_post_mime_type( $attach_id );
		$supported = [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ];

		if ( ! in_array( $mime, $supported, true ) ) {
			$message = sprintf(
				/* translators: %s: file MIME type of the attachment, for example image/svg+xml. */
				__( 'This file type (%s) cannot be analysed. Supported types are JPEG, PNG, WebP and GIF.', 'ai-alt-text-builder' ),
				$mime !== '' ? $mime : 'unknown'
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( $message );
		}
	}

	private function generate_via_rankpilot( int $attach_id ): array {

		$this->assert_supported_image( $attach_id );

		$opt   = get_option( AATB_SETTINGS_SLUG, [] );
		$token = $opt['site_token'] ?? '';
		if ( ! $token )
			throw new \Exception( 'No site token (Settings ▸ Site Key tab)' );

		$stat = aatb_check_token_status( $token );
		if ( ! empty( $stat['error'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( 'Token check: '.$stat['error'] );
		}

		$model     = $opt['model_choice'] ?? 'gpt-4.1-mini';
		$lang      = $opt['lang_choice']  ?? 'en';
		$need      = aatb_request_cost( $model, (string) $token );
		$remaining = aatb_status_remaining( $stat );

		// Token guard
		if ( $remaining <= 0 ) {
			$message = '' !== aatb_institution_slug( (string) $token ) ? aatb_institution_empty_text() : __( 'No tokens left. Please top up.', 'ai-alt-text-builder' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( $message );
		}
		if ( $remaining < $need ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( __( 'Not enough tokens for the selected model.', 'ai-alt-text-builder' ) );
		}

		// Vision check (UI only offers supported models, but keep this defensive)
		if ( ! in_array( strtolower($model), aatb_vision_models(), true ) ) {
			$message = sprintf(
	/* translators: %s: name of the selected AI model. */
	__( 'Selected model (%s) does not support image analysis.', 'ai-alt-text-builder' ),
	esc_html( $model )
);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( $message );
		}

		$file     = wp_get_attachment_metadata( $attach_id );
		$filename = basename( $file['file'] ?? get_attached_file( $attach_id ) );
		$curr_alt = get_post_meta( $attach_id, '_wp_attachment_image_alt', true );

		$img_url = wp_get_attachment_url( $attach_id );
		if ( ! $img_url )
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( __( 'Cannot retrieve image URL.', 'ai-alt-text-builder' ) );

		$base = aatb_base_prompt( $lang );
$cust = trim( (string) ( $opt['custom_prompt'] ?? '' ) );

$prompt = $base;
if ( $cust !== '' ) {
    $prompt .= "\n\nCustom Directives (OVERRIDE base rules except the 125-character limit):\n{$cust}\n\n"
             . "If a directive asks to append a specific suffix/prefix, ensure the returned alt_text includes it "
             . "exactly; shorten earlier words first to keep ≤125 characters.";
}

$payload = [
    'image_url'   => esc_url_raw( $img_url ),
    'file_name'   => $filename,
    'alt_current' => $curr_alt,
    'model'       => $model,
    'language'    => $lang,
    'lang'        => $lang,   // b/c
    'prompt'        => $prompt,
    'custom_prompt' => $cust,
];

		$res = aatb_call_rankpilot_api( $token, $payload, '/alt-text', 'POST' );

		if ( empty( $res['alt_text'] ) )
			throw new \Exception( 'RankPilot response empty' );

		$alt = sanitize_text_field( $res['alt_text'] );

		update_post_meta( $attach_id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $attach_id, '_aatb_score', aatb_length_score( $alt ) );

		return [ 'alt' => $alt ];
	}

	/* ———————————————————————————————————————————
	 *  Trial API bridge
	 * ——————————————————————————————————————————— */
	private function generate_via_trial( int $attach_id ): array {
		$opt   = get_option( AATB_SETTINGS_SLUG, [] );
		$token = $opt['trial_token'] ?? '';
		if ( ! $token )
			throw new \Exception( 'No trial token. Please start a trial from Settings.' );

		$img_url = wp_get_attachment_url( $attach_id );
		if ( ! $img_url )
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( __( 'Cannot retrieve image URL.', 'ai-alt-text-builder' ) );

		$prompt = aatb_base_prompt( 'en' );

		$res = aatb_call_trial_api( $token, esc_url_raw( $img_url ), $prompt );

		if ( ! empty( $res['error'] ) ) {
			if ( ! empty( $res['exhausted'] ) ) {
				throw new \Exception( 'Trial tokens exhausted. Enter your OpenAI API key or upgrade to Pro.' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( $res['error'] );
		}

		if ( empty( $res['alt_text'] ) )
			throw new \Exception( 'Trial response empty' );

		$alt = sanitize_text_field( $res['alt_text'] );
		update_post_meta( $attach_id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $attach_id, '_aatb_score', aatb_length_score( $alt ) );

		$remaining = (int) ( $res['remaining'] ?? 0 );
		$opt['trial_remaining'] = $remaining;
		update_option( AATB_SETTINGS_SLUG, $opt );

		return [ 'alt' => $alt, 'remaining' => $remaining ];
	}

	/* ———————————————————————————————————————————
	 *  BYOK: Direct OpenAI call
	 * ——————————————————————————————————————————— */
	private function generate_via_byok( int $attach_id ): array {
		$this->assert_supported_image( $attach_id );

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		$key = $opt['openai_key'] ?? '';
		if ( ! $key )
			throw new \Exception( 'No OpenAI API key. Please add your key in Settings.' );

		$img_url = wp_get_attachment_url( $attach_id );
		if ( ! $img_url )
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( __( 'Cannot retrieve image URL.', 'ai-alt-text-builder' ) );

		$prompt = aatb_base_prompt( 'en' );

		$res = aatb_call_openai_direct( $key, esc_url_raw( $img_url ), $prompt );

		if ( ! empty( $res['error'] ) )
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- delivered as JSON to admin.js and shown with alert(); never echoed as HTML. The one HTML sink (admin/settings-page.php) escapes it there.
			throw new \Exception( $res['error'] );

		if ( empty( $res['alt_text'] ) )
			throw new \Exception( 'OpenAI response empty' );

		$alt = sanitize_text_field( $res['alt_text'] );
		update_post_meta( $attach_id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $attach_id, '_aatb_score', aatb_length_score( $alt ) );

		return [ 'alt' => $alt ];
	}

	/* ———————————————————————————————————————————
	 *  Trial register AJAX
	 * ——————————————————————————————————————————— */
	public function trial_register_ajax() {
		if ( ! current_user_can( 'manage_options' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$res = wp_remote_post( 'https://rankpilotai.com/wp-json/rankpilotai/v1/trial-register', [
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( [
				'site_url' => home_url(),
				'plugin'   => 'ai-alt-text-builder',
			] ),
			'timeout' => 15,
		] );

		if ( is_wp_error( $res ) )
			wp_send_json_error( [ 'msg' => $res->get_error_message() ] );

		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( $code !== 200 || empty( $json['trial_token'] ) )
			wp_send_json_error( [ 'msg' => $json['error'] ?? 'Registration failed' ] );

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		$opt['trial_token']     = sanitize_text_field( $json['trial_token'] );
		$opt['trial_remaining'] = (int) ( $json['remaining'] ?? 25 );
		update_option( AATB_SETTINGS_SLUG, $opt );

		wp_send_json_success( [
			'trial_token' => $opt['trial_token'],
			'remaining'   => $opt['trial_remaining'],
			'mode'        => 'trial',
		] );
	}

	/* ———————————————————————————————————————————
	 *  BYOK key save/remove AJAX
	 * ——————————————————————————————————————————— */
	public function save_byok_key_ajax() {
		if ( ! current_user_can( 'manage_options' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$key = preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['openai_key'] ?? '' ) ) );
		if ( ! $key || strpos( $key, 'sk-' ) !== 0 )
			wp_send_json_error( [ 'msg' => 'Invalid API key. It must start with sk-' ] );

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		$opt['openai_key'] = $key;
		update_option( AATB_SETTINGS_SLUG, $opt );

		wp_send_json_success( [ 'mode' => 'byok' ] );
	}

	public function remove_byok_key_ajax() {
		if ( ! current_user_can( 'manage_options' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		$opt['openai_key'] = '';
		update_option( AATB_SETTINGS_SLUG, $opt );

		wp_send_json_success( [ 'mode' => aatb_active_mode() ] );
	}

	public function remove_trial_ajax() {
		if ( ! current_user_can( 'manage_options' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		$opt['trial_token']     = '';
		$opt['trial_remaining'] = 0;
		update_option( AATB_SETTINGS_SLUG, $opt );

		wp_send_json_success( [ 'mode' => aatb_active_mode() ] );
	}

	/* ———————————————————————————————————————————
	 *  Auto-generate on upload (Pro only)
	 * ——————————————————————————————————————————— */
	public function auto_generate_on_upload( $attach_id ) {
		if ( aatb_active_mode() !== 'pro' ) return;

		$opt = get_option( AATB_SETTINGS_SLUG, [] );
		if ( empty( $opt['auto_generate'] ) ) return;

		if ( ! wp_attachment_is_image( $attach_id ) ) return;

		try {
			$prev = (string) get_post_meta( (int) $attach_id, '_wp_attachment_image_alt', true );
			$this->generate_via_rankpilot( $attach_id );
			AATB_Activity_Log::add( 'auto_generate', (int) $attach_id, AATB_Activity_Log::previous( aatb_log_context( 'pro' ), $prev ) );
		} catch ( \Exception $e ) {
			AATB_Activity_Log::add( 'generate_failed', (int) $attach_id, 'on upload · ' . $e->getMessage() );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug output, gated by WP_DEBUG.
				error_log( '[AATB] Auto-generate failed for #' . $attach_id . ': ' . $e->getMessage() );
			}
		}
	}

	/* ………………… BULK + LIST FILTERS ……………… */
	public function bulk_items( $a ) {
  if ( aatb_active_mode() !== 'pro' ) return $a;
  $a['aatb_bulk_generate'] = esc_html__( 'Generate with AI Alt Text Builder', 'ai-alt-text-builder' );
  return $a;
}

	public function bulk_handle( $redirect, $action, $ids ) {
		if ( $action !== 'aatb_bulk_generate' ) return $redirect;
		if ( aatb_active_mode() !== 'pro' )
			return add_query_arg( 'aatb_berror', 'proonly', $redirect );

		$opt   = get_option( AATB_SETTINGS_SLUG, [] );
		$token = $opt['site_token'] ?? '';
		if ( ! $token ) return add_query_arg( 'aatb_berror', 'notoken', $redirect );

		$stat = aatb_check_token_status( $token );
		if ( ! empty( $stat['error'] ) ) {
			return add_query_arg( 'aatb_berror', 'status', $redirect );
		}

		$model     = $opt['model_choice'] ?? 'gpt-4.1-mini';
		if ( ! in_array(strtolower($model), aatb_vision_models(), true) ) {
			return add_query_arg( 'aatb_binsupported', 1, $redirect );
		}
		$need      = aatb_request_cost( $model, (string) $token );
		$remaining = aatb_status_remaining( $stat );

		if ( $remaining <= 0 ) {
			return add_query_arg( 'aatb_bzerotok', 1, $redirect );
		}
		if ( $remaining < $need ) {
			return add_query_arg( 'aatb_binsufficient', 1, $redirect );
		}

		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ), function ( $aid ) {
			return $aid && current_user_can( 'edit_post', $aid );
		} ) );
		$job = [
			'ids'   => $ids,
			'done'  => 0,
			'fail'  => 0,
			'model' => $model,
			'lang'  => $opt['lang_choice']  ?? 'en',
			'total' => count( $ids ),
		];
		$job_id = wp_generate_password( 12, false, false );
		set_transient( 'aatb_job_' . $job_id, $job, HOUR_IN_SECONDS );
		AATB_Activity_Log::add( 'bulk_start', 0, count( $ids ) . ' images · ' . aatb_log_context( 'pro' ) );

		return add_query_arg( [ 'aatb_job' => $job_id ], $redirect );
	}

	public function bulk_step_ajax() {
		if ( ! current_user_can( 'upload_files' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );

		check_ajax_referer( 'aatb_ajax', 'nonce' );

		if ( aatb_active_mode() !== 'pro' )
			wp_send_json_error( [ 'msg' => 'Bulk generation is a Pro feature.' ], 403 );

		$job_id = sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) );
		$job    = get_transient( 'aatb_job_' . $job_id );
		if ( ! $job || empty( $job['ids'] ) )
			wp_send_json_error( [ 'msg' => 'no_job' ], 404 );

		if ( get_transient( 'aatb_job_cancel_' . $job_id ) ) {
			delete_transient( 'aatb_job_' . $job_id );
			delete_transient( 'aatb_job_cancel_' . $job_id );
			AATB_Activity_Log::add( 'bulk_finish', 0, sprintf( '%d saved, %d failed, stopped', (int) $job['done'], (int) $job['fail'] ) );
			wp_send_json_success( [
				'job'       => $job_id,
				'done'      => (int) $job['done'],
				'fail'      => (int) $job['fail'],
				'remaining' => 0,
				'processed' => (int) ($job['done'] + $job['fail']),
				'total'     => (int) ($job['total'] ?? ($job['done'] + $job['fail'])),
				'cancelled' => 1,
				'message'   => aatb_bulk_result_text( (int) $job['done'], (int) $job['fail'], true ),
			] );
		}

		// One image named by the page: the grid and the list send them three at a time and count
		// for themselves, so the progress moves with every image.
		$one = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( $one ) {
			if ( ! in_array( $one, array_map( 'intval', (array) $job['ids'] ), true ) )
				wp_send_json_error( [ 'msg' => 'not_in_job' ], 400 );
			$r = $this->bulk_generate( [ $one ], $job );
			wp_send_json_success( [ 'id' => $one, 'ok' => $r['done'] > 0, 'saved' => $r['saved'] ] );
		}

		// Otherwise the next chunk of the job (an aatb_job link, reached when the list's form was
		// sent without JavaScript).
		$chunk = (int) apply_filters( 'aatb_bulk_chunk', 6 );
		$take  = array_splice( $job['ids'], 0, $chunk );
		$r     = $this->bulk_generate( $take, $job );
		$saved = $r['saved'];
		$job['done'] += $r['done'];
		$job['fail'] += $r['fail'];

		$remain = count( $job['ids'] );
		if ( $remain > 0 ) {
			set_transient( 'aatb_job_' . $job_id, $job, HOUR_IN_SECONDS );
		} else {
			delete_transient( 'aatb_job_' . $job_id );
			delete_transient( 'aatb_job_cancel_' . $job_id );
			AATB_Activity_Log::add( 'bulk_finish', 0, sprintf( '%d saved, %d failed', (int) $job['done'], (int) $job['fail'] ) );
		}

		$total     = (int) ($job['total'] ?? ($remain + $job['done'] + $job['fail']));
		$processed = (int) ($job['done'] + $job['fail']);

		wp_send_json_success( [
			'job'       => $job_id,
			'done'      => (int) $job['done'],
			'fail'      => (int) $job['fail'],
			'remaining' => (int) $remain,
			'processed' => $processed,
			'total'     => $total,
			'saved'     => $saved,
			'message'   => $remain ? '' : aatb_bulk_result_text( (int) $job['done'], (int) $job['fail'], false ),
		] );
	}

	/**
	 * Generates and saves alt text for some images of a bulk job in one API call.
	 * Returns how many were saved and failed, and the id + alt text of each one saved.
	 */
	private function bulk_generate( array $ids, array $job ): array {
		// 'prev': the alt text each saved image had before, for the activity log only.
		$out  = [ 'done' => 0, 'fail' => 0, 'saved' => [], 'prev' => [] ];
		$urls = [];
		foreach ( $ids as $aid ) {
			$u = wp_get_attachment_url( $aid );
			if ( $u ) { $urls[ $aid ] = $u; } else { $out['fail']++; }
		}
		if ( ! $urls ) return $this->log_bulk_items( $ids, $out );

		try {
			$opt  = get_option( AATB_SETTINGS_SLUG, [] );
			$lang = $job['lang'];
			$cust = trim( (string) ( $opt['custom_prompt'] ?? '' ) );

			$prompt = aatb_base_prompt( $lang );
			if ( $cust !== '' ) {
				$prompt .= "\n\nCustom Directives (OVERRIDE base rules except the 125-character limit):\n{$cust}\n\n"
				         . "If a directive asks to append a specific suffix/prefix, ensure the returned alt_text includes it "
				         . "exactly; shorten earlier words first to keep ≤125 characters.";
			}

			$res = aatb_call_rankpilot_api( ( $opt['site_token'] ?? '' ), [
				'images'        => array_values( $urls ),
				'language'      => $lang,
				'lang'          => $lang,
				'model'         => $job['model'],
				'pool'          => 3,
				'prompt'        => $prompt,
				'custom_prompt' => $cust,
			], '/alt-batch', 'POST' );

			if ( ! empty( $res['results'] ) && is_array( $res['results'] ) ) {
				$rev = array_flip( $urls );
				foreach ( $res['results'] as $row ) {
					$url = $row['image_url'] ?? '';
					$id  = $rev[ $url ] ?? 0;
					if ( $id && ! empty( $row['ok'] ) && ! empty( $row['alt_text'] ) ) {
						$alt = sanitize_text_field( $row['alt_text'] );
						$out['prev'][ (int) $id ] = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
						update_post_meta( $id, '_wp_attachment_image_alt', $alt );
						update_post_meta( $id, '_aatb_score', aatb_length_score( $alt ) );
						$out['saved'][] = [ 'id' => (int) $id, 'alt' => $alt ];
						$out['done']++;
					} else {
						$out['fail']++;
					}
				}
			} else {
				$out['fail'] += count( $urls );
			}
		} catch ( \Exception $e ) {
			$out['fail'] += count( $urls );
		}
		return $this->log_bulk_items( $ids, $out );
	}

	/** One activity-log line per image of a bulk step, with the alt text a saved image replaced. */
	private function log_bulk_items( array $ids, array $out ): array {
		$saved = array_map( 'intval', array_column( $out['saved'], 'id' ) );
		foreach ( $ids as $aid ) {
			$ok = in_array( (int) $aid, $saved, true );
			AATB_Activity_Log::add( 'bulk_item', (int) $aid, $ok ? AATB_Activity_Log::previous( 'ok', (string) ( $out['prev'][ (int) $aid ] ?? '' ) ) : 'failed' );
		}
		return $out;
	}

	/** Grid and list: the job is over. Drop it and return the result line for the counts the page kept. */
	public function bulk_finish_ajax() {
		if ( ! current_user_can( 'upload_files' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$job_id = sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) );
		delete_transient( 'aatb_job_' . $job_id );
		delete_transient( 'aatb_job_cancel_' . $job_id );
		$done    = absint( wp_unslash( $_POST['done'] ?? 0 ) );
		$fail    = absint( wp_unslash( $_POST['fail'] ?? 0 ) );
		$stopped = (bool) absint( wp_unslash( $_POST['stopped'] ?? 0 ) );
		AATB_Activity_Log::add( 'bulk_finish', 0, sprintf( '%d saved, %d failed%s', $done, $fail, $stopped ? ', stopped' : '' ) );
		wp_send_json_success( [ 'message' => aatb_bulk_result_text( $done, $fail, $stopped ) ] );
	}

	/** Media Library grid: create a bulk job from the selected attachment IDs. */
	public function bulk_start_ajax() {
		if ( ! current_user_can( 'upload_files' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		if ( aatb_active_mode() !== 'pro' )
			wp_send_json_error( [ 'code' => 'proonly', 'msg' => __( 'Bulk generation is a Pro feature.', 'ai-alt-text-builder' ) ] );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every ID is cast with absint() below.
		$raw = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : [];
		$ids = array_values( array_filter( array_map( 'absint', $raw ), function ( $aid ) {
			return $aid && wp_attachment_is_image( $aid ) && current_user_can( 'edit_post', $aid );
		} ) );
		if ( ! $ids )
			wp_send_json_error( [ 'msg' => __( 'Select at least one image.', 'ai-alt-text-builder' ) ] );

		$opt  = get_option( AATB_SETTINGS_SLUG, [] );
		$stat = aatb_check_token_status( $opt['site_token'] ?? '' );
		if ( ! empty( $stat['error'] ) )
			wp_send_json_error( [ 'msg' => __( 'Could not check your token balance. Please try again.', 'ai-alt-text-builder' ) ] );

		$model = $opt['model_choice'] ?? 'gpt-4.1-mini';
		if ( ! in_array( strtolower( $model ), aatb_vision_models(), true ) )
			wp_send_json_error( [ 'msg' => __( 'The selected model does not support image analysis.', 'ai-alt-text-builder' ) ] );
		$token = (string) ( $opt['site_token'] ?? '' );
		if ( aatb_status_remaining( $stat ) < aatb_request_cost( $model, $token ) )
			wp_send_json_error( [ 'code' => 'tokens', 'msg' => '' !== aatb_institution_slug( $token ) ? aatb_institution_empty_text() : __( 'Not enough tokens left.', 'ai-alt-text-builder' ) ] );

		$job_id = wp_generate_password( 12, false, false );
		set_transient( 'aatb_job_' . $job_id, [
			'ids'   => $ids,
			'done'  => 0,
			'fail'  => 0,
			'model' => $model,
			'lang'  => $opt['lang_choice'] ?? 'en',
			'total' => count( $ids ),
		], HOUR_IN_SECONDS );
		AATB_Activity_Log::add( 'bulk_start', 0, count( $ids ) . ' images · ' . aatb_log_context( 'pro' ) );

		wp_send_json_success( [
			'job'   => $job_id,
			'ids'   => $ids,
			'total' => count( $ids ),
			/* translators: %d: number of images in the bulk job. */
			'label' => sprintf( _n( 'Generating alt text for %d image…', 'Generating alt text for %d images…', count( $ids ), 'ai-alt-text-builder' ), count( $ids ) ),
		] );
	}

	public function bulk_cancel_ajax() {
		if ( ! current_user_can( 'upload_files' ) )
			wp_send_json_error( [ 'msg' => 'permission' ], 403 );
		check_ajax_referer( 'aatb_ajax', 'nonce' );

		$job_id = sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) );
		if ( ! get_transient( 'aatb_job_' . $job_id ) ) wp_send_json_error( [ 'msg' => 'no_job' ], 404 );

		// Its own key, not a field in the job: the step still running writes the whole job
		// back when its chunk is done, which erased the flag, so Stop never stopped.
		set_transient( 'aatb_job_cancel_' . $job_id, 1, HOUR_IN_SECONDS );
		wp_send_json_success( ['ok'=>true] );
	}

	/* ………………… BULK NOTICES ………………… */
	public function bulk_notice() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( isset( $_GET['aatb_job'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
			$job_id = sanitize_text_field( wp_unslash( $_GET['aatb_job'] ) );
			$job    = get_transient( 'aatb_job_' . $job_id );
			$total  = is_array( $job ) ? (int) ( $job['total'] ?? count( (array) ( $job['ids'] ?? [] ) ) ) : 0;
			printf(
				'<div class="notice notice-info aatb-bulk-notice"><p>'
				. '<span class="aatb-spin" aria-hidden="true"></span>'
				. '<strong>%1$s</strong>'
				. '<span class="aatb-pbar" aria-hidden="true"><i style="width:0"></i></span>'
				. '<span id="aatb-bulk-p" role="status" aria-live="polite" data-total="%2$d">%3$s</span>'
				. '<button type="button" class="button-link" id="aatb-bulk-cancel">%4$s</button>'
				. '</p></div>',
				esc_html( sprintf(
					/* translators: %d: number of images in the bulk job. */
					_n( 'Generating alt text for %d image…', 'Generating alt text for %d images…', $total, 'ai-alt-text-builder' ),
					$total
				) ),
				(int) $total,
				esc_html( '0 / ' . $total ),
				esc_html__( 'Stop', 'ai-alt-text-builder' )
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( isset($_GET['aatb_berror']) && $_GET['aatb_berror'] === 'proonly' ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>AI Alt Text Builder:</strong> Bulk generation is a Pro feature. '
			   . '<a href="https://rankpilotai.com/pricing/" target="_blank" rel="noopener">Upgrade to Pro</a></p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( isset($_GET['aatb_berror']) && $_GET['aatb_berror'] === 'notoken' ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>AI Alt Text Builder:</strong> No Site Key configured. '
			   . '<a href="' . esc_url( admin_url('admin.php?page=ai-alt-text-builder&tab=site-key') ) . '">Add your Site Key</a> to continue.</p></div>';
		}

		// Tokens are bought on rankpilotai.com. An institutional plan has none to buy: tokens
		// bought there never reach the institution's own API, so its notices carry no Buy link.
		$is_edu  = '' !== aatb_institution_slug( (string) ( get_option( AATB_SETTINGS_SLUG, [] )['site_token'] ?? '' ) );
		$buy_url = 'https://rankpilotai.com/tokens-1/?plugin=ai-alt-text-builder';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( ! empty($_GET['aatb_bzerotok']) ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>AI Alt Text Builder:</strong> '
			   . ( $is_edu
				   ? esc_html( aatb_institution_empty_text() )
				   : 'Failed: no tokens left. <a href="' . esc_url( $buy_url ) . '" target="_blank" rel="noopener">Buy Tokens</a> to continue.' )
			   . '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( ! empty($_GET['aatb_binsufficient']) ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>AI Alt Text Builder:</strong> Not enough tokens for the selected model. '
			   . 'Please switch to a cheaper model from '
			   . '<a href="' . esc_url( admin_url('admin.php?page=ai-alt-text-builder&tab=alt-settings') ) . '">Alt-Text Settings</a>'
			   . ( $is_edu ? '.' : ' or <a href="' . esc_url( $buy_url ) . '" target="_blank" rel="noopener">Buy Tokens</a>.' )
			   . '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		if ( ! empty($_GET['aatb_binsupported']) ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>AI Alt Text Builder:</strong> '
			   . 'The selected model does not support image analysis. '
			   . 'Please choose <strong>GPT-4.1 Mini</strong> or <strong>GPT-4o</strong> or <strong>GPT-4.1</strong> from '
			   . '<a href="' . esc_url( admin_url('admin.php?page=ai-alt-text-builder&tab=alt-settings') ) . '">Alt-Text Settings</a>.</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameters, no state change.
				if ( isset( $_GET['aatb_done'] ) || isset( $_GET['aatb_fail'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
			$d = isset( $_GET['aatb_done'] ) ? (int) $_GET['aatb_done'] : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
			$f = isset( $_GET['aatb_fail'] ) ? (int) $_GET['aatb_fail'] : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
			$stopped = ! empty( $_GET['aatb_stopped'] );

			if ( $d > 0 && 0 === $f ) {
				$class = 'notice-success';
			} elseif ( $d > 0 ) {
				$class = 'notice-warning';
			} else {
				$class = $stopped ? 'notice-info' : 'notice-error';
			}
			$text = aatb_bulk_result_text( $d, $f, $stopped );
			printf(
				'<div class="notice %1$s is-dismissible aatb-bulk-result"><p><strong>%2$s:</strong> %3$s</p></div>',
				esc_attr( $class ),
				esc_html__( 'AI Alt Text Builder', 'ai-alt-text-builder' ),
				esc_html( $text )
			);
		}
	}

	/* ………………… MEDIA LIST FILTER ……………… */
	public function filter_dd() {
		if ( get_current_screen()->post_type !== 'attachment' ) return;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display parameter, no state change.
		$sel = isset($_GET['aatb_alt_filter']) ? sanitize_key( wp_unslash( $_GET['aatb_alt_filter'] ) ) : '';
		if ( 'without' === $sel ) $sel = 'missing'; // links made before 1.0.21
		// The states of the Alt Text column.
		$opts = [
			''        => __( 'All alt text', 'ai-alt-text-builder' ),
			'missing' => __( 'Missing alt text', 'ai-alt-text-builder' ),
			'short'   => __( 'Alt text too short', 'ai-alt-text-builder' ),
			'good'    => __( 'Good alt text', 'ai-alt-text-builder' ),
			'long'    => __( 'Alt text too long', 'ai-alt-text-builder' ),
		];
		echo '<label for="aatb-alt-filter" class="screen-reader-text">' . esc_html__( 'Filter by alt text', 'ai-alt-text-builder' ) . '</label>'
		   . '<select name="aatb_alt_filter" id="aatb-alt-filter">';
		foreach ( $opts as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $sel, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}
	public function filter_query( $clauses, $query ) {
		global $wpdb;
		if ( $query->get( 'post_type' ) !== 'attachment' ) return $clauses;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table filter parameter, no state change.
		$f = isset($_GET['aatb_alt_filter']) ? sanitize_key( wp_unslash( $_GET['aatb_alt_filter'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table sort parameter, no state change.
		if ( isset( $_GET['orderby'] ) && sanitize_key( wp_unslash( $_GET['orderby'] ) ) === 'aatb_score'
		     && is_admin() && $query->is_main_query() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table sort parameter, no state change.
			$dir = ( isset( $_GET['order'] ) && strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) === 'asc' ) ? 'ASC' : 'DESC';
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} AS aatb_sc ON (aatb_sc.post_id = {$wpdb->posts}.ID AND aatb_sc.meta_key = '_aatb_score')"
			                    . " LEFT JOIN {$wpdb->postmeta} AS aatb_al ON (aatb_al.post_id = {$wpdb->posts}.ID AND aatb_al.meta_key = '_wp_attachment_image_alt')";
			// An empty ALT is shown as 0 in the column, so sort it as 0 as well.
			$clauses['orderby'] = "CASE WHEN aatb_al.meta_value IS NULL OR aatb_al.meta_value = '' THEN 0"
			                    . " ELSE CAST(aatb_sc.meta_value AS UNSIGNED) END {$dir}, {$wpdb->posts}.ID DESC";
			$clauses['groupby'] = "{$wpdb->posts}.ID";
		}

		// Same limits as the Alt Text column (aatb_alt_quality), and images only: a PDF or a video
		// has no alt text and used to be listed as "without". "with"/"without": links before 1.0.21.
		if ( ! is_admin() || ! $query->is_main_query() ) return $clauses;
		$len  = "(SELECT CHAR_LENGTH(TRIM(aatb_m.meta_value)) FROM {$wpdb->postmeta} AS aatb_m"
		      . " WHERE aatb_m.post_id = {$wpdb->posts}.ID AND aatb_m.meta_key = '_wp_attachment_image_alt' LIMIT 1)";
		$cond = [
			'missing' => "COALESCE({$len}, 0) = 0",
			'without' => "COALESCE({$len}, 0) = 0",
			'short'   => "{$len} BETWEEN 1 AND 9",
			'good'    => "{$len} BETWEEN 10 AND 125",
			'long'    => "{$len} > 125",
			'with'    => "{$len} > 0",
		][ $f ] ?? '';
		if ( $cond ) {
			$clauses['where'] .= " AND {$wpdb->posts}.post_mime_type LIKE 'image/%' AND {$cond}";
		}
		return $clauses;
	}

	/* ………………… PLUGIN ACTION LINK ……………… */
	public function plugin_links( $links ) {
	$settings_link = '<a href="admin.php?page=ai-alt-text-builder">' . esc_html__( 'Settings', 'ai-alt-text-builder' ) . '</a>';
	array_unshift( $links, $settings_link );
	return $links;
   }
}
AATB_Plugin::get_instance();

