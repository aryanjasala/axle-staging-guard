/**
 * Staging Guard screen: copy buttons, in-place confirm steps and spoken results.
 *
 * Everything works without this file: the confirm steps are simply shown, and
 * the copy buttons are hidden (the address is in a field that can be selected).
 *
 * @param {Object}   wp       The WordPress script globals.
 * @param {Document} document The page.
 */
( function ( wp, document ) {
	'use strict';

	const __ = wp.i18n.__;
	const speak = wp.a11y.speak;

	/**
	 * Applies a filter later scripts can hook, read lazily so they can load after this one.
	 * Any arguments after `value` are passed on to the callbacks.
	 *
	 * @param {string} name  Filter name, without the namespace.
	 * @param {*}      value Value.
	 * @return {*} The filtered value.
	 */
	function filter( name, value ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return value;
		}
		const args = Array.prototype.slice.call( arguments, 2 );
		return wp.hooks.applyFilters.apply( wp.hooks, [ 'axle_staging_guard.' + name, value ].concat( args ) );
	}

	function announce( message ) {
		speak( message, 'polite' );
		if ( wp.hooks && wp.hooks.doAction ) {
			wp.hooks.doAction( 'axle_staging_guard.announced', message );
		}
	}

	// Confirm steps: hidden until asked for, and focus moves into them and back.
	document.querySelectorAll( '.axle-sg-confirm-form' ).forEach( function ( form ) {
		const opener = form.querySelector( '.axle-sg-confirm-open' );
		const step = form.querySelector( '.axle-sg-confirm' );
		const cancel = form.querySelector( '.axle-sg-confirm-cancel' );

		if ( ! opener || ! step || ! cancel ) {
			return;
		}

		function close( focusOpener ) {
			step.hidden = true;
			opener.setAttribute( 'aria-expanded', 'false' );
			if ( focusOpener ) {
				opener.focus();
			}
		}

		opener.hidden = false;
		cancel.hidden = false;
		step.hidden = true;

		opener.addEventListener( 'click', function () {
			step.hidden = false;
			opener.setAttribute( 'aria-expanded', 'true' );
			const first = step.querySelector( 'button' );
			if ( first ) {
				first.focus();
			}
			announce( filter( 'confirmMessage', step.textContent.replace( /\s+/g, ' ' ).trim(), step ) );
		} );
		cancel.addEventListener( 'click', function () {
			close( true );
		} );
		step.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				close( true );
			}
		} );
	} );

	// Copy buttons.
	document.querySelectorAll( '.axle-sg-copy' ).forEach( function ( button ) {
		const source = document.querySelector( button.getAttribute( 'data-axle-sg-copy' ) );

		if ( ! source ) {
			return;
		}

		button.addEventListener( 'click', function () {
			function done() {
				announce( filter( 'copiedMessage', button.getAttribute( 'data-axle-sg-copied' ) || __( 'Link copied.', 'axle-staging-guard' ), source.value ) );
			}

			function fallback() {
				source.focus();
				source.select();
				try {
					document.execCommand( 'copy' );
					done();
				} catch {
					announce( __( 'Could not copy. Select the text and copy it by hand.', 'axle-staging-guard' ) );
				}
			}

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( source.value ).then( done, fallback );
			} else {
				fallback();
			}
		} );
	} );

	// Say what happened after an action, for people who cannot see the notice appear.
	document.querySelectorAll( '.axle-sg-notice' ).forEach( function ( notice ) {
		const text = notice.querySelector( 'p' );
		if ( text ) {
			announce( text.textContent.replace( /\s+/g, ' ' ).trim() );
		}
	} );
}( window.wp, document ) );
