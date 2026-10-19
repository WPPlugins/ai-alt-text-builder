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

		var state = { running: false, job: null, ids: [] };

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
				$( '<button type="button" class="button-link aatb-grid-stop"/>' ).text( t( 'stop', 'Stop' ) ).on( 'click', stop )
			);
		}

		function finish( s, err ) {
			state.running = false;
			button.sync();
			if ( err ) {
				say( err, 'is-err' );
			} else {
				say( '✓ ' + t( 'bulkDone', '%1$d alt texts saved, %2$d failed' )
					.replace( '%1$d', Number( s.done || 0 ) ).replace( '%2$d', Number( s.fail || 0 ) ), 'is-ok' );
				// Pull fresh attachment data so the details view shows the new alt text.
				var lib = controller.state().get( 'library' );
				if ( lib && lib._requery ) lib._requery( true );
			}
		}

		function errText( r ) {
			return ( r && r.data && r.data.msg ) || t( 'requestFailed', 'Request failed. Please try again.' );
		}

		function step() {
			$.post( A.url, { action: 'aatb_bulk_step', nonce: A.nonce, job: state.job }, null, 'json' )
				.done( function ( r ) {
					if ( ! r || ! r.success ) { finish( null, errText( r ) ); return; }
					var s = r.data;
					progress( Number( s.processed || 0 ), Number( s.total || state.ids.length ) );
					if ( s.cancelled || ! Number( s.remaining || 0 ) ) finish( s );
					else step();
				} )
				.fail( function () { setTimeout( step, 1200 ); } );
		}

		function stop() {
			if ( ! state.running || ! state.job ) return;
			$( this ).prop( 'disabled', true ).text( t( 'stopping', 'Stopping…' ) );
			$.post( A.url, { action: 'aatb_bulk_cancel', nonce: A.nonce, job: state.job }, null, 'json' );
		}

		function start() {
			if ( state.running ) return;
			var sel = controller.state().get( 'selection' );
			state.ids = sel ? sel.pluck( 'id' ) : [];
			if ( ! state.ids.length ) return;
			if ( A.mode !== 'pro' ) { proOnly(); return; }

			state.running = true;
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
					step();
				} )
				.fail( function () { finish( null, t( 'requestFailed', 'Request failed. Please try again.' ) ); } );
		}
	};
} )( jQuery, window.wp );
