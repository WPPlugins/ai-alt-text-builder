<?php
/*  AI Alt Text Builder — Settings Page (Admin)
 *  Version: 1.0.4
 *  -----------------------------------------------------------
 *  • Two tabs: (1) Site Key Management, (2) Alt-Text Settings
 *  • Vision models: gpt-4o-mini / gpt-4o / gpt-4.1
 *  • Usage overview (Limit / Remaining / Progress bar)
 *  • Saves Custom Prompt (appended/forwarded by backend)
 *  -----------------------------------------------------------
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function aatb_register_settings() {}

function aatb_render_settings_page() {
        $st = [];

	$opt   = get_option( 'aatb_settings', [] ); // uses AATB_SETTINGS_SLUG
	$token = $opt['site_token']   ?? '';
	$model = $opt['model_choice'] ?? 'gpt-4o-mini';
	$lang  = $opt['lang_choice']  ?? 'en';

	$tab = ( isset($_GET['tab']) && $_GET['tab']==='alt-settings' )
	     ? 'alt-settings' : 'site-key';

	/* ───────────── FORM SUBMISSIONS (nonce-protected) ───────────── */
	if ( isset($_POST['aatb_action']) ) {
    $action = sanitize_key( wp_unslash( $_POST['aatb_action'] ) );
    if ( ! check_admin_referer( $action ) ) {
        wp_die( 'Bad nonce' );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Unauthorized' );
    }

		/* 1) Save Site Key */
		if ( $_POST['aatb_action'] === 'aatb_save_site_key' ) {
			$new = sanitize_text_field( wp_unslash( $_POST['site_token'] ?? '' ) );
			$chk = $new ? aatb_check_token_status( $new ) : [ 'error' => 'empty' ];

			if ( ! empty( $chk['error'] ) ) {
				echo '<div class="notice notice-error"><p><strong>Site Key Error:</strong> '
				     . esc_html( (string)$chk['error'] ) . '</p></div>';
				unset( $opt['site_token'] );
			} else {
				$opt['site_token'] = $new;
				echo '<div class="notice notice-success is-dismissible"><p>Site Key saved.</p></div>';
			}
			update_option( 'aatb_settings', $opt );
			$token = $opt['site_token'] ?? '';
			$tab   = 'site-key';
		}

		/* 2) Alt-Text settings (model + language + custom prompt) */
		if ( $_POST['aatb_action'] === 'aatb_save_alt_settings' ) {

			$allowed = ['gpt-4o-mini','gpt-4o','gpt-4.1'];
			$chosen  = sanitize_text_field( $_POST['model_choice'] ?? 'gpt-4o-mini' );
			$opt['model_choice'] = in_array( $chosen, $allowed, true ) ? $chosen : 'gpt-4o-mini';

			$sel = sanitize_text_field( $_POST['lang_choice'] ?? 'en' );
			$opt['lang_choice'] = ( $sel === 'other' )
				? sanitize_text_field( $_POST['lang_custom'] ?? 'en' )
				: $sel;

			// Keep custom prompt size reasonable to avoid provider errors on extreme inputs
			$cp = sanitize_textarea_field( $_POST['custom_prompt'] ?? '' );
			if ( mb_strlen( $cp ) > 1500 ) { $cp = mb_substr( $cp, 0, 1500 ); }
			$opt['custom_prompt'] = $cp;

			update_option( 'aatb_settings', $opt );

			$model = $opt['model_choice'];
			$lang  = $opt['lang_choice'];
			$tab   = 'alt-settings';

			echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
		}
	}

	/* ───────────── TOKEN / USAGE NORMALIZATION ───────────── */
	$usage=$limit=$remain=$site_usage=null;
	$membership='free';
	$allowed_models_ui = ['gpt-4o-mini','gpt-4o','gpt-4.1']; // default UI allow list

	if ( $token ) {
		$st = aatb_check_token_status( $token );
		if ( empty( $st['error'] ) ) {

			$site_usage = (int)($st['site_usage'] ?? 0);
			$limit = (int)(
				$st['plan_limit_total']
				?? $st['plan_limit']
				?? $st['token_limit']
				?? 0
			);

			$usage_total = null;
			foreach ( ['usage_total','all_usage','total_usage','token_usage','usage'] as $k ) {
				if ( isset($st[$k]) ) { $usage_total = (int)$st[$k]; break; }
			}
			if ( $usage_total === null ) { $usage_total = max(0, (int)$site_usage); }

			$remain     = aatb_status_remaining( $st );
			$usage      = (int)$usage_total;
			$membership = strtolower( trim( $st['membership'] ?? 'free' ) );

			// If backend explicitly returns allowed models, respect it visually
			if ( ! empty( $st['allowed_models'] ) && is_array( $st['allowed_models'] ) ) {
				$allowed_models_ui = array_values( array_intersect( $allowed_models_ui, $st['allowed_models'] ) );
				if ( empty($allowed_models_ui) ) { $allowed_models_ui = ['gpt-4o-mini']; }
			}
		}
	}

	// Canonical models
	$canonical = ['gpt-4o-mini','gpt-4o','gpt-4.1'];

	// Membership-based gating
	$gate = [
  'free'    => ['gpt-4o-mini'],
  'starter' => ['gpt-4o-mini','gpt-4.1'],
  'creator' => ['gpt-4o-mini','gpt-4.1','gpt-4o'],
  'expert'  => ['gpt-4o-mini','gpt-4.1','gpt-4o'],
];

	// Prefer membership rules; otherwise fall back to backend's allowed models
	if ( isset($gate[$membership]) ) {
	  $allowed_models_ui = array_values( array_intersect($canonical, $gate[$membership]) );
	} elseif ( !empty($st['allowed_models']) && is_array($st['allowed_models']) ) {
	  $allowed_models_ui = array_values( array_intersect($canonical, $st['allowed_models']) );
	} else {
	  $allowed_models_ui = ['gpt-4o-mini'];
	}

	// Ensure selected model remains valid
	if ( ! in_array($model, $allowed_models_ui, true) ) {
	  $model = 'gpt-4o-mini';
	  $opt['model_choice'] = $model;
	  update_option('aatb_settings', $opt);
	}

	/* Keep selection valid (defensive) */
	if ( ! in_array( $model, $allowed_models_ui, true ) ) {
		$model               = 'gpt-4o-mini';
		$opt['model_choice'] = $model;
		update_option( 'aatb_settings', $opt );
	}

	$btn_label = ( $membership === 'free' ) ? 'GET PREMIUM NOW' : 'BUY TOKENS';
	$btn_url   = ( $membership === 'free' )
		? 'https://rankpilotai.com/ai-alt-text-builder-pricing/'
		: 'https://rankpilotai.com/tokens-1/?plugin=ai-alt-text-builder';
	?>
	<div class="aissp-wrapper">
		<aside class="aissp-sidebar">
			<h2>AI Alt Text Builder</h2>
			<nav>
				<a href="<?php echo esc_url( add_query_arg('tab','site-key',admin_url('admin.php?page=ai-alt-text-builder')) ); ?>"
				   class="<?php echo esc_attr( $tab === 'site-key' ? 'active' : '' ); ?>"><?php echo esc_html__( 'Site Key Management', 'ai-alt-text-builder' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg('tab','alt-settings',admin_url('admin.php?page=ai-alt-text-builder')) ); ?>"
				   class="<?php echo esc_attr( $tab === 'alt-settings' ? 'active' : '' ); ?>"><?php echo esc_html__( 'Alt-Text Settings', 'ai-alt-text-builder' ); ?></a>
			</nav>
		</aside>

		<main class="aissp-content">
	<?php
	/* ─────────────────────────────────────────
	 *  TAB 1 — SITE KEY
	 * ─────────────────────────────────────────*/
	if ( $tab === 'site-key' ) : ?>

		<h2><?php echo esc_html__( 'RankPilotAI: Site Key Management', 'ai-alt-text-builder' ); ?></h2>

		<?php if ( ! $token ) : ?>
			<p class="intro-txt">Enter your Site Key below to get started.</p>
			<form method="post" class="aissp-form">
				<?php wp_nonce_field('aatb_save_site_key'); ?>
				<input type="hidden" name="aatb_action" value="aatb_save_site_key">
				<input type="text" name="site_token" class="regular-text" placeholder="rp_xxxxxxxxxxxxxxxxx" required>
				<p class="desc linkpad">Generate your Site Key on
					<a href="https://rankpilotai.com" target="_blank" rel="noopener">RankPilotAI.com</a></p>
				<button class="primary-btn">Save Site Key</button>
			</form>

		<?php else : ?>
			<p><strong>Your Active Site Key</strong></p>
			<code class="token-view"><?php echo esc_html( $token ); ?></code>

			<?php if ( $limit !== null ) : ?>
			<div class="usage-card">
				<h3>Usage Overview</h3>
				<table class="usage-table"><thead><tr>
					<th>This&nbsp;Site</th>
					<th>Usage</th>
					<th>Plan&nbsp;Limit</th>
					<th>Remaining</th>
					<th>Progress</th>
					<th></th>
				</tr></thead><tbody><tr>
					<td><?php echo esc_html( parse_url( home_url(), PHP_URL_HOST ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $usage ) ); ?></td>
<td><?php echo esc_html( number_format_i18n( (int) $limit ) ); ?></td>
<td><?php echo esc_html( number_format_i18n( (int) $remain ) ); ?></td>
<td>
	<?php
		$pct = $limit ? round( ( ( (int) $limit - (int) $remain ) / max( 1, (int) $limit ) ) * 100 ) : 0;
		$pct = max( 0, min( 100, (int) $pct ) );
		$bar = ( (int) $remain === 0 ) ? '#dc3232' : '#3b82f6';
		$style = sprintf(
			'width:%d%%;background:%s',
			$pct,
			$bar
		);
	?>
	<div class="bar-bg">
		<div class="bar-fill" style="<?php echo esc_attr( $style ); ?>"></div>
	</div>
</td>
					<td>
						<a href="<?php echo esc_url( $btn_url ); ?>" target="_blank" class="primary-btn">
							<?php echo esc_html( $btn_label ); ?>
						</a>
					</td>
				</tr></tbody></table>
			</div>
			<?php endif; ?>

			<form method="post" class="aissp-form" style="margin-top:26px;">
				<?php wp_nonce_field('aatb_save_site_key'); ?>
				<input type="hidden" name="aatb_action" value="aatb_save_site_key">
				<h3 class="sub-head">Update / Change Site Key</h3>
				<div class="key-row">
					<input type="text" name="site_token" value="<?php echo esc_attr( $token ); ?>" class="regular-text">
					<button class="primary-btn">Save</button>
				</div>
			</form>
		<?php endif; ?>

	<?php
	/* ─────────────────────────────────────────
	 *  TAB 2 — ALT-TEXT SETTINGS
	 * ─────────────────────────────────────────*/
	else : ?>

		<h2><?php echo esc_html__( 'Alt-Text Settings', 'ai-alt-text-builder' ); ?></h2>

		<form method="post" class="aissp-form-wide">
			<?php wp_nonce_field('aatb_save_alt_settings'); ?>
			<input type="hidden" name="aatb_action" value="aatb_save_alt_settings">
			<table class="form-table">

				<tr>
					<th><label for="model_choice"><?php echo esc_html__( 'GPT Model', 'ai-alt-text-builder' ); ?></label></th>
					<td>
						<select id="model_choice" name="model_choice" <?php echo empty($token)?'disabled':''; ?>>
    <option value="gpt-4o-mini" <?php selected($model,'gpt-4o-mini'); ?>>
        <?php echo esc_html__( '🟢 Economical (gpt-4o-mini) - 1 token / alt-text', 'ai-alt-text-builder' ); ?>
    </option>
    <option value="gpt-4.1" <?php selected($model,'gpt-4.1'); ?>
        <?php echo in_array('gpt-4.1',$allowed_models_ui,true)?'':'disabled'; ?>>
        <?php echo esc_html__( '🔵 Balanced (gpt-4.1) - 3 tokens / alt-text', 'ai-alt-text-builder' ); ?>
    </option>
    <option value="gpt-4o" <?php selected($model,'gpt-4o'); ?>
        <?php echo in_array('gpt-4o',$allowed_models_ui,true)?'':'disabled'; ?>>
        <?php echo esc_html__( '🟣 Premium (gpt-4o) - 5 tokens / alt-text', 'ai-alt-text-builder' ); ?>
    </option>
</select>
					</td>
				</tr>

				<tr>
					<th><label for="lang_choice"><?php echo esc_html__( 'Alt-Text Language', 'ai-alt-text-builder' ); ?></label></th>
					<td>
						<select id="lang_choice" name="lang_choice">
							<option value="en" <?php selected($lang,'en'); ?>>English</option>
							<option value="de" <?php selected($lang,'de'); ?>>Deutsch</option>
							<option value="fr" <?php selected($lang,'fr'); ?>>Français</option>
							<option value="es" <?php selected($lang,'es'); ?>>Español</option>
							<option value="tr" <?php selected($lang,'tr'); ?>>Türkçe</option>
							<option value="other" <?php if( ! in_array($lang,['en','de','fr','es','tr'],true) ) echo 'selected'; ?>>
								Other / Custom
							</option>
						</select>
						<input type="text" id="lang_custom" name="lang_custom"
							placeholder="e.g. Italian, Dutch, Arabic"
							value="<?php echo esc_attr( ! in_array($lang,['en','de','fr','es','tr'],true) ? $lang : '' ); ?>"
							style="margin-top:8px;<?php echo in_array($lang,['en','de','fr','es','tr'],true) ? 'display:none;' : ''; ?>">
						<p class="desc">Select “Other / Custom” and type the language exactly as you’d like it.</p>
					</td>
				</tr>

				<tr>
					<th><label for="custom_prompt"><?php echo esc_html__( 'Custom Prompt', 'ai-alt-text-builder' ); ?></label></th>
					<td>
						<textarea id="custom_prompt" name="custom_prompt" rows="3" class="regular-text" style="width:420px;"><?php
							echo esc_textarea( $opt['custom_prompt'] ?? '' );
						?></textarea>
						<p class="description" style="margin-top:6px;">
		Optional. Add brand or style guidance. Your note is appended to the built-in instructions 
		and takes priority over general rules; the 125-character limit always applies. 
		Leave blank to use defaults.
</p>
					</td>
				</tr>

			</table>

			<p>
				<button type="submit" class="primary-btn" <?php echo empty($token)?'disabled':''; ?>>
					Save Changes
				</button>
				<?php if (empty($token)) : ?><span class="need-key">← enter a Site Key first</span><?php endif; ?>
			</p>
		</form>

	<?php endif; ?>
		</main>
	</div>
<?php }
