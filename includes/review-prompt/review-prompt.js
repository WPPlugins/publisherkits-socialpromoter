/**
 * Review Prompt - makes the notice's controls instant.
 *
 * Every control is already a working admin-post link, so with no script the
 * answer is still recorded and the notice stays gone. This only removes the
 * notice at once and records the answer in the background. If the background
 * request fails, the page follows the control's own link, which records the
 * answer the slow way: the notice can never get stuck.
 *
 * Leave a review is left to its link (it opens the review form in a new tab
 * after recording the answer); the script only hides the notice.
 *
 * @package BlackWhiteDigital\ReviewPrompt
 */
( function () {
	'use strict';

	function send( box, act, fallback ) {
		var body = new window.FormData();
		body.append( 'action', box.getAttribute( 'data-bwdrp-action' ) );
		body.append( 'nonce', box.getAttribute( 'data-bwdrp-nonce' ) );
		body.append( 'slug', box.getAttribute( 'data-bwdrp-slug' ) );
		body.append( 'act', act );
		window.fetch( box.getAttribute( 'data-bwdrp-ajax' ), { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( j ) { if ( ! j || ! j.success ) { window.location.href = fallback; } } )
			.catch( function () { window.location.href = fallback; } );
	}

	function wire( box ) {
		box.addEventListener( 'click', function ( ev ) {
			var link = ev.target.closest ? ev.target.closest( '[data-bwdrp-act]' ) : null;
			if ( ! link || ! box.contains( link ) ) {
				return;
			}
			var act = link.getAttribute( 'data-bwdrp-act' );
			if ( 'done' !== act ) {
				ev.preventDefault();
				send( box, act, link.href );
			}
			box.style.display = 'none';
		} );
	}

	function start() {
		if ( ! window.fetch || ! window.FormData ) {
			return; // The links work on their own.
		}
		Array.prototype.forEach.call( document.querySelectorAll( '.bwdrp-notice' ), wire );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
