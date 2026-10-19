/*  AI Alt Text Builder — Media Library grid (1.0.18)
 *  Adds "Generate alt text (N)" to the Bulk select toolbar, next to
 *  "Delete permanently", and runs the same bulk job as the list view.
 */
( function ( $, wp ) {
	if ( ! wp || ! wp.media || ! wp.media.view || ! wp.media.view.AttachmentsBrowser || ! wp.media.view.Button ) return;

	var A = window.AATB_Ajax || {}, t = ( window.AATB_UI && window.AATB_UI.t ) || function ( k, d ) { return d; };
	var Button = wp.media.view.Button;
	var proto = wp.media.view.AttachmentsBrowser.prototype, createToolbar = proto.createToolbar;

	proto.createToolbar = function () {
		createToolbar.apply( this, arguments );

		var controller = this.controller;
		// Only the Media Library grid (Manage frame), not the media modals in editors.
		if ( ! controller.isModeActive || ! controller.isModeActive( 'grid' ) ) return;

		var state = { running: false, stopping: false, job: null, ids: [] };

		var status = new wp.media.View( {
			tagName: 'span',
			className: 'aatb-grid-status',
			attributes: { role: 'status', 'aria-live': 'polite' },
			priority: -89,
			controller: controller
		} );

		var GenButton = Button.extend( {
			initialize: function () {
				Button.prototype.initialize.apply( this, arguments );
				this.controller.on( 'selection:toggle select:activate select:deactivate', this.sync, this );
				this.controller.on( 'select:activate select:deactivate', this.toggleMode, this );
			},
			count: function () {
				var sel = this.controller.state().get( 'selection' );
				return sel ? sel.length : 0;
			},
			sync: function () {
				var n = this.count();
				this.model.set( {
					text: '✦ ' + t( 'bulkLabel', 'Generate alt text (%d)' ).replace( '%d', n ),
					disabled: state.running || ! n
				} );
			},
			toggleMode: function () {
				var on = this.controller.isModeActive( 'select' );
				this.$el.toggleClass( 'hidden', ! on );
				// WordPress hides and shows every non-button toolbar item with jQuery, which leaves an
				// inline display:block on our status line and breaks its vertical centring. Clear that
				// and show/hide with a class instead.
				status.$el.css( 'display', '' ).toggleClass( 'aatb-off', ! on );
				if ( ! on && ! state.running ) status.$el.empty();
			},
			render: function () {
				this.model.set( 'size', '', { silent: true } );
				Button.prototype.render.apply( this, arguments );
				this.$el.addClass( 'aatb-grid-gen' );
				if ( ! this.controller.isModeActive( 'select' ) ) this.$el.addClass( 'hidden' );
				return this;
			},
			click: function () { start(); }
		} );

		var button = new GenButton( {
			controller: controller,
			priority: -90,
			disabled: true,
			text: '✦ ' + t( 'bulkLabel', 'Generate alt text (%d)' ).replace( '%d', 0 )
		} );

		this.toolbar.set( 'aatbGenerate', button.render() );
		this.toolbar.set( 'aatbStatus', status );
		status.$el.addClass( 'aatb-off' );

		function say( text, cls ) {
			status.$el.removeClass( 'is-ok is-err' ).addClass( cls || '' ).empty().append( document.createTextNode( text ) );
		}

		function proOnly() {
			say( t( 'proOnly', 'Bulk generation is a Pro feature.' ) + ' ', 'is-err' );
			status.$el.append( $( '<a/>', { href: A.pricing, target: '_blank', rel: 'noopener' } ).text( t( 'upgrade', 'Upgrade to Pro' ) ) );
		}

		function progress( done, total ) {
			var pct = total ? Math.round( 100 * done / total ) : 0;
			status.$el.removeClass( 'is-ok is-err' ).empty().append(
				$( '<span class="aatb-spin" aria-hidden="true"/>' ),
				$( '<span class="aatb-pbar" aria-hidden="true"/>' ).append( $( '<i/>' ).css( 'width', pct + '%' ) ),
				document.createTextNode( ' ' + t( 'bulkProgress', '%1$d / %2$d' ).replace( '%1$d', done ).replace( '%2$d', total ) + ' ' ),
				$( '<button type="button" class="button-link aatb-grid-stop"/>' )
					.text( state.stopping ? t( 'stopping', 'Stopping…' ) : t( 'stop', 'Stop' ) )
					.prop( 'disabled', state.stopping ).on( 'click', stop )
			);
		}

		function finish( s, err ) {
			state.running = false;
			if ( err ) {
				button.sync();
				say( err, 'is-err' );
				return;
			}
			// What stays selected is what still needs alt text: saved images drop out, failed and
			// unprocessed ones stay, so the button offers them again and cannot pay twice for the rest.
			var sel = controller.state().get( 'selection' );
			if ( sel && s.savedIds.length ) sel.remove( s.savedIds.map( function ( id ) { return sel.get( id ); } ).filter( Boolean ) );
			button.sync();
			// The server writes the result line, in the same words as the list view's notice.
			var ok = s.done > 0 && ! s.fail && ! s.stopped;
			say( ( ok ? '✓ ' : '' ) + ( s.message || s.done + ' / ' + ( s.done + s.fail ) ), ok ? 'is-ok' : ( s.done || s.stopped ? '' : 'is-err' ) );
		}

		/* Each alt text the server saved goes into its attachment model. Bulk select keeps a
		   hidden "Attachment details" view for the last image clicked; it follows the model
		   (admin.js) instead of saving its old, empty text back when the selection is cleared. */
		function applyAlt( id, alt ) {
			wp.media.attachment( id ).set( 'alt', alt );
		}

		function errText( r ) {
			return ( r && r.data && r.data.msg ) || t( 'requestFailed', 'Request failed. Please try again.' );
		}

		/* No new image is sent after Stop; the ones already on their way finish. Pressed before the
		   job exists (token check still running), it stops the job before its first image. */
		function stop() {
			if ( ! state.running || state.stopping ) return;
			state.stopping = true;
			$( this ).prop( 'disabled', true ).text( t( 'stopping', 'Stopping…' ) );
		}

		function start() {
			if ( state.running ) return;
			var sel = controller.state().get( 'selection' );
			state.ids = sel ? sel.pluck( 'id' ) : [];
			if ( ! state.ids.length ) return;
			if ( A.mode !== 'pro' ) { proOnly(); return; }

			state.running = true;
			state.stopping = false;
			state.job = null;
			button.sync();
			progress( 0, state.ids.length );
			$.post( A.url, { action: 'aatb_bulk_start', nonce: A.nonce, ids: state.ids }, null, 'json' )
				.done( function ( r ) {
					if ( ! r || ! r.success ) {
						if ( r && r.data && r.data.code === 'proonly' ) { state.running = false; button.sync(); proOnly(); return; }
						finish( null, errText( r ) );
						return;
					}
					state.job = r.data.job;
					var ids = r.data.ids || state.ids, total = ids.length;
					progress( 0, total );
					window.AATB_UI.runBulk( {
						job: state.job,
						ids: ids,
						item: function ( it ) { applyAlt( it.id, it.alt ); },
						progress: function ( n ) { progress( n, total ); },
						stopping: function () { return state.stopping; },
						end: finish
					} );
				} )
				.fail( function () { finish( null, t( 'requestFailed', 'Request failed. Please try again.' ) ); } );
		}
	};
} )( jQuery, window.wp );
