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

	/**
	 * Each object's language, and its group as stored: language => id, sorted, without members that no longer exist, and
	 * empty for an object on its own. An object can carry the group of others that does not name it (a duplicate).
	 *
	 * @param int[] $ids
	 * @return array{languages: array<int,?string>, groups: array<int,array<string,int>>}
	 */
	public static function links( string $kind, array $ids ): array {
		$slugs = self::active() ? array_flip( pll_languages_list() ) : [];
		$links = [ 'languages' => [], 'groups' => [] ];
		foreach ( $ids as $id ) {
			$exists = $slugs && self::exists( $kind, $id );
			$group  = $exists ? self::live_group( $kind, array_intersect_key( PLL()->model->$kind->get_raw_translations( $id ), $slugs ) ) : [];

			$links['languages'][ $id ] = $exists ? self::language( $kind, $id ) : null;
			$links['groups'][ $id ]    = array_values( $group ) === [ $id ] ? [] : $group;
		}
		return $links;
	}

	/** A group without members that no longer exist, sorted by language. */
	private static function live_group( string $kind, array $group ): array {
		$group = array_filter( array_map( 'intval', $group ), static fn( $id ) => self::exists( $kind, $id ) );
		ksort( $group );
		return $group;
	}

	/**
	 * Give objects these languages and groups, in the form links() returns them. Nothing else about them changes. Pass
	 * every member of every group the change touches. Objects that no longer exist are passed over. When a step fails,
	 * everything is put back, or the error names what could not be.
	 */
	public static function apply_links( string $kind, array $languages, array $groups ): bool|WP_Error {
		$languages = array_filter( $languages, static fn( $id ) => self::exists( $kind, $id ), ARRAY_FILTER_USE_KEY );
		$before    = self::links( $kind, array_keys( $languages ) );
		$want      = [];
		foreach ( $languages as $id => $lang ) {
			if ( null !== $lang && $lang !== $before['languages'][ $id ] && ! in_array( $lang, pll_languages_list(), true ) ) {
				return new WP_Error( 'language_gone', "The language \"{$lang}\" no longer exists on this site, so nothing was changed. The owner can add it again in wp-admin under Languages." );
			}
			$group       = self::live_group( $kind, $groups[ $id ] ?? [] );
			$want[ $id ] = array_values( $group ) === [ $id ] ? [] : $group;
		}

		return self::without_sync( static function () use ( $kind, $languages, $want, $before ): bool|WP_Error {
			$problem = self::try_links( $kind, $languages, $want );
			if ( null === $problem ) {
				return true;
			}
			self::try_links( $kind, $before['languages'], $before['groups'] );
			$now  = self::links( $kind, array_keys( $languages ) );
			$left = array_filter( array_keys( $languages ), static fn( $id ) => $now['languages'][ $id ] !== $before['languages'][ $id ] || $now['groups'][ $id ] !== $before['groups'][ $id ] );
			return new WP_Error( 'links_failed', 'The languages and links could not be saved: ' . rtrim( $problem, '. ' ) . '. ' . ( $left
				? "They could not all be put back. Left changed: {$kind} " . implode( ", {$kind} ", $left ) . '. Check them with wp_i18n_get_translations.'
				: 'Nothing was changed.' ) );
		} );
	}

	/** Write them and look again. Returns what went wrong, null when nothing did. */
	private static function try_links( string $kind, array $languages, array $groups ): ?string {
		try {
			self::write_links( $kind, $languages, $groups );
			$now = self::links( $kind, array_keys( $languages ) );
			return $now['languages'] === $languages && $now['groups'] === $groups ? null : 'Polylang did not store them as asked.';
		} catch ( \Throwable $e ) {
			return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
		}
	}

	/**
	 * Polylang's save_translations() takes unnamed members out one by one, but only those of the groups its named members
	 * are in, and pll_set_*_language() rewrites the group an object carries, also when it is not a member. So everyone who
	 * changes place leaves first, then languages are set, then groups are saved.
	 */
	private static function write_links( string $kind, array $languages, array $groups ): void {
		$model    = PLL()->model->$kind;
		$taxonomy = $model->get_tax_translations();
		$now      = self::links( $kind, array_keys( $languages ) );
		$changed  = array_filter( array_keys( $languages ), static fn( $id ) => $now['languages'][ $id ] !== $languages[ $id ] || $now['groups'][ $id ] !== $groups[ $id ] );
		$row_of   = static fn( int $id ): int => (int) ( $model->get_object_term( $id, $taxonomy )->term_id ?? 0 );
		$rows     = $during = $save = $shared = $heirs = $stay = $own = [];
		foreach ( $changed as $id ) {
			$rows[ $id ] = $row_of( $id );
			// Polylang links an object only in its own language. A group can name one that has none, or another.
			$during[ $id ] = array_search( $id, $groups[ $id ], true ) ?: $languages[ $id ];
			if ( in_array( $id, $groups[ $id ], true ) ) {
				$save[ wp_json_encode( $groups[ $id ] ) ] = $groups[ $id ];
			}
		}

		// A group keeps the row most of its members are in already, with whatever other plugins store there.
		foreach ( $save as $key => $group ) {
			foreach ( $group as $lang => $id ) {
				if ( $now['languages'][ $id ] === $lang && ( $now['groups'][ $id ][ $lang ] ?? 0 ) === $id ) {
					$shared[ $key ][ $rows[ $id ] ][] = $id;
				}
			}
		}
		foreach ( $shared as $candidates ) {
			uasort( $candidates, static fn( $a, $b ) => count( $b ) <=> count( $a ) );
			foreach ( $candidates as $row => $members ) {
				if ( ! in_array( $row, $heirs, true ) ) {
					$heirs[] = $row;
					$stay    = array_merge( $stay, $members );
					break;
				}
			}
		}

		foreach ( array_diff( $changed, $stay ) as $id ) {
			if ( ! $now['groups'][ $id ] || in_array( $id, $now['groups'][ $id ], true ) ) {
				$model->delete_translation( $id );
			} else {
				wp_set_object_terms( $id, [], $taxonomy ); // The group does not name it, so it stays as it is.
			}
		}
		foreach ( $during as $id => $lang ) {
			if ( null !== $lang && $lang !== $now['languages'][ $id ] ) {
				$model->set_language( $id, $lang );
			}
		}
		foreach ( $save as $group ) {
			// Polylang keeps the row of the first one.
			uasort( $group, static fn( $a, $b ) => in_array( $b, $stay, true ) <=> in_array( $a, $stay, true ) );
			$model->save_translations( reset( $group ), $group );
		}
		foreach ( $changed as $id ) {
			$carries = $groups[ $id ] && ! in_array( $id, $groups[ $id ], true ); // A group that does not name it.
			if ( $carries || ( ! $groups[ $id ] && null === $languages[ $id ] ) ) {
				$own[] = $row_of( $id );
				$row   = $carries ? $row_of( reset( $groups[ $id ] ) ) : 0;
				wp_set_object_terms( $id, $row ? [ $row ] : [], $taxonomy );
			} elseif ( 'term' === $kind && ! $row_of( $id ) ) {
				$model->save_translations( $id ); // Polylang gives every term a group, one of its own when nothing is linked.
			}
			if ( ( $during[ $id ] ?? $now['languages'][ $id ] ) !== $languages[ $id ] ) {
				$language = null === $languages[ $id ] ? [] : PLL()->model->languages->get( $languages[ $id ] )->get_tax_prop( $model->get_tax_language(), 'term_id' );
				wp_set_object_terms( $id, $language, $model->get_tax_language() );
			}
		}

		// Rows nobody is left in: they may still name an object that is gone.
		foreach ( array_unique( array_filter( array_merge( $rows, $own ) ) ) as $row ) {
			if ( ! array_filter( get_objects_in_term( $row, $taxonomy ), static fn( $id ) => self::exists( $kind, (int) $id ) ) ) {
				wp_delete_term( $row, $taxonomy );
			}
		}
		PLL()->model->clean_languages_cache(); // It holds each language's front page, which is a translation of the other.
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
