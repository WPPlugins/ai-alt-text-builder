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
			$chk = $new ? aatb_check_token_status( $new ) : [ 'error' => 'empty' ];

			if ( ! empty( $chk['error'] ) ) {
				echo '<div class="notice notice-error"><p><strong>Site Key Error:</strong> '
				     . esc_html( (string)$chk['error'] ) . '</p></div>';
				unset( $opt['site_token'] );
			} else {
				$opt['site_token'] = $new;
				echo '<div class="notice notice-success is-dismissible"><p>Site Key saved. Pro mode activated!</p></div>';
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

			$cp = sanitize_textarea_field( wp_unslash( $_POST['custom_prompt'] ?? '' ) );
			if ( mb_strlen( $cp ) > 1500 ) { $cp = mb_substr( $cp, 0, 1500 ); }
			$opt['custom_prompt'] = $cp;

			$opt['auto_generate'] = ! empty( $_POST['auto_generate'] ) ? '1' : '';

			update_option( 'aatb_settings', $opt );

			$model = $opt['model_choice'];
			$lang  = $opt['lang_choice'];

			echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
		}
	}

	/* ───────────── PRO MODE: TOKEN / USAGE NORMALIZATION ───────────── */
	$usage=$limit=$remain=$site_usage=null;
	$membership='free';
	$allowed_models_ui = ['gpt-4.1-mini','gpt-4o','gpt-4.1'];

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

		if ( isset($gate[$membership]) ) {
			$allowed_models_ui = array_values( array_intersect($canonical, $gate[$membership]) );
		}

		if ( ! in_array($model, $allowed_models_ui, true) ) {
			$model = 'gpt-4.1-mini';
			$opt['model_choice'] = $model;
			update_option('aatb_settings', $opt);
		}
	}

	$trial_remaining = (int) ( $opt['trial_remaining'] ?? 0 );
	$byok_key_masked = '';
	if ( ! empty( $opt['openai_key'] ) ) {
		$k = $opt['openai_key'];
		$byok_key_masked = substr( $k, 0, 7 ) . str_repeat( '*', max( 0, strlen($k) - 11 ) ) . substr( $k, -4 );
	}

	$is_pro = $mode === 'pro';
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
					<span class="aatb-mode-pill aatb-mode-pill-<?php echo esc_attr( $mode ); ?>">
						<?php echo esc_html( strtoupper( $mode ) ); ?> MODE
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
				<h2>Getting Started</h2>
				<p>Choose how you want to generate alt text for your images.</p>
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
						<li>25 lifetime tokens</li>
						<li>GPT-4.1 Mini model</li>
						<li>English only</li>
						<li>Single image generation</li>
						<li>SEO score badge</li>
					</ul>
					<button type="button" class="aatb-btn aatb-btn-trial" id="aatb-start-trial">
						Start Free Trial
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
						<li>GPT-4.1 Mini model</li>
						<li>English only</li>
						<li>Single image generation</li>
						<li class="aatb-feature-na">No SEO score badge</li>
					</ul>
					<div class="aatb-byok-inline-form" id="aatb-byok-form" style="display:none;">
						<input type="text" id="aatb-byok-key" placeholder="sk-..." autocomplete="off">
						<button type="button" class="aatb-btn aatb-btn-byok-save" id="aatb-save-byok">Save Key</button>
					</div>
					<button type="button" class="aatb-btn aatb-btn-byok" id="aatb-show-byok-form">
						Enter OpenAI Key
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
						<li>All models (Mini/4.1/4o)</li>
						<li>All languages</li>
						<li>Custom prompt</li>
						<li>SEO score badge</li>
					</ul>
					<form method="post" class="aatb-pro-inline-form" id="aatb-pro-form" style="display:none;">
						<?php wp_nonce_field('aatb_save_site_key'); ?>
						<input type="hidden" name="aatb_action" value="aatb_save_site_key">
						<input type="text" name="site_token" placeholder="rp_xxxxxxxxxxxxxxxxx" required>
						<button type="submit" class="aatb-btn aatb-btn-pro-save">Save Key</button>
					</form>
					<button type="button" class="aatb-btn aatb-btn-pro" id="aatb-show-pro-form">
						Enter Site Key
					</button>
					<p class="aatb-mode-card-note">
						<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener">Get a Site Key</a>
					</p>
				</div>
			</div>

			<?php elseif ( $mode === 'trial' ) : ?>
			<!-- Trial active -->
			<div class="aatb-active-mode-panel aatb-panel-trial">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon">
						<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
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
						<button type="button" class="aatb-btn aatb-btn-byok" id="aatb-show-byok-form">Use Your OpenAI Key (Free)</button>
						<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-btn aatb-btn-pro">Upgrade to Pro</a>
					</div>
				</div>
				<?php endif; ?>

				<div class="aatb-byok-inline-form" id="aatb-byok-form" style="display:none;">
					<input type="text" id="aatb-byok-key" placeholder="sk-..." autocomplete="off">
					<button type="button" class="aatb-btn aatb-btn-byok-save" id="aatb-save-byok">Save Key</button>
				</div>

				<div class="aatb-panel-footer">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-upsell-link">
						Upgrade to Pro for bulk generation, auto-generate, all languages, all models &amp; no API key hassle
					</a>
				</div>
			</div>

			<?php elseif ( $mode === 'byok' ) : ?>
			<!-- BYOK active -->
			<div class="aatb-active-mode-panel aatb-panel-byok">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon">
						<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>
					</div>
					<div>
						<h3>OpenAI API Key Active</h3>
						<p>Unlimited single image generations</p>
					</div>
				</div>

				<div class="aatb-byok-key-display">
					<code><?php echo esc_html( $byok_key_masked ); ?></code>
					<button type="button" class="aatb-btn aatb-btn-sm aatb-btn-danger" id="aatb-remove-byok">Remove Key</button>
				</div>

				<div class="aatb-panel-footer">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-upsell-link">
						Upgrade to Pro for bulk generation, auto-generate, all languages &amp; models
					</a>
				</div>
			</div>

			<?php elseif ( $mode === 'pro' ) : ?>
			<!-- Pro active -->
			<div class="aatb-active-mode-panel aatb-panel-pro">
				<div class="aatb-panel-header">
					<div class="aatb-panel-icon aatb-panel-icon-pro">
						<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
					</div>
					<div>
						<h3>Pro Mode Active</h3>
						<p>Full access to all features</p>
					</div>
					<span class="aatb-badge aatb-badge-success">Connected</span>
				</div>

				<div class="aatb-token-display">
					<code><?php echo esc_html( $token ); ?></code>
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
				$bar_color = ( (int) $remain === 0 ) ? '#ef4444' : '#3b82f6';
				?>
				<div class="aatb-progress-wrap">
					<div class="aatb-progress-bar">
						<div class="aatb-progress-fill" style="width:<?php echo (int) $pct; ?>%;background:<?php echo esc_attr( $bar_color ); ?>;"></div>
					</div>
					<span class="aatb-progress-label"><?php echo (int) $pct; ?>% used</span>
				</div>

				<div class="aatb-usage-cta">
					<?php
					$btn_label = ( $membership === 'free' ) ? 'GET PREMIUM NOW' : 'BUY TOKENS';
					$btn_url   = ( $membership === 'free' )
						? 'https://rankpilotai.com/ai-alt-text-builder-pricing/'
						: 'https://rankpilotai.com/tokens-1/?plugin=ai-alt-text-builder';
					?>
					<a href="<?php echo esc_url( $btn_url ); ?>" target="_blank" rel="noopener" class="aatb-btn aatb-btn-primary">
						<?php echo esc_html( $btn_label ); ?>
					</a>
				</div>
				<?php endif; ?>

				<!-- Update Key -->
				<div class="aatb-update-key">
					<form method="post" class="aatb-field-row">
						<?php wp_nonce_field('aatb_save_site_key'); ?>
						<input type="hidden" name="aatb_action" value="aatb_save_site_key">
						<input type="text" name="site_token" value="<?php echo esc_attr( $token ); ?>" placeholder="rp_xxxxxxxxxxxxxxxxx">
						<button type="submit" class="aatb-btn aatb-btn-primary">Update</button>
					</form>
				</div>
			</div>
			<?php endif; ?>
		</div>

		<!-- ==================== SECTION 2: ALT-TEXT SETTINGS ==================== -->
		<?php if ( $mode !== 'none' ) : ?>
		<div class="aatb-section">
			<div class="aatb-section-header">
				<h2>Alt-Text Settings</h2>
				<p>Configure how AI generates alt text for your images.</p>
			</div>

			<form method="post">
				<?php wp_nonce_field('aatb_save_alt_settings'); ?>
				<input type="hidden" name="aatb_action" value="aatb_save_alt_settings">

				<!-- Model Selection -->
				<div class="aatb-card">
					<div class="aatb-card-header">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
						<h3>AI Model</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-lock-badge">
							<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zM12 3c1.66 0 3 1.34 3 3v2H9V6c0-1.66 1.34-3 3-3zm0 14c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
							Mini only
						</span>
						<?php endif; ?>
					</div>

					<div class="aatb-model-grid">
						<label class="aatb-model-card <?php echo ($model === 'gpt-4.1-mini') ? 'selected' : ''; ?>">
							<input type="radio" name="model_choice" value="gpt-4.1-mini" <?php checked( $model, 'gpt-4.1-mini' ); ?>>
							<div class="aatb-model-card-inner">
								<span class="aatb-model-dot" style="background:#22c55e;"></span>
								<div class="aatb-model-info">
									<strong>GPT-4.1 Mini</strong>
									<span class="aatb-model-tag">Economical</span>
								</div>
								<span class="aatb-model-cost">1 token</span>
							</div>
						</label>

						<label class="aatb-model-card <?php echo ($model === 'gpt-4.1') ? 'selected' : ''; ?> <?php echo ( ! $is_pro || ! in_array('gpt-4.1',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>">
							<input type="radio" name="model_choice" value="gpt-4.1"
								   <?php checked( $model, 'gpt-4.1' ); ?>
								   <?php echo ( ! $is_pro || ! in_array('gpt-4.1',$allowed_models_ui,true) ) ? 'disabled' : ''; ?>>
							<div class="aatb-model-card-inner">
								<span class="aatb-model-dot" style="background:#3b82f6;"></span>
								<div class="aatb-model-info">
									<strong>GPT-4.1</strong>
									<span class="aatb-model-tag">Balanced</span>
								</div>
								<span class="aatb-model-cost">3 tokens</span>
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
									<strong>GPT-4o</strong>
									<span class="aatb-model-tag">Premium</span>
								</div>
								<span class="aatb-model-cost">5 tokens</span>
								<?php if ( ! $is_pro ) : ?><span class="aatb-pro-tag">PRO</span><?php endif; ?>
							</div>
						</label>
					</div>
				</div>

				<!-- Language Selection -->
				<div class="aatb-card">
					<div class="aatb-card-header">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
						<h3>Alt-Text Language</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-lock-badge">
							<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zM12 3c1.66 0 3 1.34 3 3v2H9V6c0-1.66 1.34-3 3-3zm0 14c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
							English only
						</span>
						<?php endif; ?>
					</div>

					<div class="aatb-field">
						<?php if ( $is_pro ) : ?>
						<select id="lang_choice" name="lang_choice">
							<option value="en" <?php selected($lang,'en'); ?>>English</option>
							<option value="de" <?php selected($lang,'de'); ?>>Deutsch</option>
							<option value="fr" <?php selected($lang,'fr'); ?>>Fran&ccedil;ais</option>
							<option value="es" <?php selected($lang,'es'); ?>>Espa&ntilde;ol</option>
							<option value="tr" <?php selected($lang,'tr'); ?>>T&uuml;rk&ccedil;e</option>
							<option value="other" <?php if( ! in_array($lang,['en','de','fr','es','tr'],true) ) echo 'selected'; ?>>
								Other / Custom
							</option>
						</select>
						<input type="text" id="lang_custom" name="lang_custom"
							placeholder="e.g. Italian, Dutch, Arabic"
							value="<?php echo esc_attr( ! in_array($lang,['en','de','fr','es','tr'],true) ? $lang : '' ); ?>"
							style="margin-top:8px;<?php echo in_array($lang,['en','de','fr','es','tr'],true) ? 'display:none;' : ''; ?>">
						<p class="aatb-field-hint">Select "Other / Custom" and type the language exactly as you'd like it.</p>
						<?php else : ?>
						<input type="hidden" name="lang_choice" value="en">
						<div class="aatb-locked-value">English <span class="aatb-pro-tag">All languages with Pro</span></div>
						<?php endif; ?>
					</div>
				</div>

				<!-- Custom Prompt (Pro only) -->
				<div class="aatb-card <?php echo ! $is_pro ? 'aatb-card-locked' : ''; ?>">
					<div class="aatb-card-header">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
						<h3>Custom Prompt</h3>
						<?php if ( ! $is_pro ) : ?>
						<span class="aatb-pro-tag">PRO</span>
						<?php endif; ?>
					</div>

					<div class="aatb-field">
						<?php if ( $is_pro ) : ?>
						<textarea id="custom_prompt" name="custom_prompt" rows="4"
								  placeholder="e.g. Always mention the brand name first..."><?php
							echo esc_textarea( $opt['custom_prompt'] ?? '' ); ?></textarea>
						<p class="aatb-field-hint">
							Optional. Add brand or style guidance. Your note is appended to the built-in instructions
							and takes priority over general rules; the 125-character limit always applies.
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
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><polyline points="13 2 13 9 20 9"/></svg>
						<h3>Auto-Generate on Upload</h3>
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
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
						Save Settings
					</button>
				</div>
			</form>
		</div>
		<?php endif; ?>

		<!-- ==================== SECTION 3: FEATURE COMPARISON ==================== -->
		<div class="aatb-section">
			<div class="aatb-section-header">
				<h2>Feature Comparison</h2>
				<p>See what's available in each mode.</p>
			</div>

			<div class="aatb-card">
				<table class="aatb-compare-table">
					<thead>
						<tr>
							<th>Feature</th>
							<th>Free Trial</th>
							<th>Own API Key</th>
							<th>Pro</th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td>No API Key Needed</td>
							<td><span class="aatb-check">&#10003;</span></td>
							<td><span class="aatb-cross">&#10005;</span> <small>Your OpenAI key</small></td>
							<td><span class="aatb-check">&#10003;</span> <small>We handle it</small></td>
						</tr>
						<tr>
							<td>Single Image Generate</td>
							<td><span class="aatb-check">&#10003;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
						</tr>
						<tr>
							<td>Bulk Generation</td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
						</tr>
						<tr>
							<td>Auto-Generate on Upload</td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
						</tr>
						<tr>
							<td>SEO Score Badge</td>
							<td><span class="aatb-check">&#10003;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
						</tr>
						<tr>
							<td>Languages</td>
							<td>English</td>
							<td>English</td>
							<td>All languages</td>
						</tr>
						<tr>
							<td>AI Models</td>
							<td>Mini</td>
							<td>Mini</td>
							<td>Mini / 4.1 / 4o</td>
						</tr>
						<tr>
							<td>Custom Prompt</td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-cross">&#10005;</span></td>
							<td><span class="aatb-check">&#10003;</span></td>
						</tr>
						<tr>
							<td>Generations</td>
							<td>25 lifetime</td>
							<td>Unlimited</td>
							<td>Plan-based</td>
						</tr>
					</tbody>
				</table>

				<?php if ( $mode !== 'pro' ) : ?>
				<div class="aatb-compare-cta">
					<a href="https://rankpilotai.com/ai-alt-text-builder-pricing/" target="_blank" rel="noopener" class="aatb-btn aatb-btn-pro aatb-btn-lg">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
						Get Pro
					</a>
				</div>
				<?php endif; ?>
			</div>
		</div>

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
		background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#1e40af 100%);
		border-radius:12px 12px 0 0;
		padding:0;
		margin-top:20px;
	}
	.aatb-header-inner{
		display:flex;
		align-items:center;
		justify-content:space-between;
		padding:24px 32px;
	}
	.aatb-header-left{display:flex;align-items:center;gap:16px;}
	.aatb-logo-icon{
		width:48px;height:48px;
		background:rgba(255,255,255,.12);
		border-radius:12px;
		display:flex;align-items:center;justify-content:center;
		flex-shrink:0;
	}
	.aatb-logo-icon img{border-radius:6px;}
	.aatb-header-title{
		font-size:22px;font-weight:700;color:#fff;margin:0;line-height:1.2;
	}
	.aatb-header-subtitle{
		font-size:13px;color:rgba(255,255,255,.65);margin:2px 0 0;
	}
	.aatb-header-right{display:flex;align-items:center;gap:10px;}
	.aatb-version-badge{
		background:rgba(255,255,255,.15);
		color:rgba(255,255,255,.85);
		padding:4px 12px;
		border-radius:20px;
		font-size:12px;
		font-weight:600;
	}
	.aatb-mode-pill{
		padding:4px 14px;
		border-radius:20px;
		font-size:11px;
		font-weight:700;
		letter-spacing:.5px;
	}
	.aatb-mode-pill-trial{background:#dcfce7;color:#16a34a;}
	.aatb-mode-pill-byok{background:#dbeafe;color:#2563eb;}
	.aatb-mode-pill-pro{background:#fef3c7;color:#d97706;}

	/* ========== MAIN CONTENT ========== */
	.aatb-main-content{
		background:#f8fafc;
		border:1px solid #e2e8f0;
		border-top:none;
		border-radius:0 0 12px 12px;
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
		font-size:14px;color:#64748b;margin:0;
	}

	/* ========== MODE CARDS (none state) ========== */
	.aatb-mode-cards{
		display:grid;
		grid-template-columns:repeat(3,1fr);
		gap:20px;
	}
	.aatb-mode-card{
		background:#fff;
		border:2px solid #e2e8f0;
		border-radius:12px;
		padding:28px 24px;
		position:relative;
		display:flex;
		flex-direction:column;
		transition:border-color .2s,box-shadow .2s;
	}
	.aatb-mode-card:hover{
		border-color:#93c5fd;
		box-shadow:0 4px 16px rgba(0,0,0,.06);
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
	.aatb-mode-card-trial .aatb-mode-card-badge{background:#dcfce7;color:#16a34a;}
	.aatb-mode-card-byok .aatb-mode-card-badge{background:#dbeafe;color:#2563eb;}
	.aatb-mode-card-pro .aatb-mode-card-badge{background:#fef3c7;color:#d97706;}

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
		position:absolute;left:0;top:5px;
		color:#22c55e;font-weight:700;font-size:13px;
	}
	.aatb-mode-card-features li.aatb-feature-na{color:#94a3b8;}
	.aatb-mode-card-features li.aatb-feature-na::before{
		content:"\2715";color:#ef4444;
	}
	.aatb-mode-card-note{
		font-size:11px;color:#94a3b8;text-align:center;margin:10px 0 0;
	}
	.aatb-mode-card-note a{color:#3b82f6;text-decoration:none;}
	.aatb-mode-card-note a:hover{text-decoration:underline;}

	/* ========== ACTIVE MODE PANELS ========== */
	.aatb-active-mode-panel{
		background:#fff;
		border:2px solid #e2e8f0;
		border-radius:12px;
		padding:28px;
	}
	.aatb-panel-trial{border-color:#86efac;}
	.aatb-panel-byok{border-color:#93c5fd;}
	.aatb-panel-pro{border-color:#fbbf24;}

	.aatb-panel-header{
		display:flex;align-items:center;gap:16px;
		margin-bottom:20px;
	}
	.aatb-panel-icon{
		width:44px;height:44px;
		background:#f0fdf4;color:#16a34a;
		border-radius:10px;
		display:flex;align-items:center;justify-content:center;
		flex-shrink:0;
	}
	.aatb-panel-byok .aatb-panel-icon{background:#eff6ff;color:#2563eb;}
	.aatb-panel-icon-pro{background:#fef3c7 !important;color:#d97706 !important;}

	.aatb-panel-header h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
	.aatb-panel-header p{font-size:13px;color:#64748b;margin:4px 0 0;}

	.aatb-panel-footer{
		margin-top:20px;
		padding-top:16px;
		border-top:1px solid #f1f5f9;
	}
	.aatb-upsell-link{
		font-size:13px;color:#3b82f6;text-decoration:none;font-weight:500;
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
	.aatb-byok-inline-form input{
		flex:1;padding:10px 14px;font-size:14px;
		border:1px solid #cbd5e1;border-radius:8px;
		background:#fff;color:#1e293b;
	}
	.aatb-byok-inline-form input:focus{
		outline:none;border-color:#3b82f6;
		box-shadow:0 0 0 3px rgba(59,130,246,.12);
	}
	.aatb-pro-inline-form{
		display:flex;gap:10px;margin-top:12px;
	}
	.aatb-pro-inline-form input[type="text"]{
		flex:1;padding:10px 14px;font-size:14px;
		border:1px solid #cbd5e1;border-radius:8px;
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
	.aatb-card:hover{box-shadow:0 1px 8px rgba(0,0,0,.04);}
	.aatb-card-locked{opacity:.75;}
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
	.aatb-badge-success{background:#dcfce7;color:#16a34a;}

	.aatb-lock-badge{
		display:inline-flex;align-items:center;gap:4px;
		padding:3px 10px;border-radius:20px;
		font-size:11px;font-weight:600;
		background:#f1f5f9;color:#64748b;
	}
	.aatb-pro-tag{
		display:inline-flex;align-items:center;gap:4px;
		padding:2px 8px;border-radius:4px;
		font-size:10px;font-weight:700;
		background:#fef3c7;color:#d97706;
		letter-spacing:.3px;
	}
	.aatb-locked-value{
		padding:10px 14px;
		background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;
		font-size:14px;color:#64748b;
		display:flex;align-items:center;gap:10px;
	}
	.aatb-locked-placeholder{
		padding:16px;
		background:#f8fafc;border:1px dashed #e2e8f0;border-radius:8px;
		text-align:center;
	}
	.aatb-locked-placeholder p{margin:0 0 8px;font-size:13px;color:#94a3b8;}

	/* ========== FORMS ========== */
	.aatb-field{display:flex;flex-direction:column;gap:6px;}
	.aatb-field label{font-size:13px;font-weight:600;color:#334155;}
	.aatb-field input[type="text"],
	.aatb-field textarea,
	.aatb-field select{
		width:100%;
		padding:10px 14px;
		font-size:14px;
		border:1px solid #cbd5e1;
		border-radius:8px;
		background:#fff;
		color:#1e293b;
		transition:border-color .15s ease,box-shadow .15s ease;
		font-family:inherit;
	}
	.aatb-field input[type="text"]:focus,
	.aatb-field textarea:focus,
	.aatb-field select:focus{
		outline:none;
		border-color:#3b82f6;
		box-shadow:0 0 0 3px rgba(59,130,246,.12);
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
		font-size:12px;color:#94a3b8;margin:0;line-height:1.5;
	}
	.aatb-field-hint a{color:#3b82f6;text-decoration:none;}
	.aatb-field-hint a:hover{text-decoration:underline;}

	.aatb-field-row{
		display:flex;gap:10px;align-items:center;
	}
	.aatb-field-row input[type="text"]{
		flex:1;
		padding:10px 14px;font-size:14px;
		border:1px solid #cbd5e1;border-radius:8px;
		background:#fff;color:#1e293b;
	}
	.aatb-field-row input[type="text"]:focus{
		outline:none;border-color:#3b82f6;
		box-shadow:0 0 0 3px rgba(59,130,246,.12);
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

	/* ========== BUTTONS ========== */
	.aatb-btn{
		display:inline-flex;align-items:center;justify-content:center;gap:8px;
		padding:10px 20px;
		font-size:14px;font-weight:600;
		border:none;border-radius:8px;
		cursor:pointer;
		text-decoration:none;
		transition:all .15s ease;
		line-height:1.4;
	}
	.aatb-btn-primary{
		background:linear-gradient(135deg,#2563eb,#1d4ed8);
		color:#fff !important;
		box-shadow:0 1px 3px rgba(37,99,235,.3);
	}
	.aatb-btn-primary:hover{
		background:linear-gradient(135deg,#3b82f6,#2563eb);
		box-shadow:0 2px 8px rgba(37,99,235,.35);
		transform:translateY(-1px);
		color:#fff !important;
	}
	.aatb-btn-trial{
		background:linear-gradient(135deg,#22c55e,#16a34a);
		color:#fff !important;width:100%;
		box-shadow:0 1px 3px rgba(22,163,74,.3);
	}
	.aatb-btn-trial:hover{
		background:linear-gradient(135deg,#4ade80,#22c55e);
		box-shadow:0 2px 8px rgba(22,163,74,.35);
		transform:translateY(-1px);
	}
	.aatb-btn-byok{
		background:linear-gradient(135deg,#3b82f6,#2563eb);
		color:#fff !important;width:100%;
		box-shadow:0 1px 3px rgba(37,99,235,.3);
	}
	.aatb-btn-byok:hover{
		background:linear-gradient(135deg,#60a5fa,#3b82f6);
		transform:translateY(-1px);
	}
	.aatb-btn-byok-save{
		background:#2563eb;color:#fff !important;
		padding:10px 16px;white-space:nowrap;
	}
	.aatb-btn-pro{
		background:linear-gradient(135deg,#f59e0b,#d97706);
		color:#fff !important;width:100%;
		box-shadow:0 1px 3px rgba(217,119,6,.3);
	}
	.aatb-btn-pro:hover{
		background:linear-gradient(135deg,#fbbf24,#f59e0b);
		transform:translateY(-1px);
	}
	.aatb-btn-pro-save{
		background:#d97706;color:#fff !important;
		padding:10px 16px;white-space:nowrap;
	}
	.aatb-btn-sm{padding:6px 14px;font-size:12px;}
	.aatb-btn-danger{
		background:#ef4444;color:#fff !important;
	}
	.aatb-btn-danger:hover{background:#dc2626;}
	.aatb-btn-lg{padding:12px 28px;font-size:15px;}
	.aatb-btn:disabled,.aatb-btn[disabled]{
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
		color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;
		margin-bottom:6px;
	}
	.aatb-usage-value{
		display:block;font-size:14px;font-weight:700;color:#0f172a;
		word-break:break-all;
	}
	.aatb-usage-number{font-size:20px;}
	.aatb-usage-value.aatb-danger{color:#ef4444;}
	.aatb-usage-value.aatb-success{color:#22c55e;}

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
	.aatb-model-grid{
		display:grid;
		grid-template-columns:repeat(3,1fr);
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
	.aatb-model-card-inner{
		display:flex;align-items:center;gap:10px;
	}
	.aatb-model-dot{
		width:10px;height:10px;
		border-radius:50%;flex-shrink:0;
	}
	.aatb-model-info{flex:1;min-width:0;}
	.aatb-model-info strong{display:block;font-size:14px;color:#0f172a;}
	.aatb-model-tag{font-size:11px;color:#64748b;}
	.aatb-model-cost{
		font-size:12px;font-weight:600;
		color:#3b82f6;white-space:nowrap;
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
	.aatb-compare-table th{
		font-weight:600;color:#64748b;
		text-transform:uppercase;font-size:11px;
		letter-spacing:.5px;
	}
	.aatb-compare-table th:first-child,
	.aatb-compare-table td:first-child{
		text-align:left;font-weight:500;color:#334155;
	}
	.aatb-compare-table tbody tr:hover{background:#f8fafc;}
	.aatb-check{color:#22c55e;font-weight:700;font-size:16px;}
	.aatb-cross{color:#ef4444;font-weight:700;font-size:16px;}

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
		.aatb-model-grid{grid-template-columns:1fr;}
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

		/* Show Pro form */
		$('#aatb-show-pro-form').on('click', function(){
			$(this).hide();
			$('#aatb-pro-form').show().find('input[name="site_token"]').focus();
		});

		/* Trial register */
		$('#aatb-start-trial').on('click', function(){
			var btn = $(this);
			btn.prop('disabled', true).text('Activating...');
			$.post(AATB_Ajax.url, {
				action: 'aatb_trial_register',
				nonce:  AATB_Ajax.nonce
			}, function(res){
				if(res.success){
					location.reload();
				} else {
					alert(res.data && res.data.msg ? res.data.msg : 'Registration failed.');
					btn.prop('disabled', false).text('Start Free Trial');
				}
			}).fail(function(){
				alert('Network error. Please try again.');
				btn.prop('disabled', false).text('Start Free Trial');
			});
		});

		/* Save BYOK key */
		$('#aatb-save-byok').on('click', function(){
			var key = $('#aatb-byok-key').val().trim();
			if(!key || key.indexOf('sk-') !== 0){
				alert('Please enter a valid OpenAI API key (starts with sk-)');
				return;
			}
			var btn = $(this);
			btn.prop('disabled', true).text('Saving...');
			$.post(AATB_Ajax.url, {
				action: 'aatb_save_byok_key',
				nonce:  AATB_Ajax.nonce,
				openai_key: key
			}, function(res){
				if(res.success){
					location.reload();
				} else {
					alert(res.data && res.data.msg ? res.data.msg : 'Save failed.');
					btn.prop('disabled', false).text('Save Key');
				}
			}).fail(function(){
				alert('Network error.');
				btn.prop('disabled', false).text('Save Key');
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
