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

	/* WordPress 7 pads fields by 8px but kept the alt text box at its old height, so the last
	   line of a typical alt text was cut off. Size the box to its text instead. */
	function fit( el ) {
		if ( ! el || ! el.offsetParent ) return; // hidden or not on the page yet
		el.style.height = 'auto';
		el.style.height = ( el.scrollHeight + el.offsetHeight - el.clientHeight ) + 'px';
	}

	/* The list view's "Alt Text" column label for one image. */
	function listCell( id, alt ) {
		var $cell = $( 'tr#post-' + id + ' td.column-aatb_score' );
		if ( ! $cell.length ) return;
		var $q = $cell.find( '.aatb-quality' );
		if ( ! $q.length ) {
			$q = $( '<span class="aatb-quality"><span class="aatb-dot" aria-hidden="true"></span><span class="aatb-q-label"></span></span>' );
			$cell.empty().append( $q );
		}
		renderQuality( $q, alt, false );
	}

	/* A bulk job from the grid or the list: one request per image, three at a time, so the count
	   moves with every image ("1 / 3", "2 / 3"); the server used to do six at once and the count
	   jumped from 0 to the end. o: job, ids, item( saved ), progress( n ), stopping(), end( s ),
	   where s holds done, fail, stopped, savedIds and the server's result line (message). */
	function runBulk( o ) {
		var queue = o.ids.slice(), busy = 0, ended = false, tries = {};
		var s = { done: 0, fail: 0, stopped: false, savedIds: [], message: '' };

		function counted( id, ok, saved ) {
			if ( ok ) {
				s.done++;
				s.savedIds.push( Number( id ) );
				( saved || [] ).forEach( function ( it ) { o.item( it ); } );
			} else {
				s.fail++;
			}
			o.progress( s.done + s.fail );
		}
		function one( id ) {
			busy++;
			$.post( A.url, { action: 'aatb_bulk_step', nonce: A.nonce, job: o.job, id: id }, null, 'json' )
				.done( function ( r ) {
					var d = r && r.success && r.data;
					counted( id, !! ( d && d.ok ), d && d.saved );
					busy--;
					next();
				} )
				.fail( function () {
					// A network or server hiccup: try that image again a little later, twice at most.
					tries[ id ] = ( tries[ id ] || 0 ) + 1;
					setTimeout( function () {
						if ( tries[ id ] < 3 ) queue.unshift( id );
						else counted( id, false );
						busy--;
						next();
					}, 1200 );
				} );
		}
		function next() {
			while ( busy < 3 && queue.length && ! o.stopping() ) one( queue.shift() );
			if ( busy || ended || ( queue.length && ! o.stopping() ) ) return;
			ended = true;
			s.stopped = queue.length > 0;
			$.post( A.url, { action: 'aatb_bulk_finish', nonce: A.nonce, job: o.job, done: s.done, fail: s.fail, stopped: s.stopped ? 1 : 0 }, null, 'json' )
				.done( function ( r ) { s.message = ( r && r.success && r.data && r.data.message ) || ''; } )
				.always( function () { o.end( s ); } );
		}
		next();
	}

	/* A bulk job replaces the alt text the selected images already have, and every image uses
	   tokens. Ask first when there is text to replace (had of total selected images have some);
	   true means go ahead. */
	function confirmReplace( had, total ) {
		if ( ! had ) return true;
		return window.confirm( t( 'replaceAsk', 'Selected images that already have alt text: %1$d of %2$d. Generating replaces their alt text (the Activity log keeps the previous text) and uses tokens from your plan for every image. Continue?' )
			.replace( '%1$d', had ).replace( '%2$d', total ) );
	}

	return { t: t, quality: quality, renderQuality: renderQuality, control: control, fit: fit, listCell: listCell, runBulk: runBulk, confirmReplace: confirmReplace };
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

	/*──────────────── Single "Generate" / "Regenerate" button ────────────────*/
	$( document ).on( 'click', '.aatb-gen', function ( e ) {
		e.preventDefault();

		var $btn = $( this ), id = Number( $btn.data( 'id' ) || 0 );
		if ( ! id || 'true' === $btn.attr( 'aria-disabled' ) ) return;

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
		// aria-disabled, not disabled: a disabled button drops keyboard focus to the top of the page.
		$btn.attr( { 'aria-disabled': 'true', 'aria-busy': 'true' } ).addClass( 'is-busy' );
		$ctl.addClass( 'is-busy' );
		$label.text( t( 'generating', 'Generating…' ) );
		$stat.removeClass( 'is-ok is-err' ).text( t( 'generatingAlt', 'Generating alt text…' ) );
		$q.hide();

		function fail( msg ) {
			$fields.val( old ).each( function () { UI.fit( this ); } );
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
				$fields.val( alt ).each( function () { UI.fit( this ); } );
				updateModel( id, alt );
				UI.listCell( id, alt );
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
				$btn.removeAttr( 'aria-disabled aria-busy' ).removeClass( 'is-busy' );
				$ctl.removeClass( 'is-busy' );
				$fields.each( function ( i ) { $( this ).attr( 'placeholder', placeholders[ i ] ); } );
			} );
	} );

	/* Live character count and label while typing. */
	$( document ).on( 'input', '#attachment_alt, [data-setting="alt"] textarea', function () {
		var $f = $( this ), $ctl;
		UI.fit( this );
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
			UI.fit( $f[0] );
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
		// The view is put on the page right after render; size the box once it is there.
		var ta = this.$( '[data-setting="alt"] textarea' )[0];
		setTimeout( function () { UI.fit( ta ); }, 0 );
		return this;
	};
} );

/*──────────────── Attachment edit screen (post.php) ───────────────*/
jQuery( function ( $ ) {
	if ( ! $( 'body' ).hasClass( 'post-type-attachment' ) ) return;

	var $alt = $( '#attachment_alt' ), id = Number( $( '#post_ID' ).val() || 0 );
	if ( ! id || ! $alt.length || $( '.aatb-ctl[data-id="' + id + '"]' ).length ) return;

	window.AATB_UI.control( id, $alt.val() ).insertAfter( $alt );
	window.AATB_UI.fit( $alt[0] );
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
/*──────────────── List view: Bulk actions → "Generate with AI Alt Text Builder" ───────────────*/
/* Apply starts the job on the spot, like the grid's button: the notice and its progress bar show
   at once, each row's Alt Text label changes as its text arrives, and one result line closes it.
   The form used to post and reload the page twice, so on a long list it was not clear whether
   anything had started. A job reached through an aatb_job link (the form sent without this
   script) runs the same way and reloads with the result, as before. */
jQuery( function ( $ ) {
	var A = window.AATB_Ajax || {}, UI = window.AATB_UI, t = UI.t;
	var failed = t( 'requestFailed', 'Request failed. Please try again.' );

	function param( name ) {
		try { return new URL( location.href ).searchParams.get( name ); } catch ( _ ) { return null; }
	}

	function place( $el ) {
		var $h = $( '.wp-header-end' ).first();
		return $h.length ? $el.insertAfter( $h ) : $el.prependTo( '.wrap' );
	}

	/* Same markup as the notice bulk_notice() prints for an aatb_job link. */
	function progressNotice( label, total ) {
		var $n = $( '<div class="notice notice-info aatb-bulk-notice"><p></p></div>' );
		$n.find( 'p' ).append(
			$( '<span class="aatb-spin" aria-hidden="true"></span>' ),
			$( '<strong></strong>' ).text( label ),
			$( '<span class="aatb-pbar" aria-hidden="true"><i style="width:0"></i></span>' ),
			$( '<span id="aatb-bulk-p" role="status" aria-live="polite"></span>' ).text( '0 / ' + total ),
			$( '<button type="button" class="button-link" id="aatb-bulk-cancel"></button>' ).text( t( 'stop', 'Stop' ) )
		);
		return place( $n );
	}

	function resultNotice( cls, text, $link ) {
		var $p = $( '<p></p>' ).append( $( '<strong></strong>' ).text( t( 'pluginName', 'AI Alt Text Builder' ) + ':' ), ' ', document.createTextNode( text ) );
		if ( $link ) $p.append( ' ', $link );
		var $n = place( $( '<div class="notice is-dismissible aatb-bulk-result" tabindex="-1"></div>' ).addClass( cls ).append( $p ) );
		$( document ).trigger( 'wp-updates-notice-added' ); // WordPress adds the dismiss button
		// A notice added later is not a live region: have WordPress read the result aloud.
		if ( window.wp && wp.a11y && wp.a11y.speak ) wp.a11y.speak( text );
		return $n;
	}

	/* Steps through a job chunk by chunk (aatb_job link). */
	function run( job, total, $n, done ) {
		var stopping = false;
		function cancel() {
			return $.post( A.url, { action: 'aatb_bulk_cancel', nonce: A.nonce, job: job }, null, 'json' );
		}
		$n.off( 'click.aatb' ).on( 'click.aatb', '#aatb-bulk-cancel', function () {
			if ( stopping ) return;
			stopping = true;
			$( this ).attr( 'aria-disabled', 'true' ).text( t( 'stopping', 'Stopping…' ) );
			cancel();
		} );
		function step() {
			$.post( A.url, { action: 'aatb_bulk_step', nonce: A.nonce, job: job }, null, 'json' )
				.done( function ( r ) {
					if ( ! r || ! r.success ) { done( null, ( r && r.data && r.data.msg ) || failed ); return; }
					var s = r.data, proc = Number( s.processed || 0 ), tot = Number( s.total || total || 0 );
					( s.saved || [] ).forEach( function ( it ) { UI.listCell( it.id, it.alt ); } );
					$n.find( '#aatb-bulk-p' ).text( proc + ' / ' + tot );
					$n.find( '.aatb-pbar i' ).css( 'width', ( tot ? Math.round( 100 * proc / tot ) : 0 ) + '%' );
					if ( s.cancelled || ! Number( s.remaining || 0 ) ) done( s );
					else step();
				} )
				.fail( function () { setTimeout( step, 1200 ); } );
		}
		step();
	}

	/* Reached through an aatb_job link: run, then reload with the result as before. */
	var linked = param( 'aatb_job' ), $ln = $( '.aatb-bulk-notice' ).first();
	if ( linked && $ln.length ) {
		run( linked, Number( $ln.find( '#aatb-bulk-p' ).data( 'total' ) || 0 ), $ln, function ( s, err ) {
			if ( err ) {
				$ln.removeClass( 'notice-info' ).addClass( 'notice-error' ).find( '.aatb-spin, .aatb-pbar, #aatb-bulk-cancel' ).remove();
				$ln.find( '#aatb-bulk-p' ).text( err );
				return;
			}
			var u = new URL( location.href );
			u.searchParams.delete( 'aatb_job' );
			u.searchParams.set( 'aatb_done', s.done || 0 );
			u.searchParams.set( 'aatb_fail', s.fail || 0 );
			if ( s.cancelled ) u.searchParams.set( 'aatb_stopped', 1 );
			location.href = u.toString();
		} );
	}

	var $form = $( '#posts-filter' ), busy = false;
	if ( ! $( 'body' ).hasClass( 'upload-php' ) || ! $form.length ) return;

	$form.on( 'click', '#doaction, #doaction2', function ( e ) {
		var $sel = $( this.id === 'doaction2' ? '#bulk-action-selector-bottom' : '#bulk-action-selector-top' );
		if ( $sel.val() !== 'aatb_bulk_generate' ) return;
		e.preventDefault();
		if ( busy ) return;

		var $boxes = $form.find( 'input[name="media[]"]:checked' );
		var ids = $boxes.map( function () { return this.value; } ).get();
		$( '.aatb-bulk-notice, .aatb-bulk-result' ).remove();
		if ( ! ids.length ) {
			resultNotice( 'notice-warning', t( 'selectImages', 'Select at least one image.' ) );
			return;
		}
		// Rows whose Alt Text label is not "Missing" already have alt text.
		var had = $boxes.filter( function () {
			return $( this ).closest( 'tr' ).find( 'td.column-aatb_score .aatb-quality' ).not( '.aatb-q-missing' ).length > 0;
		} ).length;
		if ( ! UI.confirmReplace( had, ids.length ) ) return;

		busy = true;
		var stopping = false;
		var $n = progressNotice( t( 'generatingAlt', 'Generating alt text…' ), ids.length );
		$n.on( 'click', '#aatb-bulk-cancel', function () {
			if ( stopping ) return;
			stopping = true;
			$( this ).attr( 'aria-disabled', 'true' ).text( t( 'stopping', 'Stopping…' ) );
		} );
		function end( cls, text, $link ) {
			busy = false;
			var hadFocus = $.contains( $n[0], document.activeElement );
			$n.remove();
			var $r = resultNotice( cls, text, $link );
			if ( hadFocus ) $r.trigger( 'focus' ); // focus was on Stop, which is gone now
		}

		$.post( A.url, { action: 'aatb_bulk_start', nonce: A.nonce, ids: ids }, null, 'json' )
			.done( function ( r ) {
				if ( ! r || ! r.success ) {
					var d = ( r && r.data ) || {}, pro = d.code === 'proonly';
					end( pro ? 'notice-warning' : 'notice-error', d.msg || failed,
						pro ? $( '<a target="_blank" rel="noopener"></a>' ).attr( 'href', A.pricing ).text( t( 'upgrade', 'Upgrade to Pro' ) ) : null );
					return;
				}
				var jobIds = r.data.ids || ids, total = jobIds.length;
				$n.find( 'strong' ).text( r.data.label );
				$n.find( '#aatb-bulk-p' ).text( '0 / ' + total );
				UI.runBulk( {
					job: r.data.job,
					ids: jobIds,
					item: function ( it ) { UI.listCell( it.id, it.alt ); },
					progress: function ( n ) {
						$n.find( '#aatb-bulk-p' ).text( n + ' / ' + total );
						$n.find( '.aatb-pbar i' ).css( 'width', Math.round( 100 * n / total ) + '%' );
					},
					stopping: function () { return stopping; },
					end: function ( s ) {
						// Saved rows are unticked; failed and unprocessed ones stay ticked for another
						// try, so Apply again cannot pay twice for the rest.
						s.savedIds.forEach( function ( id ) { $form.find( '#cb-select-' + id ).prop( 'checked', false ); } );
						$( '#cb-select-all-1, #cb-select-all-2' ).prop( 'checked', false );
						end( s.done && ! s.fail ? 'notice-success' : ( s.done ? 'notice-warning' : ( s.stopped ? 'notice-info' : 'notice-error' ) ), s.message || s.done + ' / ' + total );
					}
				} );
			} )
			.fail( function () { end( 'notice-error', failed ); } );
	} );
} );
