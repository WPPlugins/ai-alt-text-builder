<?php
/*  AI Alt Text Builder — Settings Page (Admin)
 *  Version: 2.0.0
 *  -----------------------------------------------------------
 *  • Three modes: Trial (25 free), BYOK (own OpenAI key), Pro (RankPilotAI)
 *  • Mode selection + Alt-Text Settings + Feature comparison
 *  -----------------------------------------------------------
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function aatb_register_settings() {}

/** Compare table mark: the symbol for the eye, the words for screen readers. */
function aatb_compare_mark( bool $included ): void {
	if ( $included ) {
		echo '<span class="aatb-check" aria-hidden="true">&#10003;</span><span class="screen-reader-text">' . esc_html__( 'Included', 'ai-alt-text-builder' ) . '</span>';
	} else {
		echo '<span class="aatb-cross" aria-hidden="true">&#10005;</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'ai-alt-text-builder' ) . '</span>';
	}
}

function aatb_render_settings_page() {
	$st = [];

	$opt   = get_option( 'aatb_settings', [] );
	$token = $opt['site_token']   ?? '';
	$model = $opt['model_choice'] ?? 'gpt-4.1-mini';
	$lang  = $opt['lang_choice']  ?? 'en';
	$mode  = function_exists( 'aatb_active_mode' ) ? aatb_active_mode() : 'none';

	/* ───────────── FORM SUBMISSIONS (nonce-protected) ───────────── */
	if ( isset($_POST['aatb_action']) ) {
		$action = sanitize_key( wp_unslash( $_POST['aatb_action'] ) );
		if ( ! check_admin_referer( $action ) ) {
			wp_die( 'Bad nonce' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}

		/* Save Site Key (Pro) */
		if ( $action === 'aatb_save_site_key' ) {
			$new = sanitize_text_field( wp_unslash( $_POST['site_token'] ?? '' ) );
			// A key copied from email, a PDF or a chat can carry invisible characters (no-break or
			// zero-width spaces, a byte order mark) or wrapping quotes or backticks at either end.
			// No valid key starts or ends with them, so they are removed before the check.
			$new = (string) preg_replace( '/^[\s\p{Z}\p{Cf}`"\']+|[\s\p{Z}\p{Cf}`"\']+$/u', '', $new );
			$chk = $new ? aatb_check_token_status( $new ) : [ 'error' => 'empty' ];

			if ( ! empty( $chk['error'] ) ) {
				// The key already saved stays: a typo or a short outage must not remove a working key
				// and leave the free trial or an OpenAI key in charge of this site.
				echo '<div class="notice notice-error"><p><strong>Site Key Error:</strong> '
				     . esc_html( (string)$chk['error'] ) . '</p></div>';
			} else {
				$opt['site_token'] = $new;
				$is_edu_key        = '' !== aatb_institution_slug( $new );
				if ( $is_edu_key ) {
					// An institutional site never falls back to the shared trial or to OpenAI, even if
					// its key were removed later, so those credentials are cleared.
					$opt['trial_token']     = '';
					$opt['trial_remaining'] = 0;
					$opt['openai_key']      = '';
				}
				$saved_msg = $is_edu_key
					? __( 'Site key saved. Institutional plan activated.', 'ai-alt-text-builder' )
					: __( 'Site Key saved. Pro mode activated!', 'ai-alt-text-builder' );
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $saved_msg ) . '</p></div>';
			}
			update_option( 'aatb_settings', $opt );
			$token = $opt['site_token'] ?? '';
			$mode  = function_exists( 'aatb_active_mode' ) ? aatb_active_mode() : 'none';
		}

		/* Alt-Text settings (model + language + custom prompt + auto_generate) */
		if ( $action === 'aatb_save_alt_settings' ) {
			$allowed = ['gpt-4.1-mini','gpt-4o','gpt-4.1'];
			$chosen  = sanitize_text_field( wp_unslash( $_POST['model_choice'] ?? 'gpt-4.1-mini' ) );
			$opt['model_choice'] = in_array( $chosen, $allowed, true ) ? $chosen : 'gpt-4.1-mini';

			$sel = sanitize_text_field( wp_unslash( $_POST['lang_choice'] ?? 'en' ) );
			$opt['lang_choice'] = ( $sel === 'other' )
				? sanitize_text_field( wp_unslash( $_POST['lang_custom'] ?? 'en' ) )
				: $sel;

			// The field itself stops at 1,500 characters (maxlength); this cut only catches a form
			// sent without it. Line breaks arrive as \r\n but count as one character in the field.
			$cp  = str_replace( "\r\n", "\n", sanitize_textarea_field( wp_unslash( $_POST['custom_prompt'] ?? '' ) ) );
			$cut = mb_strlen( $cp ) > 1500;
			if ( $cut ) { $cp = mb_substr( $cp, 0, 1500 ); }
			$opt['custom_prompt'] = $cp;

			$opt['auto_generate'] = ! empty( $_POST['auto_generate'] ) ? '1' : '';

			update_option( 'aatb_settings', $opt );

			$model = $opt['model_choice'];
			$lang  = $opt['lang_choice'];

			if ( $cut ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Settings saved. Custom directives were shortened to the 1,500-character limit.', 'ai-alt-text-builder' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
			}
		}
	}

	/* ───────────── PRO MODE: TOKEN / USAGE NORMALIZATION ───────────── */
	$usage=$limit=$remain=$site_usage=null;
	$membership='free';
	$allowed_models_ui = ['gpt-4.1-mini','gpt-4o','gpt-4.1'];

	// Institution slug of an rpedu_ key (requests go to the institution's own API), '' otherwise.
	$edu_slug = ( $token && $mode === 'pro' ) ? aatb_institution_slug( (string) $token ) : '';

	if ( $token && $mode === 'pro' ) {
		$st = aatb_check_token_status( $token );
		if ( empty( $st['error'] ) ) {
			$site_usage = (int)($st['site_usage'] ?? 0);
			$limit = (int)( $st['plan_limit_total'] ?? $st['plan_limit'] ?? $st['token_limit'] ?? 0 );

			$usage_total = null;
			foreach ( ['usage_total','all_usage','total_usage','token_usage','usage'] as $k ) {
				if ( isset($st[$k]) ) { $usage_total = (int)$st[$k]; break; }
			}
			if ( $usage_total === null ) { $usage_total = max(0, (int)$site_usage); }

			$remain     = aatb_status_remaining( $st );
			$usage      = (int)$usage_total;
			$membership = strtolower( trim( $st['membership'] ?? 'free' ) );

			if ( ! empty( $st['allowed_models'] ) && is_array( $st['allowed_models'] ) ) {
				$allowed_models_ui = array_values( array_intersect( $allowed_models_ui, $st['allowed_models'] ) );
				if ( empty($allowed_models_ui) ) { $allowed_models_ui = ['gpt-4.1-mini']; }
			}
		}

		$canonical = ['gpt-4.1-mini','gpt-4o','gpt-4.1'];
		$gate = [
			'free'    => ['gpt-4.1-mini'],
			'starter' => ['gpt-4.1-mini','gpt-4.1'],
			'creator' => ['gpt-4.1-mini','gpt-4.1','gpt-4o'],
			'expert'  => ['gpt-4.1-mini','gpt-4.1','gpt-4o'],
		];
		// 'institutional' is left out on purpose: its tiers are the allowed_models
		// intersection above, so all three show when the institution's API lists them.

		// When the institution's API cannot be reached, $membership is only the 'free' fallback.
		// An institutional plan then keeps its tiers and its saved choice instead of being reset
		// to Economical on every page view. Other keys keep this gate as before.
		if ( empty( $st['error'] ) || '' === $edu_slug ) {
			if ( isset($gate[$membership]) ) {
				$allowed_models_ui = array_values( array_intersect($canonical, $gate[$membership]) );
			}

			if ( ! in_array($model, $allowed_models_ui, true) ) {
				$model = 'gpt-4.1-mini';
				$opt['model_choice'] = $model;
				update_option('aatb_settings', $opt);
			}
		}
	}

	$trial_remaining = (int) ( $opt['trial_remaining'] ?? 0 );
	$byok_key_masked = '';
	if ( ! empty( $opt['openai_key'] ) ) {
		$k = $opt['openai_key'];
		$byok_key_masked = substr( $k, 0, 7 ) . str_repeat( '*', max( 0, strlen($k) - 11 ) ) . substr( $k, -4 );
	}

	$is_pro = $mode === 'pro';

	// Institutional plan: an rpedu_ key (requests go to the institution's own API) or the
	// "institutional" membership from token-info. Shown as "Institutional" instead of "Pro".
	$is_institutional = $is_pro && ( '' !== $edu_slug || 'institutional' === $membership );

	// The institution's API counts images, not tokens: every tier uses one image of the plan.
	$edu_cost = '' !== $edu_slug ? __( '1 image from your plan', 'ai-alt-text-builder' ) : '';
	?>

	<div class="aatb-settings-wrap">

		<!-- HEADER -->
		<div class="aatb-header">
			<div class="aatb-header-inner">
				<div class="aatb-header-left">
					<div class="aatb-logo-icon">
						<img src="<?php echo esc_url( AATB_URL . 'admin/assets/img/header-logo.png' ); ?>" alt="AI Alt Text Builder" width="36" height="36">
					</div>
					<div>
						<h1 class="aatb-header-title">AI Alt Text Builder</h1>
						<p class="aatb-header-subtitle">Media Library ALT Text Generator</p>
					</div>
				</div>
				<div class="aatb-header-right">
					<?php if ( $mode !== 'none' ) : ?>
					<?php $mode_labels = [ 'trial' => __( 'Free trial', 'ai-alt-text-builder' ), 'byok' => __( 'Own API key', 'ai-alt-text-builder' ), 'pro' => $is_institutional ? __( 'Institutional', 'ai-alt-text-builder' ) : __( 'Pro', 'ai-alt-text-builder' ) ]; ?>
					<span class="aatb-mode-pill aatb-mode-pill-<?php echo esc_attr( $mode ); ?>">
						<?php echo esc_html( $mode_labels[ $mode ] ?? ucfirst( $mode ) ); ?>
					</span>
					<?php endif; ?>
					<span class="aatb-version-badge">v<?php echo esc_html( AATB_VERSION ); ?></span>
				</div>
			</div>
		</div>

		<!-- MAIN CONTENT -->
		<div class="aatb-main-content">

		<!-- ==================== SECTION 1: MODE SELECTION ==================== -->
		<div class="aatb-section">
			<div class="aatb-section-header">
				<?php if ( $mode === 'none' ) : ?>
				<h2>Getting Started</h2>
				<p>Choose how you want to generate alt text for your images.</p>
				<?php else : ?>
				<h2>Your plan</h2>
				<p>Mode, usage and key for this site.</p>
				<?php endif; ?>
			</div>

			<?php if ( $mode === 'none' ) : ?>
			<!-- No mode selected: show 3 option cards -->
			<div class="aatb-mode-cards">

				<!-- Trial Card -->
				<div class="aatb-mode-card aatb-mode-card-trial">
					<div class="aatb-mode-card-badge">FREE</div>
					<h3>Free Trial</h3>
					<p class="aatb-mode-card-desc">Start instantly with 25 free alt text generations. No API key needed.</p>
					<ul class="aatb-mode-card-features">
						<li>25 free generations</li>
						<li>Economical quality tier</li>
						<li>English only</li>
						<li>One image at a time</li>
						<li>Alt text quality labels</li>
					</ul>
					<button type="button" class="aatb-btn aatb-btn-trial" id="aatb-start-trial">
						Start free trial
					</button>
					<p class="aatb-mode-card-note">No credit card required</p>
				</div>

				<!-- BYOK Card -->
				<div class="aatb-mode-card aatb-mode-card-byok">
					<div class="aatb-mode-card-badge">UNLIMITED</div>
					<h3>Your Own API Key</h3>
					<p class="aatb-mode-card-desc">Use your own OpenAI API key. You pay OpenAI directly, we don't touch your key.</p>
					<ul class="aatb-mode-card-features">
						<li>Unlimited generations</li>
						<li>OpenAI GPT-4.1 mini with your key</li>
						<li>English only</li>
						<li>One image at a time</li>
						<li>Alt text quality labels</li>
					</ul>
					<div class="aatb-byok-inline-form" id="aatb-byok-form" style="display:none;">
						<label for="aatb-byok-key" class="screen-reader-text"><?php esc_html_e( 'OpenAI API key', 'ai-alt-text-builder' ); ?></label>
						<input type="text" id="aatb-byok-key" placeholder="sk-..." autocomplete="off" spellcheck="false">
						<button type="button" class="aatb-btn aatb-btn-byok-save" id="aatb-save-byok">Save key</button>
					</div>
					<button type="button" class="aatb-btn aatb-btn-byok" id="aatb-show-byok-form">
						Enter OpenAI key
					</button>
					<p class="aatb-mode-card-note">Your key stays on your server</p>
				</div>

				<!-- Pro Card -->
				<div class="aatb-mode-card aatb-mode-card-pro">
					<div class="aatb-mode-card-badge">PRO</div>
					<h3>RankPilotAI Pro</h3>
					<p class="aatb-mode-card-desc">Full power with zero API hassle. We handle everything, just use your tokens.</p>
					<ul class="aatb-mode-card-features">
						<li>No API key needed</li>
						<li>Bulk generation</li>
						<li>Auto-generate on upload</li>
						<li>All quality tiers</li>
						<li>All languages</li>
						<li>Custom directives</li>
						<li>Alt text quality labels</li>
					</ul>
					<form method="post" class="aatb-pro-inline-form" id="aatb-pro-form" style="display:none;">
						<?php wp_nonce_field('aatb_save_site_key'); ?>
						<input type="hidden" name="aatb_action" value="aatb_save_site_key">
						<label for="aatb-pro-site-key" class="screen-reader-text"><?php esc_html_e( 'Site key', 'ai-alt-text-builder' ); ?></label>
						<input type="text" id="aatb-pro-site-key" name="site_token" placeholder="rp_xxxxxxxxxxxxxxxxx" autocomplete="off" spellcheck="false" required>
						<button type="submit" class="aatb-btn aatb-btn-pro-save">Save key</button>
					</form>
					<button type="button" class="aatb-btn aatb-btn-pro" id="aatb-show-pro-form">
						Enter site key
					</button>
					<p class="aatb-mode-card-note">
						<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener">Get a site key</a>
					</p>
				</div>
			</div>

			<?php elseif ( $mode === 'trial' ) : ?>
			<!-- Trial active -->
			<div class="aatb-active-mode-panel aatb-panel-trial">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon">
						<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
					</div>
					<div>
						<h3>Free Trial Active</h3>
						<p><?php echo esc_html( $trial_remaining ); ?> of 25 tokens remaining</p>
					</div>
				</div>
				<div class="aatb-trial-bar-wrap">
					<div class="aatb-trial-bar">
						<div class="aatb-trial-bar-fill" style="width:<?php echo esc_attr( round( ($trial_remaining / 25) * 100 ) ); ?>%"></div>
					</div>
					<span class="aatb-trial-bar-label"><?php echo esc_html( $trial_remaining ); ?> / 25</span>
				</div>

				<?php if ( $trial_remaining <= 0 ) : ?>
				<div class="aatb-trial-exhausted">
					<p>Your trial tokens are used up. Choose one of these options to continue:</p>
					<div class="aatb-trial-cta-row">
						<button type="button" class="aatb-btn aatb-btn-byok" id="aatb-show-byok-form">Use your OpenAI key (free)</button>
						<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-btn aatb-btn-pro">Upgrade to Pro</a>
					</div>
				</div>
				<?php endif; ?>

				<div class="aatb-byok-inline-form" id="aatb-byok-form" style="display:none;">
					<label for="aatb-byok-key" class="screen-reader-text"><?php esc_html_e( 'OpenAI API key', 'ai-alt-text-builder' ); ?></label>
					<input type="text" id="aatb-byok-key" placeholder="sk-..." autocomplete="off" spellcheck="false">
					<button type="button" class="aatb-btn aatb-btn-byok-save" id="aatb-save-byok">Save key</button>
				</div>

				<div class="aatb-panel-footer">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-upsell-link">
						Upgrade to Pro: it reads text inside images, writes in your language, works in bulk and automatically on upload, and offers all quality tiers, with no API key to manage
					</a>
				</div>
			</div>

			<?php elseif ( $mode === 'byok' ) : ?>
			<!-- BYOK active -->
			<div class="aatb-active-mode-panel aatb-panel-byok">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon">
						<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>
					</div>
					<div>
						<h3>OpenAI API Key Active</h3>
						<p>Unlimited single image generations</p>
					</div>
				</div>

				<div class="aatb-byok-key-display">
					<code><?php echo esc_html( $byok_key_masked ); ?></code>
					<button type="button" class="aatb-btn aatb-btn-sm aatb-btn-danger" id="aatb-remove-byok">Remove key</button>
				</div>

				<div class="aatb-panel-footer">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-upsell-link">
						Upgrade to Pro: it reads text inside images, writes in your language, works in bulk and automatically on upload, and offers all quality tiers
					</a>
				</div>
			</div>

			<?php elseif ( $mode === 'pro' ) : ?>
			<!-- Pro active -->
			<div class="aatb-active-mode-panel aatb-panel-pro">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon aatb-panel-icon-pro">
						<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
					</div>
					<div>
						<h3><?php echo esc_html( $is_institutional ? __( 'Institutional Plan Active', 'ai-alt-text-builder' ) : __( 'Pro Mode Active', 'ai-alt-text-builder' ) ); ?></h3>
						<p>Full access to all features</p>
					</div>
					<span class="aatb-badge aatb-badge-success">Connected</span>
				</div>


				<?php if ( $usage !== null ) : ?>
				<div class="aatb-usage-grid">
					<div class="aatb-usage-stat">
						<span class="aatb-usage-label">Website</span>
						<span class="aatb-usage-value"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span>
					</div>
					<div class="aatb-usage-stat">
						<span class="aatb-usage-label">Used</span>
						<span class="aatb-usage-value aatb-usage-number"><?php echo esc_html( number_format_i18n( (int) $usage ) ); ?></span>
					</div>
					<div class="aatb-usage-stat">
						<span class="aatb-usage-label">Limit</span>
						<span class="aatb-usage-value aatb-usage-number"><?php echo esc_html( number_format_i18n( (int) $limit ) ); ?></span>
					</div>
					<div class="aatb-usage-stat">
						<span class="aatb-usage-label">Remaining</span>
						<span class="aatb-usage-value aatb-usage-number <?php echo (int)$remain === 0 ? 'aatb-danger' : 'aatb-success'; ?>">
							<?php echo esc_html( number_format_i18n( (int) $remain ) ); ?>
						</span>
					</div>
				</div>

				<?php
				$pct = $limit ? round( ( ( (int) $limit - (int) $remain ) / max( 1, (int) $limit ) ) * 100 ) : 0;
				$pct = max( 0, min( 100, (int) $pct ) );
				$bar_color = ( (int) $remain === 0 ) ? '#d63638' : '#2271b1';
				?>
				<div class="aatb-progress-wrap">
					<div class="aatb-progress-bar">
						<div class="aatb-progress-fill" style="width:<?php echo (int) $pct; ?>%;background:<?php echo esc_attr( $bar_color ); ?>;"></div>
					</div>
					<span class="aatb-progress-label"><?php echo (int) $pct; ?>% used</span>
				</div>

				<?php
				// No buy button on an institutional plan: tokens bought on rankpilotai.com do not reach the institution's own API.
				if ( ! $is_institutional ) :
				?>
				<div class="aatb-usage-cta">
					<?php
					$btn_label = ( $membership === 'free' ) ? __( 'Get Premium', 'ai-alt-text-builder' ) : __( 'Buy tokens', 'ai-alt-text-builder' );
					$btn_url   = ( $membership === 'free' )
						? 'https://rankpilotai.com/ai-alt-text-builder-pricing/'
						: 'https://rankpilotai.com/tokens-1/?plugin=ai-alt-text-builder';
					?>
					<a href="<?php echo esc_url( $btn_url ); ?>" target="_blank" rel="noopener" class="aatb-btn">
						<?php echo esc_html( $btn_label ); ?>
					</a>
				</div>
				<?php endif; ?>
				<?php endif; ?>

				<!-- Site key: masked, it works like a password -->
				<?php
				$t_len      = strlen( (string) $token );
				$token_mask = $t_len > 8 ? substr( $token, 0, 4 ) . str_repeat( '•', 8 ) . substr( $token, -4 ) : str_repeat( '•', 8 );
				?>
				<div class="aatb-update-key">
					<div class="aatb-key-row">
						<span class="aatb-key-label"><?php esc_html_e( 'Site key', 'ai-alt-text-builder' ); ?></span>
						<code class="aatb-key-masked"><?php echo esc_html( $token_mask ); ?></code>
						<button type="button" class="aatb-btn aatb-btn-sm" id="aatb-change-key" aria-expanded="false" aria-controls="aatb-change-key-form"><?php esc_html_e( 'Change site key', 'ai-alt-text-builder' ); ?></button>
					</div>
					<form method="post" class="aatb-field-row" id="aatb-change-key-form" hidden>
						<?php wp_nonce_field('aatb_save_site_key'); ?>
						<input type="hidden" name="aatb_action" value="aatb_save_site_key">
						<label class="screen-reader-text" for="aatb-new-site-key"><?php esc_html_e( 'New site key', 'ai-alt-text-builder' ); ?></label>
						<input type="text" id="aatb-new-site-key" name="site_token" value="" placeholder="<?php esc_attr_e( 'Paste your new site key', 'ai-alt-text-builder' ); ?>" autocomplete="off" required>
						<button type="submit" class="aatb-btn aatb-btn-primary"><?php esc_html_e( 'Save key', 'ai-alt-text-builder' ); ?></button>
					</form>
				</div>
			</div>
			<?php endif; ?>
		</div>

		<!-- ==================== SECTION 2: ALT-TEXT SETTINGS ==================== -->
		<?php if ( $mode !== 'none' ) : ?>
		<div class="aatb-section">
			<div class="aatb-section-header">
				<h2>Alt text settings</h2>
				<p>Configure how AI generates alt text for your images.</p>
			</div>

			<form method="post">
				<?php wp_nonce_field('aatb_save_alt_settings'); ?>
				<input type="hidden" name="aatb_action" value="aatb_save_alt_settings">

				<!-- Model Selection -->
				<div class="aatb-card">
					<div class="aatb-card-header">
						<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
						<h3>Quality tier</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-lock-badge">
							<svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zM12 3c1.66 0 3 1.34 3 3v2H9V6c0-1.66 1.34-3 3-3zm0 14c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
							Economical only
						</span>
						<?php endif; ?>
					</div>

					<!-- The heading above names the group on screen; the legend names it for screen readers. -->
					<fieldset class="aatb-model-fieldset">
						<legend class="screen-reader-text"><?php esc_html_e( 'Quality tier', 'ai-alt-text-builder' ); ?></legend>
						<div class="aatb-model-grid">
							<label class="aatb-model-card <?php echo ($model === 'gpt-4.1-mini') ? 'selected' : ''; ?>">
								<input type="radio" name="model_choice" value="gpt-4.1-mini" <?php checked( $model, 'gpt-4.1-mini' ); ?>>
								<div class="aatb-model-card-inner">
									<span class="aatb-model-dot" style="background:#22c55e;"></span>
									<div class="aatb-model-info">
										<strong>Economical</strong>
										<span class="aatb-model-tag">Fast, accurate descriptions</span>
									</div>
									<span class="aatb-model-cost"><?php echo esc_html( '' !== $edu_cost ? $edu_cost : '1 token / image' ); ?></span>
								</div>
							</label>

							<label class="aatb-model-card <?php echo ($model === 'gpt-4.1') ? 'selected' : ''; ?> <?php echo ( ! $is_pro || ! in_array('gpt-4.1',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>">
								<input type="radio" name="model_choice" value="gpt-4.1"
									   <?php checked( $model, 'gpt-4.1' ); ?>
									   <?php echo ( ! $is_pro || ! in_array('gpt-4.1',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>>
								<div class="aatb-model-card-inner">
									<span class="aatb-model-dot" style="background:#3b82f6;"></span>
									<div class="aatb-model-info">
										<strong>Balanced</strong>
										<span class="aatb-model-tag">More detail</span>
									</div>
									<span class="aatb-model-cost"><?php echo esc_html( '' !== $edu_cost ? $edu_cost : '3 tokens / image' ); ?></span>
									<?php if ( ! $is_pro ) : ?><span class="aatb-pro-tag">PRO</span><?php endif; ?>
								</div>
							</label>

							<label class="aatb-model-card <?php echo ($model === 'gpt-4o') ? 'selected' : ''; ?> <?php echo ( ! $is_pro || ! in_array('gpt-4o',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>">
								<input type="radio" name="model_choice" value="gpt-4o"
									   <?php checked( $model, 'gpt-4o' ); ?>
									   <?php echo ( ! $is_pro || ! in_array('gpt-4o',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>>
								<div class="aatb-model-card-inner">
									<span class="aatb-model-dot" style="background:#a855f7;"></span>
									<div class="aatb-model-info">
										<strong>Premium</strong>
										<span class="aatb-model-tag">Most detailed</span>
									</div>
									<span class="aatb-model-cost"><?php echo esc_html( '' !== $edu_cost ? $edu_cost : '5 tokens / image' ); ?></span>
									<?php if ( ! $is_pro ) : ?><span class="aatb-pro-tag">PRO</span><?php endif; ?>
								</div>
							</label>
						</div>
					</fieldset>
					<p class="aatb-field-hint aatb-provider-note">
						<?php if ( $mode === 'byok' ) : ?>
						<?php esc_html_e( 'Your own key mode uses OpenAI GPT-4.1 mini, called directly from this site with your key.', 'ai-alt-text-builder' ); ?>
						<?php elseif ( '' !== $edu_slug ) : ?>
						<?php
						printf(
							/* translators: %s: host name of the institution's own API, for example edu-example.rankpilotai.com. */
							esc_html__( 'Alt text is generated by your institution\'s own RankPilotAI service at %s, which uses Anthropic Claude with processing in the US. Images are passed by URL and not stored.', 'ai-alt-text-builder' ),
							esc_html( 'edu-' . $edu_slug . '.rankpilotai.com' )
						);
						?>
						<?php else : ?>
						<?php esc_html_e( 'Alt text is generated by the RankPilotAI service, which uses Anthropic Claude with OpenAI as an automatic fallback. Images are passed by URL and not stored.', 'ai-alt-text-builder' ); ?>
						<?php endif; ?>
					</p>
				</div>

				<!-- Language Selection -->
				<div class="aatb-card">
					<div class="aatb-card-header">
						<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
						<h3>Alt text language</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-lock-badge">
							<svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zM12 3c1.66 0 3 1.34 3 3v2H9V6c0-1.66 1.34-3 3-3zm0 14c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
							English only
						</span>
						<?php endif; ?>
					</div>

					<div class="aatb-field">
						<?php if ( $is_pro ) : ?>
						<label for="lang_choice" class="screen-reader-text"><?php esc_html_e( 'Alt text language', 'ai-alt-text-builder' ); ?></label>
						<select id="lang_choice" name="lang_choice" aria-describedby="aatb-lang-hint">
							<option value="en" lang="en" <?php selected($lang,'en'); ?>>English</option>
							<option value="de" lang="de" <?php selected($lang,'de'); ?>>Deutsch</option>
							<option value="fr" lang="fr" <?php selected($lang,'fr'); ?>>Fran&ccedil;ais</option>
							<option value="es" lang="es" <?php selected($lang,'es'); ?>>Espa&ntilde;ol</option>
							<option value="tr" lang="tr" <?php selected($lang,'tr'); ?>>T&uuml;rk&ccedil;e</option>
							<option value="other" <?php if( ! in_array($lang,['en','de','fr','es','tr'],true) ) echo 'selected'; ?>>
								Other / Custom
							</option>
						</select>
						<label for="lang_custom" class="screen-reader-text"><?php esc_html_e( 'Custom language', 'ai-alt-text-builder' ); ?></label>
						<input type="text" id="lang_custom" name="lang_custom" aria-describedby="aatb-lang-hint"
							placeholder="e.g. Italian, Dutch, Arabic"
							value="<?php echo esc_attr( ! in_array($lang,['en','de','fr','es','tr'],true) ? $lang : '' ); ?>"
							style="margin-top:8px;<?php echo in_array($lang,['en','de','fr','es','tr'],true) ? 'display:none;' : ''; ?>">
						<p class="aatb-field-hint" id="aatb-lang-hint">Select "Other / Custom" and type the language exactly as you'd like it.</p>
						<?php else : ?>
						<input type="hidden" name="lang_choice" value="en">
						<div class="aatb-locked-value">English <span class="aatb-pro-tag">All languages with Pro</span></div>
						<?php endif; ?>
					</div>
				</div>

				<!-- Custom Prompt (Pro only) -->
				<div class="aatb-card <?php echo ! $is_pro ? 'aatb-card-locked' : ''; ?>">
					<div class="aatb-card-header">
						<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
						<h3>Custom directives</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-pro-tag">PRO</span>
						<?php endif; ?>
					</div>

					<div class="aatb-field">
						<?php if ( $is_pro ) : ?>
						<label for="custom_prompt" class="screen-reader-text"><?php esc_html_e( 'Custom directives', 'ai-alt-text-builder' ); ?></label>
						<textarea id="custom_prompt" name="custom_prompt" rows="4" maxlength="1500" aria-describedby="aatb-custom-hint"
								  placeholder="e.g. Always mention the brand name first..."><?php
							echo esc_textarea( $opt['custom_prompt'] ?? '' ); ?></textarea>
						<p class="aatb-field-hint" id="aatb-custom-hint">
							Optional, up to 1,500 characters. Add brand or style guidance. Your note is appended to the
							built-in instructions and takes priority over general rules; the alt text itself always stays
							within 125 characters.
						</p>
						<?php else : ?>
						<div class="aatb-locked-placeholder">
							<p>Add custom brand or style guidance to your alt text generations.</p>
							<span class="aatb-pro-tag">Available with Pro</span>
						</div>
						<?php endif; ?>
					</div>
				</div>

				<!-- Auto-Generate on Upload (Pro only) -->
				<div class="aatb-card <?php echo ! $is_pro ? 'aatb-card-locked' : ''; ?>">
					<div class="aatb-card-header">
						<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><polyline points="13 2 13 9 20 9"/></svg>
						<h3>Auto-generate on upload</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-pro-tag">PRO</span>
						<?php endif; ?>
					</div>

					<?php if ( $is_pro ) : ?>
					<label class="aatb-toggle-row">
						<input type="checkbox" name="auto_generate" value="1" <?php checked( ! empty( $opt['auto_generate'] ) ); ?>>
						<span class="aatb-toggle-label">Automatically generate alt text when a new image is uploaded</span>
					</label>
					<?php else : ?>
					<div class="aatb-locked-placeholder">
						<p>Automatically generate alt text every time you upload an image.</p>
						<span class="aatb-pro-tag">Available with Pro</span>
					</div>
					<?php endif; ?>
				</div>

				<!-- Save Button -->
				<div class="aatb-form-actions">
					<button type="submit" class="aatb-btn aatb-btn-primary aatb-btn-lg">
						<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
						Save settings
					</button>
				</div>
			</form>
		</div>
		<?php endif; ?>

		<!-- ==================== SECTION 3: FEATURE COMPARISON (not shown to Pro users) ==================== -->
		<?php if ( $mode !== 'pro' ) : ?>
		<div class="aatb-section">
			<div class="aatb-section-header">
				<h2 id="aatb-compare-title">Compare modes</h2>
				<p>See what's available in each mode.</p>
			</div>

			<div class="aatb-card">
				<!-- Scrolls on its own on a narrow screen, so the page does not; focusable for keyboard scrolling. -->
				<div class="aatb-table-scroll" role="region" aria-labelledby="aatb-compare-title" tabindex="0">
				<table class="aatb-compare-table" aria-labelledby="aatb-compare-title">
					<thead>
						<tr>
							<th scope="col">Feature</th>
							<th scope="col">Free Trial</th>
							<th scope="col">Own API Key</th>
							<th scope="col">Pro</th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<th scope="row">No API key needed</th>
							<td><?php aatb_compare_mark( true ); ?></td>
							<td><?php aatb_compare_mark( false ); ?> <small>Your OpenAI key</small></td>
							<td><?php aatb_compare_mark( true ); ?> <small>We handle it</small></td>
						</tr>
						<tr>
							<th scope="row">One-click generation</th>
							<td><?php aatb_compare_mark( true ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
						</tr>
						<tr>
							<th scope="row">Bulk generation</th>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
						</tr>
						<tr>
							<th scope="row">Auto-generate on upload</th>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
						</tr>
						<tr>
							<th scope="row">Alt text quality labels</th>
							<td><?php aatb_compare_mark( true ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
						</tr>
						<tr>
							<th scope="row">Languages</th>
							<td>English</td>
							<td>English</td>
							<td>All languages</td>
						</tr>
						<tr>
							<th scope="row">Quality tiers</th>
							<td>Economical</td>
							<td>GPT-4.1 mini</td>
							<td>Economical / Balanced / Premium</td>
						</tr>
						<tr>
							<th scope="row">Custom directives</th>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( false ); ?></td>
							<td><?php aatb_compare_mark( true ); ?></td>
						</tr>
						<tr>
							<th scope="row">Generations</th>
							<td>25 lifetime</td>
							<td>Unlimited</td>
							<td>Plan-based</td>
						</tr>
					</tbody>
				</table>
				</div>

				<div class="aatb-compare-cta">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-btn aatb-btn-pro aatb-btn-lg">
						<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
						Get Pro
					</a>
				</div>
			</div>
		</div>
		<?php endif; ?>

		</div>
	</div>

	<!-- =========================================================
	      SETTINGS PAGE CSS
	========================================================= -->
	<style>
	/* ========== RESET & BASE ========== */
	.aatb-settings-wrap{
		max-width:1100px;
		margin:0 20px 40px 0;
		font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen,Ubuntu,Cantarell,"Helvetica Neue",Arial,sans-serif;
		font-size:14px;
		color:#1e293b;
		line-height:1.6;
	}
	.aatb-settings-wrap *{box-sizing:border-box;}

	/* ========== HEADER ========== */
	.aatb-header{
		background:#fff;
		border:1px solid #dcdcde;
		border-bottom:none;
		border-radius:8px 8px 0 0;
		padding:0;
		margin-top:20px;
	}
	.aatb-header-inner{
		display:flex;
		align-items:center;
		justify-content:space-between;
		padding:18px 32px;
	}
	.aatb-header-left{display:flex;align-items:center;gap:16px;}
	.aatb-logo-icon{
		width:44px;height:44px;
		background:#f0f6fc;
		border-radius:12px;
		display:flex;align-items:center;justify-content:center;
		flex-shrink:0;
	}
	.aatb-logo-icon img{border-radius:6px;}
	.aatb-header-title{
		font-size:20px;font-weight:600;color:#1d2327;margin:0;line-height:1.3;padding:0;
	}
	.aatb-header-subtitle{
		font-size:13px;color:#646970;margin:2px 0 0;
	}
	.aatb-header-right{display:flex;align-items:center;gap:10px;}
	.aatb-version-badge{
		background:#f0f0f1;
		color:#50575e;
		padding:4px 12px;
		border-radius:20px;
		font-size:12px;
		font-weight:600;
	}
	.aatb-mode-pill{
		padding:3px 12px;
		border-radius:20px;
		font-size:12px;
		font-weight:600;
	}
	.aatb-mode-pill-trial{background:#f0f6fc;color:#135e96;}
	.aatb-mode-pill-byok{background:#f0f6fc;color:#135e96;}
	.aatb-mode-pill-pro{background:#edfaef;color:#00631c;}

	/* ========== MAIN CONTENT ========== */
	.aatb-main-content{
		background:#f6f7f7;
		border:1px solid #dcdcde;
		border-radius:0 0 8px 8px;
		padding:32px;
	}

	/* ========== SECTIONS ========== */
	.aatb-section{margin-bottom:36px;}
	.aatb-section:last-child{margin-bottom:0;}
	.aatb-section-header{margin-bottom:20px;}
	.aatb-section-header h2{
		font-size:20px;font-weight:700;color:#0f172a;margin:0 0 4px;
	}
	.aatb-section-header p{
		font-size:14px;color:#475569;margin:0;
	}

	/* ========== MODE CARDS (none state) ========== */
	.aatb-mode-cards{
		display:grid;
		grid-template-columns:repeat(3,1fr);
		gap:20px;
	}
	.aatb-mode-card{
		background:#fff;
		border:1px solid #dcdcde;
		border-radius:8px;
		padding:28px 24px;
		position:relative;
		display:flex;
		flex-direction:column;
		transition:border-color .2s,box-shadow .2s;
	}
	.aatb-mode-card:hover{
		border-color:#2271b1;
	}
	.aatb-mode-card-badge{
		position:absolute;
		top:-1px;right:20px;
		padding:4px 14px;
		border-radius:0 0 8px 8px;
		font-size:10px;
		font-weight:700;
		letter-spacing:1px;
	}
	.aatb-mode-card-trial .aatb-mode-card-badge,
	.aatb-mode-card-byok .aatb-mode-card-badge{background:#f0f6fc;color:#135e96;}
	.aatb-mode-card-pro .aatb-mode-card-badge{background:#2271b1;color:#fff;}

	.aatb-mode-card h3{
		font-size:18px;font-weight:700;color:#0f172a;margin:0 0 8px;
	}
	.aatb-mode-card-desc{
		font-size:13px;color:#64748b;margin:0 0 16px;line-height:1.5;
	}
	.aatb-mode-card-features{
		list-style:none;padding:0;margin:0 0 20px;flex:1;
	}
	.aatb-mode-card-features li{
		font-size:13px;color:#334155;
		padding:5px 0 5px 22px;
		position:relative;
	}
	.aatb-mode-card-features li::before{
		content:"\2713";
		content:"\2713" / ""; /* decorative: no text for screen readers where supported */
		position:absolute;left:0;top:5px;
		color:#007017;font-weight:700;font-size:13px;
	}
	.aatb-mode-card-features li.aatb-feature-na{color:#94a3b8;}
	.aatb-mode-card-features li.aatb-feature-na::before{
		content:"\2715";color:#ef4444;
	}
	.aatb-mode-card-note{
		font-size:11px;color:#475569;text-align:center;margin:10px 0 0;
	}
	.aatb-mode-card-note a{color:#1d4ed8;text-decoration:underline;}
	.aatb-mode-card-note a:hover{text-decoration:underline;}

	/* ========== ACTIVE MODE PANELS ========== */
	.aatb-active-mode-panel{
		background:#fff;
		border:2px solid #e2e8f0;
		border-radius:12px;
		padding:28px;
	}
	.aatb-panel-trial,
	.aatb-panel-byok,
	.aatb-panel-pro{border-color:#dcdcde;}

	.aatb-panel-header{
		display:flex;flex-wrap:wrap;align-items:center;gap:16px;
		margin-bottom:20px;
	}
	.aatb-panel-icon{
		width:44px;height:44px;
		background:#f0fdf4;color:#16a34a;
		border-radius:10px;
		display:flex;align-items:center;justify-content:center;
		flex-shrink:0;
	}
	.aatb-panel-icon,
	.aatb-panel-byok .aatb-panel-icon,
	.aatb-panel-icon-pro{background:#f0f6fc !important;color:#2271b1 !important;}

	.aatb-panel-header h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
	.aatb-panel-header p{font-size:13px;color:#64748b;margin:4px 0 0;}

	.aatb-panel-footer{
		margin-top:20px;
		padding-top:16px;
		border-top:1px solid #f1f5f9;
	}
	.aatb-upsell-link{
		font-size:13px;color:#1d4ed8;text-decoration:none;font-weight:500;
	}
	.aatb-upsell-link:hover{text-decoration:underline;}

	/* Trial bar */
	.aatb-trial-bar-wrap{
		display:flex;align-items:center;gap:12px;
		margin-bottom:16px;
	}
	.aatb-trial-bar{
		flex:1;height:12px;
		background:#e2e8f0;border-radius:12px;
		overflow:hidden;
	}
	.aatb-trial-bar-fill{
		height:100%;border-radius:12px;
		background:linear-gradient(90deg,#22c55e,#16a34a);
		transition:width .6s ease;
	}
	.aatb-trial-bar-label{
		font-size:13px;font-weight:600;color:#334155;white-space:nowrap;
	}
	.aatb-trial-exhausted{
		background:#fef2f2;border:1px solid #fecaca;border-radius:8px;
		padding:16px;margin-bottom:16px;
	}
	.aatb-trial-exhausted p{margin:0 0 12px;font-size:13px;color:#991b1b;}
	.aatb-trial-cta-row{display:flex;gap:10px;flex-wrap:wrap;}

	/* BYOK key display */
	.aatb-byok-key-display{
		display:flex;align-items:center;gap:12px;
		background:#f8fafc;border:1px solid #e2e8f0;
		border-radius:8px;padding:12px 16px;
	}
	.aatb-byok-key-display code{
		flex:1;font-size:14px;color:#334155;background:none;word-break:break-all;
	}

	/* BYOK inline form */
	.aatb-byok-inline-form{
		display:flex;gap:10px;margin-top:12px;
	}
	/* Field borders #8c8f94 (3.2:1 on white) and the WordPress focus style: a 2px blue edge,
	   plus a transparent outline that Windows high contrast mode turns visible. */
	.aatb-byok-inline-form input{
		flex:1;padding:10px 14px;font-size:14px;
		border:1px solid #8c8f94;border-radius:8px;
		background:#fff;color:#1e293b;
	}
	.aatb-byok-inline-form input:focus{
		outline:2px solid transparent;border-color:#2271b1;
		box-shadow:0 0 0 1px #2271b1;
	}
	.aatb-pro-inline-form{
		display:flex;gap:10px;margin-top:12px;
	}
	.aatb-pro-inline-form input[type="text"]{
		flex:1;padding:10px 14px;font-size:14px;
		border:1px solid #8c8f94;border-radius:8px;
		background:#fff;color:#1e293b;
	}

	/* ========== CARDS ========== */
	.aatb-card{
		background:#fff;
		border:1px solid #e2e8f0;
		border-radius:10px;
		padding:24px;
		margin-bottom:20px;
		transition:box-shadow .2s ease;
	}
	.aatb-card:hover{box-shadow:none;}
	.aatb-card-locked{}
	.aatb-card-header{
		display:flex;
		align-items:center;
		gap:10px;
		margin-bottom:20px;
		padding-bottom:16px;
		border-bottom:1px solid #f1f5f9;
		color:#334155;
	}
	.aatb-card-header h3{
		font-size:16px;font-weight:600;margin:0;color:#0f172a;flex:1;
	}

	/* ========== BADGES & TAGS ========== */
	.aatb-badge{
		padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.3px;text-transform:uppercase;
	}
	.aatb-badge-success{background:#dcfce7;color:#166534;}

	.aatb-lock-badge{
		display:inline-flex;align-items:center;gap:4px;
		padding:3px 10px;border-radius:20px;
		font-size:11px;font-weight:600;
		background:#f1f5f9;color:#475569;
	}
	.aatb-pro-tag{
		display:inline-flex;align-items:center;gap:4px;
		padding:2px 8px;border-radius:4px;
		font-size:10px;font-weight:700;
		background:#fef3c7;color:#92400e;
		letter-spacing:.3px;
	}
	.aatb-locked-value{
		padding:10px 14px;
		background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;
		font-size:14px;color:#475569;
		display:flex;align-items:center;gap:10px;
	}
	.aatb-locked-placeholder{
		padding:16px;
		background:#f8fafc;border:1px dashed #e2e8f0;border-radius:8px;
		text-align:center;
	}
	.aatb-locked-placeholder p{margin:0 0 8px;font-size:13px;color:#475569;}

	/* ========== FORMS ========== */
	.aatb-field{display:flex;flex-direction:column;gap:6px;}
	.aatb-field label{font-size:13px;font-weight:600;color:#334155;}
	.aatb-field input[type="text"],
	.aatb-field textarea,
	.aatb-field select{
		width:100%;
		padding:10px 14px;
		font-size:14px;
		border:1px solid #8c8f94;
		border-radius:8px;
		background:#fff;
		color:#1e293b;
		transition:border-color .15s ease,box-shadow .15s ease;
		font-family:inherit;
	}
	.aatb-field input[type="text"]:focus,
	.aatb-field textarea:focus,
	.aatb-field select:focus{
		outline:2px solid transparent;
		border-color:#2271b1;
		box-shadow:0 0 0 1px #2271b1;
	}
	.aatb-field textarea{resize:vertical;min-height:100px;}
	.aatb-field select{
		appearance:none;-webkit-appearance:none;-moz-appearance:none;
		background:#fff
			url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%23334155'%3E%3Cpath d='M7 10l5 5 5-5'/%3E%3C/svg%3E")
			no-repeat right 12px center;
		background-size:14px 14px;
		padding-right:40px;
	}
	.aatb-field-hint{
		font-size:12px;color:#475569;margin:0;line-height:1.5;
	}
	.aatb-field-hint a{color:#1d4ed8;text-decoration:underline;}
	.aatb-field-hint a:hover{text-decoration:underline;}

	.aatb-field-row{
		display:flex;gap:10px;align-items:center;
	}
	.aatb-field-row input[type="text"]{
		flex:1;
		padding:10px 14px;font-size:14px;
		border:1px solid #8c8f94;border-radius:8px;
		background:#fff;color:#1e293b;
	}
	.aatb-field-row input[type="text"]:focus{
		outline:2px solid transparent;border-color:#2271b1;
		box-shadow:0 0 0 1px #2271b1;
	}

	/* Toggle row */
	.aatb-toggle-row{
		display:flex;align-items:center;gap:12px;cursor:pointer;
		padding:8px 0;
	}
	.aatb-toggle-row input[type="checkbox"]{
		width:18px;height:18px;cursor:pointer;
	}
	.aatb-toggle-label{font-size:14px;color:#334155;}

	/* ========== SITE KEY (masked) ========== */
	.aatb-key-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
	.aatb-key-label{font-size:13px;font-weight:600;color:#1d2327;}
	.aatb-key-masked{font-size:13px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:4px 10px;letter-spacing:.5px;color:#50575e;}
	#aatb-change-key-form{margin-top:12px;}
	#aatb-change-key-form[hidden]{display:none !important;}
	.aatb-provider-note{margin:12px 2px 0;}

	/* ========== BUTTONS ==========
	 * WordPress admin button language (1.0.18): flat, 3px corners, no gradients
	 * or shadows. Main action = WP primary blue, other actions = WP secondary.
	 */
	.aatb-btn{
		display:inline-flex;align-items:center;justify-content:center;gap:6px;
		min-height:32px;padding:0 14px;
		font-size:13px;font-weight:400;line-height:2.15384615;
		border:1px solid #2271b1;border-radius:3px;
		background:#f6f7f7;color:#2271b1 !important;
		cursor:pointer;text-decoration:none;white-space:nowrap;
		box-shadow:none;transition:none;
	}
	.aatb-btn:hover{background:#f0f0f1;border-color:#0a4b78;color:#0a4b78 !important;}
	.aatb-btn:focus{outline:2px solid transparent;box-shadow:0 0 0 1px #fff,0 0 0 3px #2271b1;}
	.aatb-btn-primary,.aatb-btn-trial,.aatb-btn-pro,.aatb-btn-pro-save,.aatb-btn-byok-save{
		background:#2271b1;border-color:#2271b1;color:#fff !important;
	}
	.aatb-btn-primary:hover,.aatb-btn-trial:hover,.aatb-btn-pro:hover,.aatb-btn-pro-save:hover,.aatb-btn-byok-save:hover{
		background:#135e96;border-color:#135e96;color:#fff !important;
	}
	.aatb-btn-trial,.aatb-btn-byok,.aatb-btn-pro{width:100%;}
	.aatb-btn-sm{min-height:30px;padding:0 10px;font-size:13px;}
	.aatb-btn-danger{background:#fff;border-color:#d63638;color:#d63638 !important;}
	.aatb-btn-danger:hover{background:#d63638;border-color:#d63638;color:#fff !important;}
	.aatb-btn-lg{min-height:36px;padding:0 18px;font-size:14px;}
	.aatb-btn:disabled,.aatb-btn[disabled],.aatb-btn[aria-disabled="true"]{
		opacity:.5;cursor:not-allowed;transform:none !important;
	}

	/* ========== TOKEN DISPLAY ========== */
	.aatb-token-display{
		background:#f8fafc;
		border:1px solid #e2e8f0;
		border-radius:8px;
		padding:12px 16px;
		margin-bottom:20px;
	}
	.aatb-token-display code{
		font-size:14px;color:#334155;background:none;
		word-break:break-all;
	}

	/* ========== USAGE ========== */
	.aatb-usage-grid{
		display:grid;
		grid-template-columns:repeat(4,1fr);
		gap:16px;
		margin-bottom:20px;
	}
	.aatb-usage-stat{
		background:#f8fafc;
		border:1px solid #e2e8f0;
		border-radius:8px;
		padding:14px 16px;
		text-align:center;
	}
	.aatb-usage-label{
		display:block;font-size:11px;font-weight:600;
		color:#475569;text-transform:uppercase;letter-spacing:.5px;
		margin-bottom:6px;
	}
	.aatb-usage-value{
		display:block;font-size:14px;font-weight:700;color:#0f172a;
		word-break:break-all;
	}
	.aatb-usage-number{font-size:20px;}
	.aatb-usage-value.aatb-danger{color:#b32d2e;}
	.aatb-usage-value.aatb-success{color:#15803d;}

	.aatb-progress-wrap{
		display:flex;align-items:center;gap:12px;
		margin-bottom:20px;
	}
	.aatb-progress-bar{
		flex:1;height:10px;
		background:#e2e8f0;border-radius:10px;
		overflow:hidden;
	}
	.aatb-progress-fill{
		height:100%;border-radius:10px;
		transition:width .6s ease;
	}
	.aatb-progress-label{
		font-size:12px;font-weight:600;color:#64748b;
		white-space:nowrap;
	}
	.aatb-usage-cta{padding-top:4px;margin-bottom:16px;}
	.aatb-update-key{
		border-top:1px solid #f1f5f9;
		padding-top:16px;
	}

	/* ========== MODEL CARDS ========== */
	.aatb-model-fieldset{border:0;margin:0;padding:0;min-width:0;}
	/* minmax(0,1fr): a card never grows past its column; its content wraps instead (320px screens). */
	.aatb-model-grid{
		display:grid;
		grid-template-columns:repeat(3,minmax(0,1fr));
		gap:12px;
	}
	.aatb-model-card{
		position:relative;
		border:2px solid #e2e8f0;
		border-radius:10px;
		padding:16px;
		cursor:pointer;
		transition:all .15s ease;
		background:#fff;
	}
	.aatb-model-card:hover:not(.disabled){
		border-color:#93c5fd;background:#f8fafc;
	}
	.aatb-model-card.selected{
		border-color:#3b82f6;
		background:linear-gradient(135deg,#eff6ff,#dbeafe);
		box-shadow:0 0 0 1px rgba(59,130,246,.2);
	}
	.aatb-model-card.disabled{
		opacity:.45;cursor:not-allowed;pointer-events:none;
	}
	.aatb-model-card input[type="radio"]{
		position:absolute;opacity:0;width:0;height:0;pointer-events:none;
	}
	/* The radio itself is invisible, so its card shows the keyboard focus. */
	.aatb-model-card:has(input:focus-visible){outline:2px solid #2271b1;outline-offset:2px;}
	@supports not selector(:has(a)){
		.aatb-model-card:focus-within{outline:2px solid #2271b1;outline-offset:2px;}
	}
	.aatb-model-card-inner{
		display:flex;align-items:center;flex-wrap:wrap;gap:6px 10px;
	}
	.aatb-model-dot{
		width:10px;height:10px;
		border-radius:50%;flex-shrink:0;
	}
	.aatb-model-info{flex:1 1 6em;min-width:0;}
	.aatb-model-info strong{display:block;font-size:14px;color:#0f172a;}
	.aatb-model-tag{font-size:11px;color:#475569;}
	.aatb-model-cost{
		font-size:12px;font-weight:600;
		color:#1d4ed8;white-space:nowrap;
		background:#eff6ff;padding:3px 8px;border-radius:6px;
	}

	/* ========== COMPARISON TABLE ========== */
	.aatb-compare-table{
		width:100%;border-collapse:collapse;
	}
	.aatb-compare-table th,
	.aatb-compare-table td{
		padding:12px 16px;
		text-align:center;
		border-bottom:1px solid #f1f5f9;
		font-size:13px;
	}
	.aatb-compare-table thead th{
		font-weight:600;color:#64748b;
		text-transform:uppercase;font-size:11px;
		letter-spacing:.5px;
	}
	.aatb-compare-table th:first-child,
	.aatb-compare-table td:first-child{
		text-align:left;font-weight:500;color:#334155;
	}
	.aatb-compare-table tbody tr:hover{background:#f8fafc;}
	.aatb-check{color:#007017;font-weight:700;font-size:16px;}
	.aatb-cross{color:#b32d2e;font-weight:700;font-size:16px;}
	.aatb-table-scroll{overflow-x:auto;}
	.aatb-table-scroll:focus{outline:2px solid #2271b1;outline-offset:2px;}

	.aatb-compare-cta{
		text-align:center;
		padding-top:20px;
	}
	.aatb-compare-cta .aatb-btn{width:auto;}

	/* ========== FORM ACTIONS ========== */
	.aatb-form-actions{padding-top:8px;}

	/* ========== RESPONSIVE ========== */
	@media (max-width:900px){
		.aatb-settings-wrap{margin:0 10px 30px 0;}
		.aatb-header-inner{padding:20px 24px;}
		.aatb-main-content{padding:24px 20px;}
		.aatb-mode-cards{grid-template-columns:1fr;}
		.aatb-usage-grid{grid-template-columns:repeat(2,1fr);}
		.aatb-model-grid{grid-template-columns:minmax(0,1fr);}
		.aatb-field-row{flex-direction:column;}
		.aatb-field-row input[type="text"]{width:100%;}
		.aatb-btn{width:100%;justify-content:center;}
		.aatb-byok-inline-form{flex-direction:column;}
		.aatb-pro-inline-form{flex-direction:column;}
	}

	@media (max-width:480px){
		.aatb-header-inner{flex-direction:column;align-items:flex-start;gap:12px;}
		.aatb-header-right{align-self:flex-end;}
		.aatb-usage-grid{grid-template-columns:1fr 1fr;}
	}
	</style>

	<!-- ========================================================= -->
	<!-- INLINE JS (mode toggles, AJAX) -->
	<!-- ========================================================= -->
	<script>
	(function($){
		/* Model card click */
		var cards = document.querySelectorAll('.aatb-model-card');
		cards.forEach(function(card){
			var radio = card.querySelector('input[type="radio"]');
			if(!radio) return;
			card.addEventListener('click', function(){
				if(card.classList.contains('disabled') || radio.disabled) return;
				cards.forEach(function(c){ c.classList.remove('selected'); });
				card.classList.add('selected');
				radio.checked = true;
			});
		});

		/* Language other toggle */
		$('#lang_choice').on('change', function(){
			$('#lang_custom').toggle($(this).val() === 'other');
		});

		/* Show BYOK form */
		$(document).on('click', '#aatb-show-byok-form', function(){
			$(this).hide();
			$('#aatb-byok-form').show().find('input').focus();
		});

		/* Change site key (masked key, form hidden until asked) */
		$('#aatb-change-key').on('click', function(){
			var $f = $('#aatb-change-key-form'), open = $f.prop('hidden');
			$f.prop('hidden', !open);
			$(this).attr('aria-expanded', open ? 'true' : 'false');
			if (open) { $f.find('input[name="site_token"]').trigger('focus'); }
		});

		/* Show Pro form */
		$('#aatb-show-pro-form').on('click', function(){
			$(this).hide();
			$('#aatb-pro-form').show().find('input[name="site_token"]').focus();
		});

		/* Busy buttons: aria-disabled, not disabled, so keyboard focus stays on the button
		   (a disabled one drops it to the top of the page), and the waiting text is read out. */
		function busy(btn, text){
			btn.attr('aria-disabled', 'true').text(text);
			if(window.wp && wp.a11y && wp.a11y.speak){ wp.a11y.speak(text); }
		}
		function idle(btn, text){
			btn.removeAttr('aria-disabled').text(text);
		}

		/* Trial register */
		$('#aatb-start-trial').on('click', function(){
			var btn = $(this);
			if(btn.attr('aria-disabled') === 'true') return;
			busy(btn, 'Activating...');
			$.post(AATB_Ajax.url, {
				action: 'aatb_trial_register',
				nonce:  AATB_Ajax.nonce
			}, function(res){
				if(res.success){
					location.reload();
				} else {
					alert(res.data && res.data.msg ? res.data.msg : 'Registration failed.');
					idle(btn, 'Start free trial');
				}
			}).fail(function(){
				alert('Network error. Please try again.');
				idle(btn, 'Start free trial');
			});
		});

		/* Save BYOK key */
		$('#aatb-save-byok').on('click', function(){
			var btn = $(this);
			if(btn.attr('aria-disabled') === 'true') return;
			var key = $('#aatb-byok-key').val().trim();
			if(!key || key.indexOf('sk-') !== 0){
				alert('Please enter a valid OpenAI API key (starts with sk-)');
				return;
			}
			busy(btn, 'Saving...');
			$.post(AATB_Ajax.url, {
				action: 'aatb_save_byok_key',
				nonce:  AATB_Ajax.nonce,
				openai_key: key
			}, function(res){
				if(res.success){
					location.reload();
				} else {
					alert(res.data && res.data.msg ? res.data.msg : 'Save failed.');
					idle(btn, 'Save key');
				}
			}).fail(function(){
				alert('Network error.');
				idle(btn, 'Save key');
			});
		});

		/* Remove BYOK key */
		$('#aatb-remove-byok').on('click', function(){
			if(!confirm('Remove your OpenAI API key?')) return;
			$.post(AATB_Ajax.url, {
				action: 'aatb_remove_byok_key',
				nonce:  AATB_Ajax.nonce
			}, function(res){
				if(res.success) location.reload();
			});
		});

	})(jQuery);
	</script>
	<?php
}
