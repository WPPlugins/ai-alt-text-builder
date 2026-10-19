/*  AI Alt Text Builder — admin.js (1.0.18)  */

/* Shared helpers: strings, quality label, the control markup. */
window.AATB_UI = ( function ( $ ) {
	var A = window.AATB_Ajax || {}, T = A.i18n || {};
	function t( k, d ) { return T[ k ] || d; }

	function quality( alt ) {
		var len = String( alt == null ? '' : alt ).trim().length;
		if ( ! len )      return { key: 'missing', label: t( 'missing', 'Missing' ), len: 0 };
		if ( len < 10 )   return { key: 'short',   label: t( 'short', 'Too short' ), len: len };
		if ( len <= 125 ) return { key: 'good',    label: t( 'good', 'Good' ), len: len };
		return { key: 'long', label: t( 'long', 'Too long' ), len: len };
	}

	function renderQuality( $q, alt, withCount ) {
		var q = quality( alt );
		$q.attr( 'class', 'aatb-quality aatb-q-' + q.key );
		$q.find( '.aatb-q-label' ).text( q.label );
		var $c = $q.find( '.aatb-count' );
		if ( withCount !== false && q.len ) {
			if ( ! $c.length ) $c = $( '<span class="aatb-count"/>' ).appendTo( $q );
			$c.text( q.len + ' / 125' );
		} else {
			$c.remove();
		}
	}

	/* Same markup as aatb_control_html() in PHP. */
	function control( id, alt ) {
		var sid = 'aatb-status-' + id, has = String( alt || '' ).trim() !== '';
		var $q = $( '<span/>', { 'class': 'aatb-quality', id: 'aatb-quality-' + id } )
			.append( $( '<span class="aatb-dot" aria-hidden="true"/>' ), $( '<span class="aatb-q-label"/>' ) );
		renderQuality( $q, alt );
		return $( '<div/>', { 'class': 'aatb-ctl', 'data-id': id } ).append(
			$( '<button/>', { type: 'button', 'class': 'button aatb-gen', 'data-id': id, 'aria-describedby': sid } ).append(
				$( '<span class="aatb-gen-icon" aria-hidden="true"/>' ).text( '✦' ),
				$( '<span class="aatb-gen-label"/>' ).text( has ? t( 'regenerate', 'Regenerate' ) : t( 'generate', 'Generate alt text' ) )
			),
			$( '<span/>', { 'class': 'aatb-status', id: sid, role: 'status', 'aria-live': 'polite' } ),
			$q
		);
	}

	return { t: t, quality: quality, renderQuality: renderQuality, control: control };
} )( jQuery );

jQuery( function ( $ ) {
	var A = window.AATB_Ajax || {}, UI = window.AATB_UI, t = UI.t;

	/* Alt text fields that belong to the image a control is attached to. */
	function fieldsFor( $btn, id ) {
		var $scope = $btn.closest( '.attachment-details' );
		var $f = $scope.length ? $scope.find( '[data-setting="alt"] textarea, textarea[data-setting="alt"]' ) : $();
		return $f.add( $( '#attachment_alt' ).filter( function () { return Number( $( '#post_ID' ).val() || 0 ) === id; } ) )
			.add( $( '#attachments-' + id + '-alt, [name="attachments[' + id + '][alt]"]' ) );
	}

	/* Keep the media modal's model in step, so a later edit does not save the old text back.
	   Silent: a re-render would rebuild the control and drop the "Saved" message. */
	function updateModel( id, alt ) {
		if ( window.wp && wp.media && wp.media.attachment ) {
			var m = wp.media.attachment( id );
			if ( m ) m.set( 'alt', alt, { silent: true } );
		}
	}

	function updateListCell( id, alt ) {
		var $cell = $( 'tr#post-' + id + ' td.column-aatb_score' );
		if ( ! $cell.length ) return;
		var $q = $cell.find( '.aatb-quality' );
		if ( ! $q.length ) {
			$q = $( '<span class="aatb-quality"><span class="aatb-dot" aria-hidden="true"></span><span class="aatb-q-label"></span></span>' );
			$cell.empty().append( $q );
		}
		UI.renderQuality( $q, alt, false );
	}

	/*──────────────── Single "Generate" / "Regenerate" button ────────────────*/
	$( document ).on( 'click', '.aatb-gen', function ( e ) {
		e.preventDefault();

		var $btn = $( this ), id = Number( $btn.data( 'id' ) || 0 );
		if ( ! id || $btn.prop( 'disabled' ) ) return;

		var $ctl = $btn.closest( '.aatb-ctl' ), $stat = $ctl.find( '.aatb-status' ),
		    $q = $ctl.find( '.aatb-quality' ), $label = $btn.find( '.aatb-gen-label' ),
		    $fields = fieldsFor( $btn, id ), old = $fields.first().val() || '',
		    placeholders = $fields.map( function () { return $( this ).attr( 'placeholder' ) || ''; } ).get();

		/* The old text goes away at once, so "Regenerate" visibly starts over. The model goes
		   with it: a details view that closes meanwhile (next image, another image clicked)
		   saves every field that differs from its model, so the empty box would replace the
		   old text, and stay if the generation then failed. */
		$fields.val( '' ).attr( 'placeholder', t( 'generatingAlt', 'Generating alt text…' ) );
		updateModel( id, '' );
		$btn.prop( 'disabled', true ).attr( 'aria-busy', 'true' ).addClass( 'is-busy' );
		$ctl.addClass( 'is-busy' );
		$label.text( t( 'generating', 'Generating…' ) );
		$stat.removeClass( 'is-ok is-err' ).text( t( 'generatingAlt', 'Generating alt text…' ) );
		$q.hide();

		function fail( msg ) {
			$fields.val( old );
			updateModel( id, old );
			$label.text( old ? t( 'regenerate', 'Regenerate' ) : t( 'generate', 'Generate alt text' ) );
			$stat.addClass( 'is-err' ).text( msg );
			UI.renderQuality( $q, old );
			$q.show();
		}

		$.post( A.url, { action: 'aatb_generate_alt', nonce: A.nonce, id: id }, null, 'json' )
			.done( function ( r ) {
				if ( ! r || ! r.success ) {
					fail( ( r && r.data && r.data.msg ) || t( 'error', 'Could not generate alt text.' ) );
					return;
				}
				var alt = r.data.alt || '';
				$fields.val( alt );
				updateModel( id, alt );
				updateListCell( id, alt );
				$label.text( t( 'regenerate', 'Regenerate' ) );
				var msg = '✓ ' + t( 'saved', 'Saved' );
				if ( r.data.remaining !== undefined ) {
					msg += ' · ' + t( 'left', '%d left' ).replace( '%d', r.data.remaining );
				}
				$stat.addClass( 'is-ok' ).text( msg );
				UI.renderQuality( $q, alt );
				$q.show();
			} )
			.fail( function ( x ) {
				if ( x && ( x.status === 403 || x.responseText === '-1' ) ) {
					location.reload(); // expired nonce
					return;
				}
				fail( t( 'requestFailed', 'Request failed. Please try again.' ) );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).removeAttr( 'aria-busy' ).removeClass( 'is-busy' );
				$ctl.removeClass( 'is-busy' );
				$fields.each( function ( i ) { $( this ).attr( 'placeholder', placeholders[ i ] ); } );
			} );
	} );

	/* Live character count and label while typing. */
	$( document ).on( 'input', '#attachment_alt, [data-setting="alt"] textarea', function () {
		var $f = $( this ), $ctl;
		if ( this.id === 'attachment_alt' ) {
			$ctl = $( '.aatb-ctl[data-id="' + Number( $( '#post_ID' ).val() || 0 ) + '"]' );
		} else {
			$ctl = $f.closest( '.attachment-details' ).find( '.aatb-ctl' );
		}
		if ( ! $ctl.length ) return;
		UI.renderQuality( $ctl.find( '.aatb-quality' ), $f.val() );
		$ctl.find( '.aatb-gen-label' ).text( String( $f.val() || '' ).trim() ? t( 'regenerate', 'Regenerate' ) : t( 'generate', 'Generate alt text' ) );
	} );
} );

/*──────────── Media modal: "Attachment details" (Media Library grid, editor "Insert media") ────────────*/
jQuery( function ( $ ) {
	var view = window.wp && wp.media && wp.media.view;
	if ( ! view || ! view.Attachment || ! view.Attachment.Details ) return;

	var UI = window.AATB_UI, proto = view.Attachment.Details.prototype, render = proto.render, init = proto.initialize;

	/* WordPress keeps a details view's title and caption in step with its model, but not the
	   alt text, and a details view saves every field that differs from the model when it
	   closes. Bulk select in the grid keeps a hidden one for the last image clicked, so its
	   old (empty) text went back over the alt text just generated. Follow the model here. */
	proto.initialize = function () {
		init.apply( this, arguments );
		this.listenTo( this.model, 'change:alt', function ( m, alt ) {
			alt = alt || '';
			var $f = this.$( '[data-setting="alt"] textarea, [data-setting="alt"] input' );
			if ( ! $f.length || $f.val() === alt ) return;
			$f.val( alt );
			var $ctl = this.$( '.aatb-ctl' );
			if ( ! $ctl.length || $ctl.hasClass( 'is-busy' ) ) return;
			UI.renderQuality( $ctl.find( '.aatb-quality' ), alt );
			$ctl.find( '.aatb-gen-label' ).text( alt.trim() ? UI.t( 'regenerate', 'Regenerate' ) : UI.t( 'generate', 'Generate alt text' ) );
		} );
	};

	proto.render = function () {
		render.apply( this, arguments );
		var m = this.model, id = m && m.get( 'id' ), can = m && m.get( 'can' );
		if ( ! id || 'image' !== m.get( 'type' ) || ( can && false === can.save ) ) return this;
		var $desc = this.$( '[data-setting="alt"]' ).next( '.description' );
		if ( ! $desc.length || this.$( '.aatb-ctl' ).length ) return this;
		UI.control( id, m.get( 'alt' ) || '' ).addClass( 'aatb-ctl-modal' ).insertAfter( $desc );
		return this;
	};
} );

/*──────────────── Attachment edit screen (post.php) ───────────────*/
jQuery( function ( $ ) {
	if ( ! $( 'body' ).hasClass( 'post-type-attachment' ) ) return;

	var $alt = $( '#attachment_alt' ), id = Number( $( '#post_ID' ).val() || 0 );
	if ( ! id || ! $alt.length || $( '.aatb-ctl[data-id="' + id + '"]' ).length ) return;

	window.AATB_UI.control( id, $alt.val() ).insertAfter( $alt );
} );

/*──────────────── Bulk result: highlight model selector if tokens were insufficient ───────────────*/
jQuery(function($){
  function getParam(name){ 
    try{ return new URL(location.href).searchParams.get(name); }
    catch(_){ return null; } 
  }
  if (getParam('aatb_binsufficient')==='1'){
    var $sel = $('#model_choice');
    if ($sel.length){
      $sel.css({ outline:'2px solid #ffb300', transition:'outline .2s' });
      $('html,body').animate({scrollTop: $sel.offset().top - 100}, 300);
    }
  }
});
// Toggle the “Other / Custom” language field on settings page
jQuery(function($){
  var sel  = $('#lang_choice');
  var cust = $('#lang_custom');
  if(!sel.length || !cust.length) return;
  function toggle(){
    if(sel.val() === 'other'){ cust.show().prop('required', true); }
    else { cust.hide().prop('required', false); }
  }
  sel.on('change', toggle);
  toggle();
});
// Bulk job runner for aatb_job param (was inline in admin_notices)
jQuery(function($){
  function getParam(name){
    try{ return new URL(location.href).searchParams.get(name); }
    catch(_){ return null; }
  }
  var job = getParam('aatb_job');
  if(!job) return;

  var nonce = (typeof AATB_Ajax !== 'undefined' && AATB_Ajax.nonce) ? AATB_Ajax.nonce : '';
  var stopping = false;

  function render(s){
    var proc = Number(s.processed||0), tot = Number(s.total||$('#aatb-bulk-p').data('total')||0);
    $('#aatb-bulk-p').text(proc + ' / ' + tot);
    $('.aatb-bulk-notice .aatb-pbar i').css('width', (tot ? Math.round(100*proc/tot) : 0) + '%');
  }

  function finish(s){
    var u = new URL(location.href);
    u.searchParams.delete('aatb_job');
    if(s){
      u.searchParams.set('aatb_done', s.done||0); u.searchParams.set('aatb_fail', s.fail||0);
      if(s.cancelled){ u.searchParams.set('aatb_stopped', 1); }
    }
    location.href = u.toString();
  }

  function step(){
    $.post(ajaxurl,{action:'aatb_bulk_step',job:job,nonce:nonce},function(r){
      if(!r || !r.success){
        $('.aatb-bulk-notice').removeClass('notice-info').addClass('notice-error').find('.aatb-spin, .aatb-pbar, #aatb-bulk-cancel').remove();
        $('#aatb-bulk-p').text((r && r.data && r.data.msg) || ((window.AATB_Ajax && AATB_Ajax.i18n && AATB_Ajax.i18n.requestFailed) || 'Request failed. Please try again.'));
        return;
      }
      var s=r.data; render(s);
      if(s.cancelled || (s.remaining||0)===0){ finish(s); }
      else { step(); }
    },'json').fail(function(){ setTimeout(step, 1200); });
  }

  // The step loop keeps running and ends on the server's "cancelled" answer;
  // calling step() here again used to stop the loop, so Cancel hung forever.
  $(document).on('click', '#aatb-bulk-cancel', function(){
    if(stopping) return; stopping = true;
    $(this).prop('disabled', true);
    var T = (window.AATB_Ajax && AATB_Ajax.i18n) || {};
    $(this).text(T.stopping || 'Stopping…');
    $.post(ajaxurl,{action:'aatb_bulk_cancel',job:job,nonce:nonce},null,'json');
  });

  step();
});
