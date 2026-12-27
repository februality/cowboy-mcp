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

	/** The languages of the site for agents, { plugin, default, languages }; null when it has none. */
	public static function site(): ?array {
		$languages = self::active() ? pll_languages_list() : [];
		return $languages ? [ 'plugin' => 'Polylang', 'default' => (string) pll_default_language(), 'languages' => $languages ] : null;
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
	 * Run $fn with addresses made the way Polylang makes them for text in this language: "ueber-uns" for a German
	 * "Über uns", which WordPress in another language turns into "uber-uns". Polylang does it in its own editor screens
	 * and for core's REST routes. Without a language $fn just runs.
	 */
	public static function with_slugs_of( ?string $lang, callable $fn ): mixed {
		$language = $lang && self::active() && class_exists( 'PLL_Filters_Sanitization' ) ? PLL()->model->get_language( $lang ) : null;
		if ( ! $language ) {
			return $fn();
		}
		$filter = new PLL_Filters_Sanitization( $language->locale ); // It adds these two filters itself, for the languages that need them.
		try {
			return $fn();
		} finally {
			remove_filter( 'sanitize_title', [ $filter, 'sanitize_title' ], 10 );
			remove_filter( 'sanitize_user', [ $filter, 'sanitize_user' ], 10 );
		}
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
		$checks = [ [ [ self::active() ? PLL()->posts ?? null : null, 'set_object_terms' ], 4 ], [ [ __CLASS__, 'use_translated_terms' ], 6 ] ];
		$off    = [];
		foreach ( $checks as [ $check, $arguments ] ) {
			$priority = $check[0] ? has_action( 'set_object_terms', $check ) : false;
			if ( false !== $priority ) {
				remove_action( 'set_object_terms', $check, $priority );
				$off[] = [ $check, $priority, $arguments ];
			}
		}
		try {
			return $fn();
		} finally {
			foreach ( $off as [ $check, $priority, $arguments ] ) {
				add_action( 'set_object_terms', $check, $priority, $arguments );
			}
		}
	}

	/** Run $fn, inside with_exact_terms(), so that a term it adds to a post in another language is swapped for its translation, where there is one. */
	public static function with_translated_terms( callable $fn ): mixed {
		if ( ! self::active() ) {
			return $fn();
		}
		add_action( 'set_object_terms', [ __CLASS__, 'use_translated_terms' ], 10, 6 );
		try {
			return $fn();
		} finally {
			remove_action( 'set_object_terms', [ __CLASS__, 'use_translated_terms' ], 10 );
		}
	}

	/** What Polylang does to a post's terms on a save, but only to the new ones, and without making a term. */
	public static function use_translated_terms( $post_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		$added = array_diff( array_map( 'intval', (array) $tt_ids ), array_map( 'intval', (array) $old_tt_ids ) );
		$lang  = $added && self::translates( 'term', (string) $taxonomy ) ? self::language( 'post', (int) $post_id ) : null;
		$swap  = [];
		foreach ( null === $lang ? [] : $added as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id );
			$to   = $term && self::language( 'term', $term->term_id ) !== $lang ? self::members( 'term', $term->term_id )[ $lang ] ?? 0 : 0;
			if ( $to ) {
				$swap[ $term->term_id ] = (int) $to;
			}
		}
		if ( $swap ) {
			wp_set_object_terms( (int) $post_id, array_values( $swap ), $taxonomy, true );
			wp_remove_object_terms( (int) $post_id, array_keys( $swap ), $taxonomy );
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
			self::own_group( $kind, $member );
			$group = self::members( $kind, $member );
			if ( ( $group[ $lang ] ?? $id ) !== $id ) {
				continue;
			}
			$group[ $lang ] = $id;
			'term' === $kind ? pll_save_term_translations( $group ) : pll_save_post_translations( $group );
			break;
		}
		PLL()->model->clean_languages_cache(); // It holds each language's front page, which may be this one again.
	}

	/**
	 * What relink() could not give a re-created object back: its language, or a link to a translation that still exists.
	 * Translations its group has got since are no difference.
	 *
	 * @param array $i18n As for relink(), with a language.
	 * @return array{0: string[], 1: string} "language" and "translations", as far as they apply, and what is wrong, as a sentence.
	 */
	public static function not_put_back( string $kind, int $id, array $i18n ): array {
		$lang    = $i18n['lang'];
		$now     = self::language( $kind, $id );
		$others  = array_diff( array_map( 'intval', $i18n['translations'] ?? [] ), [ $id ], self::members( $kind, $id ) );
		$missing = array_filter( $others, static fn( $member ) => self::exists( $kind, $member ) );
		$says    = [];
		if ( self::active() && $now !== $lang ) {
			$says['language'] = ( null === $now ? 'has no language now' : "is in \"{$now}\" now" ) . ", not \"{$lang}\" as before";
		}
		if ( self::active() && $missing ) {
			$says['translations'] = "is not linked to {$kind} " . implode( ", {$kind} ", $missing ) . ' as before';
			$newer                = $now === $lang ? array_filter( array_map( static fn( $member ) => self::members( $kind, $member )[ $lang ] ?? 0, $missing ) ) : [];
			if ( $newer ) {
				$newer                 = reset( $newer );
				$object                = cowboy_mcp_i18n_member( $kind, $newer );
				$says['translations'] .= ': "' . ( $object['title'] ?? $object['name'] ?? '' ) . "\" ({$kind} {$newer}) is the \"{$lang}\" translation there now";
			}
		}
		return [ array_keys( $says ), "The restored {$kind} {$id} " . implode( ', and ', $says ) . '.' ];
	}

	/**
	 * Each object's language, and its group as stored: language => id, sorted, and empty for an object on its own. Left
	 * out are members that no longer exist and those that are not attached to this group: Polylang before 3.8 leaves such
	 * entries behind. An object can carry the group of others that does not name it (a duplicate). With fewer than two
	 * members left it is no group, for a duplicate either.
	 *
	 * @param int[] $ids
	 * @return array{languages: array<int,?string>, groups: array<int,array<string,int>>}
	 */
	public static function links( string $kind, array $ids ): array {
		$links = [ 'languages' => [], 'groups' => [] ];
		foreach ( $ids as $id ) {
			$exists = self::active() && self::exists( $kind, $id );
			$group  = $exists ? array_filter( self::named( $kind, $id ), static fn( $member ) => self::exists( $kind, $member ) && self::row( $kind, $member ) === self::row( $kind, $id ) ) : [];
			ksort( $group );
			$links['languages'][ $id ] = $exists ? self::language( $kind, $id ) : null;
			$links['groups'][ $id ]    = count( $group ) > 1 ? $group : [];
		}
		return $links;
	}

	/** group(), without the entries links() leaves out: what is really linked. */
	public static function members( string $kind, int $id ): array {
		[ 'languages' => $languages, 'groups' => $groups ] = self::links( $kind, [ $id ] );
		$group = $groups[ $id ] + ( null === $languages[ $id ] ? [] : [ $languages[ $id ] => $id ] );
		ksort( $group );
		return $group;
	}

	/**
	 * Existing objects that a group names although they are not attached to it, per object the group belongs to.
	 *
	 * @param int[] $ids
	 * @return array<int,int[]>
	 */
	public static function strays( string $kind, array $ids ): array {
		$strays = [];
		foreach ( $ids as $id ) {
			if ( self::has_own_group( $kind, $id ) ) {
				$strays[ $id ] = array_values( array_filter( self::named( $kind, $id ), static fn( $member ) => self::exists( $kind, $member ) && self::row( $kind, $member ) !== self::row( $kind, $id ) ) );
			}
		}
		return array_filter( $strays );
	}

	/**
	 * Take out of an object's group what links() leaves out. Polylang would act on such an entry at the next save of the
	 * group, and pull the object it names out of the group it really is in.
	 */
	public static function drop_strays( string $kind, int $id ): void {
		if ( ! self::has_own_group( $kind, $id ) ) {
			return;
		}
		$taxonomy = PLL()->model->$kind->get_tax_translations();
		$row      = self::row( $kind, $id );
		$stored   = maybe_unserialize( get_term( $row, $taxonomy )->description );
		$real     = array_filter( self::named( $kind, $id ), static fn( $member ) => self::exists( $kind, $member ) && self::row( $kind, $member ) === $row );
		$kept     = array_diff_key( (array) $stored, array_diff_key( self::named( $kind, $id ), $real ) );
		if ( ! $kept ) {
			wp_delete_term( $row, $taxonomy );
		} elseif ( $kept !== $stored ) {
			wp_update_term( $row, $taxonomy, [ 'description' => wp_slash( maybe_serialize( $kept ) ) ] );
		}
	}

	/** Make sure that the group Polylang saves next for this object is its own, and names only who is in it. */
	public static function own_group( string $kind, int $id ): void {
		if ( self::has_own_group( $kind, $id ) ) {
			self::drop_strays( $kind, $id );
		} else {
			self::leave( $kind, $id );
		}
	}

	/**
	 * Detach duplicates from the groups of objects that are on their own. Otherwise the next link of such an object would
	 * take them along. Not for an undo, where the group they were attached to can come back. Whoever is named in the group
	 * is no duplicate, also when Polylang's list leaves out the language, and nor is one that Polylang shows in another
	 * group.
	 *
	 * @param int[] $ids
	 * @return int[] The ones it detached.
	 */
	public static function free_duplicates( string $kind, array $ids ): array {
		$detached = [];
		foreach ( $ids as $id ) {
			if ( self::has_own_group( $kind, $id ) && ! self::links( $kind, [ $id ] )['groups'][ $id ] ) {
				foreach ( self::duplicates( $kind, $id ) as $other ) {
					self::leave( $kind, $other );
					$detached[] = $other;
				}
			}
		}
		return $detached;
	}

	/** Who is attached to the group of an object without being named in it. @return int[] */
	public static function duplicates( string $kind, int $id ): array {
		$row = self::row( $kind, $id );
		$all = $row ? array_map( 'intval', (array) get_objects_in_term( $row, PLL()->model->$kind->get_tax_translations() ) ) : [];
		return array_values( array_filter( $all, static fn( $other ) => self::row( $kind, $other ) === $row && self::attached_to( $kind, $other ) ) );
	}

	/** An object of the group this one is attached to without being named in it, in any language (a duplicate). 0 for all others. */
	public static function attached_to( string $kind, int $id ): int {
		if ( in_array( $id, array_map( 'intval', array_filter( PLL()->model->$kind->get_raw_translations( $id ), 'is_numeric' ) ), true ) ) {
			return 0;
		}
		foreach ( self::named( $kind, $id ) as $member ) {
			if ( self::exists( $kind, $member ) && self::row( $kind, $member ) === self::row( $kind, $id ) ) {
				return $member;
			}
		}
		return 0;
	}

	/** Detach an object from the group Polylang shows for it, which does not name it. That group stays as it is, and so does another one the object is in. */
	public static function leave( string $kind, int $id ): void {
		$model = PLL()->model->$kind;
		wp_remove_object_terms( $id, self::row( $kind, $id ), $model->get_tax_translations() );
		if ( 'term' === $kind && self::exists( $kind, $id ) && ! self::row( $kind, $id ) ) {
			$model->save_translations( $id ); // Polylang gives every term a group, one of its own when nothing is linked.
		}
	}

	/**
	 * Refuses to go near a language that exists but that Polylang's list leaves out (switched off, not deleted). links()
	 * does not see who is in one, so neither a change nor its undo could tell what became of them.
	 *
	 * @param int[]    $ids    Objects that may not be in such a language.
	 * @param int[]    $groups Objects whose group may not name an existing object under one.
	 * @param string[] $wanted Object => the language it is about to get.
	 */
	public static function unavailable_error( string $kind, array $ids, array $groups = [], array $wanted = [] ): ?WP_Error {
		$model = PLL()->model->$kind;
		$off   = static fn( string $lang ) => '' !== $lang && ! in_array( $lang, pll_languages_list(), true ) && ( get_term_by( 'slug', $lang, 'language' )->slug ?? '' ) === $lang; // It finds "en" for "EN" too.
		$error = static fn( string $what, string $lang ) => new WP_Error( 'language_unavailable', "{$what}, but \"{$lang}\" exists but is not active in Polylang. Nothing was changed. The language has to be active in Polylang for this: ask the owner to activate it, then try again." );
		foreach ( $ids as $id ) {
			$lang = (string) ( $model->get_object_term( $id, $model->get_tax_language() )->slug ?? '' );
			$lang = 'term' === $kind ? (string) preg_replace( '/^pll_/', '', $lang ) : $lang;
			if ( $off( $lang ) ) {
				return $error( ucfirst( $kind ) . " {$id} is in \"{$lang}\"", $lang );
			}
		}
		foreach ( $groups as $id ) {
			// Every group it is attached to: a second one shows as soon as it leaves the first.
			foreach ( wp_get_object_terms( $id, $model->get_tax_translations() ) as $group ) {
				foreach ( (array) maybe_unserialize( $group->description ) as $lang => $member ) {
					if ( is_numeric( $member ) && self::exists( $kind, (int) $member ) && $off( (string) $lang ) ) {
						return $error( "The translation group of {$kind} {$id} names {$kind} {$member} as its \"{$lang}\" translation", $lang );
					}
				}
			}
		}
		foreach ( $wanted as $id => $lang ) {
			if ( self::exists( $kind, $id ) && $off( (string) $lang ) ) {
				return $error( "This would put {$kind} {$id} back into \"{$lang}\"", $lang );
			}
		}
		return null;
	}

	/** Whether an object has a group that is its own, and not that of others which does not name it. */
	private static function has_own_group( string $kind, int $id ): bool {
		return in_array( $id, self::named( $kind, $id ), true );
	}

	/** Everyone the group of an object names, language => id. */
	private static function named( string $kind, int $id ): array {
		return array_map( 'intval', array_intersect_key( PLL()->model->$kind->get_raw_translations( $id ), array_flip( pll_languages_list() ) ) );
	}

	/** The term that holds an object's group, 0 when it has none. */
	private static function row( string $kind, int $id ): int {
		$model = PLL()->model->$kind;
		return (int) ( $model->get_object_term( $id, $model->get_tax_translations() )->term_id ?? 0 );
	}

	/**
	 * Give objects these languages and groups, in the form links() returns them. Nothing else about them changes. Pass
	 * every member of every group the change touches. Objects that no longer exist are passed over. When a step fails,
	 * everything is put back, or the error names what could not be.
	 * A duplicate that is not among them stays attached to its group, and loses it only when all others leave that group.
	 *
	 * @param int[] $detached Duplicates the caller detached before. They stay that way, and the error says so.
	 */
	public static function apply_links( string $kind, array $languages, array $groups, array $detached = [] ): bool|WP_Error {
		$languages = array_filter( $languages, static fn( $id ) => self::exists( $kind, $id ), ARRAY_FILTER_USE_KEY );
		$before    = self::links( $kind, array_keys( $languages ) );
		$want      = [];
		foreach ( $languages as $id => $lang ) {
			if ( null !== $lang && $lang !== $before['languages'][ $id ] && ! in_array( $lang, pll_languages_list(), true ) ) {
				return new WP_Error( 'language_gone', "The language \"{$lang}\" no longer exists on this site, so nothing was changed. The owner can add it again in wp-admin under Languages." );
			}
			$group       = array_filter( $groups[ $id ] ?? [], static fn( $member ) => self::exists( $kind, (int) $member ) );
			ksort( $group );
			$want[ $id ] = count( $group ) > 1 ? $group : [];
		}

		return self::without_sync( static function () use ( $kind, $languages, $want, $before, $detached ): bool|WP_Error {
			$problem = self::try_links( $kind, $languages, $want );
			if ( null === $problem ) {
				return true;
			}
			self::try_links( $kind, $before['languages'], $before['groups'] );
			$now  = self::links( $kind, array_keys( $languages ) );
			$left = array_filter( array_keys( $languages ), static fn( $id ) => $now['languages'][ $id ] !== $before['languages'][ $id ] || $now['groups'][ $id ] !== $before['groups'][ $id ] );
			return new WP_Error( 'links_failed', 'The languages and links could not be saved: ' . rtrim( $problem, '. ' ) . '. ' . ( $left
				? "They could not all be put back. Left changed: {$kind} " . implode( ", {$kind} ", $left ) . '. Check them with wp_i18n_get_translations.'
				: ( $detached ? 'They are as before.' : 'Nothing was changed.' ) )
				. ( $detached ? " Detached, and not attached again: {$kind} " . implode( ", {$kind} ", $detached ) . ' (until now attached to a group without being named in it, a duplicate probably).' : '' ) );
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
		$strays   = self::strays( $kind, array_keys( $languages ) );
		$now      = self::links( $kind, array_keys( $languages ) );
		$changed  = array_filter( array_keys( $languages ), static fn( $id ) => $now['languages'][ $id ] !== $languages[ $id ] || $now['groups'][ $id ] !== $groups[ $id ] );
		foreach ( array_unique( array_merge( array_keys( $strays ), $changed ) ) as $id ) {
			self::drop_strays( $kind, $id );
		}

		$rows = $during = $save = $own = [];
		foreach ( array_keys( $languages ) as $id ) {
			$rows[ $id ] = self::row( $kind, $id );
		}
		foreach ( $changed as $id ) {
			// Polylang links an object only in its own language. A group can name one that has none, or another.
			$during[ $id ] = array_search( $id, $groups[ $id ], true ) ?: $languages[ $id ];
			if ( in_array( $id, $groups[ $id ], true ) ) {
				$save[ wp_json_encode( $groups[ $id ] ) ] = $groups[ $id ];
			}
		}
		$stay = self::staying( $kind, $now, $languages, $groups, $save, $rows );

		foreach ( array_diff( $changed, $stay ) as $id ) {
			if ( self::has_own_group( $kind, $id ) ) {
				$model->delete_translation( $id );
				if ( 'term' === $kind ) {
					wp_delete_term( self::row( $kind, $id ), $taxonomy ); // The new group it just gave the term. Polylang 3.7 would leave it behind when the language changes.
				}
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
				$own[] = self::row( $kind, $id );
				$row   = $carries ? self::row( $kind, reset( $groups[ $id ] ) ) : 0;
				wp_set_object_terms( $id, $row ? [ $row ] : [], $taxonomy );
			} elseif ( 'term' === $kind && ! self::row( $kind, $id ) ) {
				$model->save_translations( $id ); // Polylang gives every term a group, one of its own when nothing is linked.
			}
			if ( ( $during[ $id ] ?? $now['languages'][ $id ] ) !== $languages[ $id ] ) {
				$language = null === $languages[ $id ] ? [] : PLL()->model->languages->get( $languages[ $id ] )->get_tax_prop( $model->get_tax_language(), 'term_id' );
				wp_set_object_terms( $id, $language, $model->get_tax_language() );
			}
		}

		// Rows nobody is left in: they may still name an object that is gone.
		foreach ( array_unique( array_filter( array_merge( array_intersect_key( $rows, array_flip( $changed ) ), $own ) ) ) as $row ) {
			if ( ! array_filter( get_objects_in_term( $row, $taxonomy ), static fn( $id ) => self::exists( $kind, (int) $id ) ) ) {
				wp_delete_term( $row, $taxonomy );
			}
		}
		PLL()->model->clean_languages_cache(); // It holds each language's front page, which is a translation of the other.
	}

	/**
	 * Who keeps the stored group they are in. It goes to the new group most of its members are in, or to the last one left
	 * on its own, as Polylang has it, unless someone who is not among these objects is still in it. Where a new group
	 * could take more than one, first goes the one in which other plugins stored something, then the one with more objects
	 * attached (duplicates).
	 *
	 * @param array                    $now  links() as it is.
	 * @param array[]                  $save The groups to be saved.
	 * @param array<int,int>           $rows Object => the term that holds its group.
	 * @return int[]
	 */
	private static function staying( string $kind, array $now, array $languages, array $groups, array $save, array $rows ): array {
		$taxonomy = PLL()->model->$kind->get_tax_translations();
		$bids     = [];
		foreach ( $rows as $id => $row ) {
			$lang  = $languages[ $id ];
			$was   = $now['groups'][ $id ];
			$named = ( $was[ $lang ] ?? 0 ) === $id;
			if ( ! self::has_own_group( $kind, $id ) || null === $lang || $now['languages'][ $id ] !== $lang || ( $was && ! $named ) ) {
				continue;
			}
			$group = $groups[ $id ];
			if ( ( $group[ $lang ] ?? 0 ) === $id && in_array( $group, $save, true ) ) {
				$bids[ wp_json_encode( $group ) . "|{$row}" ][] = $id;
			} elseif ( ! $group && $named && ! array_diff( $was, array_keys( $languages ) ) ) {
				$bids[ "alone|{$row}" ] = [ $id ];
			}
		}
		$rank = [];
		foreach ( $bids as $key => $members ) {
			[ $group, $row ] = explode( '|', $key );
			$stored          = maybe_unserialize( get_term( (int) $row, $taxonomy )->description );
			$rank[ $key ]    = [ count( $members ), (int) (bool) array_diff_key( (array) $stored, array_flip( pll_languages_list() ) ), count( (array) get_objects_in_term( (int) $row, $taxonomy ) ), (int) ( 'alone' !== $group ) ];
		}
		uksort( $bids, static fn( $a, $b ) => $rank[ $b ] <=> $rank[ $a ] );
		$stay = $taken = [];
		foreach ( $bids as $key => $members ) {
			[ $group, $row ] = explode( '|', $key );
			if ( ! isset( $taken[ "row {$row}" ] ) && ( 'alone' === $group || ! isset( $taken[ $group ] ) ) ) {
				$taken[ "row {$row}" ] = $taken[ $group ] = true;
				$stay                  = array_merge( $stay, $members );
			}
		}
		return $stay;
	}

	/* ── Site texts ────────────────────────────────────────── */

	/** Where Polylang keeps the translations of the site's texts: a list of [ text, translation ] on the language. */
	private const STRINGS_META = '_pll_strings_translations';

	/** The term of a language, 0 when there is none, also for one that is switched off. */
	private static function language_term( string $lang ): int {
		$term = self::active() ? get_term_by( 'slug', $lang, 'language' ) : null;
		return $term instanceof WP_Term && $term->slug === $lang ? $term->term_id : 0; // It finds "en" for "EN" too.
	}

	/**
	 * The translated site texts of a language exactly as stored, and as they are now: neither from WordPress's cache nor
	 * from Polylang's own copy, which may be older than what another request saved. `stored` is null when there are none
	 * yet; the whole answer is null when there is no such language.
	 *
	 * @return array{stored: mixed}|null
	 */
	public static function stored_strings( string $lang ): ?array {
		$id = self::language_term( $lang );
		if ( ! $id ) {
			return null;
		}
		wp_cache_delete( $id, 'term_meta' );
		return [ 'stored' => metadata_exists( 'term', $id, self::STRINGS_META ) ? get_term_meta( $id, self::STRINGS_META, true ) : null ];
	}

	/** Stored texts as Polylang's own object, read as its import_from_db() does. */
	public static function strings_mo( mixed $stored ): PLL_MO {
		$mo = new PLL_MO();
		foreach ( is_array( $stored ) ? $stored : [] as $pair ) {
			if ( is_array( $pair ) && is_scalar( $pair[0] ?? null ) && is_scalar( $pair[1] ?? null ) && '' !== (string) $pair[0] && '' !== (string) $pair[1] ) {
				$mo->add_entry( $mo->make_entry( (string) $pair[0], (string) $pair[1] ) );
			}
		}
		return $mo;
	}

	/** A site text cut for a message or a label. It keeps its tags: a text can be nothing but an image. */
	public static function short_text( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '...' : $text;
	}

	/** What went wrong around the last save_strings(), although it stored the texts. */
	public static ?string $strings_warning = null;

	/** Store the translated site texts of a language as Polylang does. Returns stored_strings() after it. */
	public static function save_strings( string $lang, PLL_MO $mo ): ?array {
		self::$strings_warning = null;
		$mo->export_to_db( PLL()->model->languages->get( $lang ) ); // It also drops Polylang's own copy.
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang's action: cache plugins clear their pages on it.
			do_action( 'pll_save_strings_translations' );
		} catch ( Throwable $e ) { // The texts are live by now: the change has to be journaled all the same.
			$message               = Cowboy_MCP_Security::redact_option_value( $e->getMessage() );
			self::$strings_warning = "The translations are stored, but another plugin failed when it was told about them ({$message}). Its cached pages may still show the old texts.";
		}
		return self::stored_strings( $lang );
	}

	/** The objects through which Polylang translates an option; none when it leaves that option alone. */
	public static function option_translators( string $option ): array {
		$found = [];
		foreach ( self::active() ? $GLOBALS['wp_filter'][ "option_{$option}" ]->callbacks ?? [] : [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof PLL_Translate_Option ) {
					$found[] = $callback['function'][0];
				}
			}
		}
		return $found;
	}

	/**
	 * Run $fn, which writes an option. When Polylang translates it, Polylang moves the translations of a changed text to
	 * the new text, and for that rewrites the site texts of every language from what it read before. So then no other
	 * request of ours may save texts meanwhile, and what it reads has to be what is stored now.
	 */
	public static function with_option( string $option, callable $fn ): mixed {
		if ( ! self::option_translators( $option ) ) {
			return $fn();
		}
		Cowboy_MCP_Tools::boot_domains();
		return cowboy_mcp_i18n_strings_locked( static function () use ( $option, $fn ): mixed {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			// Polylang drops its own copy only when it saves, so let it save without writing anything.
			$write_nothing = static fn() => false;
			add_filter( 'update_term_metadata', $write_nothing, PHP_INT_MAX );
			try {
				foreach ( PLL()->model->get_languages_list() as $language ) {
					wp_cache_delete( $language->term_id, 'term_meta' );
					( new PLL_MO() )->export_to_db( $language );
				}
			} finally {
				remove_filter( 'update_term_metadata', $write_nothing, PHP_INT_MAX );
			}
			return $fn();
		} );
	}

	/** Why the site texts of a language cannot be put back, null when they can. */
	public static function strings_error( string $lang ): ?WP_Error {
		if ( ! self::active() || ! class_exists( 'PLL_MO' ) ) {
			return new WP_Error( 'undo_unsupported', 'Polylang is not active; activate it, then undo again.' );
		}
		if ( in_array( $lang, pll_languages_list(), true ) ) {
			return null;
		}
		return self::language_term( $lang )
			? new WP_Error( 'language_unavailable', "\"{$lang}\" exists but is not active in Polylang. Nothing was changed. The language has to be active in Polylang for this: ask the owner to activate it, then try again." )
			: new WP_Error( 'language_gone', "The language \"{$lang}\" no longer exists on this site, so nothing was changed. Its translated texts went with it." );
	}

	/**
	 * Put the translated site texts of a language back byte for byte.
	 *
	 * @param array $state As stored_strings() returned it.
	 */
	public static function restore_strings( string $lang, array $state ): bool|WP_Error {
		$error = self::strings_error( $lang );
		if ( $error ) {
			return $error;
		}
		// Through Polylang first, because nothing else drops its own copy. It leaves out empty entries, so then as it was.
		$now = self::save_strings( $lang, self::strings_mo( $state['stored'] ) );
		if ( $now !== $state ) {
			$id = self::language_term( $lang );
			null === $state['stored'] ? delete_term_meta( $id, self::STRINGS_META ) : update_term_meta( $id, self::STRINGS_META, wp_slash( $state['stored'] ) );
			$now = self::stored_strings( $lang );
		}
		return $now === $state ? true : new WP_Error( 'undo_failed', "The translated site texts in \"{$lang}\" could not be stored as they were." );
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
