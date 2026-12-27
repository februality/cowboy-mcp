<?php
defined( 'ABSPATH' ) || exit;

/**
 * PRE_DISPATCH check for tools with a `meta` argument (posts, products, orders), so
 * a dry run refuses a blocked key exactly as the handler does. Also used by the
 * WooCommerce domain files, which always load with this one.
 */
function cowboy_mcp_check_meta_arg( array $a ): array|WP_Error {
    if ( isset( $a['meta'] ) && is_array( $a['meta'] ) ) {
        $meta = Cowboy_MCP_Security::writable_meta_or_error( $a['meta'] );
        if ( is_wp_error( $meta ) ) {
            return $meta;
        }
    }
    return $a;
}

/** A status WordPress does not know is stored all the same, and the post is then gone from the site and from wp-admin's lists. */
function cowboy_mcp_post_status_error( array $a ): ?WP_Error {
    $status = $a['status'] ?? null;
    if ( null === $status || '' === $status || ( is_string( $status ) && in_array( sanitize_key( $status ), get_post_stati(), true ) ) ) {
        return null;
    }
    return new WP_Error( 'invalid_params', 'There is no status ' . wp_json_encode( $status ) . '. Use publish, draft, pending, private or future. Nothing was changed.' );
}

/** PRE_DISPATCH check for wp_create_post and wp_update_post: the status and the meta keys. */
function cowboy_mcp_check_post_args( array $a ): array|WP_Error {
    return cowboy_mcp_post_status_error( $a ) ?? cowboy_mcp_check_meta_arg( $a );
}

/**
 * Format a WP_Post into a consistent response shape.
 * Superset of resource_single_post(): adds meta, terms, author_id, parent, menu_order.
 */
/**
 * outputSchema shared by wp_get_post / wp_create_post / wp_update_post (all return
 * cowboy_mcp_format_post()). Declaring it makes call_tool() emit structuredContent,
 * which ChatGPT's connector needs: a text-only result whose JSON has a top-level
 * "content" key is rendered as {} there (live-verified 2026-10-18). terms/meta are
 * PHP arrays that encode as [] when empty and as objects otherwise, hence the
 * two-type declarations; change_id/batch_id are appended by the dispatcher on writes.
 */
function cowboy_mcp_post_output_schema(): array {
    return [
        'type'       => 'object',
        'properties' => [
            'ID'         => [ 'type' => 'integer' ],
            'title'      => [ 'type' => 'string' ],
            'slug'       => [ 'type' => 'string' ],
            'status'     => [ 'type' => 'string' ],
            'type'       => [ 'type' => 'string', 'description' => 'Post type' ],
            'content'    => [ 'type' => 'string', 'description' => 'Post content as stored (block markup / HTML)' ],
            'excerpt'    => [ 'type' => 'string' ],
            'date'       => [ 'type' => 'string', 'description' => 'Site-timezone Y-m-d H:i:s' ],
            'modified'   => [ 'type' => 'string', 'description' => 'Site-timezone Y-m-d H:i:s' ],
            'author'     => [ 'type' => 'string', 'description' => 'Author display name' ],
            'author_id'  => [ 'type' => 'integer' ],
            'parent'     => [ 'type' => 'integer' ],
            'menu_order' => [ 'type' => 'integer' ],
            'permalink'  => [ 'type' => 'string' ],
            'terms'      => [ 'type' => [ 'object', 'array' ], 'description' => 'taxonomy => [ { term_id, name, slug } ]; an empty list when the post has no terms' ],
            'meta'       => [ 'type' => [ 'object', 'array' ], 'description' => 'meta key => [ values ]; an empty list when the post has no meta' ],
            'change_id'  => [ 'type' => 'integer', 'description' => 'Undo journal entry (writes only)' ],
            'batch_id'   => [ 'description' => 'Set when the write ran inside wp_batch_execute' ],
        ],
        'required'   => [ 'ID', 'title', 'slug', 'status', 'type', 'content', 'date', 'modified', 'permalink' ],
    ];
}

function cowboy_mcp_format_post( WP_Post $post ): array {
    $taxonomies = get_object_taxonomies( $post->post_type, 'names' );
    $terms      = [];
    foreach ( $taxonomies as $tax ) {
        $post_terms = wp_get_post_terms( $post->ID, $tax, [ 'fields' => 'all' ] );
        if ( ! is_wp_error( $post_terms ) && ! empty( $post_terms ) ) {
            $terms[ $tax ] = array_map( fn( $t ) => [
                'term_id' => $t->term_id,
                'name'    => $t->name,
                'slug'    => $t->slug,
            ], $post_terms );
        }
    }

    return [
        'ID'         => $post->ID,
        'title'      => $post->post_title,
        'slug'       => $post->post_name,
        'status'     => $post->post_status,
        'type'       => $post->post_type,
        'content'    => $post->post_content,
        'excerpt'    => $post->post_excerpt,
        'date'       => $post->post_date,
        'modified'   => $post->post_modified,
        'author'     => get_the_author_meta( 'display_name', $post->post_author ),
        'author_id'  => (int) $post->post_author,
        'parent'     => (int) $post->post_parent,
        'menu_order' => (int) $post->menu_order,
        'permalink'  => get_permalink( $post->ID ),
        'terms'      => $terms,
        // Same redaction as the Woo customer meta tool: plugins keep API keys and
        // tokens in post meta too. Form submissions and sent emails also lose the
        // meta that carries request dumps, transcripts and password fields.
        'meta'       => Cowboy_MCP_Security::redact_meta( Cowboy_MCP_Privacy::post_meta_for_agents( get_post_meta( $post->ID ), $post->post_type ) ),
    ];
}

/**
 * Content goes through wp_kses_post(), which never reads the block-comment JSON that
 * dynamic blocks print from, so new content may not carry more script-capable block
 * attributes than the post already had (an untouched block copied back is fine).
 */
function cowboy_mcp_post_content_gate( array $a, string $current ): ?WP_Error {
    if ( ! isset( $a['content'] ) || ! is_string( $a['content'] ) || ! has_blocks( $a['content'] ) ) {
        return null;
    }
    $before = '' === $current ? 0 : Cowboy_MCP_Security::blocks_attrs_risk( parse_blocks( $current ) );
    if ( Cowboy_MCP_Security::blocks_attrs_risk( parse_blocks( $a['content'] ) ) > $before ) {
        return new WP_Error( 'unfiltered_html_blocked', 'The content adds block attributes with script-capable values (or a tagName naming a script element). Use wp_edit_blocks with allow_unfiltered_html: true if that is intended.' );
    }
    return null;
}

/**
 * Apply optional post fields from arguments into a wp_insert_post data array.
 * Uses isset() guards so callers can do partial updates.
 */
function cowboy_mcp_set_post_fields( array &$data, array $a ): void {
    if ( isset( $a['title'] ) )      $data['post_title']   = sanitize_text_field( $a['title'] );
    if ( isset( $a['content'] ) )    $data['post_content'] = wp_kses_post( $a['content'] );
    if ( isset( $a['excerpt'] ) )    $data['post_excerpt'] = sanitize_text_field( $a['excerpt'] );
    if ( isset( $a['status'] ) )     $data['post_status']  = sanitize_key( $a['status'] );
    if ( isset( $a['post_type'] ) )  $data['post_type']    = sanitize_key( $a['post_type'] );
    if ( isset( $a['slug'] ) )       $data['post_name']    = sanitize_title( $a['slug'] );
    if ( isset( $a['author'] ) )     $data['post_author']  = (int) $a['author'];
    if ( isset( $a['parent'] ) )     $data['post_parent']  = (int) $a['parent'];
    if ( isset( $a['menu_order'] ) ) $data['menu_order']   = (int) $a['menu_order'];
}

/**
 * Parse an agent-supplied publish date into post_date / post_date_gmt.
 * ISO 8601 with an offset or "Z" is converted exactly; anything else is read in
 * the site timezone. Returns WP_Error when the value cannot be parsed.
 */
function cowboy_mcp_parse_post_date( string $raw ): array|WP_Error {
    $raw = trim( $raw );
    if ( $raw === '' ) {
        return new WP_Error( 'invalid_param', 'date must not be empty.' );
    }
    $has_offset = (bool) preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', $raw );
    try {
        $dt = $has_offset ? new DateTimeImmutable( $raw ) : new DateTimeImmutable( $raw, wp_timezone() );
    } catch ( \Exception $e ) {
        return new WP_Error( 'invalid_param', 'date could not be parsed. Use "YYYY-MM-DD HH:MM:SS" (site timezone) or ISO 8601 with an offset, e.g. 2026-10-01T09:00:00+02:00.' );
    }
    $gmt = $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    return [
        'post_date'     => get_date_from_gmt( $gmt ),
        'post_date_gmt' => $gmt,
    ];
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_list_posts', '[Content] List posts, pages, or custom post types with filtering and pagination.', [
            'post_type' => [ 'type' => 'string',  'description' => 'Post type slug (default "post")', 'default' => 'post' ],
            'status'    => [ 'type' => 'string',  'description' => 'Post status: publish, draft, pending, trash, any (default "any")', 'default' => 'any' ],
            'author'    => [ 'type' => 'integer', 'description' => 'Filter by author user ID' ],
            'search'    => [ 'type' => 'string',  'description' => 'Search keyword' ],
            'category'  => [ 'type' => 'string',  'description' => 'Category slug to filter by' ],
            'tag'       => [ 'type' => 'string',  'description' => 'Tag slug to filter by' ],
            'orderby'   => [ 'type' => 'string',  'description' => 'Order by field (default "date")', 'default' => 'date', 'enum' => [ 'date', 'title', 'modified', 'ID', 'menu_order', 'rand' ] ],
            'order'     => [ 'type' => 'string',  'description' => 'Sort direction (default "DESC")', 'default' => 'DESC', 'enum' => [ 'ASC', 'DESC' ] ],
            'per_page'  => [ 'type' => 'integer', 'description' => 'Results per page, max 100 (default 20)', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ],
            'page'      => [ 'type' => 'integer', 'description' => 'Page number (default 1)', 'default' => 1, 'minimum' => 1 ],
        ], [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_get_post', '[Content] Get a single post, page, or custom post type by ID with full details including meta and terms.', [
            'post_id' => [ 'type' => 'integer', 'description' => 'Post ID', 'required' => true ],
        ], [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], cowboy_mcp_post_output_schema() ),

        Cowboy_MCP_Tools::tool( 'wp_create_post', '[Content] Create a new post, page, or custom post type.', [
            'title'      => [ 'type' => 'string',  'description' => 'Post title', 'required' => true ],
            'content'    => [ 'type' => 'string',  'description' => 'Post content (HTML allowed)' ],
            'excerpt'    => [ 'type' => 'string',  'description' => 'Post excerpt' ],
            'status'     => [ 'type' => 'string',  'description' => 'Post status (default "draft")', 'default' => 'draft', 'enum' => [ 'publish', 'draft', 'pending', 'private', 'future' ] ],
            'date'       => [ 'type' => 'string',  'description' => 'Publish date: "YYYY-MM-DD HH:MM:SS" in the site timezone, or ISO 8601 with an offset (e.g. 2026-10-01T09:00:00+02:00). With status "future" - or "publish" and a date in the future - the post is scheduled.' ],
            'post_type'  => [ 'type' => 'string',  'description' => 'Post type (default "post")', 'default' => 'post' ],
            'slug'       => [ 'type' => 'string',  'description' => 'Post slug' ],
            'author'     => [ 'type' => 'integer', 'description' => 'Author user ID' ],
            'parent'     => [ 'type' => 'integer', 'description' => 'Parent post ID (for hierarchical types)' ],
            'menu_order' => [ 'type' => 'integer', 'description' => 'Menu order' ],
            'categories' => [ 'type' => 'array',   'description' => 'Category IDs to assign', 'items' => [ 'type' => 'integer' ] ],
            'tags'       => [ 'type' => 'array',   'description' => 'Tag names or slugs to assign', 'items' => [ 'type' => 'string' ] ],
            'meta'       => [ 'type' => 'object',  'description' => 'Post meta key-value pairs to set' ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ], cowboy_mcp_post_output_schema() ),

        Cowboy_MCP_Tools::tool( 'wp_update_post', '[Content] Update an existing post, page, or custom post type. Only provided fields are changed.', [
            'post_id'    => [ 'type' => 'integer', 'description' => 'Post ID to update', 'required' => true ],
            'title'      => [ 'type' => 'string',  'description' => 'New title' ],
            'content'    => [ 'type' => 'string',  'description' => 'New content (HTML allowed)' ],
            'excerpt'    => [ 'type' => 'string',  'description' => 'New excerpt' ],
            'status'     => [ 'type' => 'string',  'description' => 'New status', 'enum' => [ 'publish', 'draft', 'pending', 'private', 'future', 'trash' ] ],
            'date'       => [ 'type' => 'string',  'description' => 'New publish date: "YYYY-MM-DD HH:MM:SS" in the site timezone, or ISO 8601 with an offset. Combine with status "future" to schedule; a "publish" status with a future date is scheduled too.' ],
            'slug'       => [ 'type' => 'string',  'description' => 'New slug' ],
            'author'     => [ 'type' => 'integer', 'description' => 'New author user ID' ],
            'parent'     => [ 'type' => 'integer', 'description' => 'New parent post ID' ],
            'menu_order' => [ 'type' => 'integer', 'description' => 'New menu order' ],
            'categories' => [ 'type' => 'array',   'description' => 'Category IDs to set (replaces existing)', 'items' => [ 'type' => 'integer' ] ],
            'tags'       => [ 'type' => 'array',   'description' => 'Tag names or slugs to set (replaces existing)', 'items' => [ 'type' => 'string' ] ],
            'meta'       => [ 'type' => 'object',  'description' => 'Post meta key-value pairs to set or update' ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], cowboy_mcp_post_output_schema() ),

        Cowboy_MCP_Tools::tool( 'wp_delete_post', '[Content] Delete or trash a post, page, or custom post type.', [
            'post_id' => [ 'type' => 'integer', 'description' => 'Post ID to delete', 'required' => true ],
            'force'   => [ 'type' => 'boolean', 'description' => 'If true, permanently delete instead of trashing (default false)', 'default' => false ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),
    ],

    'handlers' => [

        'wp_list_posts' => function ( array $a ): array {
            $per_page = min( max( (int) ( $a['per_page'] ?? 20 ), 1 ), 100 );
            $page     = max( (int) ( $a['page'] ?? 1 ), 1 );

            $post_type = sanitize_key( $a['post_type'] ?? 'post' );
            if ( 'any' === $post_type ) {
                // WP_Query's own "any" (searchable types), minus sent email and (masking on) form submissions.
                $post_type = Cowboy_MCP_Privacy::listable_post_types( get_post_types( [ 'exclude_from_search' => false ] ) );
            }
            $query_args = [
                'post_type'      => $post_type,
                'post_status'    => sanitize_key( $a['status'] ?? 'any' ),
                'posts_per_page' => $per_page,
                'paged'          => $page,
                'orderby'        => sanitize_key( $a['orderby'] ?? 'date' ),
                'order'          => strtoupper( $a['order'] ?? 'DESC' ) === 'ASC' ? 'ASC' : 'DESC',
            ];

            if ( isset( $a['author'] ) )   $query_args['author']        = (int) $a['author'];
            if ( isset( $a['search'] ) )   $query_args['s']             = sanitize_text_field( $a['search'] );
            if ( isset( $a['category'] ) ) $query_args['category_name'] = sanitize_text_field( $a['category'] );
            if ( isset( $a['tag'] ) )      $query_args['tag']           = sanitize_text_field( $a['tag'] );

            $query = new WP_Query( $query_args );

            $posts = array_map( function ( WP_Post $p ) {
                return [
                    'ID'        => $p->ID,
                    'title'     => $p->post_title,
                    'slug'      => $p->post_name,
                    'status'    => $p->post_status,
                    'type'      => $p->post_type,
                    'date'      => $p->post_date,
                    'modified'  => $p->post_modified,
                    'author'    => get_the_author_meta( 'display_name', $p->post_author ),
                    'author_id' => (int) $p->post_author,
                    'permalink' => get_permalink( $p->ID ),
                ];
            }, $query->posts );

            return [
                'posts'         => $posts,
                'total'         => (int) $query->found_posts,
                'pages'         => (int) $query->max_num_pages,
                'page'          => $page,
                'per_page'      => $per_page,
            ];
        },

        'wp_get_post' => function ( array $a ): array|WP_Error {
            $post = (int) $a['post_id'] > 0 ? get_post( (int) $a['post_id'] ) : null; // get_post( 0 ) is the global post
            if ( ! $post ) {
                return new WP_Error( 'not_found', "Post {$a['post_id']} not found." );
            }
            return cowboy_mcp_format_post( $post );
        },

        'wp_create_post' => function ( array $a ): array|WP_Error {
            $data = [
                'post_status' => 'draft',
                'post_type'   => 'post',
            ];
            if ( isset( $a['author'] ) && ! get_userdata( (int) $a['author'] ) ) {
                return new WP_Error( 'invalid_param', "author {$a['author']} is not an existing user." );
            }
            $gate = cowboy_mcp_post_content_gate( $a, '' );
            if ( $gate ) {
                return $gate;
            }
            $allowed_meta = null;
            if ( isset( $a['meta'] ) && is_array( $a['meta'] ) ) {
                $allowed_meta = Cowboy_MCP_Security::writable_meta_or_error( $a['meta'] );
                if ( is_wp_error( $allowed_meta ) ) {
                    return $allowed_meta;
                }
            }
            cowboy_mcp_set_post_fields( $data, $a );
            if ( isset( $a['date'] ) ) {
                $when = cowboy_mcp_parse_post_date( (string) $a['date'] );
                if ( is_wp_error( $when ) ) {
                    return $when;
                }
                $data = array_merge( $data, $when );
            }

            // wp_slash() to counteract wp_insert_post's wp_unslash().
            $post_id = wp_insert_post( wp_slash( $data ), true );
            if ( is_wp_error( $post_id ) ) {
                return $post_id;
            }

            // Set categories.
            if ( isset( $a['categories'] ) && is_array( $a['categories'] ) ) {
                wp_set_post_categories( $post_id, array_map( 'intval', $a['categories'] ) );
            }

            // Set tags.
            if ( isset( $a['tags'] ) && is_array( $a['tags'] ) ) {
                wp_set_post_tags( $post_id, array_map( 'sanitize_text_field', $a['tags'] ) );
            }

            // Set meta (blocked keys already refused above, before the insert).
            if ( is_array( $allowed_meta ) ) {
                foreach ( $allowed_meta as $key => $value ) {
                    update_post_meta( $post_id, $key, $value );
                }
            }

            return cowboy_mcp_format_post( get_post( $post_id ) );
        },

        'wp_update_post' => function ( array $a ): array|WP_Error {
            $post_id = (int) $a['post_id'];
            $post    = $post_id > 0 ? get_post( $post_id ) : null; // get_post( 0 ) is the global post
            if ( ! $post ) {
                return new WP_Error( 'not_found', "Post {$post_id} not found." );
            }

            if ( isset( $a['author'] ) && ! get_userdata( (int) $a['author'] ) ) {
                return new WP_Error( 'invalid_param', "author {$a['author']} is not an existing user." );
            }

            $gate = cowboy_mcp_post_content_gate( $a, (string) $post->post_content );
            if ( $gate ) {
                return $gate;
            }
            $allowed_meta = null;
            if ( isset( $a['meta'] ) && is_array( $a['meta'] ) ) {
                $allowed_meta = Cowboy_MCP_Security::writable_meta_or_error( $a['meta'] );
                if ( is_wp_error( $allowed_meta ) ) {
                    return $allowed_meta;
                }
            }
            $data = [ 'ID' => $post_id ];
            $lang = Cowboy_MCP_Polylang::language( 'post', $post_id );
            Cowboy_MCP_Polylang::with_slugs_of( $lang, static function () use ( &$data, $a ): void {
                cowboy_mcp_set_post_fields( $data, $a );
            } );
            if ( isset( $a['date'] ) ) {
                $when = cowboy_mcp_parse_post_date( (string) $a['date'] );
                if ( is_wp_error( $when ) ) {
                    return $when;
                }
                // edit_date: otherwise wp_update_post() clears the date on drafts/pending.
                $data = array_merge( $data, $when, [ 'edit_date' => true ] );
            }

            // Only call wp_update_post if there are fields beyond ID.
            if ( count( $data ) > 1 ) {
                $result = Cowboy_MCP_Polylang::with_slugs_of( $lang, static fn() => wp_update_post( wp_slash( $data ), true ) );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
            }

            // Update categories.
            if ( isset( $a['categories'] ) && is_array( $a['categories'] ) ) {
                wp_set_post_categories( $post_id, array_map( 'intval', $a['categories'] ) );
            }

            // Update tags.
            if ( isset( $a['tags'] ) && is_array( $a['tags'] ) ) {
                wp_set_post_tags( $post_id, array_map( 'sanitize_text_field', $a['tags'] ) );
            }

            // Update meta (blocked keys already refused above, before any write).
            if ( is_array( $allowed_meta ) ) {
                foreach ( $allowed_meta as $key => $value ) {
                    update_post_meta( $post_id, $key, $value );
                }
            }

            return cowboy_mcp_format_post( get_post( $post_id ) );
        },

        'wp_delete_post' => function ( array $a ): array|WP_Error {
            $post_id = (int) $a['post_id'];
            $post    = $post_id > 0 ? get_post( $post_id ) : null; // get_post( 0 ) is the global post
            if ( ! $post ) {
                return new WP_Error( 'not_found', "Post {$post_id} not found." );
            }

            $force = ! empty( $a['force'] );
            $title = $post->post_title;

            if ( $force ) {
                $result = wp_delete_post( $post_id, true );
            } else {
                $result = wp_trash_post( $post_id );
            }

            if ( ! $result ) {
                return new WP_Error( 'delete_failed', "Failed to delete post {$post_id}." );
            }

            return [
                'deleted'   => true,
                'post_id'   => $post_id,
                'title'     => $title,
                'trashed'   => ! $force,
                'permanent' => $force,
            ];
        },

    ],
];
