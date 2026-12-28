<?php
/**
 * Cowboy MCP – Rollback / Undo journal
 *
 * Captures full before-state snapshots of every introspectable mutation at the
 * dispatch chokepoint, and restores them wholesale on undo. Snapshots, not diffs:
 * restore correctness is independent of current state; after_hash is the advisory
 * conflict rail. See docs spec 2026-07-07-rollback-undo-design.md.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Rollback {

	const STATUS_ACTIVE       = 'active';
	const STATUS_UNDONE       = 'undone';
	const STATUS_NOT_UNDOABLE = 'not_undoable';

	/** Sentinel after_hash meaning "object absent after the change" (deletes). */
	const ABSENT_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

	/** Max gz-compressed before-state blob size (16 MB). Larger → not_undoable row. */
	const MAX_BLOB = 16777216;

	/** @var string|null Batch UUID set by wp_batch_execute around its loop. */
	public static ?string $batch_id = null;

	/** @var int|null Checkpoint id set by Cowboy_MCP_Checkpoint::maybe_auto_checkpoint. */
	public static ?int $last_checkpoint_id = null;

	/** TEC custom tables captured with an event: table => column holding the event post id. */
	public const TEC_TABLES = [ 'tec_events' => 'post_id', 'tec_occurrences' => 'post_id', 'tec_series_relationships' => 'event_post_id' ];

	/**
	 * Columns TEC rewrites on every re-sync. Probed on TEC 6.17.5.1 / Pro 7.8.3:
	 * a no-op Updates\Events::update() re-stamps tec_occurrences.updated_at
	 * (tec_events.updated_at is ON UPDATE CURRENT_TIMESTAMP too) and, for a
	 * recurring event, bumps tec_occurrences.sequence on every row (2 → 3).
	 * They are captured under the snapshot's hash-ignored `_volatile` key and
	 * written back verbatim, never compared.
	 */
	private const TEC_VOLATILE = [ 'updated_at', 'sequence' ];

	/**
	 * Event post meta TEC/Pro rewrite on their own after a save (probed on TEC
	 * 6.17.5.1 / Pro 7.8.3): Pro's shutdown re-sync stores the "N occurrences
	 * created/updated" admin-notice payload in _EventOccurrencesCount, and TEC's
	 * modified-fields tracker stamps _tribe_modified_fields on every meta write.
	 * Neither is event data: both are captured under the snapshot's `_volatile`
	 * key, which state_hash() ignores (no false undo_conflict), and are put back
	 * verbatim on restore.
	 */
	private const TEC_VOLATILE_META = [ '_tribe_modified_fields', '_EventOccurrencesCount' ];

	/**
	 * Core's ping queue: every save of a published post re-adds these
	 * (_publish_post_hook) and the do_pings cron deletes them on a later request.
	 * Not post data, so snapshots leave them out (a cron run is never a conflict)
	 * and restore_post() leaves the live rows alone.
	 */
	private const PING_META = [ '_encloseme', '_pingme' ];

	/**
	 * The draft-copy links a drafts-only connection writes onto a live ORIGINAL when it
	 * makes a copy: Cowboy MCP's own, and Yoast Duplicate Post's "has a copy" marker.
	 * Not the original's data: snapshots leave them out (a new copy is never a conflict
	 * for an earlier edit's undo) and restore_post() leaves the live rows alone (an undo
	 * never unlinks or orphans a copy). The keys on a copy itself are its own state.
	 */
	private const LINK_META = [ '_cowboy_mcp_draft_copy', '_dp_has_rewrite_republish_copy' ];

	/** Meta that WordPress itself writes on a menu item. Any other key belongs to a plugin (or to the owner). */
	private const MENU_ITEM_META = [
		'_menu_item_type', '_menu_item_menu_item_parent', '_menu_item_object_id', '_menu_item_object', '_menu_item_target',
		'_menu_item_classes', '_menu_item_xfn', '_menu_item_url', '_menu_item_orphaned',
		'_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
	];

	/**
	 * Post meta Elementor (read in 4.4.4) generates when a page is viewed. Not post data: snapshots leave it out, and a
	 * restore deletes it so that Elementor makes it anew. GENERATED_META is its cache, emptied when content is saved;
	 * GENERATED_STATE is what it notes about the content: data migrations done (one key per kind of data) and global
	 * classes used (also noted for the editor's preview), plus the page as Markdown.
	 */
	private const GENERATED_META  = [ '_elementor_css', '_elementor_element_cache', '_elementor_page_assets' ];
	private const GENERATED_STATE = '/^_elementor_(migrations_state_.+|used_global_class(_preview)?|global_class_usage_indexed(_preview)?|markdown_cache)$/';

	/**
	 * WooCommerce fields that are null while empty; its set_props() skips null, so a restore empties them one by one.
	 * Not stock_quantity: its setter takes '' for empty. Not cogs_value: its setter logs a notice while that feature
	 * is off.
	 */
	private const WC_CAN_BE_EMPTY = [
		'date_expires', 'limit_usage_to_x_items', 'date_on_sale_from', 'date_on_sale_to', 'date_paid', 'date_completed',
		'customs_commodity_code', 'customs_country_of_origin', 'customs_description',
	];

	/** What WooCommerce notes on an order about its own work: stock taken, sales and coupon uses counted, downloads allowed, mail to the shop sent. */
	private const WC_ORDER_BOOKKEEPING = [ 'order_stock_reduced', 'recorded_sales', 'recorded_coupon_usage_counts', 'download_permissions_granted', 'new_order_email_sent' ];

	/** What WordPress and WooCommerce note on an object they move to the trash: when, its status and slug, and the status of its comments. */
	private const TRASH_META = [ '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wp_desired_post_slug' ];

	/** Real columns of {$wpdb->comments}; get_comment( …, ARRAY_A ) adds children, populated_children, post_fields. */
	private const COMMENT_COLUMNS = [
		'comment_ID', 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_author_url',
		'comment_author_IP', 'comment_date', 'comment_date_gmt', 'comment_content', 'comment_karma',
		'comment_approved', 'comment_agent', 'comment_type', 'comment_parent', 'user_id',
	];

	/** Tools that journal from inside their handler (begin() bypass), besides the installer tools. */
	private const HANDLER_JOURNALED = [ 'wp_delete_media', 'wp_redirects_create' ];

	/** @var array|null Current capture handle (between begin() and commit()/discard()). */
	private static ?array $pending = null;

	/** The id of the menu or WooCommerce object the last restore() wrote: one it made anew has another than before. */
	private static int $written_id = 0;

	/**
	 * Capture registry: tool name → strategy config.
	 * type: snapshot/restore family. action: create|update|delete|toggle.
	 * id_arg: argument holding the object id. result_id: result key holding a
	 * created object's id (create actions). Extended by Tasks 4-9.
	 */
	private const STRATEGIES = [
		'wp_update_option'      => [ 'type' => 'option', 'action' => 'update', 'id_arg' => 'option_name' ],
		'wp_woo_update_setting' => [ 'type' => 'option', 'action' => 'update', 'id_arg' => 'key' ],

		'wp_create_post'        => [ 'type' => 'post', 'action' => 'create', 'result_id' => 'ID' ],
		'wp_update_post'        => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_delete_post'        => [ 'type' => 'post', 'action' => 'delete', 'id_arg' => 'post_id' ],
		'wp_restore_revision'   => [ 'type' => 'post', 'action' => 'update', 'parent_of_arg' => 'revision_id' ],
		'wp_elementor_update_template'      => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'template_id' ],
		'wp_elementor_update_page'          => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_elementor_update_global_styles' => [ 'type' => 'post', 'action' => 'update' ], // kit id resolved below
		'wp_beaver_update_layout'           => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_beaver_update_settings'         => [ 'type' => 'option', 'action' => 'update', 'static_id' => '_fl_builder_settings' ],
		'wp_oxygen_update_layout'           => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_oxygen_update_global_styles'    => [ 'type' => 'option', 'action' => 'update' ], // colors or fonts, resolved below
		'wp_siteorigin_update_layout'          => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_siteorigin_edit_layout'            => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_siteorigin_apply_prebuilt_layout'  => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id' ],
		'wp_siteorigin_update_settings'        => [ 'type' => 'option', 'action' => 'update', 'static_id' => 'siteorigin_panels_settings' ],
		'wp_siteorigin_set_widgets_active'     => [ 'type' => 'option', 'action' => 'update', 'static_id' => 'siteorigin_widgets_active' ],
		'wp_seo_update_meta'                => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'post_id', 'seo_dynamic' => true ],
		'wp_events_create_venue'     => [ 'type' => 'post', 'action' => 'create', 'result_id' => 'id' ],
		'wp_events_update_venue'     => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'venue_id' ],
		'wp_events_create_organizer' => [ 'type' => 'post', 'action' => 'create', 'result_id' => 'id' ],
		'wp_events_update_organizer' => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'organizer_id' ],
		'wp_events_create'           => [ 'type' => 'tec_event', 'action' => 'create', 'result_id' => 'id' ],
		'wp_events_update'           => [ 'type' => 'tec_event', 'action' => 'update', 'id_arg' => 'event_id' ],
		'wp_events_delete'           => [ 'type' => 'tec_event', 'action' => 'delete', 'id_arg' => 'event_id' ],
		'wp_events_exclude_date'     => [ 'type' => 'tec_event', 'action' => 'update', 'id_arg' => 'event_id' ],
		'wp_edit_blocks'          => [ 'type' => 'post', 'action' => 'update', 'dynamic' => true ],
		'wp_save_template'        => [ 'type' => 'post', 'action' => 'update', 'dynamic' => true ],
		'wp_reset_template'       => [ 'type' => 'post', 'action' => 'delete', 'dynamic' => true ],
		'wp_update_global_styles' => [ 'type' => 'post', 'action' => 'update', 'dynamic' => true ],
		'wp_create_pattern'     => [ 'type' => 'post', 'action' => 'create', 'result_id' => 'id' ],
		'wp_update_pattern'     => [ 'type' => 'post', 'action' => 'update', 'id_arg' => 'id' ],
		'wp_delete_pattern'     => [ 'type' => 'post', 'action' => 'delete', 'id_arg' => 'id' ],
		'wp_acf_update_field'   => [ 'type' => 'acf_value', 'action' => 'update' ],
		'wp_acf_delete_field'   => [ 'type' => 'acf_value', 'action' => 'delete' ],
		'wp_acf_add_row'        => [ 'type' => 'acf_value', 'action' => 'update' ],
		'wp_acf_update_row'     => [ 'type' => 'acf_value', 'action' => 'update' ],
		'wp_acf_delete_row'     => [ 'type' => 'acf_value', 'action' => 'update' ],

		'wp_write_file'  => [ 'type' => 'file', 'action' => 'update', 'id_arg' => 'path' ],
		'wp_delete_file' => [ 'type' => 'file', 'action' => 'delete', 'id_arg' => 'path' ],

		'wp_create_term'      => [ 'type' => 'term', 'action' => 'create', 'result_id' => 'term_id' ],
		'wp_update_term'      => [ 'type' => 'term', 'action' => 'update' ],
		'wp_delete_term'      => [ 'type' => 'term', 'action' => 'delete' ],
		'wp_create_comment'   => [ 'type' => 'comment', 'action' => 'create', 'result_id' => 'comment_id' ],
		'wp_update_comment'   => [ 'type' => 'comment', 'action' => 'update', 'id_arg' => 'comment_id' ],
		'wp_delete_comment'   => [ 'type' => 'comment', 'action' => 'delete', 'id_arg' => 'comment_id' ],
		'wp_woo_add_order_note' => [ 'type' => 'comment', 'action' => 'create', 'result_id' => 'note_id' ],

		'wp_create_menu'      => [ 'type' => 'menu', 'action' => 'create', 'result_id' => 'menu_id' ],
		'wp_update_menu'      => [ 'type' => 'menu', 'action' => 'update', 'id_arg' => 'menu_id' ],
		'wp_delete_menu'      => [ 'type' => 'menu', 'action' => 'delete', 'id_arg' => 'menu_id' ],
		'wp_set_menu_items'   => [ 'type' => 'menu', 'action' => 'update', 'id_arg' => 'menu_id' ],

		'wp_activate_plugin'   => [ 'type' => 'plugin', 'action' => 'toggle', 'id_arg' => 'plugin_file' ],
		'wp_deactivate_plugin' => [ 'type' => 'plugin', 'action' => 'toggle', 'id_arg' => 'plugin_file' ],
		'wp_switch_theme'      => [ 'type' => 'theme', 'action' => 'toggle', 'static_id' => 'active' ],
		'wp_upload_media'      => [ 'type' => 'media', 'action' => 'create', 'result_id' => 'attachment_id' ],
		'wp_update_media'      => [ 'type' => 'media', 'action' => 'update', 'id_arg' => 'attachment_id' ],
		'wp_create_user'       => [ 'type' => 'user', 'action' => 'create', 'result_id' => 'user_id' ],
		'wp_update_user'       => [ 'type' => 'user', 'action' => 'update', 'id_arg' => 'user_id' ],
		'wp_delete_user'       => [ 'type' => 'user', 'action' => 'delete', 'id_arg' => 'user_id' ],

		'wp_woo_create_product'   => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'product', 'result_id' => 'product_id' ],
		'wp_woo_update_product'   => [ 'type' => 'wc_object', 'action' => 'update', 'kind' => 'product', 'id_arg' => 'product_id' ],
		'wp_woo_delete_product'   => [ 'type' => 'wc_object', 'action' => 'delete', 'kind' => 'product', 'id_arg' => 'product_id' ],
		'wp_woo_create_variation' => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'product', 'result_id' => 'variation_id' ],
		'wp_woo_update_variation' => [ 'type' => 'wc_object', 'action' => 'update', 'kind' => 'product', 'id_arg' => 'variation_id' ],
		'wp_woo_delete_variation' => [ 'type' => 'wc_object', 'action' => 'delete', 'kind' => 'product', 'id_arg' => 'variation_id' ],
		'wp_woo_create_order'     => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'order', 'result_id' => 'order_id' ],
		'wp_woo_update_order'     => [ 'type' => 'wc_object', 'action' => 'update', 'kind' => 'order', 'id_arg' => 'order_id' ],
		'wp_woo_delete_order'     => [ 'type' => 'wc_object', 'action' => 'delete', 'kind' => 'order', 'id_arg' => 'order_id' ],
		'wp_woo_create_refund'    => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'order', 'result_id' => 'refund_id' ],
		'wp_woo_create_customer'  => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'customer', 'result_id' => 'customer_id' ],
		'wp_woo_update_customer'  => [ 'type' => 'wc_object', 'action' => 'update', 'kind' => 'customer', 'id_arg' => 'customer_id' ],
		'wp_woo_create_coupon'    => [ 'type' => 'wc_object', 'action' => 'create', 'kind' => 'coupon', 'result_id' => 'coupon_id' ],
		'wp_woo_update_coupon'    => [ 'type' => 'wc_object', 'action' => 'update', 'kind' => 'coupon', 'id_arg' => 'coupon_id' ],
		'wp_woo_delete_coupon'    => [ 'type' => 'wc_object', 'action' => 'delete', 'kind' => 'coupon', 'id_arg' => 'coupon_id' ],
		// wp_woo_manage_stock is NOT registered here: its args are `{ updates: [{product_id,...}] }`
		// with no top-level product_id, so it cannot be captured as a single wc_object (see NOT_UNDOABLE).
		// wp_wordfence_block_ip/block_country/block_pattern are NOT registered here: verified none of
		// their handlers return a created block id (see NOT_UNDOABLE).
		'wp_wordfence_update_settings'   => [ 'type' => 'wf_config', 'action' => 'update' ],
		'wp_wordfence_set_firewall_mode' => [ 'type' => 'wf_config', 'action' => 'update' ],

		'wp_search_replace' => [ 'type' => 'db_rows', 'action' => 'update', 'static_id' => 'posts:post_content' ],

		// Redirection rules (wp_redirects_create journals from its handler: HANDLER_JOURNALED).
		'wp_redirects_update' => [ 'type' => 'redirect_row', 'action' => 'update', 'id_arg' => 'redirect_id' ],
		'wp_redirects_delete' => [ 'type' => 'redirect_row', 'action' => 'delete', 'id_arg' => 'redirect_id' ],

		'wp_i18n_create_translation' => [ 'action' => 'create', 'result_id' => 'id', 'i18n_kind' => true ], // type resolved below
		'wp_i18n_set_language'       => [ 'type' => 'i18n_links', 'action' => 'update' ], // the handler reports it: links_changed()
		'wp_i18n_link_translations'  => [ 'type' => 'i18n_links', 'action' => 'update' ],
		'wp_i18n_update_strings'     => [ 'type' => 'i18n_strings', 'action' => 'update' ], // the same: strings_changed()
	];

	/**
	 * Mutating tools with no strategy — journaled as not_undoable so the ledger
	 * stays complete. Extended by Task 13 (wp_cli reason references checkpoints).
	 */
	private const NOT_UNDOABLE = [
		'wp_cli'                   => 'Arbitrary WP-CLI commands cannot be inverted. Covered by DB checkpoints (see checkpoint_id in the tool response when auto-checkpointing is on).',
		'wp_batch_execute'         => 'Batch wrapper — the individual calls are journaled with a shared batch_id.',
		'wp_cache_flush'           => 'Cache contents are transient; nothing to restore.',
		'wp_cache_preload'         => 'Cache warming has no persistent before-state.',
		'wp_send_test_email'       => 'A sent email cannot be recalled.',
		'wp_test_email'            => 'A sent email cannot be recalled.',
		'wp_regenerate_thumbnails' => 'Thumbnail files are derived data; regenerate again to change them.',
		'wp_db_repair_table'       => 'REPAIR TABLE is a storage-level operation with no logical inverse.',
		'wp_get_transients'        => 'Transient deletion/cleanup removes ephemeral cache data only.',
		'wp_flush_rewrite_rules'   => 'Rewrite rules are derived data; flushing regenerates them.',
		'wp_wordfence_start_scan'  => 'A started scan cannot be un-started.',
		'wp_woo_create_tax_rate'   => 'Tax-rate rows are not journaled in v1.',
		'wp_woo_manage_stock'      => 'Bulk stock updates touch multiple products via a single updates[] array with no per-call product_id; not journaled as a single object in v1.',
		'wp_wordfence_block_ip'           => 'Wordfence does not return the created block id; remove blocks via wp_wordfence_unblock_ip.',
		'wp_wordfence_block_country'      => 'Wordfence does not return the created block id; remove blocks via wp_wordfence_unblock_ip.',
		'wp_wordfence_block_pattern'      => 'Wordfence does not return the created block id; remove blocks via wp_wordfence_unblock_ip.',
		'wp_wordfence_unblock_ip'         => 'Re-creating a removed block is not journaled in v1; re-block explicitly if needed.',
		'wp_wordfence_resolve_scan_issue' => 'Scan issue state is managed by Wordfence and not journaled.',
		'wp_wordfence_delete_scan_issues' => 'Scan issue state is managed by Wordfence and not journaled.',
		'wp_http_request'                 => 'An outbound request to another server cannot be recalled.',
		'wp_update_mcp_settings'          => 'A settings change is recorded in the audit log; an undo could raise a limit.',
	];

	/**
	 * Whether a wp_http_request call only fetches a page (GET, the default, or
	 * HEAD). Mirrors the handler's strtoupper( $a['method'] ?? 'GET' ); a
	 * non-string method counts as a change.
	 */
	private static function is_page_fetch( array $args ): bool {
		$method = $args['method'] ?? 'GET';
		return is_string( $method ) && in_array( strtoupper( $method ), [ 'GET', 'HEAD' ], true );
	}

	/**
	 * Whether wp_undo_change can revert what a tool does. Strategy-backed tools,
	 * the installer tools, wp_delete_media and wp_redirects_create (all journal
	 * from inside their handlers) are undoable; NOT_UNDOABLE and read-only/unknown
	 * tools are not. The Abilities bridge advertises this per ability.
	 */
	public static function is_undoable_tool( string $tool ): bool {
		if ( isset( self::NOT_UNDOABLE[ $tool ] ) ) {
			return false;
		}
		if ( isset( self::STRATEGIES[ $tool ] ) || in_array( $tool, self::HANDLER_JOURNALED, true ) ) {
			return true;
		}
		return class_exists( 'Cowboy_MCP_Installer' ) && in_array( $tool, Cowboy_MCP_Installer::TOOLS, true );
	}

	/* ── Capture plumbing (called from Cowboy_MCP_Tools::call_tool) ── */

	public static function begin( string $tool, array $args, array $annotations ): ?array {
		try {
			if ( ! empty( $annotations['readOnlyHint'] ) ) {
				return null;
			}
			// A page fetch changes nothing on this site: no journal row, no change_id.
			if ( 'wp_http_request' === $tool && self::is_page_fetch( $args ) ) {
				return null;
			}
			if ( empty( Cowboy_MCP_Tools::get_settings()['undo_enabled'] ?? true ) ) {
				return null;
			}
			// Undo/checkpoint tools manage their own journaling (Task 3 / Task 14).
			if ( in_array( $tool, [ 'wp_undo_change', 'wp_create_checkpoint', 'wp_list_checkpoints', 'wp_restore_checkpoint', 'wp_delete_checkpoint', 'wp_list_changes', 'cowboy_mcp_get_audit_log' ], true ) ) {
				return null;
			}
			// Installer tools journal per-item from inside the handler (all: true
			// updates produce several rows per call — the one-row dispatch capture
			// cannot represent that). See Cowboy_MCP_Installer.
			if ( class_exists( 'Cowboy_MCP_Installer' ) && in_array( $tool, Cowboy_MCP_Installer::TOOLS, true ) ) {
				return null;
			}
			// wp_delete_media journals from inside the handler too: the before-state
			// records the trash directory the handler creates, which does not exist
			// at dispatch time. wp_redirects_create makes up to 100 redirects per call,
			// one journal row each (record_create()).
			if ( in_array( $tool, self::HANDLER_JOURNALED, true ) ) {
				return null;
			}

			if ( isset( self::NOT_UNDOABLE[ $tool ] ) ) {
				$handle = [
					'tool'   => $tool,
					'type'   => 'none',
					'action' => 'update',
					'object_id' => '',
					'object_label' => null,
					'before' => null,
					'rows'   => [],
					'reason' => self::NOT_UNDOABLE[ $tool ],
				];
				self::$pending = $handle;
				return $handle;
			}

			$strategy = self::STRATEGIES[ $tool ] ?? null;
			if ( $strategy === null ) {
				// Unknown mutating tool (filter-added / future) or an inbound ability
				// wrapper: visible gap, not silent.
				$reason = 'No capture strategy registered for this tool.';
				if ( class_exists( 'Cowboy_MCP_Tools' ) && Cowboy_MCP_Tools::tool_category( $tool ) === 'abilities' ) {
					$reason = 'Ability provided by another plugin (' . explode( '/', $tool, 2 )[0] . '); Cowboy has no before-state capture for it.';
				}
				$handle = [
					'tool' => $tool, 'type' => 'none', 'action' => 'update',
					'object_id' => '', 'object_label' => null, 'before' => null, 'rows' => [],
					'reason' => $reason,
				];
				self::$pending = $handle;
				return $handle;
			}

			// Permanent event delete: TEC/Pro cascade through custom tables and
			// series posts; the auto-checkpoint taken by the handler is the undo.
			// Trash disabled (EMPTY_TRASH_DAYS = 0): the handler refuses the non-force
			// path, so journal it the same way (the refused call is discarded anyway).
			if ( $tool === 'wp_events_delete' && ( ! empty( $args['force'] ) || ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) ) ) {
				$handle = [
					'tool' => $tool, 'type' => 'none', 'action' => 'delete',
					'object_id' => (string) ( $args['event_id'] ?? '' ), 'object_label' => null, 'before' => null, 'rows' => [],
					'reason' => 'Permanent event deletes are not journaled row-for-row.',
				];
				self::$pending = $handle;
				return $handle;
			}

			// AIOSEO keeps per-post SEO in its own table, not postmeta: switch to
			// a row snapshot when it is the provider wp_seo_update_meta will write.
			if ( ! empty( $strategy['seo_dynamic'] ) ) {
				if ( class_exists( 'Cowboy_MCP_Tools' ) ) {
					Cowboy_MCP_Tools::boot_domains();
				}
				if ( function_exists( 'cowboy_mcp_seo_get_provider' ) && ( cowboy_mcp_seo_get_provider()['provider'] ?? '' ) === 'aioseo' ) {
					$strategy['type'] = 'seo_row';
				}
			}

			// A translation is an ordinary post or term create; a term's taxonomy is that of its source.
			if ( ! empty( $strategy['i18n_kind'] ) ) {
				$strategy['type'] = 'term' === ( $args['object_type'] ?? '' ) ? 'term' : 'post';
				$source           = 'term' === $strategy['type'] ? get_term( (int) ( $args['source_id'] ?? 0 ) ) : null;
				$args['taxonomy'] = $source instanceof WP_Term ? $source->taxonomy : '';
			}

			// Gutenberg targets may not exist yet (template override /
			// global-styles materialization): resolve the backing post now;
			// absent → journal as CREATE so undo deletes the materialized
			// post, which reverts a theme-file template to the theme file.
			if ( ! empty( $strategy['dynamic'] ) ) {
				if ( class_exists( 'Cowboy_MCP_Tools' ) ) {
					Cowboy_MCP_Tools::boot_domains();
				}
				$resolved = function_exists( 'cowboy_mcp_gutenberg_rollback_target' )
					? cowboy_mcp_gutenberg_rollback_target( $tool, $args )
					: null;
				if ( $resolved !== null ) {
					$strategy['static_id'] = (string) $resolved;
				} elseif ( $strategy['action'] !== 'delete' ) {
					$strategy = [ 'type' => 'post', 'action' => 'create', 'result_id' => 'post_id' ];
				}
				// delete with no resolvable target: fall through — extract_id
				// returns null and begin() records "Could not identify the
				// target"; the handler errors out and the capture is discarded.
			}

			if ( $strategy['type'] === 'db_rows' ) {
				$handle = [
					'tool'         => $tool,
					'type'         => 'db_rows',
					'action'       => 'update',
					'object_id'    => $strategy['static_id'] ?? '',
					'object_label' => sprintf( 'Replace "%s" → "%s"', (string) ( $args['search'] ?? '' ), (string) ( $args['replace'] ?? '' ) ),
					'before'       => null,
					'rows'         => [],
					'reason'       => null,
					'ctx'          => [],
				];
				self::$pending = $handle;
				return $handle;
			}

			if ( in_array( $strategy['type'], [ 'i18n_links', 'i18n_strings' ], true ) ) {
				$handle = [
					'tool' => $tool, 'type' => $strategy['type'], 'action' => 'update',
					'object_id' => '', 'object_label' => null, 'before' => null, 'rows' => [], 'reason' => null,
				];
				self::$pending = $handle;
				return $handle;
			}

			$object_id = self::extract_id( $tool, $strategy, $args );
			$before    = null;
			$siblings  = [];
			if ( $strategy['action'] !== 'create' ) {
				if ( $object_id === null ) {
					$handle = [
						'tool' => $tool, 'type' => $strategy['type'], 'action' => $strategy['action'],
						'object_id' => '', 'object_label' => null, 'before' => null, 'rows' => [],
						'reason' => 'Could not identify the target object from the arguments.',
					];
					self::$pending = $handle;
					return $handle;
				}
				$before = self::snapshot( $strategy['type'], $object_id );
				if ( $strategy['type'] === 'user' && $before !== null && ! empty( $args['reassign_to'] ) ) {
					$before['reassigned_to'] = (int) $args['reassign_to'];
				}
				$siblings = self::sibling_states( $strategy['type'], $object_id, self::sibling_ids( $strategy['type'], $object_id ) );
				if ( 'delete' === $strategy['action'] ) {
					$before = self::with_dependents( $strategy['type'], $object_id, $before );
				}
			} elseif ( 'menu' === $strategy['type'] && ! empty( $args['locations'] ) ) {
				$held = self::menu_locations();
			}

			$handle = [
				'tool'         => $tool,
				'type'         => $strategy['type'],
				'action'       => $strategy['action'],
				'object_id'    => $object_id ?? '',
				'object_label' => self::object_label( $strategy['type'], $object_id, $before, $args ),
				'before'       => $before,
				'held'         => $held ?? [],
				'siblings'     => $siblings,
				'rows'         => [],
				'reason'       => null,
				'result_id'    => $strategy['result_id'] ?? null,
				'ctx'          => [
					'taxonomy' => (string) ( $args['taxonomy'] ?? '' ),
					'kind'     => (string) ( $strategy['kind'] ?? '' ),
				],
			];
			self::$pending = $handle;
			return $handle;
		} catch ( \Throwable $e ) {
			$handle = [
				'tool' => $tool, 'type' => 'none', 'action' => 'update',
				'object_id' => '', 'object_label' => null, 'before' => null, 'rows' => [],
				'reason' => 'Capture failed: ' . substr( $e->getMessage(), 0, 150 ),
			];
			self::$pending = $handle;
			return $handle;
		}
	}

	/** Handler-assisted capture (wp_search_replace): push row-level old/new values. */
	public static function add_rows( array $rows ): void {
		if ( self::$pending !== null ) {
			self::$pending['rows'] = array_merge( self::$pending['rows'], $rows );
		}
	}

	/**
	 * Handler-assisted capture (wp_i18n_set_language, wp_i18n_link_translations): languages and groups before and after,
	 * read while the handler holds its lock. A call that changed nothing reports nothing and gets no journal row.
	 *
	 * @param int[] $ids    Everyone the change touches, the object it is named after first.
	 * @param array $before { languages, groups } as Cowboy_MCP_Polylang::links() returns them.
	 * @param array $after  The same.
	 */
	public static function links_changed( string $kind, array $ids, array $before, array $after ): void {
		if ( self::$pending !== null ) {
			$who           = [ 'kind' => $kind, 'ids' => $ids ];
			$more          = count( $ids ) - 3;
			self::$pending = array_merge( self::$pending, [
				'object_id'    => "{$kind}:{$ids[0]}",
				'object_label' => "Languages and links of {$kind} #" . implode( ', #', array_slice( $ids, 0, 3 ) ) . ( $more > 0 ? " and {$more} more" : '' ),
				'before'       => $who + $before,
				'after'        => $who + $after,
			] );
		}
	}

	/**
	 * Handler-assisted capture (wp_i18n_update_strings): all translated site texts of a language before and after, read
	 * while the handler holds its lock.
	 *
	 * @param string[] $texts  The site texts whose translation changed.
	 * @param array    $before As Cowboy_MCP_Polylang::stored_strings() returns it.
	 * @param array    $after  The same.
	 */
	public static function strings_changed( string $lang, array $texts, array $before, array $after ): void {
		if ( self::$pending !== null ) {
			$more  = count( $texts ) - 3;
			$names = array_map( static fn( $text ) => '"' . Cowboy_MCP_Polylang::short_text( Cowboy_MCP_Privacy::mask_text( $text ), 40 ) . '"', array_slice( $texts, 0, 3 ) );
			self::$pending = array_merge( self::$pending, [
				'object_id'    => $lang,
				'object_label' => "Site texts in {$lang}: " . implode( ', ', $names ) . ( $more > 0 ? " and {$more} more" : '' ),
				'before'       => $before,
				'after'        => $after,
			] );
		}
	}

	public static function discard( ?array $capture ): void {
		self::$pending = null;
		// A checkpoint id set by a handler that then failed must not be attributed
		// to a later not-undoable row (e.g. a wp_cli call in the same batch).
		self::$last_checkpoint_id = null;
	}

	public static function commit( ?array $capture, mixed $result ): ?int {
		if ( $capture === null ) {
			return null;
		}
		// add_rows() mutates the stored copy; prefer it over the caller's stale handle.
		$capture       = self::$pending ?? $capture;
		self::$pending = null;
		try {
			if ( $capture['reason'] !== null || $capture['type'] === 'none' ) {
				$reason = $capture['reason'] ?? 'No capture strategy.';
				// Consumes the id set by wp_cli's auto-checkpoint earlier in THIS call;
				// relies on the system.php invariant that commit() always runs for wp_cli.
				// wp_events_delete (force) sets it right before deleting, same invariant.
				if ( in_array( $capture['tool'], [ 'wp_cli', 'wp_events_delete' ], true ) && self::$last_checkpoint_id !== null ) {
					$reason .= $capture['tool'] === 'wp_events_delete'
						? ' Safety checkpoint #' . self::$last_checkpoint_id . ' was taken before the delete, but wp_restore_checkpoint restores the ENTIRE database to that moment (every later change on the site, e.g. new orders, is lost), and only the ' . max( 1, (int) ( Cowboy_MCP_Tools::get_settings()['checkpoint_max'] ?? 5 ) ) . ' most recent checkpoints are kept.'
						: ' Checkpoint #' . self::$last_checkpoint_id . ' was taken before this command.';
					self::$last_checkpoint_id = null;
				}
				return self::insert_row( [
					'tool'                => $capture['tool'],
					'action'              => $capture['action'],
					'object_type'         => $capture['type'],
					'object_id'           => $capture['object_id'],
					'object_label'        => $capture['object_label'],
					'before_state'        => null,
					'after_hash'          => null,
					'status'              => self::STATUS_NOT_UNDOABLE,
					'not_undoable_reason' => $reason,
				] );
			}

			// db_rows: rows pushed by the handler ARE the state (Task 9).
			if ( $capture['type'] === 'db_rows' ) {
				if ( empty( $capture['rows'] ) ) {
					return null; // nothing changed → nothing to journal
				}
				$news = array_column( $capture['rows'], 'new' );
				return self::insert_row( [
					'tool'         => $capture['tool'],
					'action'       => 'update',
					'object_type'  => 'db_rows',
					'object_id'    => $capture['object_id'],
					'object_label' => $capture['object_label'],
					'before_state' => [ 'rows' => $capture['rows'] ],
					'after_hash'   => self::state_hash( [ 'values' => $news ] ),
				] );
			}

			if ( in_array( $capture['type'], [ 'i18n_links', 'i18n_strings' ], true ) ) {
				return null === $capture['before'] ? null : self::insert_row( [
					'tool'         => $capture['tool'],
					'action'       => 'update',
					'object_type'  => $capture['type'],
					'object_id'    => $capture['object_id'],
					'object_label' => $capture['object_label'],
					'before_state' => $capture['before'],
					'after_hash'   => self::state_hash( $capture['after'] ),
				] );
			}

			// Resolve created object's id from the result.
			if ( $capture['action'] === 'create' ) {
				$rid = null;
				if ( is_array( $result ) && ! empty( $capture['result_id'] ) ) {
					$rid = $result[ $capture['result_id'] ] ?? null;
				}
				if ( $rid === null ) {
					return self::insert_row( [
						'tool' => $capture['tool'], 'action' => 'create',
						'object_type' => $capture['type'], 'object_id' => '',
						'object_label' => $capture['object_label'],
						'status' => self::STATUS_NOT_UNDOABLE,
						'not_undoable_reason' => 'Could not identify the created object from the tool result.',
					] );
				}
				$capture['object_id'] = match ( $capture['type'] ) {
					'term'      => ( $capture['ctx']['taxonomy'] ?? '' ) . ':' . $rid,
					'wc_object' => ( $capture['ctx']['kind'] ?? 'product' ) . ':' . $rid,
					default     => (string) $rid,
				};
			}

			$after = self::snapshot( $capture['type'], $capture['object_id'] );
			if ( null === $after && 'delete' === $capture['action'] && null !== $capture['before'] && self::is_order( $capture['type'], $capture['object_id'] ) ) {
				return self::insert_row( [
					'tool'                => $capture['tool'],
					'action'              => 'delete',
					'object_type'         => $capture['type'],
					'object_id'           => $capture['object_id'],
					'object_label'        => $capture['object_label'],
					'status'              => self::STATUS_NOT_UNDOABLE,
					'not_undoable_reason' => self::order_deleted( $capture['before'] ),
				] );
			}
			if ( $capture['object_label'] === null ) {
				$capture['object_label'] = self::object_label( $capture['type'], $capture['object_id'], $after, [] );
			}
			// Polylang may have written the same change to the translations: keep those it did change.
			$siblings = $capture['siblings'] ?? [];
			$changed  = self::changed_siblings( $capture['type'], $capture['object_id'], $siblings );
			if ( $changed ) {
				$capture['before']['siblings'] = array_intersect_key( $siblings, $changed );
				$after['siblings']             = $changed;
			}
			return self::insert_row( [
				'tool'         => $capture['tool'],
				'action'       => $capture['action'],
				'object_type'  => $capture['type'],
				'object_id'    => $capture['object_id'],
				'object_label' => $capture['object_label'],
				'before_state' => $capture['before'] ?? ( empty( $capture['held'] ) ? null : [ 'absent' => true, 'held' => $capture['held'] ] ),
				'after_hash'   => self::state_hash( $after ),
			] );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/* ── Object id/label extraction ────────────────────────── */

	private static function extract_id( string $tool, array $strategy, array $args ): ?string {
		// wp_woo_update_setting normalizes its key (prepends woocommerce_ when
		// missing) before writing; capture must target the same option.
		if ( $tool === 'wp_woo_update_setting' ) {
			$key = (string) ( $args['key'] ?? '' );
			if ( $key === '' ) {
				return null;
			}
			return strpos( $key, 'woocommerce_' ) === 0 ? $key : 'woocommerce_' . $key;
		}

		// Tools whose target is not in the args.
		if ( $tool === 'wp_elementor_update_global_styles' ) {
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->kits_manager ) ) {
				$kit = \Elementor\Plugin::$instance->kits_manager->get_active_id();
				return $kit ? (string) $kit : null;
			}
			return null;
		}
		if ( $tool === 'wp_oxygen_update_global_styles' ) {
			return ! empty( $args['fonts'] ) ? 'ct_global_settings' : 'oxygen_vsb_global_colors';
		}
		if ( $strategy['type'] === 'acf_value' ) {
			$f = $args['field_name'] ?? '';
			$o = $args['object_id'] ?? '';
			return ( $f !== '' && $o !== '' ) ? "{$f}@{$o}" : null;
		}
		if ( isset( $strategy['static_id'] ) ) {
			return $strategy['static_id'];
		}
		if ( $strategy['type'] === 'term' && isset( $args['taxonomy'], $args['term_id'] ) ) {
			return $args['taxonomy'] . ':' . $args['term_id'];
		}
		if ( $strategy['type'] === 'wc_object' ) {
			$arg = $strategy['id_arg'] ?? null;
			$oid = $arg !== null ? ( $args[ $arg ] ?? null ) : null;
			return $oid !== null ? $strategy['kind'] . ':' . $oid : null;
		}
		if ( $strategy['type'] === 'wf_config' ) {
			$keys = array_keys( (array) ( $args['settings'] ?? [] ) );
			if ( $keys === [] && isset( $args['mode'] ) ) {
				// set_firewall_mode writes wafStatus always, firewallEnabled for enabled/disabled.
				$keys = [ 'wafStatus' ];
				if ( in_array( $args['mode'], [ 'enabled', 'disabled' ], true ) ) {
					$keys[] = 'firewallEnabled';
				}
			}
			sort( $keys );
			return 'wfconfig:' . implode( ',', $keys );
		}
		// Target is the parent of the post named by an argument (revisions).
		if ( isset( $strategy['parent_of_arg'] ) ) {
			$parent = wp_get_post_parent_id( (int) ( $args[ $strategy['parent_of_arg'] ] ?? 0 ) );
			return $parent ? (string) $parent : null;
		}
		$arg = $strategy['id_arg'] ?? null;
		if ( $arg !== null && isset( $args[ $arg ] ) && $args[ $arg ] !== '' ) {
			return (string) $args[ $arg ];
		}
		return null;
	}

	/** Short human label for the Activity list. Extended per-type in later tasks. */
	private static function object_label( string $type, ?string $id, ?array $state, array $args ): ?string {
		return match ( $type ) {
			'option'    => $id,
			'seo_row' => ( $id !== null ? ( get_the_title( (int) $id ) ?: "post #{$id}" ) : 'post' ) . ' (AIOSEO)',
			'post', 'media' => $state['post']['post_title'] ?? ( $id !== null ? "post #{$id}" : null ),
			'acf_value' => 'ACF ' . str_replace( '@', ' on ', (string) $id ),
			'term'    => $state['term']['name'] ?? $id,
			'comment' => $id !== null ? "comment #{$id}" : null,
			'plugin' => $id,
			'theme'  => 'active theme',
			'user'   => $state['user']['user_login'] ?? ( $id !== null ? "user #{$id}" : null ),
			'menu'    => $state['menu']['name'] ?? ( $id !== null ? "menu #{$id}" : null ),
			'media_file' => $state['post']['post_title'] ?? ( $id !== null ? "attachment #{$id}" : null ),
			'wc_object' => ucfirst( str_replace( ':', ' #', (string) $id ) ),
			'wf_config' => 'Wordfence settings (' . substr( (string) $id, strlen( 'wfconfig:' ) ) . ')',
			'wf_block'  => $id !== null ? "Wordfence block #{$id}" : null,
			'tec_event' => $state['post']['post']['post_title'] ?? ( $id !== null ? "event #{$id}" : 'event' ),
			'redirect_row' => self::redirect_label( $id, $state ),
			default     => $id,
		};
	}

	/** "Redirect #12 /old → /new"; rules that answer themselves (404, 410, conditions) show the code. */
	private static function redirect_label( ?string $id, ?array $state ): string {
		$label = 'Redirect #' . ( $id ?? '?' );
		$row   = $state['row'] ?? null;
		if ( ! is_array( $row ) ) {
			return $label;
		}
		$target = (string) ( $row['action_data'] ?? '' );
		$to     = ( ( $row['match_type'] ?? 'url' ) === 'url' && in_array( $row['action_type'] ?? '', [ 'url', 'pass' ], true ) && $target !== '' )
			? $target
			: (string) ( $row['action_code'] ?? '' );
		return $label . ' ' . ( $row['url'] ?? '' ) . ' → ' . $to;
	}

	/**
	 * Journal one object a handler created (begin() bypass, for tools that create several
	 * objects per call: wp_redirects_create). Undo deletes it. Rows carry self::$batch_id when
	 * the caller sets one. Null when undo is off or the insert failed.
	 */
	public static function record_create( string $tool, string $type, string $id ): ?int {
		if ( empty( Cowboy_MCP_Tools::get_settings()['undo_enabled'] ?? true ) ) {
			return null;
		}
		$after = self::snapshot( $type, $id );
		return self::insert_row( [
			'tool'         => $tool,
			'action'       => 'create',
			'object_type'  => $type,
			'object_id'    => $id,
			'object_label' => self::object_label( $type, $id, $after, [] ),
			'before_state' => null,
			'after_hash'   => self::state_hash( $after ),
		] );
	}

	/* ── Snapshots (extended per-type in Tasks 4-9) ────────── */

	/** Sentinel distinguishing "option absent" from a stored false. */
	private const OPTION_MISSING = '__cowboy_mcp_option_missing__';

	/**
	 * Current full state of an object, or null when it does not exist.
	 * Public: the undo engine (Task 3) and conflict checks reuse it.
	 */
	public static function snapshot( string $type, string $id ): ?array {
		switch ( $type ) {
			case 'i18n_strings':
				return Cowboy_MCP_Polylang::stored_strings( $id );

			case 'option':
				$v = get_option( $id, self::OPTION_MISSING );
				if ( self::OPTION_MISSING === $v ) {
					return null;
				}
				return [ 'value' => $v ];

			case 'seo_row': {
				if ( (int) $id < 1 || ! get_post( (int) $id ) ) { // get_post( 0 ) is the global post
					return null;
				}
				global $wpdb;
				$table = $wpdb->prefix . 'aioseo_posts';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", (int) $id ), ARRAY_A );
				$meta = [];
				foreach ( get_post_meta( (int) $id ) as $k => $v ) {
					if ( str_starts_with( (string) $k, '_aioseo_' ) ) {
						$meta[ $k ] = $v;
					}
				}
				ksort( $meta );
				return [ 'row' => is_array( $row ) ? $row : null, 'meta' => $meta ];
			}

			case 'post':
			case 'media':
				$post = (int) $id > 0 ? get_post( (int) $id, ARRAY_A ) : null; // get_post( 0 ) is the global post
				if ( ! $post ) {
					return null;
				}
				$meta = get_post_meta( (int) $id );
				unset( $meta['_edit_lock'], $meta['_edit_last'] ); // volatile; false conflicts
				$meta  = array_diff_key( $meta, array_flip( self::PING_META ), array_flip( self::LINK_META ), self::generated_meta( $meta ) );
				$terms = self::post_terms( (int) $id, array_diff( get_object_taxonomies( $post['post_type'] ), self::polylang_taxonomies() ) );
				return self::with_i18n( 'post', $post['post_type'], (int) $id, [ 'post' => $post, 'meta' => $meta, 'terms' => $terms ] );

			case 'tec_event': {
				$post = self::snapshot( 'post', $id );
				if ( $post === null ) {
					return null;
				}
				$i18n = $post['_volatile'] ?? []; // At the top, where state_hash() leaves it out.
				unset( $post['_volatile'] );
				$volatile     = array_intersect_key( $post['meta'], array_flip( self::TEC_VOLATILE_META ) );
				$post['meta'] = array_diff_key( $post['meta'], $volatile );
				$tables       = [];
				$vol_tables   = [];
				if ( class_exists( 'Cowboy_MCP_Tools' ) && Cowboy_MCP_Tools::events_ct1_ready() ) {
					$tables = self::tec_rows( (int) $id, $vol_tables );
				}
				$series = array_values( array_unique( array_map( 'intval', array_column( $tables['tec_series_relationships'] ?? [], 'series_post_id' ) ) ) );
				sort( $series );
				return [ 'post' => $post, 'tables' => $tables, 'series' => $series, '_volatile' => [ 'meta' => $volatile, 'tables' => $vol_tables ] + $i18n ];
			}

			case 'acf_value':
				if ( ! function_exists( 'get_field' ) ) {
					return null;
				}
				[ $field, $object ] = array_pad( explode( '@', $id, 2 ), 2, '' );
				$object = is_numeric( $object ) ? (int) $object : $object;
				$value  = get_field( $field, $object, false ); // raw/unformatted round-trips with update_field
				return [ 'exists' => $value !== null && $value !== false, 'value' => $value ];

			case 'file':
				if ( class_exists( 'Cowboy_MCP_Tools' ) ) {
					Cowboy_MCP_Tools::boot_domains();
				}
				if ( ! function_exists( 'cowboy_mcp_resolve_wp_content_path' ) ) {
					return null;
				}
				$full = cowboy_mcp_resolve_wp_content_path( $id );
				if ( is_wp_error( $full ) || ! is_file( $full ) ) {
					return null;
				}
				$content = file_get_contents( $full ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( $content === false ) {
					return null;
				}
				return [ 'content_b64' => base64_encode( $content ), 'size' => strlen( $content ) ];

			case 'term': {
				global $wpdb;
				[ $tax, $tid ] = array_pad( explode( ':', $id, 2 ), 2, '' );
				$tid = (int) $tid;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$term = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE term_id = %d', $wpdb->terms, $tid ), ARRAY_A );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$tt = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $tid, $tax ), ARRAY_A );
				if ( ! $term || ! $tt ) {
					return null;
				}
				$objects = get_objects_in_term( $tid, $tax );
				$objects = is_wp_error( $objects ) ? [] : array_map( 'intval', $objects );
				sort( $objects );
				return self::with_i18n( 'term', $tax, $tid, [ 'term' => $term, 'tt' => $tt, 'meta' => get_term_meta( $tid ), 'objects' => $objects ] );
			}

			case 'comment': {
				$c = get_comment( (int) $id, ARRAY_A );
				if ( ! $c ) {
					return null;
				}
				return [ 'comment' => $c, 'meta' => get_comment_meta( (int) $id ) ];
			}

			case 'menu': {
				$menu = wp_get_nav_menu_object( (int) $id );
				if ( ! $menu ) {
					return null;
				}
				$items = [];
				foreach ( wp_get_nav_menu_items( $menu->term_id ) ?: [] as $item ) {
					$items[] = [
						'db_id'       => (int) $item->db_id,
						'parent'      => (int) $item->menu_item_parent,
						'order'       => (int) $item->menu_order,
						'title'       => $item->title,
						'url'         => $item->url,
						'type'        => $item->type,
						'object'      => $item->object,
						'object_id'   => (int) $item->object_id,
						'target'      => $item->target,
						'classes'     => array_values( array_filter( (array) $item->classes ) ),
						'description' => $item->description,
						'attr_title'  => $item->attr_title,
						'xfn'         => $item->xfn,
					] + array_filter( [ 'meta' => self::menu_item_meta( (int) $item->db_id ) ] ); // Only when there is any: other menus keep their hash.
				}
				$locations = [];
				foreach ( self::menu_locations() as $location => $held_by ) {
					if ( (int) $held_by === (int) $menu->term_id ) {
						$locations[] = $location;
					}
				}
				sort( $locations );
				return [
					'menu'      => [ 'name' => $menu->name, 'slug' => $menu->slug, 'description' => $menu->description ],
					'locations' => $locations,
					'items'     => $items,
					'_volatile' => [
						'item_meta' => true, // Rows of 1.7.11 and earlier don't know that meta: see menu_meta_unknown().
						'held'      => self::menu_locations(), // For give_back_locations().
					],
				];
			}

			case 'media_file':
				// Journaled by the handler, which owns the trash directory; there is
				// no meaningful live snapshot of an already-deleted attachment.
				return null;

			case 'plugin':
				return [ 'active' => Cowboy_MCP_Compat::is_plugin_active( $id ) ];

			case 'theme':
				return [ 'stylesheet' => get_stylesheet() ];

			case 'user': {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$user = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $wpdb->users, (int) $id ), ARRAY_A );
				if ( ! $user ) {
					return null;
				}
				$meta = get_user_meta( (int) $id );
				unset( $meta['session_tokens'] ); // stale sessions must not be resurrected
				return [ 'user' => $user, 'meta' => $meta, 'reassigned_to' => null ];
			}

			case 'wc_object': {
				if ( ! class_exists( 'WooCommerce' ) ) {
					return null;
				}
				[ $kind, $oid ] = array_pad( explode( ':', $id, 2 ), 2, '' );
				$obj = self::wc_get_object( $kind, (int) $oid );
				if ( ! $obj || ! $obj->get_id() ) {
					return null;
				}
				$state = [ 'class' => get_class( $obj ), 'data' => self::wc_clean_data( $obj->get_data() ) ];
				$alone = $obj instanceof WC_Product_Variable && 'trash' !== $obj->get_status() ? get_posts( [ 'post_type' => 'product_variation', 'post_parent' => $obj->get_id(), 'post_status' => 'trash', 'numberposts' => -1, 'fields' => 'ids' ] ) : [];
				return $state + ( $alone ? [ '_volatile' => [ 'trashed_variations' => $alone ] ] : [] ); // Trashed on their own, see untrash_post().
			}

			case 'wf_config': {
				if ( ! class_exists( 'wfConfig' ) ) {
					return null;
				}
				$keys = explode( ',', substr( $id, strlen( 'wfconfig:' ) ) );
				$vals = [];
				foreach ( array_filter( $keys ) as $k ) {
					$vals[ $k ] = wfConfig::get( $k );
				}
				return [ 'keys' => $vals ];
			}

			// Currently unreachable: no strategy maps to wf_block (handlers return no block id); kept as forward-compat scaffolding.
			case 'wf_block':
				return null; // creates only; nothing to snapshot before

			case 'plugin_files': {
				$file = Cowboy_MCP_Installer::find_plugin_file( $id );
				if ( $file === null ) {
					return null;
				}
				$v = Cowboy_MCP_Compat::get_plugins()[ $file ]['Version'] ?? '';
				return [ 'version' => (string) $v ];
			}

			case 'theme_files': {
				$theme = wp_get_theme( $id );
				return $theme->exists() ? [ 'version' => (string) $theme->get( 'Version' ) ] : null;
			}

			// A Redirection rule: its whole {prefix}redirection_items row. Hit counters are
			// left out of hashes and verification (redirect_counters_out()).
			case 'redirect_row': {
				if ( (int) $id < 1 ) {
					return null;
				}
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Redirection's own table; value prepared.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}redirection_items WHERE id = %d", (int) $id ), ARRAY_A );
				if ( ! is_array( $row ) ) {
					return null;
				}
				return [ 'row' => $row, 'group_exists' => self::redirect_group_module( (int) $row['group_id'] ) !== null ];
			}
		}
		return null;
	}

	/** The part of a post's meta that Elementor generates. */
	private static function generated_meta( array $meta ): array {
		return array_filter(
			$meta,
			static fn( $key ): bool => in_array( $key, self::GENERATED_META, true ) || preg_match( self::GENERATED_STATE, (string) $key ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/** @return array<string,int[]> The post's term ids, sorted, for the taxonomies it has terms in. */
	private static function post_terms( int $id, array $taxonomies ): array {
		$terms = [];
		foreach ( $taxonomies as $tax ) {
			$t = wp_get_object_terms( $id, $tax, [ 'fields' => 'ids' ] );
			if ( ! is_wp_error( $t ) && $t ) {
				sort( $t );
				$terms[ $tax ] = array_map( 'intval', $t );
			}
		}
		return $terms;
	}

	/* ── Translations (Polylang) ───────────────────────────── */

	/** Where Polylang keeps languages and groups. Without it, a taxonomy of that name is the site's own. */
	private static function polylang_taxonomies(): array {
		return Cowboy_MCP_Polylang::active() ? Cowboy_MCP_Polylang::TAXONOMIES : [];
	}

	/**
	 * Add a translated object's language and group, for relink() when an undo re-creates it. `_volatile`,
	 * because linking a translation is not an edit of this object.
	 */
	private static function with_i18n( string $kind, string $type, int $id, array $state ): array {
		if ( Cowboy_MCP_Polylang::translates( $kind, $type ) ) {
			$state['_volatile']['i18n'] = [
				'lang'         => Cowboy_MCP_Polylang::language( $kind, $id ),
				'translations' => Cowboy_MCP_Polylang::members( $kind, $id ),
			];
		}
		return $state;
	}

	/**
	 * Ids of the object's translations. Polylang also reports a group for a draft copy of a linked post, without the
	 * copy in it: those are the live post's translations, not the copy's. group(), not members(): Polylang copies to all it names.
	 *
	 * @return int[]
	 */
	private static function sibling_ids( string $type, string $id ): array {
		// What a drafts-only connection writes reaches no translation (Cowboy_MCP_Drafts::isolated()).
		if ( ! in_array( $type, [ 'post', 'media', 'term' ], true ) || Cowboy_MCP_Drafts::active() ) {
			return [];
		}
		$object = (int) ( 'term' === $type ? substr( (string) strrchr( $id, ':' ), 1 ) : $id );
		$group  = Cowboy_MCP_Polylang::group( 'term' === $type ? 'term' : 'post', $object );
		return in_array( $object, $group, true ) ? array_diff( $group, [ $object ] ) : [];
	}

	/** A translation's id in the form snapshot() and restore() take. */
	private static function sibling_object_id( string $type, string $id, int $sibling ): string {
		return 'term' === $type ? strstr( $id, ':', true ) . ":$sibling" : (string) $sibling;
	}

	/**
	 * Snapshots of translations by id, without what changes on its own: modified dates, comment counts, the posts in a
	 * category. An id that no longer exists is left out.
	 *
	 * @param int[] $siblings
	 * @return array<int,array>
	 */
	private static function sibling_states( string $type, string $id, array $siblings ): array {
		$states = [];
		foreach ( $siblings as $sibling ) {
			$state = self::snapshot( $type, self::sibling_object_id( $type, $id, (int) $sibling ) );
			if ( null === $state ) {
				continue;
			}
			$state = self::verifiable( $state );
			if ( 'term' === $type ) {
				unset( $state['objects'], $state['tt']['count'] );
			} else {
				$state['post'] = self::post_columns_only( $state['post'] );
				unset( $state['post']['comment_count'] );
			}
			$states[ (int) $sibling ] = $state;
		}
		return $states;
	}

	/** Of the translations in $siblings (their states before a save), those that are different now, as they are now. */
	private static function changed_siblings( string $type, string $id, array $siblings ): array {
		return array_filter(
			self::sibling_states( $type, $id, array_keys( $siblings ) ),
			static fn( array $state, int $sibling ): bool => self::state_hash( $state ) !== self::state_hash( $siblings[ $sibling ] ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Run a save, and put the object and its translations back when it returns an error: a failed call gets no journal
	 * row, so nobody could undo what it wrote before it failed. Also while undo is switched off. The error then says
	 * how things stand, by comparing them with the state before.
	 */
	public static function or_put_back( string $type, string $id, callable $save ): mixed {
		$before   = self::snapshot( $type, $id );
		$siblings = self::sibling_states( $type, $id, self::sibling_ids( $type, $id ) );
		$result   = $save();
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		$changed = array_intersect_key( $siblings, self::changed_siblings( $type, $id, $siblings ) );
		try {
			$back = self::restore( $type, $id, $before + ( $changed ? [ 'siblings' => $changed ] : [] ) );
		} catch ( \Throwable $e ) {
			$back = new WP_Error( 'undo_failed', $e->getMessage() );
		}
		if ( in_array( $type, [ 'post', 'media' ], true ) ) { // Another plugin may have written past the cache.
			array_map( 'clean_post_cache', [ (int) $id, ...array_keys( $siblings ) ] );
		}
		$left = self::verify_restore( $type, $before, self::snapshot( $type, $id ) )['differences'];
		$now  = self::sibling_states( $type, $id, array_keys( $siblings ) );
		foreach ( $siblings as $sibling => $state ) {
			foreach ( self::verify_restore( $type, $state, $now[ $sibling ] ?? null )['differences'] as $what ) {
				$left[] = "translation #{$sibling} {$what}";
			}
		}
		$says = $left
			? "The {$type} could not be put back completely. Different from before the call: " . implode( ', ', $left ) . '.' . ( is_wp_error( $back ) ? ' Reason: ' . $back->get_error_message() . '.' : '' ) . ' Read it again before you change anything else.'
			: "The {$type} is as it was before the call.";
		return new WP_Error( $result->get_error_code(), rtrim( $result->get_error_message() ) . ' ' . $says );
	}

	/** The live state to compare with a journal row: the object, and the translations the change also wrote to. */
	private static function current_state( array $row ): ?array {
		if ( 'i18n_links' === $row['object_type'] ) { // Its id names one object; the row holds them all.
			$who = array_intersect_key( (array) $row['before_state'], [ 'kind' => 1, 'ids' => 1 ] );
			return $who + Cowboy_MCP_Polylang::links( $who['kind'], $who['ids'] );
		}
		return self::with_live_siblings( $row, self::snapshot( $row['object_type'], $row['object_id'] ) );
	}

	/** A state of the row's object, with the translations the change also wrote to as they are now. */
	private static function with_live_siblings( array $row, ?array $state ): ?array {
		unset( $state['siblings'] );
		if ( isset( $row['before_state']['siblings'] ) ) {
			$state['siblings'] = self::sibling_states( $row['object_type'], $row['object_id'], array_keys( $row['before_state']['siblings'] ) );
		}
		return $state;
	}

	/** A Redirection group's module id (1 WordPress, 2 Apache, 3 Nginx), or null when the group is gone. */
	private static function redirect_group_module( int $group_id ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Redirection's own table; value prepared.
		$module = $wpdb->get_var( $wpdb->prepare( "SELECT module_id FROM {$wpdb->prefix}redirection_groups WHERE id = %d", $group_id ) );
		return $module === null ? null : (int) $module;
	}

	private static function wc_get_object( string $kind, int $id ): ?object {
		try {
			return match ( $kind ) {
				'product'  => wc_get_product( $id ) ?: null,
				'order'    => wc_get_order( $id ) ?: null,
				'customer' => new WC_Customer( $id ),
				'coupon'   => new WC_Coupon( $id ),
				default    => null,
			};
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Recursively convert WC_DateTime/DateTime values to ISO strings for JSON round-trips. */
	private static function wc_clean_data( mixed $data ): mixed {
		if ( $data instanceof \DateTimeInterface ) {
			return $data->format( DATE_ATOM );
		}
		if ( is_object( $data ) && method_exists( $data, 'get_data' ) ) {
			return self::wc_clean_data( $data->get_data() ); // WC_Meta_Data and friends
		}
		if ( is_array( $data ) ) {
			return array_map( [ __CLASS__, 'wc_clean_data' ], $data );
		}
		return $data;
	}

	/* ── Restore (inverse application; per-type cases extended in Tasks 4-9) ── */

	/**
	 * Write a captured state back wholesale. $state null = delete the object.
	 */
	public static function restore( string $type, string $id, ?array $state ): bool|WP_Error {
		if ( class_exists( 'Cowboy_MCP_Tools' ) ) {
			Cowboy_MCP_Tools::boot_domains(); // domain helper functions (file paths etc.)
		}
		$siblings = (array) ( $state['siblings'] ?? [] );
		if ( isset( $state['siblings'] ) ) { // Empty when they were deleted as well.
			unset( $state['siblings'] );
			$state = $state ?: null; // Only translations: the object itself did not exist.
		}
		// Each language gets its own values back, so Polylang must not copy them across. An existing event is the
		// exception: its row does not hold its translations, and Polylang's copying is what brings them back.
		$exact = null === $state || $siblings || ( isset( $state['_volatile']['i18n'] ) && ! ( 'tec_event' === $type && get_post( (int) $id ) ) );
		// Terms are written back as they were. Not while an object is deleted: what WordPress then gives the posts of a
		// deleted term is new, and Polylang has to pick it in each post's language.
		$as_stored = static fn( callable $fn ) => $exact ? Cowboy_MCP_Polylang::with_exact_terms( $fn ) : $fn();
		$apply     = static function () use ( $type, $id, $state, $siblings, $as_stored ) {
			$object   = static fn() => self::restore_object( $type, $id, $state );
			$restored = null === $state ? $object() : $as_stored( $object );
			// Only its row could not be written back: everything else went through, so the translations follow.
			$row_only = is_wp_error( $restored ) && ! empty( $restored->get_error_data()['row_only'] );
			if ( is_wp_error( $restored ) && ! $row_only ) {
				return $restored;
			}
			$failed = [];
			foreach ( $siblings as $sibling => $sibling_state ) {
				$sibling_id = self::sibling_object_id( $type, $id, (int) $sibling );
				if ( null === self::snapshot( $type, $sibling_id ) ) {
					continue; // Deleted since: undoing an edit never brings it back.
				}
				$r = $as_stored( static fn() => self::restore_object( $type, $sibling_id, $sibling_state, true ) );
				if ( is_wp_error( $r ) ) {
					$failed[] = "#{$sibling} (" . $r->get_error_message() . ')';
				}
			}
			if ( ! $failed ) {
				return $restored;
			}
			$what = $row_only ? 'was not fully restored (its row could not be written), and' : 'was restored, but';
			return new WP_Error( 'undo_failed', "Partial undo: {$type} {$id} {$what} these translations were not: " . implode( ', ', $failed ) );
		};
		$run = static fn() => $exact ? Cowboy_MCP_Polylang::without_sync( $apply ) : $apply();
		if ( ! isset( $state['_volatile']['i18n']['lang'] ) || ! Cowboy_MCP_Polylang::active() || null !== self::snapshot( $type, $id ) ) {
			return $run();
		}
		// It comes back and joins its translations again (relink()). Take the lock before anything is written: when
		// another request holds it for too long, the undo is refused and can be repeated.
		return cowboy_mcp_i18n_locked( 'term' === $type ? 'term' : 'post', array_map( 'intval', array_values( (array) $state['_volatile']['i18n']['translations'] ) ), $run, 'term' === $type ? (string) strstr( $id, ':', true ) : '' );
	}

	/** $translation: the object is a translation of the edited one, see restore_post() and restore_term(). */
	private static function restore_object( string $type, string $id, ?array $state, bool $translation = false ): bool|WP_Error {
		switch ( $type ) {
			case 'option':
				if ( $state === null ) {
					delete_option( $id );
				} else {
					update_option( $id, $state['value'] ); // false = value unchanged; still success
				}
				self::refresh_builder_cache( 'option', $id );
				self::refresh_siteorigin_cache( $id );
				return true;

			case 'db_rows':
				return self::restore_db_rows( $state );

			case 'seo_row':
				return self::restore_seo_row( (int) $id, $state );

			case 'redirect_row':
				return self::restore_redirect_row( (int) $id, $state );

			case 'i18n_links':
				return cowboy_mcp_i18n_locked( $state['kind'], $state['ids'], static fn() => cowboy_mcp_i18n_save_links( $state['kind'], $state ) );

			case 'i18n_strings':
				return Cowboy_MCP_Polylang::restore_strings( $id, $state );

			case 'post':
				$r = self::restore_post( (int) $id, $state, $translation );
				self::refresh_builder_cache( 'post', $id );
				return $r;

			case 'tec_event':
				return self::restore_tec_event( (int) $id, $state );

			case 'acf_value':
				if ( ! function_exists( 'update_field' ) ) {
					return new WP_Error( 'undo_unsupported', 'ACF is not active; cannot restore field value.' );
				}
				[ $field, $object ] = array_pad( explode( '@', $id, 2 ), 2, '' );
				$object = is_numeric( $object ) ? (int) $object : $object;
				if ( $state === null || empty( $state['exists'] ) ) {
					delete_field( $field, $object );
				} else {
					update_field( $field, $state['value'], $object );
				}
				return true;

			case 'file':
				return self::restore_file( $id, $state );

			case 'term':
				return self::restore_term( $id, $state, $translation );

			case 'comment':
				return self::restore_comment( (int) $id, $state );

			case 'menu':
				return self::restore_menu( (int) $id, $state );

			case 'plugin':
				if ( $state === null ) {
					return new WP_Error( 'undo_unsupported', 'No captured plugin state.' );
				}
				if ( empty( $state['active'] ) && Cowboy_MCP_Security::is_own_plugin( plugin_basename( trim( $id ) ) ) ) {
					return new WP_Error( 'self_target', 'Refusing to deactivate Cowboy MCP itself: this connection would drop and only wp-admin could bring it back.' );
				}
				if ( ! empty( $state['active'] ) ) {
					$r = Cowboy_MCP_Compat::activate_plugin( $id );
					return is_wp_error( $r ) ? $r : true;
				}
				Cowboy_MCP_Compat::deactivate_plugin( $id );
				return true;

			case 'theme':
				if ( $state === null || empty( $state['stylesheet'] ) ) {
					return new WP_Error( 'undo_unsupported', 'No captured theme state.' );
				}
				switch_theme( $state['stylesheet'] );
				return true;

			case 'media':
				// Null state = undo of an upload → remove the attachment. Non-null =
				// undo of a metadata edit; the attachment post row and meta (including
				// _wp_attachment_image_alt) round-trip through restore_post().
				if ( $state === null ) {
					return wp_delete_attachment( (int) $id, true )
						? true
						: new WP_Error( 'undo_failed', "Could not delete attachment #{$id}." );
				}
				return self::restore_post( (int) $id, $state, $translation );

			case 'media_file':
				return self::restore_media_file( (int) $id, $state );

			case 'user':
				return self::restore_user( (int) $id, $state );

			case 'wc_object':
				return self::restore_wc_object( $id, $state );

			case 'wf_config':
				if ( ! class_exists( 'wfConfig' ) ) {
					return new WP_Error( 'undo_unsupported', 'Wordfence is not active.' );
				}
				foreach ( (array) ( $state['keys'] ?? [] ) as $k => $v ) {
					wfConfig::set( $k, $v );
				}
				return true;

			// Currently unreachable: no strategy maps to wf_block (handlers return no block id); kept as forward-compat scaffolding.
			case 'wf_block':
				if ( $state === null ) {
					if ( class_exists( 'wfBlock' ) && method_exists( 'wfBlock', 'removeBlockIDs' ) ) {
						wfBlock::removeBlockIDs( [ (int) $id ] );
						return true;
					}
					return new WP_Error( 'undo_unsupported', 'Wordfence block removal API unavailable.' );
				}
				return new WP_Error( 'undo_unsupported', 'Re-creating a removed Wordfence block is not supported.' );

			case 'plugin_files':
			case 'theme_files': {
				$root    = $type === 'plugin_files' ? Cowboy_MCP_Compat::plugins_dir() : get_theme_root();
				$current = $root . '/' . $id;
				$flush   = static function () use ( $type ) {
					if ( $type === 'plugin_files' ) {
						Cowboy_MCP_Compat::flush_plugins_cache();
					} else {
						wp_clean_themes_cache();
					}
				};
				if ( $state === null ) { // undo-install / redo-delete → remove the package
					// Never remove an ACTIVE package: undoing an install that was later
					// activated must not break the live site (mirrors the delete tools'
					// active_delete guard). Also covers redo-of-delete.
					if ( $type === 'plugin_files' ) {
						$pf = Cowboy_MCP_Installer::find_plugin_file( $id );
						if ( $pf !== null && ( Cowboy_MCP_Compat::is_plugin_active( $pf ) || Cowboy_MCP_Compat::is_plugin_active_for_network( $pf ) ) ) {
							return new WP_Error( 'active_undo_target', "Plugin '{$pf}' is active. Deactivate it first with wp_deactivate_plugin, then retry the undo." );
						}
					} elseif ( $id === get_stylesheet() || $id === get_template() ) {
						return new WP_Error( 'active_undo_target', "Theme '{$id}' is the active theme (or its parent). Switch themes first with wp_switch_theme, then retry the undo." );
					}
					if ( is_dir( $current ) ) {
						Cowboy_MCP_Installer::delete_dir( $current );
					} elseif ( is_file( $current ) ) {
						wp_delete_file( $current );
					}
					$flush();
					return true;
				}
				if ( empty( $state['backup_zip'] ) ) {
					return new WP_Error( 'undo_unsupported', 'No file backup in this journal entry; re-run the install/update tool to re-apply it.' );
				}
				$backups = Cowboy_MCP_Installer::backups_dir();
				$breal   = is_string( $backups ) ? realpath( $backups ) : false;
				$zreal   = realpath( (string) $state['backup_zip'] );
				if ( is_wp_error( $backups ) || $breal === false || $zreal === false || ! str_starts_with( $zreal, $breal . '/' ) ) {
					return new WP_Error( 'backup_missing', 'The backup archive for this change no longer exists (pruned or removed).' );
				}

				// Stage-then-swap: extract the backup into a temp dir first and verify
				// it, so a mid-extraction failure never leaves the live folder half-restored.
				$staging = $backups . '/tmp-restore-' . wp_generate_password( 8, false );
				wp_mkdir_p( $staging );
				$ex = Cowboy_MCP_Installer::extract_backup( $zreal, $staging );
				if ( is_wp_error( $ex ) ) {
					Cowboy_MCP_Installer::delete_dir( $staging );
					return $ex;
				}
				$staged = $staging . '/' . $id;
				if ( ! file_exists( $staged ) ) {
					Cowboy_MCP_Installer::delete_dir( $staging );
					return new WP_Error( 'backup_missing', 'The backup archive does not contain the expected package.' );
				}
				// Aside-rename swap (same shape as Cowboy_MCP_Installer::update_single()):
				// the live package is only ever discarded AFTER the verified staged
				// copy is confirmed in place, so a failed swap always leaves a working
				// package behind — never a half-deleted live folder.
				$aside       = $root . '/' . $id . '-cowboy-aside-' . time();
				$had_current = is_dir( $current ) || is_file( $current );
				if ( $had_current && ! @rename( $current, $aside ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap; WP_Filesystem requires wp-admin includes (hard invariant)
					Cowboy_MCP_Installer::delete_dir( $staging );
					return new WP_Error( 'fs_not_writable', 'Could not move the current package aside for restore.' );
				}
				if ( ! @rename( $staged, $current ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap; WP_Filesystem requires wp-admin includes (hard invariant)
					if ( $had_current ) {
						@rename( $aside, $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- rollback of failed swap
					}
					Cowboy_MCP_Installer::delete_dir( $staging );
					$flush();
					return new WP_Error( 'fs_not_writable', 'Could not move the restored package into place; the previous state was preserved.' );
				}
				if ( $had_current ) {
					if ( is_dir( $aside ) ) {
						Cowboy_MCP_Installer::delete_dir( $aside );
					} elseif ( is_file( $aside ) ) {
						wp_delete_file( $aside );
					}
				}
				Cowboy_MCP_Installer::delete_dir( $staging );
				$flush();
				return true;
			}
		}
		return new WP_Error( 'undo_unsupported', "No restore handler for object type '{$type}'." );
	}

	/** Put the AIOSEO row (or its absence) and the _aioseo_* postmeta mirror back exactly. */
	private static function restore_seo_row( int $post_id, ?array $state ): bool|WP_Error {
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_posts';
		// Delete + insert as one unit: a failed insert must not leave the post with no row.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $wpdb->delete( $table, [ 'post_id' => $post_id ], [ '%d' ] ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			return new WP_Error( 'undo_failed', "Could not clear the AIOSEO row for post #{$post_id}; nothing was changed: {$wpdb->last_error}" );
		}
		if ( ! empty( $state['row'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->insert( $table, $state['row'] ) ) {
				$error = $wpdb->last_error;
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return new WP_Error( 'undo_failed', "Could not restore the AIOSEO row for post #{$post_id}; the current row was kept and nothing was changed: {$error}" );
			}
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( array_keys( get_post_meta( $post_id ) ) as $k ) {
			if ( str_starts_with( (string) $k, '_aioseo_' ) ) {
				delete_post_meta( $post_id, $k );
			}
		}
		foreach ( (array) ( $state['meta'] ?? [] ) as $k => $values ) {
			foreach ( (array) $values as $v ) {
				self::add_stored_meta( 'post', $post_id, $k, $v );
			}
		}
		self::forget_product_fields( $post_id );
		return true;
	}

	/**
	 * WooCommerce keeps its own copy of a product's fields. Up to 9.3 it renews it when a field is updated, but not when
	 * one is deleted or added, as an undo does. Does nothing to other posts.
	 */
	private static function forget_product_fields( int $post_id ): void {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'object_' . $post_id );
		}
	}

	/**
	 * Put a Redirection rule back: null state deletes it (Red_Item::delete(), so Redirection's
	 * own hook runs); otherwise DELETE + INSERT of the captured row under its original id, in one
	 * transaction (restore_seo_row() pattern). Hit counters a live row has gathered since are kept.
	 * Never touches a rule in, or puts one into, an Apache or Nginx group (their rules live in
	 * .htaccess / server config); refuses when the rule's group is gone.
	 */
	private static function restore_redirect_row( int $id, ?array $state ): bool|WP_Error {
		global $wpdb;
		if ( ! class_exists( 'Red_Item' ) ) {
			return new WP_Error( 'undo_unsupported', 'Redirection is not active; activate it, then undo again.' );
		}
		$table = $wpdb->prefix . 'redirection_items';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Redirection's own table; value prepared.
		$live = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( is_array( $live ) ) {
			$module = self::redirect_group_module( (int) $live['group_id'] );
			if ( $module !== null && $module !== 1 ) {
				return new WP_Error( 'undo_group_not_writable', "Redirect #{$id} is now in group #{$live['group_id']}, an Apache or Nginx group, which Cowboy MCP doesn't change. Move it to a WordPress group in wp-admin › Redirection first." );
			}
		}

		if ( $state === null ) {
			$item = is_array( $live ) ? Red_Item::get_by_id( $id ) : false;
			if ( $item ) {
				$item->delete();
			}
		} else {
			$row    = (array) ( $state['row'] ?? [] );
			$gid    = (int) ( $row['group_id'] ?? 0 );
			$module = self::redirect_group_module( $gid );
			if ( $module === null ) {
				return new WP_Error( 'undo_group_missing', "Group #{$gid} no longer exists; recreate it in wp-admin › Redirection first." );
			}
			if ( $module !== 1 ) {
				return new WP_Error( 'undo_group_not_writable', "Group #{$gid} is now an Apache or Nginx group, which Cowboy MCP doesn't change, so the rule can't be put back there. Switch the group back to WordPress in wp-admin › Redirection, or recreate the rule there yourself." );
			}
			$row['id'] = $id;
			if ( is_array( $live ) ) {
				$row['last_count']  = $live['last_count'];
				$row['last_access'] = $live['last_access'];
			}
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return new WP_Error( 'undo_failed', "Could not clear redirect #{$id}; nothing was changed: {$wpdb->last_error}" );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->insert( $table, $row ) ) {
				$error = $wpdb->last_error;
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return new WP_Error( 'undo_failed', "Could not restore redirect #{$id}; the current rule was kept and nothing was changed: {$error}" );
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
		if ( function_exists( 'cowboy_mcp_redirects_reset_caches' ) ) {
			cowboy_mcp_redirects_reset_caches();
		}
		return true;
	}

	/** Restore (or recreate with original ID) a post + meta + terms. Null state = delete. */
	/**
	 * wp_slash() that also reaches object properties. add_post_meta() unslashes
	 * through objects (map_deep), but wp_slash() leaves objects untouched, so
	 * stdClass meta (e.g. Beaver Builder layouts) would lose every backslash.
	 */
	public static function slash_deep( $value ) {
		if ( is_object( $value ) ) {
			$value = clone $value;
			foreach ( get_object_vars( $value ) as $k => $v ) {
				$value->$k = self::slash_deep( $v );
			}
			return $value;
		}
		if ( is_array( $value ) ) {
			return array_map( [ __CLASS__, 'slash_deep' ], $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}

	/**
	 * Write a captured meta value back, always as exactly the captured text. The normal way, because hooks of other
	 * plugins rely on it: Polylang gives the translations the field again. Text that WordPress would pack differently
	 * (broken, or by an older PHP), or that a plugin cleaned on its way in, is then put into the new row. Only what
	 * throws is written past the hooks: an object whose class is not loaded or refuses.
	 */
	private static function add_stored_meta( string $type, int $id, string $key, mixed $stored ): void {
		global $wpdb;
		$table = $wpdb->{"{$type}meta"};
		$field = [ "{$type}_id" => $id, 'meta_key' => $key ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		try {
			$value = self::slash_deep( maybe_unserialize( $stored ) );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			$wpdb->insert( $table, $field + [ 'meta_value' => $stored ] );
			wp_cache_delete( $id, "{$type}_meta" );
			return;
		}
		$row = ( "add_{$type}_meta" )( $id, $key, $value );
		if ( ! is_string( $stored ) || ! is_int( $row ) ) { // A filter may return anything instead of the new row's id: never touch another field.
			return;
		}
		$column = 'user' === $type ? 'umeta_id' : 'meta_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$now = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d", $row ) );
		if ( (string) $now !== $stored ) { // get_var() answers null for an empty text.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			$wpdb->update( $table, [ 'meta_value' => $stored ], $field + [ $column => $row ] );
			wp_cache_delete( $id, "{$type}_meta" );
		}
	}

	/**
	 * Beaver Builder serves cached per-post CSS/JS; after restoring its layout
	 * meta or global settings the cache must go or the old styles keep showing.
	 * delete_all_asset_cache() on a non-BB post only globs and unlinks nothing.
	 * Elementor's stylesheet of the post goes for the same reason, and what Elementor 4 keeps separately: the styles of
	 * the post's atomic elements, and the global classes each page uses (also a page that shows this post as a template).
	 * An editor of Elementor's that is open on the post would save the undone version again, so it is told.
	 */
	private static function refresh_builder_cache( string $type, string $id ): void {
		// Oxygen Classic writes a CSS file per page and one for the site; an undo must renew them.
		if ( Cowboy_MCP_Tools::domain_available( 'oxygen/tools-oxygen.php' ) ) {
			require_once __DIR__ . '/tools/oxygen/layout.php';
			if ( $type === 'post' && metadata_exists( 'post', (int) $id, '_ct_builder_json' ) ) {
				cowboy_mcp_oxygen_rebuild_css( (int) $id );
			} elseif ( $type === 'option' && in_array( $id, [ 'ct_global_settings', 'oxygen_vsb_global_colors' ], true ) ) {
				cowboy_mcp_oxygen_rebuild_global_css( $id );
			}
		}
		if ( $type === 'post' && class_exists( '\Elementor\Core\Files\CSS\Post' ) && ( get_post_meta( (int) $id, '_elementor_data', true ) || get_post_meta( (int) $id, '_elementor_edit_mode', true ) ) ) {
			\Elementor\Core\Files\CSS\Post::create( (int) $id )->delete();
			foreach ( [ [ 'local', (int) $id ], [ 'global' ] ] as $path ) {
				do_action( 'elementor/atomic-widgets/styles/clear', $path ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own hook.
			}
			if ( 'kit' === get_post_meta( (int) $id, '_elementor_template_type', true ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache(); // Every page's stylesheet names the global colors and fonts it uses.
			}
			if ( function_exists( 'cowboy_mcp_elementor_mark_change' ) ) {
				cowboy_mcp_elementor_mark_change( (int) $id );
			}
		}
		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return;
		}
		if ( $type === 'option' && $id === '_fl_builder_settings' && method_exists( 'FLBuilderModel', 'delete_asset_cache_for_all_posts' ) ) {
			FLBuilderModel::delete_asset_cache_for_all_posts();
		} elseif ( $type === 'post' && method_exists( 'FLBuilderModel', 'delete_all_asset_cache' ) ) {
			FLBuilderModel::delete_all_asset_cache( (int) $id );
		}
	}

	/** SiteOrigin caches its settings and active-widget list per request/object cache; drop them after an option restore. */
	private static function refresh_siteorigin_cache( string $id ): void {
		if ( $id === 'siteorigin_panels_settings' && class_exists( 'SiteOrigin_Panels_Settings' ) ) {
			SiteOrigin_Panels_Settings::single()->clear_cache();
		} elseif ( $id === 'siteorigin_widgets_active' ) {
			wp_cache_delete( 'active_widgets', 'siteorigin_widgets' );
			delete_transient( 'siteorigin_panels_widgets' );
		}
	}

	/**
	 * Write captured values straight to an object's own row, only the columns that differ, as Polylang does when it
	 * syncs. A save through WordPress filters every column: it strips HTML the current user may not write, and Polylang
	 * drops a parent of another language. Only for values that were in the database before: from a journal row, or the
	 * source of a translation. Never for what an agent sends.
	 * The caller cleans the cache.
	 */
	public static function write_columns( string $table, string $key, int $id, array $columns ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$live    = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d', $table, $key, $id ), ARRAY_A );
		$changed = array_diff_assoc( array_map( 'strval', array_intersect_key( $columns, $live ) ), array_map( 'strval', $live ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return ! $changed || false !== $wpdb->update( $table, $changed, [ $key => $id ] );
	}

	/** Put back a translation that Polylang changed together with the edited post: its row directly, without a save. */
	private static function restore_translated_row( int $post_id, array $columns ): bool {
		global $wpdb;
		$live = get_post( $post_id );
		// Not captured for a draft without a fixed date. Such a date stays; a fixed one the edit copied here goes.
		$columns += [ 'post_date' => '0000-00-00 00:00:00' === $live->post_date_gmt ? $live->post_date : current_time( 'mysql' ) ];
		if ( $columns['post_name'] !== $live->post_name ) { // Another post may have taken it since.
			$columns['post_name'] = wp_unique_post_slug( $columns['post_name'], $post_id, $columns['post_status'], $columns['post_type'], (int) $columns['post_parent'] );
		}
		$written = self::write_columns( $wpdb->posts, 'ID', $post_id, $columns );
		clean_post_cache( $post_id );
		if ( $written && $columns['post_status'] !== $live->post_status ) {
			wp_transition_post_status( $columns['post_status'], $live->post_status, get_post( $post_id ) );
		}
		return $written;
	}

	/** The edited object's save went through, but not the write that puts back what the save changed. */
	private static function row_not_written( string $type, int $id ): WP_Error {
		return new WP_Error( 'undo_failed', "Partial undo: {$type} {$id} was not fully restored, its row could not be written.", [ 'row_only' => true ] );
	}

	/**
	 * Before a restore takes a post out of the trash: its comments (reviews, order notes) get the status they had.
	 * WordPress keeps that in meta, which the restore removes. Without that record nothing happens.
	 */
	private static function comments_out_of_trash( int $post_id, string $status ): void {
		if ( 'trash' !== $status && 'trash' === get_post_status( $post_id ) ) {
			wp_untrash_post_comments( $post_id );
		}
	}

	/**
	 * wp_untrash_post(), where every post that comes along gets the status it had before the trash, as in wp-admin.
	 * Those in $stay don't come along: WooCommerce would bring back every variation, also one that was trashed on its own.
	 */
	private static function untrash_post( int $post_id, array $stay = [] ): bool {
		// Core untrashes to "draft" by default (WP 5.6+), also the posts a plugin takes along from its untrashed_post
		// hook (an event's series, a product's variations). Own callback, not core's
		// wp_untrash_post_set_previous_status: Pro's legacy Children_Events adds AND removes that exact callback
		// inside untrashed_post, which would strip it before the series is untrashed.
		$previous = static fn( $new_status, $id, $previous_status ) => $previous_status ?: $new_status;
		$skip     = static fn( $untrash, $post ) => in_array( $post->ID, $stay, true ) ? false : $untrash;
		add_filter( 'wp_untrash_post_status', $previous, 10, 3 );
		add_filter( 'pre_untrash_post', $skip, 10, 2 );
		try {
			return (bool) wp_untrash_post( $post_id );
		} finally {
			remove_filter( 'wp_untrash_post_status', $previous, 10 );
			remove_filter( 'pre_untrash_post', $skip, 10 );
		}
	}

	/** $translation: see restore_translated_row(). Meta and terms are restored the same way for both. */
	private static function restore_post( int $post_id, ?array $state, bool $translation = false ): bool|WP_Error {
		if ( $state === null ) {
			$deleted = wp_delete_post( $post_id, true );
			return $deleted ? true : new WP_Error( 'undo_failed', "Could not delete post #{$post_id}." );
		}
		global $wpdb;
		$postarr = $state['post'];
		$existed = (bool) get_post( $post_id );
		self::comments_out_of_trash( $post_id, (string) ( $postarr['post_status'] ?? '' ) );
		// The template is meta and restored below. Here WordPress would refuse one the theme no longer has.
		$postarr['page_template'] = '';
		$columns                  = self::post_columns_only( $postarr );
		$columns['post_parent']   = wp_check_post_hierarchy_for_loops( (int) $columns['post_parent'], $post_id );
		if ( $translation ) {
			$result = self::restore_translated_row( $post_id, $columns ) ? $post_id : new WP_Error( 'undo_failed', 'its row could not be written' );
		} elseif ( $existed ) {
			$postarr['ID'] = $post_id;
			// Without this, WordPress drops the date when the live post is a draft that has none.
			$postarr['edit_date'] = '0000-00-00 00:00:00' !== ( $postarr['post_date_gmt'] ?? '' );
			$result = wp_update_post( wp_slash( $postarr ), true );
		} else {
			unset( $postarr['ID'] );
			$postarr['import_id'] = $post_id; // preserve the original ID on reinsert
			$result = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$live_id = (int) $result;
		$written = true;
		if ( ! $translation ) { // What the filters of that save changed.
			$written = self::write_columns( $wpdb->posts, 'ID', $live_id, array_intersect_key( $columns, array_flip( [ 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered', 'post_parent' ] ) ) );
			clean_post_cache( $live_id );
		}
		$i18n = $state['_volatile']['i18n'] ?? null;
		if ( ! $existed ) { // First, because Polylang swaps terms for those of the post's language.
			Cowboy_MCP_Polylang::relink( 'post', $live_id, $i18n ?? [] );
		}

		// Meta: clear current, re-add captured (values are stored serialized-raw arrays).
		// The ping queue stays as core left it (journal rows from before 1.7.5 still carry
		// it), and so do the draft-copy links (LINK_META). Generated data only goes.
		$meta = array_diff_key( (array) $state['meta'], array_flip( self::PING_META ), array_flip( self::LINK_META ), self::generated_meta( $state['meta'] ) );
		foreach ( array_keys( get_post_meta( $live_id ) ) as $k ) {
			if ( ! in_array( $k, self::PING_META, true ) && ! in_array( $k, self::LINK_META, true ) ) {
				delete_post_meta( $live_id, $k );
			}
		}
		foreach ( $meta as $k => $values ) {
			foreach ( (array) $values as $v ) {
				self::add_stored_meta( 'post', $live_id, $k, $v );
			}
		}
		if ( isset( $meta['_elementor_data'] ) ) {
			// Elementor has just noted the current user as its last editor, which decides whether it trusts the content.
			delete_post_meta( $live_id, '_elementor_data_last_editor' );
			foreach ( (array) ( $meta['_elementor_data_last_editor'] ?? [] ) as $v ) {
				add_post_meta( $live_id, '_elementor_data_last_editor', $v );
			}
		}

		// Terms: restore per-taxonomy assignments exactly. An existing post keeps its language and group, and one that is
		// re-created has them from relink() above. Otherwise they are restored like any other: from a row of 1.7.11 or
		// earlier, which holds them as terms, or to none, where Polylang gave a post without a language the default one.
		$linked = $existed || ( $i18n && Cowboy_MCP_Polylang::language( 'post', $live_id ) === $i18n['lang'] );
		foreach ( array_diff( get_object_taxonomies( $postarr['post_type'] ?? 'post' ), $linked ? self::polylang_taxonomies() : [] ) as $tax ) {
			wp_set_object_terms( $live_id, $state['terms'][ $tax ] ?? [], $tax );
		}
		clean_post_cache( $live_id );
		foreach ( $existed ? [] : ( $state['_volatile']['children'] ?? [] ) as $child ) { // Only those still where WordPress moved them to.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->posts, [ 'post_parent' => $live_id ], [ 'ID' => (int) $child, 'post_parent' => (int) $state['post']['post_parent'] ] );
			clean_post_cache( (int) $child );
		}
		self::forget_product_fields( $live_id );
		// Meta and terms are restored either way: a re-created post has none yet.
		return $written ? true : self::row_not_written( 'post', $post_id );
	}

	/**
	 * Current TEC custom-table rows for an event, volatile columns removed; the
	 * removed values land in $volatile[ table ][ row index ].
	 */
	private static function tec_rows( int $post_id, ?array &$volatile = null ): array {
		$volatile = [];
		global $wpdb;
		$out = [];
		foreach ( self::TEC_TABLES as $short => $col ) {
			$table = $wpdb->prefix . $short;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE `{$col}` = %d ORDER BY 1", $post_id ), ARRAY_A );
			$volatile[ $short ] = [];
			foreach ( $rows as $i => &$row ) {
				$volatile[ $short ][ $i ] = array_intersect_key( $row, array_flip( self::TEC_VOLATILE ) );
				$row                      = array_diff_key( $row, $volatile[ $short ][ $i ] );
			}
			unset( $row );
			$out[ $short ] = $rows;
		}
		return $out;
	}

	/** Replace an event's TEC rows with $tables (+ their captured volatile columns) verbatim (keeps occurrence ids). */
	private static function tec_write_rows( int $post_id, array $tables, array $volatile = [] ): ?WP_Error {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( self::TEC_TABLES as $short => $col ) {
			if ( ! array_key_exists( $short, $tables ) ) {
				continue;
			}
			$table = $wpdb->prefix . $short;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( false === $wpdb->delete( $table, [ $col => $post_id ], [ '%d' ] ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return new WP_Error( 'undo_failed', "Could not clear {$short} rows for event #{$post_id}: {$wpdb->last_error}" );
			}
			foreach ( $tables[ $short ] as $i => $row ) {
				$row += (array) ( $volatile[ $short ][ $i ] ?? [] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
				if ( false === $wpdb->insert( $table, $row ) ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
					return new WP_Error( 'undo_failed', "Could not restore {$short} rows for event #{$post_id}: {$wpdb->last_error}" );
				}
			}
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return null;
	}

	/**
	 * Undo for The Events Calendar events: post + meta + terms, then the event's
	 * custom-table rows verbatim, then a TEC re-sync (captured rows win if the
	 * re-sync re-keys them), then drop series created since that are now empty.
	 */
	private static function restore_tec_event( int $post_id, ?array $state ): bool|WP_Error {
		// TEC's modified-fields tracker rewrites _tribe_modified_fields on every meta
		// add/delete: left on, restoring meta stamps fresh timestamps over the captured
		// value (and adds a second row next to it). The captured value is the truth.
		add_filter( 'tribe_tracker_enabled', '__return_false', PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TEC's hook.
		add_filter( 'tribe_tracker_enabled_for_terms', '__return_false', PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- TEC's hook.
		try {
			return self::restore_tec_event_inner( $post_id, $state );
		} finally {
			remove_filter( 'tribe_tracker_enabled', '__return_false', PHP_INT_MAX );
			remove_filter( 'tribe_tracker_enabled_for_terms', '__return_false', PHP_INT_MAX );
		}
	}

	private static function restore_tec_event_inner( int $post_id, ?array $state ): bool|WP_Error {
		if ( $state === null ) {
			if ( get_post( $post_id ) && ! wp_delete_post( $post_id, true ) ) { // TEC/Pro cascade: rows + sole-member auto series
				return new WP_Error( 'undo_failed', "Could not delete event #{$post_id}." );
			}
			return true;
		}
		$ct1     = class_exists( 'Cowboy_MCP_Tools' ) && Cowboy_MCP_Tools::events_ct1_ready();
		$current = $ct1 ? array_map( 'intval', array_column( self::tec_rows( $post_id )['tec_series_relationships'] ?? [], 'series_post_id' ) ) : [];

		// Trash transitions go through core's trash API so its cascades run too:
		// wp_untrash_post() fires untrashed_post (Pro untrashes the auto series it
		// trashed with the event) and restores the post's comments; wp_trash_post()
		// is the mirror for a redo of a trash-undo. restore_post() then writes the
		// captured status/fields/meta over whatever those set.
		$live          = get_post( $post_id );
		$target_status = (string) ( $state['post']['post']['post_status'] ?? '' );
		if ( $live instanceof WP_Post && $live->post_status === 'trash' && $target_status !== 'trash' ) {
			if ( ! self::untrash_post( $post_id ) ) {
				return new WP_Error( 'undo_failed', "Could not restore event #{$post_id} from the trash." );
			}
		} elseif ( $live instanceof WP_Post && $live->post_status !== 'trash' && $target_status === 'trash' && ( ! defined( 'EMPTY_TRASH_DAYS' ) || EMPTY_TRASH_DAYS ) ) {
			if ( ! wp_trash_post( $post_id ) ) {
				return new WP_Error( 'undo_failed', "Could not move event #{$post_id} to the trash." );
			}
		}

		$restored = self::restore_post( $post_id, $state['post'] + [ '_volatile' => $state['_volatile'] ?? [] ] ); // clears every meta key, volatile ones included
		if ( ! is_wp_error( $restored ) ) {
			foreach ( (array) ( $state['_volatile']['meta'] ?? [] ) as $k => $values ) {
				foreach ( (array) $values as $v ) {
					self::add_stored_meta( 'post', $post_id, $k, $v );
				}
			}
		}
		if ( is_wp_error( $restored ) || ! $ct1 || empty( $state['tables'] ) ) {
			return $restored;
		}
		$partial = static fn( WP_Error $e, string $what ): WP_Error => new WP_Error(
			'undo_failed',
			"Partial undo of event #{$post_id}: the post, its meta and terms were restored, but {$what} " . $e->get_error_message()
		);
		$err = self::tec_write_rows( $post_id, $state['tables'], (array) ( $state['_volatile']['tables'] ?? [] ) );
		if ( $err ) {
			return $partial( $err, 'its The Events Calendar table rows were NOT (rolled back):' );
		}
		if ( function_exists( 'cowboy_mcp_events_resync' ) ) {
			$sync = cowboy_mcp_events_resync( $post_id );
			if ( is_wp_error( $sync ) ) {
				return $partial( $sync, 'after the captured The Events Calendar rows were written the re-sync failed:' );
			}
		}
		// Both sides come from the same SELECT * … ORDER BY 1 (ARRAY_A, volatile columns
		// stripped the same way), so key order and string types match exactly.
		if ( self::tec_rows( $post_id ) !== $state['tables'] ) {
			$err = self::tec_write_rows( $post_id, $state['tables'], (array) ( $state['_volatile']['tables'] ?? [] ) );
			if ( $err ) {
				return $partial( $err, 're-applying the captured The Events Calendar rows after the re-sync failed (rolled back to the re-synced rows):' );
			}
		}
		global $wpdb;
		$rel = $wpdb->prefix . 'tec_series_relationships';
		foreach ( array_diff( $current, (array) ( $state['series'] ?? [] ) ) as $sid ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$members = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$rel}` WHERE series_post_id = %d", $sid ) );
			if ( $members === 0 && get_post_type( $sid ) === 'tribe_event_series' ) {
				wp_delete_post( $sid, true );
			}
		}
		return true;
	}

	/** Re-apply captured old values row by row (wp_search_replace inverse). */
	private static function restore_db_rows( ?array $state ): bool|WP_Error {
		global $wpdb;
		$rows = $state['rows'] ?? [];
		if ( empty( $rows ) ) {
			return new WP_Error( 'undo_failed', 'No captured rows to restore.' );
		}
		$flush = false;
		foreach ( $rows as $r ) {
			// Table/column names come from our own capture code (trusted), values are data.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update( $r['table'], [ $r['col'] => $r['old'] ], [ $r['pk_col'] => $r['pk_val'] ] );
			if ( $r['table'] !== $wpdb->posts ) {
				$flush = true; // options/meta rows: direct writes bypass the object cache
			}
			if ( $updated === false ) {
				if ( $flush ) {
					wp_cache_flush();
				}
				return new WP_Error( 'undo_failed', "Row restore failed for {$r['table']} {$r['pk_col']}={$r['pk_val']}: " . $wpdb->last_error );
			}
			if ( $r['table'] === $wpdb->posts ) {
				clean_post_cache( (int) $r['pk_val'] );
			}
		}
		if ( $flush ) {
			wp_cache_flush();
		}
		return true;
	}

	/** Rewrite a file's captured bytes atomically, or delete it (null state). */
	private static function restore_file( string $relpath, ?array $state ): bool|WP_Error {
		if ( ! function_exists( 'cowboy_mcp_resolve_wp_content_path' ) ) {
			return new WP_Error( 'undo_failed', 'File helpers unavailable.' );
		}
		$full = cowboy_mcp_resolve_wp_content_path( $relpath );
		if ( is_wp_error( $full ) ) {
			return $full;
		}
		if ( $state === null ) {
			if ( file_exists( $full ) ) {
				wp_delete_file( $full );
			}
			return true;
		}
		if ( function_exists( 'cowboy_mcp_is_blocked_upload_write' ) && cowboy_mcp_is_blocked_upload_write( $full ) ) {
			return new WP_Error( 'blocked_extension', 'Refusing to restore an executable file into the uploads directory.' );
		}
		$content = base64_decode( (string) ( $state['content_b64'] ?? '' ), true );
		if ( $content === false ) {
			return new WP_Error( 'undo_failed', 'Captured file content is corrupted.' );
		}
		$dir = dirname( $full );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$tmp = $full . '.mcp_tmp_' . uniqid( '', true );
		if ( file_put_contents( $tmp, $content ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_delete_file( $tmp );
			return new WP_Error( 'undo_failed', "Could not write {$relpath}." );
		}
		// Atomic same-directory rename; same justification as wp_write_file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $full ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'undo_failed', "Atomic rename failed for {$relpath}." );
		}
		return true;
	}

	/** Restore (or recreate with the original ID) a term + term_taxonomy row + meta + object relationships. */
	private static function restore_term( string $composite, ?array $state, bool $translation = false ): bool|WP_Error {
		global $wpdb;
		[ $tax, $tid ] = array_pad( explode( ':', $composite, 2 ), 2, '' );
		$tid = (int) $tid;
		if ( $state === null ) {
			$r = wp_delete_term( $tid, $tax );
			return is_wp_error( $r ) ? $r : true;
		}
		$exists = term_exists( $tid, $tax );
		if ( ! $exists ) {
			// Recreate rows with the original IDs (wp_insert_term cannot force an id).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $wpdb->terms, $state['term'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $wpdb->term_taxonomy, $state['tt'] );
			clean_term_cache( $tid, $tax );
			Cowboy_MCP_Polylang::relink( 'term', $tid, $state['_volatile']['i18n'] ?? [] ); // Before posts get it back: Polylang refuses a term of another language.
		} else {
			$columns = [ 'name' => $state['term']['name'] ];
			if ( ! $translation ) {
				$r = wp_update_term( $tid, $tax, wp_slash( [
					'name'        => $state['term']['name'],
					'slug'        => $state['term']['slug'],
					'description' => $state['tt']['description'],
					'parent'      => (int) $state['tt']['parent'],
				] ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			} elseif ( $state['term']['slug'] !== get_term( $tid, $tax )->slug ) { // Another term may have taken it since.
				$columns['slug'] = wp_unique_term_slug( $state['term']['slug'], (object) ( $state['term'] + $state['tt'] ) );
			}
			// A translation is not saved, and the save of the edited term strips HTML: see write_columns().
			$written = self::write_columns( $wpdb->terms, 'term_id', $tid, $columns )
				&& self::write_columns( $wpdb->term_taxonomy, 'term_taxonomy_id', (int) $state['tt']['term_taxonomy_id'], [
					'description' => $state['tt']['description'],
					'parent'      => wp_check_term_hierarchy_for_loops( (int) $state['tt']['parent'], $tid, $tax ),
				] );
			clean_term_cache( $tid, $tax );
			if ( ! $written && $translation ) {
				return new WP_Error( 'undo_failed', 'its row could not be written' );
			}
		}
		foreach ( array_keys( get_term_meta( $tid ) ) as $k ) {
			delete_term_meta( $tid, $k );
		}
		foreach ( $state['meta'] as $k => $values ) {
			foreach ( (array) $values as $v ) {
				self::add_stored_meta( 'term', $tid, $k, $v );
			}
		}
		$only      = $exists ? [] : array_flip( $state['_volatile']['only'] ?? [] );
		$stand_ins = $only ? self::stand_in_terms( $tax ) : [];
		foreach ( $state['objects'] ?? [] as $object_id ) { // A translation's row has none.
			$now     = isset( $only[ $object_id ] ) ? wp_get_object_terms( (int) $object_id, $tax, [ 'fields' => 'ids', 'lang' => '' ] ) : [];
			$replace = is_array( $now ) && 1 === count( $now ) && in_array( (int) $now[0], $stand_ins, true );
			wp_set_object_terms( (int) $object_id, [ $tid ], $tax, ! $replace );
		}
		$children = $exists ? [] : ( $state['_volatile']['children'] ?? [] );
		foreach ( $children as $child ) { // Only those still where WordPress moved them to.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->term_taxonomy, [ 'parent' => $tid ], [ 'term_id' => (int) $child, 'taxonomy' => $tax, 'parent' => (int) $state['tt']['parent'] ] );
		}
		clean_term_cache( [ $tid, ...$children ], $tax );
		return ( $written ?? true ) ? true : self::row_not_written( 'term', $tid );
	}

	/** Restore (or recreate with the original ID) a comment row + meta. Null state = delete. */
	private static function restore_comment( int $cid, ?array $state ): bool|WP_Error {
		global $wpdb;
		if ( $state === null ) {
			return wp_delete_comment( $cid, true ) ? true : new WP_Error( 'undo_failed', "Could not delete comment #{$cid}." );
		}
		if ( get_comment( $cid ) ) {
			$row = $state['comment'];
			$row['comment_ID'] = $cid;
			wp_update_comment( wp_slash( $row ) );
		} else {
			$row = array_intersect_key( (array) $state['comment'], array_flip( self::COMMENT_COLUMNS ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( ! $wpdb->insert( $wpdb->comments, $row ) ) {
				return new WP_Error( 'undo_failed', "Could not reinsert comment #{$cid}." );
			}
			wp_update_comment_count( (int) $row['comment_post_ID'] );
		}
		foreach ( array_keys( get_comment_meta( $cid ) ) as $k ) {
			delete_comment_meta( $cid, $k );
		}
		foreach ( $state['meta'] as $k => $values ) {
			foreach ( (array) $values as $v ) {
				self::add_stored_meta( 'comment', $cid, $k, $v );
			}
		}
		clean_comment_cache( $cid );
		return true;
	}

	/** Recreate a deleted user with the original ID + all usermeta. */
	/**
	 * Real columns of {$wpdb->posts}. get_post( …, ARRAY_A ) also returns derived
	 * fields (filter, ancestors, page_template, post_category, tags_input) that are
	 * NOT columns, so a raw $wpdb->insert() of that array fails with
	 * "Unknown column 'filter'". Capture and restore both filter through this.
	 */
	public const POST_COLUMNS = [
		'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title',
		'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password',
		'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt',
		'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type',
		'post_mime_type', 'comment_count',
	];

	/** Reduce a get_post( ARRAY_A ) array to insertable wp_posts columns. */
	public static function post_columns_only( array $post ): array {
		return array_intersect_key( $post, array_flip( self::POST_COLUMNS ) );
	}

	/** Move a deleted attachment's files back and reinsert its post row. */
	private static function restore_media_file( int $attachment_id, ?array $state ): bool|WP_Error {
		global $wpdb;
		if ( $state === null ) {
			return new WP_Error( 'undo_unsupported', 'No captured attachment state.' );
		}
		if ( get_post( $attachment_id ) ) {
			return new WP_Error( 'undo_conflict', "Post #{$attachment_id} already exists; cannot restore the attachment over it." );
		}

		$base  = wp_upload_dir()['basedir'] ?? '';
		$trash = (string) ( $state['trash_dir'] ?? '' );
		$treal = $trash !== '' ? realpath( $trash ) : false;
		if ( $base === '' || $treal === false ) {
			return new WP_Error( 'undo_failed', 'The trashed files for this attachment are no longer on disk (pruned or removed).' );
		}
		// Contain the journaled paths: the trash dir must be ours, and every file a plain
		// relative path, so a damaged journal row can never move files elsewhere.
		$trash_root = self::trash_dir();
		$troot      = is_wp_error( $trash_root ) ? false : realpath( $trash_root );
		if ( false === $troot || ! str_starts_with( $treal . '/', $troot . '/' ) ) {
			return new WP_Error( 'undo_failed', 'The journaled trash location is outside the media trash.' );
		}
		foreach ( (array) ( $state['files'] ?? [] ) as $rel ) {
			if ( ! is_string( $rel ) || '' === $rel || str_contains( $rel, '..' ) || str_contains( $rel, "\0" ) || str_starts_with( $rel, '/' ) || str_contains( $rel, '\\' ) ) {
				return new WP_Error( 'undo_failed', 'The journaled file list is not a list of uploads paths.' );
			}
		}

		$moved = [];
		foreach ( (array) ( $state['files'] ?? [] ) as $rel ) {
			$from = $treal . '/' . $rel;
			$to   = $base . '/' . $rel;
			if ( ! is_file( $from ) ) {
				continue;
			}
			if ( file_exists( $to ) ) {
				// Roll back the moves already done so undo is all-or-nothing.
				foreach ( $moved as list( $undo_from, $undo_to ) ) {
					@rename( $undo_to, $undo_from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- rollback of a partial restore; WP_Filesystem requires wp-admin includes (hard invariant)
				}
				return new WP_Error( 'undo_conflict', "A file already exists at {$rel}; refusing to overwrite it." );
			}
			wp_mkdir_p( dirname( $to ) );
			if ( ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic move out of the trash dir; WP_Filesystem requires wp-admin includes (hard invariant)
				foreach ( $moved as list( $undo_from, $undo_to ) ) {
					@rename( $undo_to, $undo_from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- rollback of a partial restore
				}
				return new WP_Error( 'undo_failed', "Could not move {$rel} back into the uploads directory." );
			}
			$moved[] = [ $from, $to ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( ! $wpdb->insert( $wpdb->posts, self::post_columns_only( (array) $state['post'] ) ) ) {
			// Put the files back in the trash so the undo is all-or-nothing rather
			// than leaving orphaned files in uploads with no attachment row.
			foreach ( array_reverse( $moved ) as list( $trash_path, $live_path ) ) {
				@rename( $live_path, $trash_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- re-trash after a failed row insert so undo is all-or-nothing
			}
			return new WP_Error( 'undo_failed', "Could not reinsert attachment #{$attachment_id}." );
		}
		Cowboy_MCP_Polylang::relink( 'post', $attachment_id, $state['_volatile']['i18n'] ?? [] );
		foreach ( (array) ( $state['meta'] ?? [] ) as $key => $values ) {
			foreach ( (array) $values as $value ) {
				self::add_stored_meta( 'post', $attachment_id, $key, $value );
			}
		}

		// Re-link the references wp_delete_attachment() tore down. Without this the
		// image comes back but every post that used it as a featured image stays
		// blank, which reads as a successful undo while the site is still wrong.
		$refs = (array) ( $state['references'] ?? [] );
		foreach ( (array) ( $refs['thumbnail_post_ids'] ?? [] ) as $post_id ) {
			if ( get_post( (int) $post_id ) ) {
				update_post_meta( (int) $post_id, '_thumbnail_id', $attachment_id );
			}
		}
		// WordPress 7.2+ crop lineage: point the edited copies back at their original.
		foreach ( (array) ( $refs['edited_copy_ids'] ?? [] ) as $copy_id ) {
			if ( get_post_type( (int) $copy_id ) === 'attachment' ) {
				update_post_meta( (int) $copy_id, '_wp_attachment_edit_root_id', $attachment_id );
			}
		}
		if ( ! empty( $refs['site_icon'] ) ) {
			update_option( 'site_icon', $attachment_id );
		}
		if ( ! empty( $refs['custom_logo'] ) ) {
			set_theme_mod( 'custom_logo', $attachment_id );
		}

		clean_post_cache( $attachment_id );
		return true;
	}

	/** What plugins store on a menu item: every value as it is in the database, by key. */
	private static function menu_item_meta( int $item_id ): array {
		return array_diff_key( get_post_meta( $item_id ) ?: [], array_flip( self::MENU_ITEM_META ) );
	}

	/** Whether a menu's state is from a release that did not capture what plugins store on its items. */
	private static function menu_meta_unknown( string $type, ?array $state ): bool {
		return 'menu' === $type && ! empty( $state['items'] ) && empty( $state['_volatile']['item_meta'] );
	}

	/** A menu as those releases captured it. */
	private static function without_item_meta( ?array $state ): ?array {
		foreach ( $state['items'] ?? [] as $i => $item ) {
			unset( $state['items'][ $i ]['meta'] );
		}
		return $state;
	}

	/**
	 * Whether a menu is as a change made with one of those releases left it. What plugins store on its items may have
	 * changed since: the row can't tell, and restore_menu() keeps it. That goes by the ids of the live items, so
	 * left_by_own_undo() must not use this: after an undo the items have other ids.
	 */
	private static function old_menu_matches( array $row, ?array $live ): bool {
		return 'menu' === $row['object_type'] && is_array( $row['before_state'] ) && empty( $row['before_state']['_volatile']['item_meta'] )
			&& hash_equals( (string) $row['after_hash'], self::state_hash( self::without_item_meta( $live ) ) );
	}

	/** Give a new menu item exactly this meta, instead of what plugins stored on it while it was saved. */
	private static function restore_menu_item_meta( int $item_id, array $meta ): void {
		global $wpdb;
		foreach ( array_keys( self::menu_item_meta( $item_id ) ) as $key ) {
			delete_post_meta( $item_id, wp_slash( (string) $key ) );
		}
		foreach ( $meta as $key => $values ) {
			foreach ( $values as $value ) { // Past add_post_meta(), whose filters may change a value.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $item_id, 'meta_key' => (string) $key, 'meta_value' => $value ] );
			}
		}
		wp_cache_delete( $item_id, 'post_meta' );
	}

	/**
	 * Restore a classic nav menu. Null state deletes it (undo of a create).
	 * A missing menu is re-created, which yields a NEW term_id — the same
	 * constraint restore_wc_object() carries, surfaced in undo()'s note.
	 */
	private static function restore_menu( int $menu_id, ?array $state ): bool|WP_Error {
		if ( $state === null ) {
			if ( ! wp_get_nav_menu_object( $menu_id ) ) {
				return true; // already gone; undo is idempotent
			}
			$deleted = wp_delete_nav_menu( $menu_id );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
			return $deleted !== false ? true : new WP_Error( 'undo_failed', "Could not delete menu #{$menu_id}." );
		}

		if ( ! function_exists( 'cowboy_mcp_menu_item_args' ) ) {
			return new WP_Error( 'undo_unsupported', 'Menu tools are unavailable; cannot restore menu items.' );
		}

		$target_id = $menu_id;
		if ( ! wp_get_nav_menu_object( $menu_id ) ) {
			$created = wp_create_nav_menu( $state['menu']['name'] );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$target_id = (int) $created;
		} else {
			$updated = wp_update_nav_menu_object( $menu_id, [ 'menu-name' => $state['menu']['name'] ] );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		$kept = []; // What plugins store on the live items, for a state that does not know it.
		self::$written_id = $target_id;
		foreach ( wp_get_nav_menu_items( $target_id ) ?: [] as $existing ) {
			if ( self::menu_meta_unknown( 'menu', $state ) ) {
				$kept[ (int) $existing->db_id ] ??= self::menu_item_meta( (int) $existing->db_id );
			}
			wp_delete_post( (int) $existing->db_id, true );
		}

		// Parents must exist before their children, and menu_order does not
		// guarantee that ordering. Create what we can each pass until no further
		// progress is possible; anything left over was orphaned.
		$pending = $state['items'];
		usort( $pending, static fn( $x, $y ) => $x['order'] <=> $y['order'] );
		$id_map   = [];
		$position = 0;
		$guard    = 0;
		while ( $pending && $guard++ < 50 ) {
			$deferred = [];
			foreach ( $pending as $row ) {
				$old_parent = (int) $row['parent'];
				if ( $old_parent !== 0 && ! isset( $id_map[ $old_parent ] ) ) {
					$deferred[] = $row;
					continue;
				}
				$new_id = wp_update_nav_menu_item(
					$target_id,
					0,
					cowboy_mcp_menu_item_args( $row, $old_parent === 0 ? 0 : (int) $id_map[ $old_parent ], ++$position )
				);
				if ( ! is_wp_error( $new_id ) ) {
					$id_map[ (int) $row['db_id'] ] = (int) $new_id;
					if ( ! self::menu_meta_unknown( 'menu', $state ) ) {
						self::restore_menu_item_meta( (int) $new_id, $row['meta'] ?? [] );
					} elseif ( ! empty( $kept[ (int) $row['db_id'] ] ) ) {
						self::restore_menu_item_meta( (int) $new_id, $kept[ (int) $row['db_id'] ] );
					}
				}
			}
			if ( count( $deferred ) === count( $pending ) ) {
				break; // orphaned items reference a parent that never existed
			}
			$pending = $deferred;
		}

		$locations = self::menu_locations();
		foreach ( $locations as $location => $held_by ) {
			if ( (int) $held_by === $target_id ) {
				$locations[ $location ] = 0;
			}
		}
		foreach ( (array) $state['locations'] as $location ) {
			$locations[ $location ] = $target_id;
		}
		set_theme_mod( 'nav_menu_locations', $locations );

		return true;
	}

	/** Location => menu id as the theme stores it. In wp-admin, Polylang adds the menus of other languages to what WordPress reports. */
	public static function menu_locations(): array {
		$stored = get_theme_mods()['nav_menu_locations'] ?? null;
		return is_array( $stored ) ? array_map( 'intval', $stored ) : [];
	}

	/**
	 * After the undo of a menu: the theme locations the change had taken from other menus go back to them. One that was
	 * given to yet another menu since stays there. Rows of 1.7.11 and earlier don't know who held them.
	 *
	 * @param ?array $live The menu just before the undo.
	 * @return ?string What could not be given back.
	 */
	private static function give_back_locations( array $row, ?array $live ): ?string {
		$held      = $row['held'] ?? $row['before_state']['_volatile']['held'] ?? [];
		$locations = self::menu_locations();
		$back      = $gone = [];
		foreach ( array_diff( $live['locations'] ?? [], $row['before_state']['locations'] ?? [] ) as $location ) {
			$menu = (int) ( $held[ $location ] ?? 0 );
			if ( ! $menu || ! empty( $locations[ $location ] ) ) {
				continue;
			}
			if ( wp_get_nav_menu_object( $menu ) ) {
				$back[ $location ] = $menu;
			} else {
				$gone[] = $location;
			}
		}
		if ( $back ) {
			set_theme_mod( 'nav_menu_locations', $back + $locations );
		}
		return $gone ? 'The menu that was at theme location ' . implode( ', ', $gone ) . ' before the change no longer exists, so no menu is there now.' : null;
	}

	/**
	 * What WordPress changes on other objects when this one is deleted for good, added to its state: it moves the
	 * children up (and files attached to a post), and gives posts whose only term this was the default one.
	 */
	private static function with_dependents( string $type, string $id, ?array $state ): ?array {
		global $wpdb;
		if ( isset( $state['post']['post_type'] ) && 'post' === $type ) {
			$pages = is_post_type_hierarchical( $state['post']['post_type'] ) ? $state['post']['post_type'] : 'attachment';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$children = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_parent = %d AND post_type IN (%s, %s)', $wpdb->posts, (int) $id, $pages, 'attachment' ) );
		} elseif ( isset( $state['tt'] ) && 'term' === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$children = $wpdb->get_col( $wpdb->prepare( 'SELECT term_id FROM %i WHERE parent = %d AND taxonomy = %s', $wpdb->term_taxonomy, (int) $state['tt']['term_id'], $state['tt']['taxonomy'] ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$only = $wpdb->get_col( $wpdb->prepare( 'SELECT r.object_id FROM %i r WHERE r.term_taxonomy_id = %d AND NOT EXISTS ( SELECT 1 FROM %i o JOIN %i t ON t.term_taxonomy_id = o.term_taxonomy_id WHERE o.object_id = r.object_id AND t.taxonomy = %s AND o.term_taxonomy_id <> r.term_taxonomy_id )', $wpdb->term_relationships, (int) $state['tt']['term_taxonomy_id'], $wpdb->term_relationships, $wpdb->term_taxonomy, $state['tt']['taxonomy'] ) );
		}
		if ( 'user' === $type && isset( $state['user'] ) && function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders( [ 'customer_id' => (int) $id, 'limit' => -1, 'return' => 'ids' ] );
			if ( $orders ) {
				$state['_volatile']['orders'] = array_map( 'intval', $orders );
			}
		}
		if ( 'wc_object' === $type && $state && str_starts_with( $id, 'product:' ) ) {
			$state['_volatile']['lost'] = self::lost_with_product( (int) substr( $id, 8 ) );
		}
		if ( ! empty( $children ) ) {
			$state['_volatile']['children'] = array_map( 'intval', $children );
		}
		if ( ! empty( $only ) ) {
			$state['_volatile']['only'] = array_map( 'intval', $only );
		}
		return $state;
	}

	/** What goes with a product that is deleted for good, and no undo brings back: "3 variations and 2 reviews". */
	public static function lost_with_product( int $id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$variations = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_parent = %d AND post_type = 'product_variation'", $wpdb->posts, $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$reviews = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE comment_post_ID = %d', $wpdb->comments, $id ) );
		return implode( ' and ', array_filter( [
			$variations ? $variations . ( 1 === $variations ? ' variation' : ' variations' ) : '',
			$reviews ? $reviews . ( 1 === $reviews ? ' review' : ' reviews' ) : '',
		] ) );
	}

	/** The terms WordPress gives an object that would have none, in every language. */
	private static function stand_in_terms( string $taxonomy ): array {
		$default = (int) ( get_option( "default_{$taxonomy}" ) ?: get_option( "default_term_{$taxonomy}" ) );
		return $default ? [ $default, ...array_values( Cowboy_MCP_Polylang::group( 'term', $default ) ) ] : [];
	}

	private static function restore_user( int $uid, ?array $state ): bool|WP_Error {
		global $wpdb;

		// ── Undo of a creation → remove the user again. ──
		if ( $state === null ) {
			if ( ! get_user_by( 'id', $uid ) ) {
				return true; // already gone; undo is idempotent
			}
			if ( $uid === get_current_user_id() ) {
				return new WP_Error( 'undo_conflict', "User #{$uid} is the currently authenticated user and cannot be removed." );
			}
			$user = get_userdata( $uid );
			if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
				$admins = get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 2 ] );
				if ( count( $admins ) <= 1 ) {
					return new WP_Error( 'undo_conflict', 'Undoing this creation would delete the last administrator.' );
				}
			}
			// Multisite: the creation made a network account, so its undo deletes the account —
			// but only while nothing outside this site depends on it.
			if ( is_multisite() ) {
				$elsewhere = array_diff( array_keys( get_blogs_of_user( $uid, true ) ), [ get_current_blog_id() ] );
				if ( $elsewhere || is_super_admin( $uid ) ) {
					return new WP_Error( 'undo_conflict', "User #{$uid} has since been added to another site in the network or made a super admin; undoing the creation would delete the account everywhere. Remove them from this site with wp_delete_user instead." );
				}
			}
			return Cowboy_MCP_Compat::delete_user( $uid, null, true )
				? true
				: new WP_Error( 'undo_failed', "Could not remove user #{$uid}." );
		}

		// ── Undo of a deletion → reinsert the row verbatim. ──
		if ( ! get_user_by( 'id', $uid ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( ! $wpdb->insert( $wpdb->users, $state['user'] ) ) {
				return new WP_Error( 'undo_failed', "Could not reinsert user #{$uid}." );
			}
			foreach ( $state['meta'] as $k => $values ) {
				foreach ( (array) $values as $v ) {
					self::add_stored_meta( 'user', $uid, $k, $v );
				}
			}
			clean_user_cache( $uid );
			self::orders_back( $uid, $state );
			return true;
		}

		// ── Undo of an update → restore columns, then reconcile captured meta. ──
		$columns = $state['user'];
		unset( $columns['ID'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( $wpdb->users, $columns, [ 'ID' => $uid ] );

		// session_tokens is deliberately excluded from snapshot(): restoring stale
		// sessions is wrong, and DELETING the live blob would log every user on the
		// site out the moment someone undoes a profile edit. Everything else is
		// reconciled — captured keys are rewritten, and keys that appeared after the
		// capture are removed so the undo is a true inverse.
		$skip     = [ 'session_tokens' ];
		$captured = array_keys( (array) $state['meta'] );
		$current  = array_keys( (array) get_user_meta( $uid ) );
		foreach ( array_diff( $current, $captured, $skip ) as $stale_key ) {
			delete_user_meta( $uid, $stale_key );
		}
		foreach ( $state['meta'] as $k => $values ) {
			if ( in_array( $k, $skip, true ) ) {
				continue;
			}
			delete_user_meta( $uid, $k );
			foreach ( (array) $values as $v ) {
				self::add_stored_meta( 'user', $uid, $k, $v );
			}
		}
		clean_user_cache( $uid );
		self::orders_back( $uid, $state ); // On a multisite, a deletion only takes the user off this site.
		return true;
	}

	/** WooCommerce makes the orders of a deleted user a guest's. Those that still are go back to the restored one. */
	private static function orders_back( int $uid, array $state ): void {
		$orders = function_exists( 'wc_get_order' ) ? ( $state['_volatile']['orders'] ?? [] ) : [];
		foreach ( $orders as $order_id ) {
			clean_post_cache( (int) $order_id );
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof WC_Order && ! $order->get_customer_id() ) {
				$order->set_customer_id( $uid );
				$order->save();
			}
		}
		if ( $orders ) { // Saving an order can count as a visit of its customer.
			delete_user_meta( $uid, 'wc_last_active' );
			foreach ( (array) ( $state['meta']['wc_last_active'] ?? [] ) as $v ) {
				self::add_stored_meta( 'user', $uid, 'wc_last_active', $v );
			}
		}
	}

	/**
	 * Captured fields as WooCommerce's setters want them. set_attributes() drops everything but objects, so a product would
	 * lose its attributes; set_downloads() gives a file without a download_id a new one, and buyers have the old one.
	 */
	private static function wc_setter_values( array $data ): array {
		foreach ( (array) ( $data['attributes'] ?? [] ) as $key => $value ) {
			if ( is_array( $value ) && isset( $value['name'] ) ) { // Those of a variation are plain texts.
				$attribute = new WC_Product_Attribute();
				$attribute->set_id( $value['id'] ?? 0 );
				$attribute->set_name( $value['name'] );
				$attribute->set_options( (array) ( $value['options'] ?? [] ) );
				$attribute->set_position( $value['position'] ?? 0 );
				$attribute->set_visible( $value['visible'] ?? false );
				$attribute->set_variation( $value['variation'] ?? false );
				if ( is_callable( [ $attribute, 'set_extra_data' ] ) ) { // WooCommerce 10.6: what a plugin keeps on it.
					foreach ( array_diff_key( $value, $attribute->get_data() ) as $extra => $kept ) {
						$attribute->set_extra_data( (string) $extra, $kept );
					}
				}
				$data['attributes'][ $key ] = $attribute;
			}
		}
		foreach ( (array) ( $data['downloads'] ?? [] ) as $key => $value ) {
			if ( is_array( $value ) && ! empty( $value['id'] ) ) {
				$data['downloads'][ $key ]['download_id'] = $value['id'];
			}
		}
		return $data;
	}

	/**
	 * Runs $fn with WooCommerce's stock hooks for orders off. Coming out of the trash is no reason to move stock, but the
	 * hooks see a new status, and would take stock for an order that never took any (an imported one, for example).
	 */
	private static function without_order_stock( callable $fn ): mixed {
		$off = [];
		foreach ( [
			'wc_maybe_reduce_stock_levels'   => [ 'processing', 'on-hold', 'completed' ],
			'wc_maybe_increase_stock_levels' => [ 'pending', 'cancelled', 'failed' ],
		] as $callback => $statuses ) {
			foreach ( $statuses as $status ) {
				$hook     = "woocommerce_order_status_$status";
				$priority = has_action( $hook, $callback );
				if ( false !== $priority ) {
					remove_action( $hook, $callback, $priority );
					$off[] = [ $hook, $callback, $priority ];
				}
			}
		}
		try {
			return $fn();
		} finally {
			foreach ( $off as $action ) {
				add_action( ...$action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce's hooks.
			}
		}
	}

	/**
	 * Runs $fn, the save of an order, so that WooCommerce takes back only the stock the order held when $data was captured.
	 * By itself it takes what was ordered, also for an order that never took any or had some of it restocked by a refund.
	 */
	private static function with_held_stock( int $order_id, array $data, callable $fn ): mixed {
		$held = []; // Item id => pieces. An item that was added since is not in here and is left to WooCommerce.
		foreach ( (array) ( $data['line_items'] ?? [] ) as $item ) {
			$notes = array_column( $item['meta_data'] ?? [], 'value', 'key' );
			$held[ (int) ( $item['id'] ?? 0 ) ] = wc_stock_amount( $notes['_reduced_stock'] ?? 0 );
		}
		// Other orders can be saved by hooks meanwhile, so each filter looks at the order or the item.
		$ours = static fn( $order ) => $order instanceof WC_Order && $order->get_id() === $order_id;
		// An item without a product is passed over. A quantity of 0 would still leave a note, and could mail "low in stock".
		$product = static fn( $product, $item ) => 0 == ( $held[ $item->get_id() ] ?? 1 ) ? false : $product;
		$filters = [
			[ 'woocommerce_payment_complete_reduce_order_stock', static fn( $take, $id = 0 ) => $take && ( (int) $id !== $order_id || ! empty( $data['order_stock_reduced'] ) ) ],
			[ 'woocommerce_order_item_quantity', static fn( $quantity, $order, $item ) => $held[ $item->get_id() ] ?? $quantity ],
			// Only between these two, while WooCommerce goes through the items: mails need the product.
			[ 'woocommerce_can_reduce_order_stock', static function ( $can, $order = null ) use ( $ours, $product ) {
				if ( $can && $ours( $order ) ) {
					add_filter( 'woocommerce_order_item_product', $product, PHP_INT_MAX, 2 );
				}
				return $can;
			} ],
			[ 'woocommerce_reduce_order_stock', static function ( $order ) use ( $ours, $product ) {
				if ( $ours( $order ) ) {
					remove_filter( 'woocommerce_order_item_product', $product, PHP_INT_MAX );
				}
			} ],
		];
		foreach ( $filters as [ $hook, $filter ] ) {
			add_filter( $hook, $filter, PHP_INT_MAX, 3 );
		}
		try {
			return $fn();
		} finally {
			foreach ( [ ...$filters, [ 'woocommerce_order_item_product', $product ] ] as [ $hook, $filter ] ) {
				remove_filter( $hook, $filter, PHP_INT_MAX );
			}
		}
	}

	/**
	 * Before an order is deleted: the stock its items still hold, and its coupon uses. WooCommerce itself takes back only
	 * the sales then. Not by way of a cancellation or the trash: the first sends mails, the second can be switched off.
	 */
	private static function order_gives_back( WC_Order $order ): void {
		wc_increase_stock_levels( $order ); // By each item's own note, so nothing for an order that took none.
		$leaves = static fn( $statuses ) => [ ...(array) $statuses, $order->get_status() ];
		add_filter( 'woocommerce_update_coupon_usage_invalid_statuses', $leaves );
		try {
			wc_update_coupon_usage_counts( $order->get_id() );
		} finally {
			remove_filter( 'woocommerce_update_coupon_usage_invalid_statuses', $leaves );
		}
	}

	/** Whether a WooCommerce object is there, and in the trash. Null: it is not there, or it is of a kind without a trash. */
	private static function wc_trashed( string $kind, int $id ): ?bool {
		$obj = 'customer' === $kind ? null : self::wc_get_object( $kind, $id );
		if ( ! $obj || ! $obj->get_id() ) {
			return null;
		}
		return 'trash' === ( 'order' === $kind ? $obj->get_status() : get_post_status( $id ) ); // An order need not be a post.
	}

	/** Restore (or recreate with a NEW id) a WooCommerce object. Null state = delete. */
	private static function restore_wc_object( string $composite, ?array $state ): bool|WP_Error {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'undo_unsupported', 'WooCommerce is not active.' );
		}
		[ $kind, $oid ] = array_pad( explode( ':', $composite, 2 ), 2, '' );
		$oid = (int) $oid;
		if ( $state === null ) {
			$obj = self::wc_get_object( $kind, $oid );
			if ( 'customer' === $kind ) { // WooCommerce deletes it with a function that only wp-admin has.
				return self::restore_user( $oid, null );
			}
			if ( $obj && $obj->get_id() ) {
				if ( $obj instanceof WC_Order ) {
					self::order_gives_back( $obj );
				}
				$obj->delete( true );
				if ( $obj instanceof WC_Order ) {
					wc_delete_shop_order_transients( $obj ); // The customer's totals, stored again meanwhile.
				}
			}
			return true;
		}
		// In and out of the trash the way WooCommerce does it, so that variations, refunds, comments and sales counts go along
		// and no customer gets a mail about an old order (since WooCommerce 10.9). It goes in last: saving a variable product
		// without its variations would make it out of stock.
		$status   = (string) ( $state['data']['status'] ?? '' );
		$trashed  = self::wc_trashed( $kind, $oid );
		$to_trash = false === $trashed && 'trash' === $status && ( ! defined( 'EMPTY_TRASH_DAYS' ) || EMPTY_TRASH_DAYS ); // Without a trash it would be deleted.
		if ( $trashed && '' !== $status && 'trash' !== $status ) {
			if ( 'order' === $kind ) {
				$order = self::wc_get_object( $kind, $oid );
				is_callable( [ $order, 'untrash' ] ) && self::without_order_stock( [ $order, 'untrash' ] );
			} else {
				self::untrash_post( $oid, array_map( 'intval', (array) ( $state['_volatile']['trashed_variations'] ?? [] ) ) );
			}
		}
		if ( 'customer' !== $kind ) { // Its id is that of a user.
			self::comments_out_of_trash( $oid, $status ); // Only when that did not work.
		}
		$obj = self::wc_get_object( $kind, $oid );
		if ( ! $obj || ! $obj->get_id() ) {
			// Recreate: WC data stores cannot force an id → NEW id, flagged in undo() note.
			$class = $state['class'];
			if ( ! class_exists( $class ) ) {
				return new WP_Error( 'undo_failed', "Class {$class} unavailable." );
			}
			$obj = new $class();
		}
		$data = $state['data'];
		$meta = $data['meta_data'] ?? null;
		unset( $data['id'], $data['meta_data'] );
		if ( $to_trash ) {
			unset( $data['status'], $data['slug'] ); // The move changes both.
		}
		$in_trash = 'order' === $kind && $trashed && self::wc_trashed( $kind, $oid ); // Still: WooCommerce could not take it out.
		if ( 'order' === $kind ) {
			// WooCommerce's to write: written here first, they would tell its status hooks that the work is already done.
			$data = array_diff_key( $data, array_flip( self::WC_ORDER_BOOKKEEPING ) );
		}
		foreach ( [ 'billing', 'shipping' ] as $address ) { // A customer has a setter for each field only.
			if ( is_array( $data[ $address ] ?? null ) && ! is_callable( [ $obj, "set_$address" ] ) ) {
				foreach ( $data[ $address ] as $field => $value ) {
					$data[ "{$address}_{$field}" ] = $value;
				}
			}
		}
		if ( isset( $data['attributes'] ) && wp_json_encode( $data['attributes'] ) === wp_json_encode( self::wc_clean_data( $obj->get_data() )['attributes'] ?? null ) ) {
			unset( $data['attributes'] ); // As they are: a plugin can keep data on them that only it reads.
		}
		$obj->set_props( self::wc_setter_values( $data ) );
		foreach ( self::WC_CAN_BE_EMPTY as $prop ) {
			if ( array_key_exists( $prop, $data ) && null === $data[ $prop ] && is_callable( [ $obj, "set_$prop" ] ) ) {
				$obj->{"set_$prop"}( null );
			}
		}
		if ( array_key_exists( 'stock_quantity', $data ) && null === $data['stock_quantity'] && is_callable( [ $obj, 'set_stock_quantity' ] ) ) {
			$obj->set_stock_quantity( '' ); // It would store null as 0.
		}
		if ( is_array( $meta ) ) {
			$noted = $to_trash ? array_flip( self::TRASH_META ) : []; // The move writes them.
			$rows  = []; // key => ids of its rows, so that each value goes back into its own row
			foreach ( $obj->get_meta_data() as $m ) {
				$rows[ $m->key ][] = $m->id;
			}
			foreach ( $meta as $m ) {
				if ( ! isset( $m['key'] ) || '_edit_lock' === $m['key'] || isset( $noted[ $m['key'] ] ) ) {
					continue;
				}
				$row = empty( $rows[ $m['key'] ] ) ? 0 : array_shift( $rows[ $m['key'] ] );
				if ( $row ) {
					$obj->update_meta_data( $m['key'], $m['value'] ?? '', $row );
				} else {
					$obj->add_meta_data( $m['key'], $m['value'] ?? '' );
				}
			}
			foreach ( array_diff_key( $rows, array_flip( self::LINK_META ), [ '_edit_lock' => 1 ] ) as $added ) {
				foreach ( $added as $row ) {
					$obj->delete_meta_data_by_mid( $row );
				}
			}
		}
		if ( $in_trash ) {
			self::without_order_stock( [ $obj, 'save' ] );
		} elseif ( 'order' === $kind ) {
			self::with_held_stock( $oid, $state['data'], [ $obj, 'save' ] );
		} else {
			$obj->save();
		}
		if ( $to_trash ) {
			$obj = self::wc_get_object( $kind, $oid );
			if ( ! $obj || ! $obj->delete( false ) ) {
				return new WP_Error( 'undo_failed', "Could not move {$kind} #{$oid} to the trash." );
			}
			// The move noted the status and slug it had just now; those from before the trash are what it goes back to.
			$was = array_intersect_key( array_column( $meta ?? [], 'value', 'key' ), [ '_wp_trash_meta_status' => 1, '_wp_desired_post_slug' => 1 ] );
			$obj = $was ? self::wc_get_object( $kind, $oid ) : null;
			if ( $obj ) {
				foreach ( $was as $key => $value ) {
					$obj->update_meta_data( $key, $value );
				}
				$obj->save_meta_data();
			}
		}
		self::$written_id = $obj ? (int) $obj->get_id() : $oid;
		return true;
	}

	/** Current values of captured db_rows, for conflict hashing. */
	private static function db_rows_current_values( array $rows ): array {
		global $wpdb;
		$values = [];
		foreach ( $rows as $r ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$values[] = $wpdb->get_var( $wpdb->prepare( "SELECT {$r['col']} FROM %i WHERE {$r['pk_col']} = %s", $r['table'], $r['pk_val'] ) );
		}
		return $values;
	}

	/* ── Undo engine ───────────────────────────────────────── */

	/** Whether a journaled object is an order or a refund. */
	private static function is_order( string $type, string $id ): bool {
		return 'wc_object' === $type && str_starts_with( $id, 'order:' );
	}

	/** "order" or "refund", for messages. */
	private static function order_or_refund( array $state ): string {
		return is_a( (string) ( $state['class'] ?? '' ), 'WC_Order_Refund', true ) ? 'refund' : 'order';
	}

	/** Why the permanent deletion of an order can't be undone: the journal has no line items, and WooCommerce mails the customer about the "new" order. */
	private static function order_deleted( array $state ): string {
		return 'This ' . self::order_or_refund( $state ) . " was deleted permanently and can't be rebuilt: the change history does not hold its items. Only a database checkpoint from before the deletion has it.";
	}

	public static function undo( int $change_id, bool $force = false, string $actor = 'mcp' ): array|WP_Error {
		$undo = static fn() => self::undo_row( $change_id, $force, $actor );
		$row  = self::get_row( $change_id );
		$type = $row['object_type'] ?? '';
		if ( 'option' === $type ) {
			return Cowboy_MCP_Polylang::with_option( (string) $row['object_id'], $undo );
		}
		if ( 'i18n_strings' === $type && Cowboy_MCP_Polylang::active() ) {
			// A row holds all texts of the language: none may be saved between the conflict check and the restore.
			Cowboy_MCP_Tools::boot_domains();
			return cowboy_mcp_i18n_strings_locked( $undo );
		}
		return $undo();
	}

	/** What undo() would refuse, or the change it would undo. Nothing is written. */
	public static function undo_plan( int $change_id, bool $force = false, string $actor = 'mcp' ): array|WP_Error {
		return self::undo_row( $change_id, $force, $actor, true );
	}

	private static function undo_row( int $change_id, bool $force, string $actor, bool $plan = false ): array|WP_Error {
		global $wpdb;
		$row = self::get_row( $change_id );
		if ( $row === null ) {
			return new WP_Error( 'not_found', "Change #{$change_id} not found in the undo journal." );
		}
		if ( $row['status'] === self::STATUS_UNDONE ) {
			return new WP_Error( 'already_undone', "Change #{$change_id} was already undone (by {$row['undone_by']} at {$row['undone_at']})." );
		}
		if ( $row['status'] === self::STATUS_NOT_UNDOABLE ) {
			return new WP_Error( 'not_undoable', "Change #{$change_id} is not undoable: {$row['not_undoable_reason']}" );
		}
		if ( 'admin' !== $actor ) {
			$denied = self::undo_policy( $row, $force );
			if ( null !== $denied ) {
				return $denied;
			}
		}

		$type = $row['object_type'];
		$id   = $row['object_id'];

		// A redirect with Redirection off or its rules table gone: say so, not "modified since".
		if ( 'redirect_row' === $type ) {
			if ( ! class_exists( 'Red_Item' ) ) {
				return new WP_Error( 'undo_unsupported', 'Redirection is not active; activate it, then undo again.' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'redirection_items' ) ) ) ) {
				return new WP_Error( 'undo_unsupported', "Redirection's rules table ({$wpdb->prefix}redirection_items) is missing, so nothing can be restored. Ask the owner to repair it in wp-admin › Tools › Redirection › Support (Plugin Status, \"Magic fix\"), then undo again." );
			}
		}

		if ( 'i18n_links' === $type && ! Cowboy_MCP_Polylang::active() ) {
			return new WP_Error( 'undo_unsupported', 'Polylang is not active; activate it, then undo again.' );
		}
		if ( 'i18n_links' === $type ) { // Before the conflict check, which would offer to force it.
			$ids         = (array) ( $row['before_state']['ids'] ?? [] );
			$unavailable = Cowboy_MCP_Polylang::unavailable_error( (string) $row['before_state']['kind'], $ids, $ids, (array) $row['before_state']['languages'] );
			if ( $unavailable ) {
				return $unavailable;
			}
		}

		if ( 'i18n_strings' === $type ) {
			$error = Cowboy_MCP_Polylang::strings_error( $id );
			if ( $error ) {
				return $error;
			}
		}

		// An order that is gone, see order_deleted(), or that WooCommerce can't load (its storage was switched, for example).
		if ( self::is_order( $type, $id ) && null !== $row['before_state'] && class_exists( 'WooCommerce' )
			&& null === self::wc_get_object( 'order', (int) substr( $id, 6 ) ) ) {
			return new WP_Error( 'not_undoable', 'This ' . self::order_or_refund( $row['before_state'] ) . " no longer exists or can't be loaded, and the change history can't rebuild it: it does not hold its items. If it was deleted, only a database checkpoint from before that has it." );
		}

		// Oxygen's editor holds the whole layout and would save over what the undo puts back, so no $force here either.
		if ( function_exists( 'is_oxygen_edit_post_locked' ) && (
			( 'post' === $type && metadata_exists( 'post', (int) $id, '_ct_builder_json' ) && is_oxygen_edit_post_locked( (int) $id ) )
			|| ( 'option' === $type && in_array( $id, [ 'ct_global_settings', 'oxygen_vsb_global_colors' ], true ) && is_oxygen_edit_post_locked() )
		) ) {
			return new WP_Error( 'editor_open', "Oxygen's editor is open right now, and saving there would overwrite the undo. Nothing was changed. Save and close the editor, then undo again." );
		}

		// ── Conflict check: has the object changed since this edit? ──
		if ( $type === 'db_rows' ) {
			$current      = [ 'values' => self::db_rows_current_values( $row['before_state']['rows'] ?? [] ) ];
			$current_hash = self::state_hash( $current );
			$pre_undo     = null; // redo state built by swapping old/new below
		} else {
			$pre_undo     = self::current_state( $row );
			$current_hash = self::state_hash( $pre_undo );
		}
		// The creation of a drafts-only connection's draft copy is hashed without
		// post_modified*: undoing the edit made with it re-stamps them (draft_copy_hash()).
		$copy_of = ( 'post' === $type && 'create' === $row['action'] && 'wp_create_post' === $row['tool'] && class_exists( 'Cowboy_MCP_Drafts' ) )
			? Cowboy_MCP_Drafts::original_of( (int) $id )
			: 0;
		// An agent's conflict message names the object; a masked form submission is named by id only.
		$label = 'admin' === $actor || ! class_exists( 'Cowboy_MCP_Privacy' )
			? $row['object_label']
			: ( Cowboy_MCP_Privacy::journal_rows( [ $row ] )[0]['object_label'] ?? $row['object_label'] );
		if ( ! $force && $row['after_hash'] !== null && $row['after_hash'] !== '' && $current_hash !== $row['after_hash']
			&& ! self::legacy_hash_matches( $row, $pre_undo, $copy_of > 0 ) && ! self::old_menu_matches( $row, $pre_undo ) && ! self::left_by_own_undo( $row ) ) {
			return new WP_Error(
				'undo_conflict',
				"Conflict: '{$label}' ({$type} {$id}) has been modified since change #{$change_id} was made. "
					. 'Undoing now would clobber the later change.',
				[ 'suggestion' => ( class_exists( 'Cowboy_MCP_Drafts' ) && Cowboy_MCP_Drafts::active() )
					? 'Undo the later change first, or pass both change ids in change_ids. A drafts-only connection cannot force an undo.'
					: 'Inspect the object, then resend with force: true to undo anyway.' ]
			);
		}

		if ( $plan ) {
			return [ 'change_id' => $change_id, 'tool' => $row['tool'], 'action' => $row['action'], 'object_type' => $type, 'object_id' => $id, 'object_label' => $label, 'timestamp' => $row['timestamp'] ];
		}

		// ── Apply the inverse ──
		if ( null === $row['before_state'] ) { // It deletes: for the undo of the undo.
			$pre_undo = self::with_dependents( $type, $id, $pre_undo );
		}
		$restored = self::restore( $type, $id, $row['before_state'] );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}
		$location_note = 'menu' === $type ? self::give_back_locations( $row, $pre_undo ) : null;

		// ── Journal the undo itself (redo capability) ──
		$redo_action = match ( $row['action'] ) {
			'create' => 'delete',
			'delete' => 'create',
			default  => $row['action'],
		};
		if ( $type === 'db_rows' ) {
			$swapped = array_map(
				fn( $r ) => array_merge( $r, [ 'old' => $r['new'], 'new' => $r['old'] ] ),
				$row['before_state']['rows'] ?? []
			);
			$pre_undo = [ 'rows' => $swapped ];
		}
		if ( $copy_of > 0 && is_array( $pre_undo ) ) {
			// The original's link to the copy is not post state (LINK_META), so a redo would
			// re-create the copy with nothing pointing at it; mark it for undo_policy(). `_volatile` is never hashed or compared.
			$pre_undo['_volatile']['draft_copy_of'] = $copy_of;
		}
		$after_undo      = $type === 'db_rows'
			? [ 'values' => self::db_rows_current_values( $row['before_state']['rows'] ?? [] ) ]
			: self::current_state( $row );
		$verification    = self::verify_restore( $type, $row['before_state'], $after_undo, (string) $row['action'] );
		$redo_supported = ! ( $type === 'media' && $redo_action === 'delete' );
		$redo_reason    = 'Re-creating a deleted attachment is not supported.';
		if ( $type === 'media_file' ) {
			// Redo would have to re-trash every file; call wp_delete_media again instead.
			$redo_supported = false;
			$redo_reason    = 'Re-deleting a restored attachment is not journaled; call wp_delete_media again.';
		}
		if ( null === $after_undo && null !== $pre_undo && self::is_order( $type, $id ) ) { // The undo of a creation.
			$redo_supported = false;
			$redo_reason    = self::order_deleted( $pre_undo );
		}
		if ( in_array( $type, [ 'plugin_files', 'theme_files' ], true ) && $pre_undo !== null ) {
			// Redo would need the removed version's bytes, which are not re-zipped
			// on undo; only "remove the package again" redos are journaled.
			$redo_supported = false;
			$redo_reason    = 'Package redo is not journaled; re-run the install/update tool to re-apply it.';
		}
		$redo_change_id  = self::insert_row( [
			'tool'                => 'wp_undo_change',
			'action'              => $redo_action,
			'object_type'         => $type,
			'object_id'           => $id,
			'object_label'        => $row['object_label'],
			'before_state'        => $pre_undo,
			'after_hash'          => self::state_hash( $after_undo ),
			'undo_of'             => $change_id,
			'key_id'              => $actor,
			'status'              => $redo_supported ? self::STATUS_ACTIVE : self::STATUS_NOT_UNDOABLE,
			'not_undoable_reason' => $redo_supported ? null : $redo_reason,
		] );

		// ── Mark the original row undone ──
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$marked = $wpdb->update( self::table(), [
			'status'    => self::STATUS_UNDONE,
			'undone_at' => gmdate( 'Y-m-d H:i:s' ),
			'undone_by' => substr( $actor, 0, 64 ),
		], [ 'id' => $change_id, 'status' => self::STATUS_ACTIVE ] );

		$note = null;
		if ( $type === 'user' && $row['action'] === 'delete' && ! empty( $row['before_state']['reassigned_to'] ) ) {
			$note = 'User restored. Content reassigned to user #' . $row['before_state']['reassigned_to']
				. ' during deletion was NOT re-reassigned; move it back explicitly if needed.';
		}
		if ( $type === 'wc_object' && null !== $row['before_state'] && null === $pre_undo ) { // Not from the trash: it keeps its id.
			$lost = $row['before_state']['_volatile']['lost'] ?? '';
			$note = 'WooCommerce object recreated with a NEW id: ' . self::$written_id . ' (original id could not be preserved). Check references.' . ( $lost ? " Its {$lost} are lost: only a database checkpoint from before the deletion has them." : '' );
		}
		if ( $type === 'menu' && $row['action'] === 'delete' ) {
			$note = 'Menu re-created with a NEW id: ' . self::$written_id . ' (the original term_id could not be preserved). Items and theme location assignments were restored; check any hard-coded menu ids.';
		}
		$order = self::is_order( $type, $id ) && 'refunded' === ( $pre_undo['data']['status'] ?? '' ) && ! in_array( $row['before_state']['data']['status'] ?? 'refunded', [ 'refunded', 'trash' ], true )
			? wc_get_order( (int) substr( $id, 6 ) ) : null;
		if ( $order instanceof WC_Order && $order->get_refunds() && (float) $order->get_remaining_refund_amount() <= 0 ) {
			$note         = trim( $note . ' WooCommerce had recorded a refund for the whole order when it became "refunded". The undo leaves that refund in place: the owner deletes it on the page of the order in wp-admin.' );
			$verification = [ 'verified' => false, 'differences' => [ ...$verification['differences'], 'refunds' ] ];
		}
		if ( $location_note ) {
			$note = trim( $note . ' ' . $location_note );
		}
		if ( self::menu_meta_unknown( $type, $row['before_state'] ) ) {
			$note = trim( $note . ' This change was recorded by an older version of Cowboy MCP, which did not capture what plugins store on menu items (an icon or a visibility rule, for example). Items that were still in the menu, under the same id, kept such data as it was just before this undo. Items that were not are back without it: check them.' );
		}
		if ( in_array( $type, [ 'plugin_files', 'theme_files' ], true ) && $row['action'] === 'update' ) {
			$note = 'Files restored to the previous version. Database changes made by the update (migrations) are NOT reverted — restore the pre-update checkpoint if the update ran migrations.';
		}

		if ( 'i18n_strings' === $type ) {
			$note = Cowboy_MCP_Polylang::$strings_warning;
		}

		$i18n = $row['before_state']['_volatile']['i18n'] ?? [];
		if ( isset( $i18n['lang'] ) && ! array_diff_key( (array) $pre_undo, [ 'siblings' => 1 ] ) ) { // It was re-created.
			[ $missing, $why ] = Cowboy_MCP_Polylang::not_put_back( 'term' === $type ? 'term' : 'post', (int) ( 'term' === $type ? substr( (string) strrchr( $id, ':' ), 1 ) : $id ), $i18n );
			if ( $missing ) {
				$note = trim( $note . ' ' . $why );
				if ( null !== $verification['verified'] ) {
					$verification = [ 'verified' => false, 'differences' => array_merge( $verification['differences'], $missing ) ];
				}
			}
		}

		if ( $verification['verified'] === false ) {
			$note = trim( ( $note ? $note . ' ' : '' ) . 'Verification: the live state still differs from the captured before-state in '
				. implode( ', ', $verification['differences'] ) . '. Inspect the object before relying on this undo.' );
		}
		$response = [ 'undone' => true, 'change_id' => $change_id, 'redo_change_id' => $redo_change_id, 'note' => $note ];
		if ( $verification['verified'] !== null ) {
			$response['verified'] = $verification['verified'];
			if ( $verification['verified'] === false ) {
				$response['differences'] = $verification['differences'];
			}
		}
		if ( ! $redo_supported ) {
			$response += [ 'redoable' => false, 'redo_note' => $redo_reason ];
		}
		if ( $marked === false || $marked === 0 ) {
			$response['warning'] = 'Object restored, but the journal row could not be marked undone (possible concurrent undo).';
		}
		return $response;
	}

	/**
	 * What an agent's undo may not do (wp-admin's Activity tab is not limited).
	 * An undo is a write of the journaled object, so it must stay within what the
	 * credential could write directly: the tool that made the change must be in its
	 * scope, and the gates that tool applies at write time are applied again when
	 * the restore could carry state the caller did not just write — a redo (it
	 * re-applies an earlier agent write, perhaps made in Power mode) or a forced
	 * undo (it overrides later changes).
	 */
	private static function undo_policy( array $row, bool $force ): ?WP_Error {
		// Scope: judged against the tool that made the original change.
		if ( null !== Cowboy_MCP_Security::current_scope() && class_exists( 'Cowboy_MCP_Tools' ) ) {
			$origin = $row;
			for ( $hops = 0; 'wp_undo_change' === ( $origin['tool'] ?? '' ) && ! empty( $origin['undo_of'] ) && $hops < 50; $hops++ ) {
				$parent = self::get_row( (int) $origin['undo_of'] );
				if ( null === $parent ) {
					break;
				}
				$origin = $parent;
			}
			$tool = (string) ( $origin['tool'] ?? '' );
			if ( 'wp_undo_change' === $tool || ! Cowboy_MCP_Tools::tool_permitted( $tool ) ) {
				return new WP_Error( 'tool_scope_denied', "This credential's scope does not include {$tool}, which made change #{$row['id']}; it cannot undo that change." );
			}
		}
		if ( class_exists( 'Cowboy_MCP_Drafts' ) && Cowboy_MCP_Drafts::active() ) {
			$b = Cowboy_MCP_Drafts::undo_block( $row, $force );
			if ( $b ) {
				return $b;
			}
		}

		$type  = (string) $row['object_type'];
		$id    = (string) $row['object_id'];
		$redo  = 'wp_undo_change' === ( $row['tool'] ?? '' );
		$power = Cowboy_MCP_Security::power_mode_enabled();

		if ( 'user' === $type ) {
			return self::user_restore_block( (int) $id, $row['before_state'], $redo || $force, $power );
		}
		if ( 'option' === $type && null !== $row['before_state'] ) {
			$block = Cowboy_MCP_Security::option_write_block( $id );
			if ( 'hard' === $block || 'invalid' === $block || ( $redo && 'soft' === $block && ! $power ) ) {
				return new WP_Error( 'protected_option', "Restoring option '{$id}' needs Power mode (or is never allowed through MCP)." );
			}
		}
		if ( 'i18n_strings' === $type && $force && Cowboy_MCP_Polylang::active() ) {
			return cowboy_mcp_i18n_strings_force_error( $id, $row['before_state'] );
		}
		if ( 'file' === $type && $redo && null !== $row['before_state'] && function_exists( 'cowboy_mcp_resolve_wp_content_path' ) ) {
			$full = cowboy_mcp_resolve_wp_content_path( $id );
			if ( ! is_wp_error( $full ) && function_exists( 'cowboy_mcp_is_blocked_mu_plugin_write' ) && cowboy_mcp_is_blocked_mu_plugin_write( $full ) ) {
				return new WP_Error( 'mu_plugins_blocked', 'Re-applying a write into mu-plugins needs Power mode.' );
			}
		}
		return null;
	}

	/**
	 * The users-tool write gates, for restoring a captured user row: never the
	 * caller's own password, email or role; without Power mode no password
	 * change, no email change on a privileged account and no privileged role
	 * grant. $strict = a redo or a forced undo; an ordinary undo restores a state
	 * nothing has changed since the agent's own write, so only the self rule applies.
	 */
	private static function user_restore_block( int $uid, ?array $state, bool $strict, bool $power ): ?WP_Error {
		global $wpdb;
		if ( null === $state || empty( $state['user'] ) ) {
			return null; // undo of a creation: restore_user() keeps its own self / last-admin rules
		}
		$live = get_userdata( $uid );
		if ( ! $live ) {
			return null; // re-inserting a deleted account restores exactly what was there
		}
		$caps_key   = $wpdb->get_blog_prefix() . 'capabilities';
		$state_caps = maybe_unserialize( ( (array) ( $state['meta'][ $caps_key ] ?? [] ) )[0] ?? '' );
		$state_caps = is_array( $state_caps ) ? $state_caps : [];
		$pass_diff  = (string) ( $state['user']['user_pass'] ?? $live->user_pass ) !== (string) $live->user_pass;
		$mail_diff  = strtolower( (string) ( $state['user']['user_email'] ?? $live->user_email ) ) !== strtolower( (string) $live->user_email );
		$caps_diff  = array_key_exists( $caps_key, (array) $state['meta'] ) && $state_caps != (array) $live->caps; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- order-insensitive array compare

		if ( $uid === get_current_user_id() && ( $pass_diff || $mail_diff || $caps_diff ) ) {
			return new WP_Error( 'self_modify', 'This undo would change your own password, email or role, which cannot be done through the MCP endpoint. Power mode does not lift this; undo it from Settings > Cowboy MCP > Activity.' );
		}
		if ( ! $strict || $power ) {
			return null;
		}
		$grants_privileged = false;
		foreach ( $state_caps as $role => $on ) {
			if ( $on && ! in_array( $role, (array) $live->roles, true ) && Cowboy_MCP_Security::role_is_privileged( (string) $role ) ) {
				$grants_privileged = true;
			}
		}
		if ( $pass_diff || $grants_privileged || ( $mail_diff && Cowboy_MCP_Security::user_is_privileged( $live ) ) ) {
			return new WP_Error( 'power_mode_required', 'This redo or forced undo would set a password, a privileged role or a privileged user\'s email, which requires Power mode (or undo it from Settings > Cowboy MCP > Activity).' );
		}
		return null;
	}

	/** Undo several entries newest-first; stop at the first failure/conflict. */
	public static function undo_many( array $ids, bool $force = false, string $actor = 'mcp' ): array {
		$ids = array_unique( array_map( 'intval', $ids ) );
		rsort( $ids );
		$results = [];
		$stopped = false;
		foreach ( $ids as $id ) {
			$r = self::undo( $id, $force, $actor );
			if ( is_wp_error( $r ) ) {
				$results[] = [ 'change_id' => $id, 'undone' => false, 'error' => $r->get_error_code(), 'message' => $r->get_error_message() ];
				$stopped   = true;
				break;
			}
			$results[] = $r;
		}
		return [
			'results'       => $results,
			'undone_count'  => count( array_filter( $results, fn( $r ) => ! empty( $r['undone'] ) ) ),
			'stopped_early' => $stopped,
		];
	}

	/** Undo the active entries of a batch. Steps that can't be undone are left out, and named in `not_undoable`. */
	public static function undo_batch( string $batch_id, bool $force = false, string $actor = 'mcp' ): array|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, status, not_undoable_reason FROM %i WHERE batch_id = %s AND status IN ( %s, %s ) ORDER BY id DESC',
			self::table(), $batch_id, self::STATUS_ACTIVE, self::STATUS_NOT_UNDOABLE
		), ARRAY_A );
		$ids  = [];
		$left = [];
		foreach ( (array) $rows as $row ) {
			if ( self::STATUS_ACTIVE === $row['status'] ) {
				$ids[] = (int) $row['id'];
			} else {
				$left[] = [ 'change_id' => (int) $row['id'], 'reason' => (string) $row['not_undoable_reason'] ];
			}
		}
		if ( empty( $ids ) ) {
			return new WP_Error( 'not_found', "No active journal entries for batch '{$batch_id}'." );
		}
		return self::undo_many( $ids, $force, $actor ) + ( $left ? [ 'not_undoable' => $left ] : [] );
	}

	/**
	 * Guarded media-trash dir (mirrors Cowboy_MCP_Installer::backups_dir()).
	 * Deleted attachments' files are moved here so wp_delete_media stays undoable
	 * without base64-ing megabytes of image data into the journal blob.
	 */
	public static function trash_dir(): string|WP_Error {
		$base = wp_upload_dir()['basedir'] ?? '';
		if ( $base === '' ) {
			return new WP_Error( 'fs_not_writable', 'Uploads directory unavailable.' );
		}
		$dir = $base . '/cowboy-mcp/trash';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'fs_not_writable', 'Could not create the media trash directory.' );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Recursively delete $dir, but ONLY if it resolves inside $must_be_inside.
	 * The containment check mirrors prune()'s backup-zip guard: realpath first, so
	 * a symlinked or crafted stored path can never escape our own directory.
	 */
	public static function delete_tree( string $dir, string $must_be_inside ): void {
		$real   = realpath( $dir );
		$parent = realpath( $must_be_inside );
		if ( $real === false || $parent === false || ! str_starts_with( $real, $parent . '/' ) ) {
			return;
		}
		foreach ( glob( $real . '/*' ) ?: [] as $item ) {
			if ( is_dir( $item ) ) {
				self::delete_tree( $item, $parent );
			} elseif ( is_file( $item ) ) {
				wp_delete_file( $item );
			}
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cowboy_mcp_undo_journal';
	}

	/** Register the prune callback on the existing daily cron. */
	public static function init(): void {
		add_action( Cowboy_MCP_Audit_Log::CRON_HOOK, [ __CLASS__, 'cron_prune' ] );
	}

	public static function cron_prune(): void {
		$days = (int) ( Cowboy_MCP_Tools::get_settings()['undo_retention_days'] ?? 7 );
		self::prune( max( 1, $days ) );
	}

	public static function create_table(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			key_id VARCHAR(64) DEFAULT NULL,
			key_label VARCHAR(255) DEFAULT NULL,
			session_id VARCHAR(64) DEFAULT NULL,
			batch_id VARCHAR(36) DEFAULT NULL,
			tool VARCHAR(100) NOT NULL,
			action VARCHAR(20) NOT NULL,
			object_type VARCHAR(32) NOT NULL,
			object_id VARCHAR(191) NOT NULL DEFAULT '',
			object_label VARCHAR(255) DEFAULT NULL,
			before_state LONGBLOB DEFAULT NULL,
			after_hash CHAR(64) DEFAULT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'active',
			not_undoable_reason VARCHAR(255) DEFAULT NULL,
			undo_of BIGINT UNSIGNED DEFAULT NULL,
			undone_at DATETIME DEFAULT NULL,
			undone_by VARCHAR(64) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_timestamp (timestamp),
			KEY idx_object (object_type, object_id(64)),
			KEY idx_batch (batch_id),
			KEY idx_status (status),
			KEY idx_session (session_id)
		) {$charset};";
		// Direct idempotent DDL, trusted identifiers — same pattern as the audit log table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $sql );
	}

	/* ── State hashing ─────────────────────────────────────── */

	/** Recursively key-sort so hashes are order-independent. */
	private static function canonical( mixed $state ): mixed {
		if ( is_array( $state ) ) {
			ksort( $state );
			foreach ( $state as &$v ) {
				$v = self::canonical( $v );
			}
			unset( $v );
		}
		return $state;
	}

	/**
	 * Journal rows written before 1.7.5 hashed post snapshots WITH core's ping queue
	 * (PING_META). Core always stores both keys as a single '1', so the four
	 * combinations cover every after_hash such a row can hold: no false conflict
	 * after the upgrade, while a real edit still changes all four hashes.
	 */
	private static function legacy_ping_hash_matches( string $type, ?array $live, string $after_hash ): bool {
		if ( $live === null || ( $type !== 'post' && $type !== 'tec_event' ) ) {
			return false;
		}
		foreach ( [ [ '_encloseme' ], [ '_pingme' ], self::PING_META ] as $keys ) {
			$state = $live;
			foreach ( $keys as $k ) {
				if ( $type === 'tec_event' ) {
					$state['post']['meta'][ $k ] = [ '1' ];
				} else {
					$state['meta'][ $k ] = [ '1' ];
				}
			}
			if ( hash_equals( $after_hash, self::state_hash( $state ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A post as 1.7.11 and earlier captured it: with its language and group, which are terms to WordPress, and with the
	 * data Elementor generates. The group and that data come from the row's before-state when it is given (no tool edits
	 * them), else from the live post; the language always does, because a later change of it is an edit. $generated: 'all', 'state' (the change emptied Elementor's cache) or 'none' (first viewed since).
	 *
	 * @param array $state The post as snapshot() returns it.
	 */
	private static function legacy_snapshot( string $type, string $id, array $state, ?array $before, string $generated ): array {
		unset( $state['siblings'] );
		$event = 'tec_event' === $type;
		$post  = $event ? $state['post'] : $state;
		$old   = $event ? ( $before['post'] ?? null ) : $before;
		if ( 'none' !== $generated ) {
			$meta          = self::generated_meta( $old['meta'] ?? get_post_meta( (int) $id ) );
			$post['meta'] += 'state' === $generated ? array_diff_key( $meta, array_flip( self::GENERATED_META ) ) : $meta;
		}
		$taxonomies     = array_intersect( self::polylang_taxonomies(), get_object_taxonomies( $post['post']['post_type'] ) );
		$post['terms'] += self::post_terms( (int) $id, $taxonomies );
		if ( $old && in_array( 'post_translations', $taxonomies, true ) ) {
			unset( $post['terms']['post_translations'] );
			$post['terms'] += array_intersect_key( $old['terms'], [ 'post_translations' => true ] );
		}
		return $event ? [ 'post' => $post ] + $state : $post;
	}

	/** Whether the object is as the change left it, going by the hashes older releases made. */
	private static function legacy_hash_matches( array $row, ?array $live, bool $draft_copy ): bool {
		if ( null === $live ) {
			return false;
		}
		$type   = (string) $row['object_type'];
		$hash   = (string) $row['after_hash'];
		$states = [ $live ];
		if ( in_array( $type, [ 'post', 'media', 'tec_event' ], true ) ) {
			foreach ( [ null, $row['before_state'] ] as $before ) {
				foreach ( [ 'all', 'state', 'none' ] as $generated ) {
					$states[] = self::legacy_snapshot( $type, (string) $row['object_id'], $live, $before, $generated );
				}
			}
		}
		if ( in_array( $type, [ 'option', 'acf_value', 'wf_config' ], true ) ) {
			// Hashed with the types it had right after the change, see values_as_text().
			$typed = [ $live ];
			if ( array_key_exists( 'value', $live ) && ( null === $live['value'] || is_scalar( $live['value'] ) ) ) {
				$text = (string) $live['value'];
				foreach ( [ $text, (int) $text, (float) $text, true, false, null ] as $value ) {
					if ( (string) $value === $text ) {
						$typed[] = [ 'value' => $value ] + $live;
					}
				}
			}
			foreach ( $typed as $state ) {
				if ( hash_equals( $hash, self::hash_as_is( $state ) ) ) {
					return true;
				}
			}
		}
		if ( 'wc_object' === $type && isset( $live['data'] ) ) {
			// Hashed with the edit lock an order had: the live one, or the one from before the change.
			$old  = self::edit_lock_out( $live );
			$lock = array_filter( (array) ( $row['before_state']['data']['meta_data'] ?? [] ), static fn( $m ) => '_edit_lock' === ( $m['key'] ?? '' ) );
			$old['data']['meta_data'] = array_merge( $old['data']['meta_data'] ?? [], $lock );
			usort( $old['data']['meta_data'], static fn( $x, $y ) => (int) ( $x['id'] ?? 0 ) <=> (int) ( $y['id'] ?? 0 ) );
			if ( hash_equals( $hash, self::hash_as_is( $live ) ) || hash_equals( $hash, self::hash_as_is( $old ) ) ) {
				return true;
			}
		}
		foreach ( $states as $state ) {
			if ( hash_equals( $hash, self::state_hash( $state ) ) || self::legacy_ping_hash_matches( $type, $state, $hash )
				|| ( $draft_copy && hash_equals( $hash, self::draft_copy_hash( $state ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether only our own undos of later changes came after this one. An undo stamps a new modified time (a menu gets new
	 * item ids), so the object no longer has the hash the older change left. It stands for that state all the same when it
	 * is exactly as an undo left it, and what that undo put back is what this row's change left. That state can in turn be
	 * one an earlier undo left (undo, redo, undo). Any other edit, before or after, breaks the chain.
	 */
	private static function left_by_own_undo( array $row ): bool {
		global $wpdb;
		[ $types, $ids ] = self::journaled_as( (string) $row['object_type'], (string) $row['object_id'] );
		$states          = []; // By object type, where the chain has got to.
		$time            = '';
		$state_of        = static function ( array $r ) use ( &$states, &$time ): ?array {
			return array_key_exists( $r['object_type'], $states )
				? $states[ $r['object_type'] ]
				: self::without_stamp( $r, self::snapshot( $r['object_type'], $r['object_id'] ), $time );
		};
		$in  = static fn( array $values ): string => implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$sql = "SELECT id FROM %i WHERE object_type IN ( {$in( $types )} ) AND object_id IN ( {$in( $ids )} ) AND undo_of IS NOT NULL AND id > %d ORDER BY id DESC LIMIT 50";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- only placeholders are put in
		$undos = $wpdb->get_col( $wpdb->prepare( $sql, self::table(), ...$types, ...array_merge( $ids, [ (int) $row['id'] ] ) ) );
		$before = PHP_INT_MAX;
		foreach ( $undos as $id ) {
			if ( $id >= $before ) {
				continue; // Later than the state the chain has got to.
			}
			$undo   = self::get_row( (int) $id );
			$undone = $undo && self::is_as_left( $undo, $state_of( $undo ) ) ? self::get_row( (int) $undo['undo_of'] ) : null;
			// The last undo before that state left it, or something else did. And what an undo could not put back may be someone else's.
			if ( ! $undone || ! self::verify_restore( $undone['object_type'], $undone['before_state'], self::with_live_siblings( $undone, $state_of( $undone ) ), (string) $undone['action'] )['verified'] ) {
				return false;
			}
			$before = (int) $undone['id'];
			$time   = self::modified_time( $undone['object_type'], $undone['before_state'] );
			$states = [ $undone['object_type'] => $undone['before_state'] ];
			if ( 'tec_event' === $undone['object_type'] && $undone['before_state'] ) { // It holds the post, too.
				$states['post']          = $undone['before_state']['post'];
				$states['post']['meta'] += $undone['before_state']['_volatile']['meta'] ?? [];
			}
			if ( self::is_as_left( $row, $state_of( $row ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The object types and ids the journal can hold an object under: a product or an event is a post to some tools.
	 *
	 * @return array{0:string[],1:string[]}
	 */
	private static function journaled_as( string $type, string $id ): array {
		if ( ! preg_match( '/^(?:post|tec_event):(\d+)$|^wc_object:(?:product|coupon):(\d+)$/', "$type:$id", $match ) ) {
			return [ [ $type ], [ $id ] ];
		}
		$post = end( $match );
		return [ [ 'post', 'tec_event', 'wc_object' ], [ $post, "product:$post", "coupon:$post" ] ];
	}

	/** The modified time (GMT) in a snapshot of a post, an event or a WooCommerce object; '' when it has none. */
	private static function modified_time( string $type, ?array $state ): string {
		return match ( $type ) {
			'post'      => (string) ( $state['post']['post_modified_gmt'] ?? '' ),
			'tec_event' => (string) ( $state['post']['post']['post_modified_gmt'] ?? '' ),
			'wc_object' => empty( $state['data']['date_modified'] ) ? '' : gmdate( 'Y-m-d H:i:s', (int) strtotime( $state['data']['date_modified'] ) ),
			default     => '',
		};
	}

	/**
	 * The live object as the row's change would have left it, had the undo of a later change (journaled as another type)
	 * not saved it again: with the modified time from before that change. An undo also writes meta rows anew, so a product
	 * gets the meta ids it had before the row's change.
	 */
	private static function without_stamp( array $row, ?array $live, string $gmt ): ?array {
		if ( null === $live || '' === $gmt ) {
			return $live;
		}
		$times = [ 'post_modified' => get_date_from_gmt( $gmt ), 'post_modified_gmt' => $gmt ];
		if ( 'post' === $row['object_type'] ) {
			$live['post'] = $times + $live['post'];
		} elseif ( 'tec_event' === $row['object_type'] ) {
			$live['post']['post'] = $times + $live['post']['post'];
		} elseif ( 'wc_object' === $row['object_type'] ) {
			$live['data']['date_modified'] = wp_date( DATE_ATOM, (int) strtotime( "$gmt UTC" ) );
			$ids                           = [];
			foreach ( $row['before_state']['data']['meta_data'] ?? [] as $meta ) {
				$ids[ $meta['key'] ][] = $meta['id'];
			}
			foreach ( $live['data']['meta_data'] ?? [] as $i => $meta ) {
				if ( ! empty( $ids[ $meta['key'] ] ) ) {
					$live['data']['meta_data'][ $i ]['id'] = array_shift( $ids[ $meta['key'] ] );
				}
			}
		}
		return $live;
	}

	/** Whether a state is the one a row's change left. */
	private static function is_as_left( array $row, ?array $state ): bool {
		$state = self::with_live_siblings( $row, $state );
		return self::state_hash( $state ) === $row['after_hash'] || self::legacy_hash_matches( $row, $state, false );
	}

	/** sha256 of canonical JSON; null (absent object) → ABSENT_HASH sentinel. */
	public static function state_hash( ?array $state ): string {
		if ( $state === null ) {
			return self::ABSENT_HASH;
		}
		// `_volatile`: captured and restored, but rewritten by third-party code on
		// its own (e.g. TEC's shutdown re-sync) — never evidence of a later edit.
		unset( $state['_volatile'] );
		return self::hash_as_is( self::values_as_text( self::redirect_counters_out( self::edit_lock_out( $state ) ) ) );
	}

	private static function hash_as_is( array $state ): string {
		return hash( 'sha256', (string) wp_json_encode( self::canonical( $state ) ) );
	}

	/**
	 * An option, an ACF value or Wordfence settings, with numbers, yes/no and null as the text the database holds. Right
	 * after a change they are read with their type, later as text: the same value. Only for comparing: a restore writes
	 * the captured value. An array in an option is stored with its types and keeps them; the parts of an ACF value can
	 * be stored one by one. Other states pass through: no other type has one of these shapes.
	 */
	private static function values_as_text( array $state ): array {
		$to_text = static function ( mixed &$value ): void {
			$value = null === $value || is_scalar( $value ) ? (string) $value : $value;
		};
		if ( [ 'value' ] === array_keys( $state ) ) {
			$to_text( $state['value'] );
		} elseif ( [ 'exists', 'value' ] === array_keys( $state ) || [ 'keys' ] === array_keys( $state ) ) {
			$key    = array_key_last( $state );
			$values = [ $state[ $key ] ];
			array_walk_recursive( $values, $to_text );
			$state[ $key ] = $values[0];
		}
		return $state;
	}

	/**
	 * A redirect_row snapshot without its hit counters: every visit rewrites last_count and
	 * last_access, so traffic between a change and its undo is never a conflict or a difference.
	 * Other states pass through (redirect_row is the only shape with row + group_exists).
	 */
	private static function redirect_counters_out( array $state ): array {
		if ( isset( $state['row'] ) && is_array( $state['row'] ) && array_key_exists( 'group_exists', $state ) ) {
			unset( $state['row']['last_count'], $state['row']['last_access'] );
		}
		return $state;
	}

	/**
	 * A WooCommerce object without the note of who has it open in wp-admin. For an order in WooCommerce's own tables that is
	 * meta like any other, so looking at an order would count as a change. Orders in posts and products leave it out anyway.
	 */
	private static function edit_lock_out( array $state ): array {
		if ( isset( $state['class'], $state['data']['meta_data'] ) && is_array( $state['data']['meta_data'] ) ) {
			$state['data']['meta_data'] = array_values( array_filter( $state['data']['meta_data'], static fn( $m ) => '_edit_lock' !== ( $m['key'] ?? '' ) ) );
		}
		return $state;
	}

	/**
	 * The after_hash of a drafts-only draft copy's CREATE row: the copy as made,
	 * post_modified* left out. Undoing the edit that made the copy restores that
	 * state but re-stamps the modified time, which must not block undoing the creation.
	 */
	public static function draft_copy_hash( ?array $state ): string {
		if ( is_array( $state ) && isset( $state['post'] ) && is_array( $state['post'] ) ) {
			unset( $state['post']['post_modified'], $state['post']['post_modified_gmt'] );
		}
		return self::state_hash( $state );
	}

	/**
	 * After an undo, compare the live state with the before-state it restored.
	 * Returns [ 'verified' => bool|null, 'differences' => string[] ]; null means the
	 * type has no comparable snapshot (raw db rows), or an old one that leaves something out (menu_meta_unknown()). Fields WordPress rewrites on
	 * every save (post_modified*) and `_volatile` blobs are ignored. Advisory only:
	 * a false never fails the undo, it is surfaced in the tool result.
	 */
	public static function verify_restore( string $type, ?array $expected, ?array $actual, string $action = '' ): array {
		// db_rows has no comparable snapshot; media_file's before-state is the handler's
		// trash bookkeeping and snapshot() returns null for it even after a good restore.
		// A deleted menu or WooCommerce object comes back under a NEW id, so a snapshot
		// of the old id is always empty.
		if ( $type === 'db_rows' || $type === 'media_file'
			|| ( $action === 'delete' && ( $type === 'menu' || $type === 'wc_object' ) ) ) {
			return [ 'verified' => null, 'differences' => [] ];
		}
		// Installer rows also journal backup_zip/folder; only the version is live state.
		if ( ( $type === 'plugin_files' || $type === 'theme_files' ) && $expected !== null ) {
			$expected = array_intersect_key( $expected, [ 'version' => true ] );
		}
		if ( $expected === null || $actual === null ) {
			$ok = ( $expected === null ) === ( $actual === null );
			return [ 'verified' => $ok, 'differences' => $ok ? [] : [ $expected === null ? 'object still exists' : 'object missing' ] ];
		}
		if ( self::menu_meta_unknown( $type, $expected ) ) {
			$actual = self::without_item_meta( $actual );
		}
		$exp = self::canonical( self::verifiable( $expected ) );
		$act = self::canonical( self::verifiable( $actual ) );
		if ( wp_json_encode( $exp ) === wp_json_encode( $act ) ) {
			return [ 'verified' => self::menu_meta_unknown( $type, $expected ) ? null : true, 'differences' => [] ];
		}
		$diff = [];
		foreach ( array_unique( array_merge( array_keys( $exp ), array_keys( $act ) ) ) as $k ) {
			$e = $exp[ $k ] ?? null;
			$a = $act[ $k ] ?? null;
			if ( wp_json_encode( $e ) === wp_json_encode( $a ) ) {
				continue;
			}
			if ( is_array( $e ) && is_array( $a ) ) {
				foreach ( array_unique( array_merge( array_keys( $e ), array_keys( $a ) ) ) as $sk ) {
					if ( wp_json_encode( $e[ $sk ] ?? null ) !== wp_json_encode( $a[ $sk ] ?? null ) ) {
						$diff[] = "{$k}.{$sk}";
					}
				}
			} else {
				$diff[] = (string) $k;
			}
		}
		$diff = array_slice( $diff, 0, 20 );
		return [ 'verified' => $diff === [], 'differences' => $diff ];
	}

	/** Strip the fields a restore cannot reproduce byte-for-byte. */
	private static function verifiable( array $state ): array {
		// reassigned_to records what a user delete did; a live user snapshot always has null.
		unset( $state['_volatile'], $state['reassigned_to'] );
		$state = self::values_as_text( self::redirect_counters_out( self::edit_lock_out( $state ) ) );
		// WooCommerce stamps date_modified on every save, the undo's own included.
		if ( isset( $state['class'], $state['data'] ) && is_array( $state['data'] ) ) {
			unset( $state['data']['date_modified'] );
			if ( isset( $state['data']['line_items'] ) ) {
				// WooCommerce's own notes, which an undo leaves to it. order_stock_reduced stays in: when it differs, the stock does.
				$state['data'] = array_diff_key( $state['data'], array_flip( array_diff( self::WC_ORDER_BOOKKEEPING, [ 'order_stock_reduced' ] ) ) );
				foreach ( $state['data']['line_items'] as &$item ) { // Taking stock again adds _reduced_stock as a new row, with a new id.
					foreach ( $item['meta_data'] ?? [] as $i => $meta ) {
						unset( $item['meta_data'][ $i ]['id'] );
					}
					if ( isset( $item['meta_data'] ) ) {
						usort( $item['meta_data'], static fn( $x, $y ) => strcmp( (string) ( $x['key'] ?? '' ), (string) ( $y['key'] ?? '' ) ) );
					}
				}
				unset( $item );
			}
			foreach ( $state['data']['meta_data'] ?? [] as $i => $meta ) { // A meta row that is written anew gets a new id.
				unset( $state['data']['meta_data'][ $i ]['id'] );
				if ( in_array( $meta['key'] ?? '', [ '_wp_trash_meta_time', '_wp_trash_meta_comments_status' ], true ) ) { // Noted anew by each move to the trash.
					unset( $state['data']['meta_data'][ $i ] );
				}
			}
			if ( isset( $state['data']['meta_data'] ) ) { // Such a row also comes last; only the order within a key counts.
				usort( $state['data']['meta_data'], static fn( $x, $y ) => strcmp( (string) ( $x['key'] ?? '' ), (string) ( $y['key'] ?? '' ) ) );
			}
		}
		if ( isset( $state['post']['post'] ) ) { // An event holds the state of its post.
			$state['post'] = self::verifiable( $state['post'] );
		}
		// The items of a menu come back under new ids: compare where they are, and what plugins store on them.
		if ( isset( $state['menu'], $state['items'] ) ) {
			$place = array_flip( array_column( $state['items'], 'db_id' ) );
			foreach ( $state['items'] as &$item ) {
				$item['parent'] = $place[ $item['parent'] ] ?? null;
				if ( $item['object_id'] === $item['db_id'] ) { // A custom link is its own object.
					unset( $item['object_id'] );
				}
				unset( $item['db_id'] );
			}
			unset( $item );
		}
		if ( isset( $state['post'] ) && is_array( $state['post'] ) ) {
			unset( $state['post']['post_modified'], $state['post']['post_modified_gmt'] );
			// Before-states journaled by 1.7.4 and earlier still include the ping queue.
			if ( isset( $state['meta'] ) && is_array( $state['meta'] ) ) {
				$state['meta'] = array_diff_key( $state['meta'], array_flip( self::PING_META ), array_flip( self::LINK_META ), array_flip( self::TEC_VOLATILE_META ), self::generated_meta( $state['meta'] ) );
			}
			// Those of 1.7.11 and earlier hold a post's language and group as terms.
			if ( isset( $state['terms'] ) && is_array( $state['terms'] ) ) {
				$state['terms'] = array_diff_key( $state['terms'], array_flip( self::polylang_taxonomies() ) );
			}
			// A draft with no fixed date (zero post_date_gmt) gets post_date = now on every save.
			if ( ( $state['post']['post_date_gmt'] ?? '' ) === '0000-00-00 00:00:00' ) {
				unset( $state['post']['post_date'] );
			}
		}
		return $state;
	}

	/* ── Row IO ────────────────────────────────────────────── */

	/**
	 * Insert a journal row. $data keys: tool, action, object_type, object_id,
	 * object_label, before_state (?array — encoded+gzipped here), after_hash,
	 * status, not_undoable_reason, undo_of. Auth/session/batch context added here.
	 * Fail-open: returns null on any failure.
	 */
	public static function insert_row( array $data ): ?int {
		global $wpdb;
		try {
			$blob = null;
			if ( isset( $data['before_state'] ) && $data['before_state'] !== null ) {
				$json = wp_json_encode( $data['before_state'] );
				$blob = false === $json ? null : gzcompress( $json, 6 );
				if ( $blob === false ) {
					return null;
				}
				if ( null === $blob ) {
					// Unencodable state (e.g. invalid UTF-8 a wp_json_encode() sanity pass
					// could not repair): an empty blob would read as "did not exist", and
					// undoing an update would then DELETE the object.
					$data['status']              = self::STATUS_NOT_UNDOABLE;
					$data['not_undoable_reason'] = 'The before-state could not be encoded.';
				} elseif ( strlen( $blob ) > self::MAX_BLOB ) {
					$data['status']              = self::STATUS_NOT_UNDOABLE;
					$data['not_undoable_reason'] = 'Before-state exceeded the 16 MB compressed cap.';
					$blob                        = null;
				}
			}
			$ctx       = class_exists( 'Cowboy_MCP_Auth' ) ? Cowboy_MCP_Auth::$current_key_context : [];
			$object_id = Cowboy_MCP_Compat::cut_text( (string) ( $data['object_id'] ?? '' ), 191 );
			if ( $object_id !== (string) ( $data['object_id'] ?? '' ) && 'wf_config' !== ( $data['object_type'] ?? '' ) ) {
				// It names another object than the one that was changed: a file with a shorter name, for example.
				// (The id of wf_config is a list of settings. Their undo writes what the before-state holds.)
				$data['status']                = self::STATUS_NOT_UNDOABLE;
				$data['not_undoable_reason'] ??= 'The name of the changed object could not be stored in full.';
			}
			$row = [
				'key_id'              => substr( (string) ( $data['key_id'] ?? $ctx['key_id'] ?? '' ), 0, 64 ) ?: null,
				'key_label'           => Cowboy_MCP_Compat::cut_text( (string) ( $ctx['key_label'] ?? '' ), 255 ) ?: null,
				'session_id'          => substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_MCP_SESSION_ID'] ?? '' ) ), 0, 64 ) ?: null,
				'batch_id'            => self::$batch_id !== null ? substr( self::$batch_id, 0, 36 ) : null,
				'tool'                => substr( (string) ( $data['tool'] ?? '' ), 0, 100 ),
				'action'              => substr( (string) ( $data['action'] ?? '' ), 0, 20 ),
				'object_type'         => substr( (string) ( $data['object_type'] ?? '' ), 0, 32 ),
				'object_id'           => $object_id,
				'object_label'        => isset( $data['object_label'] ) ? Cowboy_MCP_Compat::cut_text( (string) $data['object_label'], 255 ) : null,
				'before_state'        => $blob,
				'after_hash'          => $data['after_hash'] ?? null,
				'status'              => $data['status'] ?? self::STATUS_ACTIVE,
				'not_undoable_reason' => isset( $data['not_undoable_reason'] ) ? Cowboy_MCP_Compat::cut_text( (string) $data['not_undoable_reason'], 255 ) : null,
				'undo_of'             => $data['undo_of'] ?? null,
			];
			$formats = [ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ];
			// Explicit formats: wpdb's global field_types maps the column NAME object_id
			// to %d (core tables use it for ints); ours is a string — without this, option
			// names and file paths get silently zeroed. Live-verified failure mode.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$ok = $wpdb->insert( self::table(), $row, $formats );
			return $ok ? (int) $wpdb->insert_id : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Fetch one raw row (before_state decoded to array) or null. */
	public static function get_row( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['before_state'] = self::decode_blob( $row['before_state'] );
		if ( ! empty( $row['before_state']['absent'] ) ) { // A new menu: there was none, but its locations had others.
			$row['held']         = $row['before_state']['held'];
			$row['before_state'] = null;
		}
		return $row;
	}

	private static function decode_blob( ?string $blob ): ?array {
		if ( $blob === null || $blob === '' ) {
			return null;
		}
		$json = @gzuncompress( $blob );
		if ( $json === false ) {
			return null;
		}
		$state = json_decode( $json, true );
		return is_array( $state ) ? $state : null;
	}

	/* ── Query (scrubbed listing) ──────────────────────────── */

	/**
	 * Filters: object_type, object_id, tool, batch_id, session_id, status,
	 * date_from, date_to (YYYY-MM-DD), per_page (<=200), page.
	 * before_state values are REDACTED and truncated — raw blobs never leave the server.
	 */
	public static function query( array $filters = [] ): array {
		global $wpdb;
		$conditions = [];
		$per_page   = max( 1, min( 200, (int) ( $filters['per_page'] ?? 50 ) ) );
		$page       = max( 1, (int) ( $filters['page'] ?? 1 ) );
		foreach ( [ 'object_type', 'object_id', 'tool', 'batch_id', 'session_id', 'status', 'key_id' ] as $col ) {
			if ( ! empty( $filters[ $col ] ) ) {
				$conditions[] = $wpdb->prepare( "{$col} = %s", $filters[ $col ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		if ( ! empty( $filters['date_from'] ) ) {
			$conditions[] = $wpdb->prepare( 'timestamp >= %s', $filters['date_from'] . ' 00:00:00' );
		}
		if ( ! empty( $filters['date_to'] ) ) {
			$conditions[] = $wpdb->prepare( 'timestamp <= %s', $filters['date_to'] . ' 23:59:59' );
		}
		$key_ids = array_values( array_filter( array_map( 'strval', (array) ( $filters['key_ids'] ?? [] ) ) ) );
		if ( $key_ids ) {
			$in = implode( ',', array_fill( 0, count( $key_ids ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a run of %s placeholders, one per id.
			$conditions[] = $wpdb->prepare( "key_id IN ({$in})", ...$key_ids );
		}
		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like         = '%' . $wpdb->esc_like( $search ) . '%';
			$conditions[] = $wpdb->prepare( '(tool LIKE %s OR object_label LIKE %s OR object_id LIKE %s)', $like, $like, $like );
		}
		if ( ! empty( $filters['hide_batch_wrappers'] ) ) {
			// The Activity tab lists a batch through its own calls (batch tag + Undo batch).
			$conditions[] = $wpdb->prepare( 'NOT (tool = %s AND status = %s)', 'wp_batch_execute', self::STATUS_NOT_UNDOABLE );
		}
		$where = $conditions ? 'WHERE ' . implode( ' AND ', $conditions ) : '';

		$count_sql = $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) . " {$where}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $count_sql );

		$select_sql = $wpdb->prepare( 'SELECT * FROM %i', self::table() ) . " {$where} "
			. $wpdb->prepare( 'ORDER BY id DESC LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $select_sql, ARRAY_A ) ?: [];

		foreach ( $rows as &$row ) {
			$state = self::decode_blob( $row['before_state'] );
			$row['before_state'] = $state === null || ! empty( $state['absent'] ) ? null : self::preview_state( $state, $row['object_type'], $row['object_id'] );
			unset( $row['after_hash'] ); // internal detail, not useful to callers
		}
		unset( $row );

		return [ 'entries' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per_page ];
	}

	/**
	 * Map change ids to the newest wp_undo_change entry that reverted each one
	 * (the undo row's `undo_of`). Ids with no undo are omitted.
	 *
	 * @param int[] $ids
	 * @return array<int,int>
	 */
	public static function undone_by_map( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return [];
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT undo_of, MAX(id) AS id FROM %i WHERE undo_of IN ({$in}) GROUP BY undo_of", self::table(), ...$ids ), ARRAY_A ) ?: [];
		$map  = [];
		foreach ( $rows as $r ) {
			$map[ (int) $r['undo_of'] ] = (int) $r['id'];
		}
		return $map;
	}

	/**
	 * Credentials that appear in the journal, most recently active first. Not capped
	 * at a handful: OAuth rows carry one key per hourly access token, so the admin
	 * groups these before deciding what to show.
	 *
	 * @return array<string,array{label:string,last:int}> key_id => newest label + newest row id
	 */
	public static function journal_keys(): array {
		global $wpdb;
		// Label from each key's newest row, so a renamed key shows its current name.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT j.id, j.key_id, j.key_label FROM %i j JOIN ( SELECT MAX(id) AS mid FROM %i WHERE key_id IS NOT NULL AND key_id <> %s GROUP BY key_id ORDER BY mid DESC LIMIT 2000 ) m ON j.id = m.mid ORDER BY j.id DESC', self::table(), self::table(), '' ), ARRAY_A ) ?: [];
		$out  = [];
		foreach ( $rows as $r ) {
			$out[ (string) $r['key_id'] ] = [ 'label' => (string) ( $r['key_label'] ?: $r['key_id'] ), 'last' => (int) $r['id'] ];
		}
		return $out;
	}

	/** Redact secrets and truncate long values for listing display. */
	private static function preview_state( array $state, string $object_type, string $object_id ): array {
		if ( $object_type === 'option' && class_exists( 'Cowboy_MCP_Security' ) && array_key_exists( 'value', $state ) ) {
			// Same redaction as every other option read path (resources, settings tools).
			$state['value'] = Cowboy_MCP_Security::is_sensitive_option( $object_id )
				? '[REDACTED]'
				: Cowboy_MCP_Security::redact_option_value( $state['value'] );
			if ( class_exists( 'Cowboy_MCP_Privacy' ) ) {
				$state['value'] = Cowboy_MCP_Privacy::mask_strings( $state['value'] );   // "Mask personal details"
			}
		}
		if ( in_array( $object_type, [ 'post', 'media' ], true ) && is_array( $state['meta'] ?? null ) && class_exists( 'Cowboy_MCP_Privacy' ) ) {
			// The post tools' meta rule: a form submission's or sent email's secret-bearing meta stays out.
			$state['meta'] = Cowboy_MCP_Privacy::post_meta_for_agents( $state['meta'], is_scalar( $state['post']['post_type'] ?? null ) ? (string) $state['post']['post_type'] : '' );
		}
		if ( 'i18n_strings' === $object_type ) { // Also translations of values the option tools hide.
			$state['stored'] = '(' . count( (array) $state['stored'] ) . ' translated site texts)';
		}
		foreach ( (array) ( $state['siblings'] ?? [] ) as $sibling => $sibling_state ) {
			$state['siblings'][ $sibling ] = self::preview_state( $sibling_state, $object_type, (string) $sibling );
		}
		$state = Cowboy_MCP_Audit_Log::redact_sensitive( $state );
		array_walk_recursive( $state, function ( &$v, $k ) {
			if ( $k === 'content_b64' ) {
				$v = '(file contents, ' . size_format( (int) ( strlen( (string) $v ) * 0.75 ) ) . ')';
			} elseif ( is_string( $v ) && strlen( $v ) > 500 ) {
				$v = substr( $v, 0, 500 ) . '… (truncated)';
			}
		} );
		return $state;
	}

	/* ── Pruning ───────────────────────────────────────────── */

	public static function prune( int $days ): int {
		global $wpdb;
		// Package rows own a backup zip on disk; delete it with the row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$blobs = $wpdb->get_col( $wpdb->prepare( "SELECT before_state FROM %i WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY) AND object_type IN ('plugin_files','theme_files') AND before_state IS NOT NULL", self::table(), $days ) );
		$backups = class_exists( 'Cowboy_MCP_Installer' ) ? Cowboy_MCP_Installer::backups_dir() : null;
		$breal   = is_string( $backups ) ? realpath( $backups ) : false;
		foreach ( $blobs as $blob ) {
			$state = json_decode( (string) @gzuncompress( (string) $blob ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$zip   = is_array( $state ) ? (string) ( $state['backup_zip'] ?? '' ) : '';
			// Containment check: only ever delete inside our own backups dir.
			$zreal = $zip !== '' ? realpath( $zip ) : false;
			if ( $zreal !== false && $breal !== false && str_starts_with( $zreal, $breal . '/' ) && is_file( $zreal ) ) {
				wp_delete_file( $zreal );
			}
		}
		// media_file rows own a trash directory on disk; delete it with the row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$media_blobs = $wpdb->get_col( $wpdb->prepare( "SELECT before_state FROM %i WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY) AND object_type = 'media_file' AND before_state IS NOT NULL", self::table(), $days ) );
		$trash_root  = self::trash_dir();
		if ( ! is_wp_error( $trash_root ) ) {
			foreach ( $media_blobs as $blob ) {
				$state = json_decode( (string) @gzuncompress( (string) $blob ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$dir   = is_array( $state ) ? (string) ( $state['trash_dir'] ?? '' ) : '';
				if ( $dir !== '' ) {
					self::delete_tree( $dir, $trash_root );
				}
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)',
			self::table(),
			$days
		) );
		return (int) $wpdb->rows_affected;
	}
}
