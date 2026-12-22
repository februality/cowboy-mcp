<?php
/**
 * Cowboy MCP – Polylang helper
 *
 * What the undo journal, drafts-only access and the wp_i18n_* tools need to know about languages and
 * translation groups, and a way to run code with Polylang's syncing between translations switched off.
 * Loaded on every site; without Polylang (3.7+) every method answers "nothing" and changes nothing.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Polylang {

	/** The taxonomies in which Polylang stores languages and translation groups. */
	const TAXONOMIES = [ 'language', 'post_translations', 'term_language', 'term_translations' ];

	/** @var object[] Polylang's sync objects while their callbacks are detached, otherwise empty. */
	private static array $sync_objects = [];

	/** @var array[] [ hook, priority, that priority's callbacks before detaching ], one per priority we changed. */
	private static array $detached = [];

	public static function active(): bool {
		return function_exists( 'pll_insert_post' ) && isset( PLL()->model );
	}

	/** Whether the owner switched on any of Polylang's synchronization settings. */
	public static function sync_enabled(): bool {
		return self::active() && ! empty( PLL()->options['sync'] );
	}

	/**
	 * @param string $kind 'post' or 'term'.
	 * @param string $type Post type or taxonomy.
	 */
	public static function translates( string $kind, string $type ): bool {
		if ( ! self::active() ) {
			return false;
		}
		return (bool) ( 'term' === $kind ? pll_is_translated_taxonomy( $type ) : pll_is_translated_post_type( $type ) );
	}

	/** Language slug of a post or term, null when it has none. */
	public static function language( string $kind, int $id ): ?string {
		if ( ! self::active() ) {
			return null;
		}
		return ( 'term' === $kind ? pll_get_term_language( $id ) : pll_get_post_language( $id ) ) ?: null;
	}

	/** A post's or term's translations as language => id, itself included, sorted by language. */
	public static function group( string $kind, int $id ): array {
		if ( ! self::active() ) {
			return [];
		}
		$group = 'term' === $kind ? pll_get_term_translations( $id ) : pll_get_post_translations( $id );
		ksort( $group );
		return $group;
	}

	/**
	 * Run $fn so that nothing it writes is copied to other translations, and return its result.
	 *
	 * Takes the callbacks of Polylang's sync objects off every hook and puts them back afterwards, also when $fn
	 * throws. Polylang's options stay as they are (it saves them by itself on shutdown), and so do its
	 * "can synchronize" filters (they block the writes themselves). Polylang's copy() methods add their own hooks
	 * back: call redetach() after each one. A nested call only runs its $fn.
	 */
	public static function without_sync( callable $fn ): mixed {
		if ( self::$sync_objects || ! self::active() || ! isset( PLL()->sync ) ) {
			return $fn();
		}
		$sync = PLL()->sync;

		self::$sync_objects = [
			'sync'       => $sync,
			'taxonomies' => $sync->taxonomies,
			'post_metas' => $sync->post_metas,
			'term_metas' => $sync->term_metas,
		];
		self::$detached = self::detach();
		try {
			return $fn();
		} finally {
			self::reattach();
			self::$sync_objects = [];
			self::$detached     = [];
		}
	}

	/**
	 * Run $fn so that terms are stored as given, and return its result. Polylang otherwise swaps a term of another
	 * language for its translation, or drops it, on every save; a post can still hold one from before.
	 */
	public static function with_exact_terms( callable $fn ): mixed {
		$check    = [ self::active() ? PLL()->posts ?? null : null, 'set_object_terms' ];
		$priority = $check[0] ? has_action( 'set_object_terms', $check ) : false;
		if ( false === $priority ) {
			return $fn();
		}
		remove_action( 'set_object_terms', $check, $priority );
		try {
			return $fn();
		} finally {
			add_action( 'set_object_terms', $check, $priority, 4 );
		}
	}

	/** Inside without_sync(): take off again what Polylang's copy() methods put back. Elsewhere: nothing. */
	public static function redetach(): void {
		if ( self::$sync_objects ) {
			self::detach();
		}
	}

	/**
	 * Give an object that was deleted and re-created its language and its place among its translations.
	 *
	 * It joins the current group of the first stored member that still exists in its stored language and whose
	 * group has no other object in this language; if there is none, it only gets the language. A missing language,
	 * or one the site no longer has, changes nothing (Polylang would take the object's language away).
	 * Not for an object that is in another group by now: Polylang would break that group up.
	 *
	 * @param array $i18n { lang: ?string, translations: array<string,int> }
	 */
	public static function relink( string $kind, int $id, array $i18n ): void {
		$lang = $i18n['lang'] ?? null;
		if ( ! self::active() || ! in_array( $lang, pll_languages_list(), true ) ) {
			return;
		}
		'term' === $kind ? pll_set_term_language( $id, $lang ) : pll_set_post_language( $id, $lang );

		foreach ( $i18n['translations'] ?? [] as $member_lang => $member ) {
			$member = (int) $member;
			if ( $member === $id || ! self::exists( $kind, $member ) || self::language( $kind, $member ) !== $member_lang ) {
				continue;
			}
			$group = self::group( $kind, $member );
			if ( ( $group[ $lang ] ?? $id ) !== $id ) {
				continue;
			}
			$group[ $lang ] = $id;
			'term' === $kind ? pll_save_term_translations( $group ) : pll_save_post_translations( $group );
			return;
		}
	}

	private static function exists( string $kind, int $id ): bool {
		return $id > 0 && ( 'term' === $kind ? get_term( $id ) instanceof WP_Term : get_post( $id ) instanceof WP_Post );
	}

	/**
	 * Take the sync callbacks off every hook they are on now.
	 *
	 * remove_filter() and add_filter() are not enough: add_filter() puts a callback behind the others of its
	 * priority (on set_object_terms Polylang's term sync runs before its own language check), and when $fn
	 * runs inside one of these callbacks, emptying the last priorities ends that hook's run, so the callbacks
	 * still to come are skipped. Replacing the list inside a priority, through WP_Hook's array access, keeps the
	 * priority itself in place, empty or not.
	 *
	 * @return array[] [ hook, priority, callbacks before ] for each priority changed.
	 */
	private static function detach(): array {
		$changed = [];
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				$others = array_filter( $callbacks, fn( $callback ) => ! self::is_sync( $callback['function'] ) );
				if ( count( $others ) < count( $callbacks ) ) {
					$changed[]         = [ $name, $priority, $callbacks ];
					$hook[ $priority ] = $others;
				}
			}
		}
		return $changed;
	}

	/** Put the sync callbacks back in their old places, keeping what other code changed around them meanwhile. */
	private static function reattach(): void {
		self::detach(); // What Polylang added back itself.
		foreach ( self::$detached as [ $name, $priority, $before ] ) {
			$now = $GLOBALS['wp_filter'][ $name ][ $priority ] ?? null;
			if ( null === $now ) { // The hook or this priority was removed meanwhile.
				foreach ( $before as $callback ) {
					if ( self::is_sync( $callback['function'] ) ) {
						add_filter( $name, $callback['function'], $priority, $callback['accepted_args'] );
					}
				}
				continue;
			}
			$callbacks = [];
			foreach ( $before as $key => $callback ) {
				if ( self::is_sync( $callback['function'] ) ) {
					$callbacks[ $key ] = $callback;
				} elseif ( isset( $now[ $key ] ) ) {
					$callbacks[ $key ] = $now[ $key ];
				}
			}
			$GLOBALS['wp_filter'][ $name ][ $priority ] = $callbacks + $now;
		}
	}

	/**
	 * Whether a callback belongs to one of Polylang's sync objects. The one exception stays on its hook: it writes
	 * nothing, it swaps an image for its translation, and without it copy() would give a German page the English one.
	 */
	private static function is_sync( $function ): bool {
		return is_array( $function )
			&& in_array( $function[0], self::$sync_objects, true )
			&& ! ( $function[0] === self::$sync_objects['post_metas'] && 'translate_thumbnail_id' === $function[1] );
	}
}
