<?php
/**
 * Review Prompt — bundle entry point.
 *
 * The Review Prompt is a versioned module vendored VERBATIM inside adopting
 * plugins (the Support Copilot pattern). It is NOT a plugin. At runtime the
 * newest vendored copy across all active plugins wins and its class definition
 * serves every host, which is what lets it show one notice per page load and
 * keep a single cooldown across all of them.
 *
 * Each vendoring host does exactly two things (registration early, the config
 * on init, since the config carries translated strings):
 *
 *     require_once __DIR__ . '/review-prompt/review-prompt.php';
 *     \BlackWhiteDigital\ReviewPrompt\Loader::queue( array( ...host config... ) );
 *
 * Do NOT require class-review-prompt.php directly — that degrades the whole
 * install to first-wins for every adopter.
 *
 * @package BlackWhiteDigital\ReviewPrompt
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Register THIS copy's version with the shared loader.
 *
 * $bwdrp_this_version is the version of the module vendored in this plugin.
 * Bump it together with Prompt::MODULE_VERSION on any module change. It is a
 * closure-local variable: not a constant (constants collide across copies) and
 * not a global (a global in a verbatim-vendored file can carry no host prefix,
 * which Plugin Check flags — the Support Copilot 2.1.5 lesson).
 */
( static function () {
	$bwdrp_this_version = '1.0.0';

	// The loader is a tiny, FROZEN registry shared by all vendored copies. The
	// first copy to load defines it; later copies reuse it (class_exists guard
	// inside). Versioned behaviour lives in the class file it loads, never here.
	require_once __DIR__ . '/class-loader.php';

	\BlackWhiteDigital\ReviewPrompt\Loader::register( $bwdrp_this_version, __DIR__ );
} )();

// Negotiate once every host has had a chance to register. boot() is idempotent
// and WP dedupes identical callbacks, so repeated requires of entry copies are
// harmless. A queue() arriving after boot boots that host immediately.
if ( function_exists( 'add_action' ) ) {
	add_action( 'plugins_loaded', array( '\BlackWhiteDigital\ReviewPrompt\Loader', 'boot' ), 99 );
	add_action( 'init', array( '\BlackWhiteDigital\ReviewPrompt\Loader', 'boot' ), 0 );
}
