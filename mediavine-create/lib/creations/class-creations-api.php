<?php
namespace Mediavine\Create;

use Mediavine\MV_DBI;
use Mediavine\Settings;
use \WP_REST_Request as Request;
use \WP_REST_Response as Response;

/**
 * Endpoints for our v1 Creations API
 */
class Creations_API extends Creations {

	public function valid_creation( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params = $request->get_params();
		$error  = [
			'status'  => 400,
			'message' => 'Missing required field: [%s]',
			'data'    => $params,
		];
		if ( empty( $params['title'] ) ) {
			$error['message'] = sprintf( $error['message'], 'title' );
			return new \WP_Error( 'mv-missing-required-fields', __( 'Missing required field: [title]', 'mediavine-create' ), $error );
		}

		if ( empty( $params['type'] ) ) {
			$error['message'] = sprintf( $error['message'], 'type' );
			return new \WP_Error( 'Missing Required Field', __( 'Missing required field: [type]', 'mediavine-create' ), $error );
		}
		return $response;
	}

	public function computed_properties( \WP_REST_Request $request, \WP_REST_Response $response ) {
		return $response;
	}

	/**
	 * Sideload externally-hosted thumbnail images into the Media Library.
	 *
	 * When a card's main image or Pinterest image is supplied as an external URL
	 * (i.e. the user pasted an image/GIF link instead of choosing from the Media
	 * Library) the inbound data has a `thumbnail_uri` / `pinterest_img_uri` but no
	 * attachment id. We import the remote image once so it flows through the normal
	 * image-size, schema, and responsive-image pipeline, mirroring how relations
	 * (list items) and products already handle external images.
	 *
	 * `Images::get_attachment_id_from_url()` is a no-op for empty/invalid URLs and
	 * returns an existing attachment when the URL already points at local media, so
	 * this is safe to run on every save and only downloads genuinely remote images.
	 *
	 * @param array $data Inbound creation params.
	 * @return array Params with `thumbnail_id` / `pinterest_img_id` populated when a remote image was sideloaded.
	 */
	private function sideload_external_thumbnails( array $data ) {
		$image_fields = [
			'thumbnail_id'     => 'thumbnail_uri',
			'pinterest_img_id' => 'pinterest_img_uri',
		];

		foreach ( $image_fields as $id_key => $uri_key ) {
			// Skip when an attachment is already selected.
			if ( ! empty( $data[ $id_key ] ) ) {
				continue;
			}
			if ( empty( $data[ $uri_key ] ) || ! is_string( $data[ $uri_key ] ) ) {
				continue;
			}

			$attachment_id = Images::get_attachment_id_from_url( $data[ $uri_key ] );
			if ( ! empty( $attachment_id ) ) {
				$data[ $id_key ] = $attachment_id;
			}
		}

		return $data;
	}

	/**
	 * Restores the fields the shared response preparer reshapes, so a write
	 * returns the same creation a read would.
	 *
	 * API_Services::prepare_item_for_response() serves every Create API: it
	 * converts date columns to unix timestamps and resolves `author` as a
	 * category term id. Creations do neither — every GET returns the stored
	 * datetime strings and the stored author name, and `author` here is free
	 * text, so the term lookup blanks it out.
	 *
	 * @param array  $data     Prepared response data.
	 * @param object $creation Creation row as stored.
	 * @return array
	 */
	private static function match_read_shape( array $data, $creation ) {
		foreach ( [ 'created', 'modified', 'author' ] as $key ) {
			if ( isset( $creation->{$key} ) ) {
				$data[ $key ] = $creation->{$key};
			}
		}

		return $data;
	}

	/**
	 * Columns the server owns. The editor never gets to write these: schema and the published
	 * snapshot are built on publish, object_id points at the card's shadow post, and the post
	 * links are derived from the posts the card is embedded in. rating and rating_count are
	 * recalculated from reviews (Reviews_Models::update_creation_rating); importers and that
	 * recalculation write them through the model, never through this route.
	 */
	const SERVER_OWNED_FIELDS = [
		'json_ld',
		'published',
		'object_id',
		'original_object_id',
		'original_post_id',
		'associated_posts',
		'rating',
		'rating_count',
	];

	/**
	 * Drops server-owned columns from an editor write and checks the canonical post.
	 *
	 * canonical_post_id is the one the editor legitimately picks, so it is kept only when it is
	 * unchanged, cleared, or a post the user can edit.
	 *
	 * @param array    $data      Request params.
	 * @param int|null $stored_id Stored canonical_post_id of the card being updated, if any.
	 * @return array
	 */
	private static function restrict_editor_fields( array $data, $stored_id = null ) {
		foreach ( self::SERVER_OWNED_FIELDS as $field ) {
			unset( $data[ $field ] );
		}

		if ( array_key_exists( 'canonical_post_id', $data ) ) {
			$wanted = (int) $data['canonical_post_id'];
			if ( $wanted && $wanted !== (int) $stored_id && ( ! get_post( $wanted ) || ! current_user_can( 'edit_post', $wanted ) ) ) {
				unset( $data['canonical_post_id'] );
			}
		}

		return $data;
	}

	/**
	 * Checks a card's own print layout on an editor write.
	 *
	 * Clearing it is always allowed. A new choice needs the plan, and a layout
	 * that prints this type of card. Anything else leaves the stored choice
	 * alone, so it survives a downgrade or a removed layout.
	 *
	 * @param array       $data   Request params.
	 * @param object|null $stored Card being updated, if any.
	 * @return array
	 */
	private static function restrict_print_layout( array $data, $stored = null ) {
		if ( empty( $data['print_layout'] ) ) {
			return $data;
		}

		$type = $stored && ! empty( $stored->type ) ? $stored->type : ( isset( $data['type'] ) ? $data['type'] : '' );
		if (
			! in_array( $type, Print_Layouts::CARD_TYPES, true )
			|| ! GateKeeper::can_access( GateKeeper::FEATURE_PRINT_CARD_LAYOUT )
			|| '' === Print_Layouts::sanitize_layout_slug( $data['print_layout'], $type )
			|| ! GateKeeper::can_access_print_layout( $data['print_layout'], $type )
		) {
			unset( $data['print_layout'] );
		}

		return $data;
	}

	/**
	 * Whether a post's title may be shown to the current reader.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function can_expose_post_title( $post_id ) {
		return \Mediavine\Permissions::is_post_public( (int) $post_id )
			|| ( \Mediavine\Permissions::is_user_authorized() && \Mediavine\Permissions::can_read_post( (int) $post_id ) );
	}

	public function create( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params = $this->restrict_editor_fields( $request->get_params() );
		$params = self::restrict_print_layout( $params );
		$params = $this->sideload_external_thumbnails( $params );
		do_action( 'mv_pre_create_card', $params );
		if ( ! empty( $params['type'] ) ) {
			do_action( 'mv_pre_create_' . $params['type'] . '_card', $params );
		}
		$creation = self::$models_v2->mv_creations->create( $params );

		if ( empty( $creation ) ) {
			return new \WP_Error( 409, __( 'Entry Not Created', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the Creation could not be created', 'mediavine-create' ) ] );
		}
		do_action( 'mv_post_create_card', $creation );
		if ( ! empty( $params->type ) ) {
			do_action( 'mv_post_create_' . $params->type . '_card', $creation );
		}
		$data     = self::$api_services->prepare_item_for_response( $creation, $request );
		$data     = self::match_read_shape( $data, $creation );
		$response = API_Services::set_response_data( $data, $response );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * The unit conversion cache in a card's metadata is written by the server only. A card update sends back
	 * the metadata the editor loaded, which can hold a copy that a supplies save has since invalidated, so
	 * the incoming copy is replaced by whatever is stored now (or dropped when nothing is).
	 *
	 * @param array $data Card update params.
	 * @return array
	 */
	private function keep_server_unit_conversions( $data ) {
		if ( ! isset( $data['metadata'] ) || ! is_string( $data['metadata'] ) || '' === $data['metadata'] ) {
			return $data;
		}
		$incoming = json_decode( $data['metadata'], true );
		if ( ! is_array( $incoming ) ) {
			return $data;
		}
		$key = \Mediavine\Create\Unit_Conversion::METADATA_KEY;
		unset( $incoming[ $key ] );

		$stored = ! empty( $data['id'] ) ? self::$models_v2->mv_creations->find_one_by_id( intval( $data['id'] ) ) : null;
		$saved  = ( $stored && ! empty( $stored->metadata ) ) ? json_decode( $stored->metadata, true ) : null;
		if ( is_array( $saved ) && isset( $saved[ $key ] ) ) {
			$incoming[ $key ] = $saved[ $key ];
		}

		$data['metadata'] = wp_json_encode( $incoming );
		return $data;
	}

	/**
	 * Update a single creation
	 *
	 * @param Request  $request    Request that was sent
	 * @param Response $response   Response that was recieved
	 * @return Response $response
	 */
	public function update( Request $request, Response $response ) {
		$data   = $request->get_params();
		$stored = ! empty( $data['id'] ) ? self::$models_v2->mv_creations->find_one_by_id( intval( $data['id'] ) ) : null;
		$data   = self::restrict_editor_fields( $data, $stored ? $stored->canonical_post_id : null );
		$data   = self::restrict_print_layout( $data, $stored );

		$remove_original_object_id = apply_filters( 'mv_create_dbi_update_remove_original_object_id', true );
		if ( $remove_original_object_id ) {
			unset( $data['original_object_id'] );
		}
		unset( $data['published'] );

		$data = $this->keep_server_unit_conversions( $data );

		// if custom_fields is not set, just set it to an empty array
		$data['custom_fields'] = $data['custom_fields'] ?? '[]';
		// Content with relations (like Lists) doesn't have thumbnails, but our UI
		// depends on having them, so we fake it.
		if ( ! empty( $data['type'] ) && 'list' === $data['type'] && ! empty( $data['relations'] ) && is_array( $data['relations'] ) ) {
			// cycle through relations until we find one with a thumbnail
			foreach ( $data['relations'] as $relation ) {
				if ( empty( $relation['thumbnail_id'] ) ) {
					continue;
				}
				$data['thumbnail_id'] = $relation['thumbnail_id'];
				break;
			}
		}

		// if this is a list with a new Layout type, and Trellis is active, purge the Critical CSS for any post this list is on
		if ( ! empty( $data['type'] ) && 'list' === $data['type'] && Theme_Checker::is_trellis() && function_exists( 'mv_trellis_purge_page_critical_css' ) ) {
			$card = self::$models_v2->mv_creations->find_one( $data['id'] );
			if ( $card->layout !== $data['layout'] ) {
				$associated_posts = array_map( 'intval', (array) json_decode( $card->associated_posts ?: '[]' ) );
				$associated_posts = ! empty( $associated_posts ) ? \get_posts( [ 'include' => $associated_posts ] ) : [];
				foreach ( $associated_posts as $post ) {
					/**
					 * Purge the critical CSS of posts associated with the given list when the list layout is updated.
					 *
					 * @function: mv_trellis_purge_page_critical_css
					 *
					 * @since 1.8.0
					 */
					mv_trellis_purge_page_critical_css( $post->ID );
				}
			}
		}

		// Import pasted external image/GIF URLs (main + Pinterest) into the Media
		// Library. Runs after the list thumbnail derivation above so lists that
		// already borrowed a relation thumbnail are left untouched.
		$data = $this->sideload_external_thumbnails( $data );

		do_action( 'mv_pre_update_card', $data );
		if ( ! empty( $data['type'] ) ) {
			do_action( 'mv_pre_update_' . $data['type'] . '_card', $data );
		}

		$updated = self::$models_v2->mv_creations->upsert(
			$data,
			[ 'id' => intval( $data['id'] ) ]
		);
		if ( empty( $updated ) ) {
			return new \WP_Error( 409, __( 'Entry Not Updated', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the Creation could not be updated', 'mediavine-create' ) ] );
		}
		do_action( 'mv_post_update_card', $updated );
		if ( ! empty( $updated->type ) ) {
			do_action( 'mv_post_update_' . $updated->type . '_card', $updated );
		}
		// Set is_published flag before unsetting the published data
		$updated->is_published = ! empty( $updated->published );
		unset( $updated->published );
		unset( $updated->json_ld );

		$data                  = self::$api_services->prepare_item_for_response( $updated, $request );
		$data                  = self::match_read_shape( $data, $updated );
		$data['custom_fields'] = json_decode($data['custom_fields'] ?: '{}');
		$response              = API_Services::set_response_data( $data, $response );

		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Get unique authors from all creations.
	 *
	 * @param \WP_REST_Request  $request
	 * @param \WP_REST_Response $response
	 * @return \WP_REST_Response
	 */
	public function get_authors( \WP_REST_Request $request, \WP_REST_Response $response ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'mv_creations';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$results = $wpdb->get_results(
			"SELECT author, COUNT(*) as count FROM {$table_name} WHERE author IS NOT NULL AND author != '' GROUP BY author ORDER BY author ASC"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$authors = [];
		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$authors[] = [
					'name'  => $row->author,
					'count' => (int) $row->count,
				];
			}
		}

		return API_Services::set_response_data( $authors, $response );
	}

	public function find( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$allowed_params = [
			'author',
			'category',
			'cuisine',
			'type',
			'missing_fields',
		];

		$params = $request->get_params();

		// Filter params end up as column filters, so each must be a plain scalar.
		// Array-shaped values (e.g. `search[x][]=y`) are never valid here.
		foreach ( array_merge( $allowed_params, [ 'search', 'exclude_type', 'linked_posts', 'post_id', 'created_after', 'created_before' ] ) as $scalar_param ) {
			if ( isset( $params[ $scalar_param ] ) && ! is_scalar( $params[ $scalar_param ] ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					__( 'Invalid filter value.', 'mediavine-create' ),
					[
						'status' => 400,
						'params' => [ $scalar_param ],
					]
				);
			}
		}

		$query_args = [];
		if ( isset( $response->query_args ) ) {
			$query_args = $response->query_args;
		}

		$query_args['where'] = [];

		if ( empty( $params['order_by'] ) ) {
			$query_args['order_by'] = 'created';
		} elseif ( 'rating' === $params['order_by'] ) {
			// Use weighted rating (Bayesian average) that considers both rating value and count
			// Formula: (v/(v+m)) * R + (m/(v+m)) * C
			// where v = rating_count, m = minimum votes (5), R = rating, C = mean rating (4.0)
			// This ensures that a 5-star rating with 1 review ranks lower than a 4.9-star with 50 reviews
			// CASE statement ensures cards with NULL ratings are pushed to the bottom (0 weighted score)
			$query_args['order_by'] = 'CASE WHEN rating IS NULL OR rating_count IS NULL OR rating_count = 0 THEN 0 ELSE ((rating_count / (rating_count + 5)) * rating + (5 / (rating_count + 5)) * 4.0) END';
			// This expression is hard-coded (not request input), so it is exempt from
			// the ORDER BY allowlist enforced by MV_DBI::set_order_by().
			$query_args['order_by_trusted'] = true;
		}

		if ( ! empty( $params['search'] ) ) {
			$query_args['where']['published'] = $params['search'];
		}

		if ( ! empty( $params ) ) {
			foreach ( $params as $param => $value ) {
				if ( in_array( $param, $allowed_params, true ) ) {
					// Skip missing_fields as it requires special handling
					if ( 'missing_fields' === $param ) {
						continue;
					}
					// Support comma-separated type values (e.g. "recipe,diy")
					if ( 'type' === $param && false !== strpos( $value, ',' ) ) {
						$query_args['type_in'] = array_map( 'trim', explode( ',', $value ) );
						continue;
					}
					$query_args['where'][ $param ] = $value;
				}
			}
		}

		if ( ! empty( $params['show_trash'] ) ) {
			$show_trash               = (bool) $params['show_trash'];
			$query_args['show_trash'] = $show_trash;
		}

		// Parse exclude_type (comma-separated) so callers can hide card types
		// from the results, e.g. the reviews card picker hides List cards.
		$exclude_type_in = [];
		if ( ! empty( $params['exclude_type'] ) ) {
			$exclude_type_in = array_map( 'trim', explode( ',', $params['exclude_type'] ) );
		}

		// Check if we need to use custom SQL for advanced filters
		$has_linked_posts_filter = ! empty( $params['linked_posts'] ) && in_array( $params['linked_posts'], [ 'has', 'none' ], true );
		$has_created_after       = ! empty( $params['created_after'] );
		$has_created_before      = ! empty( $params['created_before'] );
		$has_missing_fields      = ! empty( $params['missing_fields'] ) && filter_var( $params['missing_fields'], FILTER_VALIDATE_BOOLEAN );
		$has_post_id             = ! empty( $params['post_id'] ) && is_numeric( $params['post_id'] );
		$has_type_in             = ! empty( $query_args['type_in'] );
		$has_exclude_type        = ! empty( $exclude_type_in );

		// Used to report X-Total-Items below. Defaults to the normal get_count()
		// path; the advanced-filter branch below overrides it with a matching
		// raw COUNT(*) query, since get_count() can't count custom 'sql'/'params'.
		$count_query_args = $query_args;

		// If any advanced filter is set, use custom SQL
		if ( $has_linked_posts_filter || $has_created_after || $has_created_before || $has_missing_fields || $has_post_id || $has_type_in || $has_exclude_type ) {
			global $wpdb;
			$table_name = $wpdb->prefix . 'mv_creations';

			// Build base query with existing where conditions
			$where_conditions = [];
			$prepare_params   = [];

			// Columns that use LIKE instead of exact match (mirrors MV_DBI::find logic)
			$like_columns = [ 'published', 'title', 'post_title', 'associated_posts' ];

			if ( ! empty( $query_args['where'] ) ) {
				foreach ( $query_args['where'] as $col => $val ) {
					if ( in_array( $col, $like_columns, true ) ) {
						$where_conditions[] = "$col LIKE %s";
						$prepare_params[]   = '%' . $wpdb->esc_like( $val ) . '%';
					} else {
						$where_conditions[] = "$col = %s";
						$prepare_params[]   = $val;
					}
				}
			}

			// Handle linked_posts filter
			// Note: We use %s placeholders for string literals because wpdb->prepare()
			// converts the bare string 'null' to SQL NULL, breaking the comparison.
			if ( $has_linked_posts_filter ) {
				if ( 'has' === $params['linked_posts'] ) {
					$where_conditions[] = "(associated_posts IS NOT NULL AND associated_posts != %s AND associated_posts != %s)";
					$prepare_params[]   = '';
					$prepare_params[]   = '[]';
				} else {
					$where_conditions[] = "(associated_posts IS NULL OR associated_posts = %s OR associated_posts = %s)";
					$prepare_params[]   = '';
					$prepare_params[]   = '[]';
				}
			}

			// Handle date filters
			if ( $has_created_after ) {
				$date               = sanitize_text_field( $params['created_after'] );
				$where_conditions[] = "created >= %s";
				$prepare_params[]   = $date;
			}

			if ( $has_created_before ) {
				$date               = sanitize_text_field( $params['created_before'] );
				$where_conditions[] = "created <= %s";
				$prepare_params[]   = $date . ' 23:59:59';
			}

			// Handle missing_fields filter
			if ( $has_missing_fields ) {
				$where_conditions[] = "(thumbnail_id IS NULL OR thumbnail_id = '' OR description IS NULL OR description = '')";
			}

			// Handle post_id filter - matches cards linked to this post via canonical_post_id or original_post_id
			if ( $has_post_id ) {
				$post_id            = absint( $params['post_id'] );
				$where_conditions[] = "(canonical_post_id = %d OR original_post_id = %d)";
				$prepare_params[]   = $post_id;
				$prepare_params[]   = $post_id;
			}

			// Handle comma-separated type filter (e.g. "recipe,diy")
			if ( $has_type_in ) {
				$type_placeholders = implode( ', ', array_fill( 0, count( $query_args['type_in'] ), '%s' ) );
				$where_conditions[] = "type IN ($type_placeholders)";
				foreach ( $query_args['type_in'] as $type_val ) {
					$prepare_params[] = sanitize_text_field( $type_val );
				}
			}

			// Handle exclude_type filter (e.g. "list") — used by the reviews card
			// picker so List cards (which have no reviews) never appear there.
			if ( $has_exclude_type ) {
				$exclude_placeholders = implode( ', ', array_fill( 0, count( $exclude_type_in ), '%s' ) );
				$where_conditions[]   = "type NOT IN ($exclude_placeholders)";
				foreach ( $exclude_type_in as $type_val ) {
					$prepare_params[] = sanitize_text_field( $type_val );
				}
			}

			$where_clause = ! empty( $where_conditions ) ? implode( ' AND ', $where_conditions ) : '1=1';

			// Count query mirrors the same WHERE, without ORDER BY/LIMIT/OFFSET —
			// $prepare_params here holds only the WHERE-bound values, since
			// offset/limit are appended to it below (after this snapshot).
			$count_query_args = [
				'sql'    => "SELECT COUNT(*) FROM $table_name WHERE $where_clause",
				'params' => $prepare_params,
			];

			// Build complete SQL query.
			// $order_by is server-generated here (either the literal 'created' or the
			// hard-coded rating CASE expression set above) and is NEVER raw request
			// input, so it is safe to interpolate. $order is user-supplied, so it is
			// allowlisted to ASC|DESC. LIMIT/OFFSET are %d placeholders and the WHERE
			// values are %s/%d placeholders.
			$order_by = ! empty( $query_args['order_by'] ) ? $query_args['order_by'] : 'created';
			$order    = MV_DBI::sanitize_sql_order( isset( $params['order'] ) ? $params['order'] : '' );
			$limit    = ! empty( $params['limit'] ) ? intval( $params['limit'] ) : 50;
			$offset   = ! empty( $params['offset'] ) ? intval( $params['offset'] ) : 0;

			$sql              = "SELECT * FROM $table_name WHERE $where_clause ORDER BY $order_by $order LIMIT %d, %d";
			$prepare_params[] = $offset;
			$prepare_params[] = $limit;

			$query_args['sql']    = $sql;
			$query_args['params'] = $prepare_params;

			// Clear the where array since we're using custom SQL
			unset( $query_args['where'] );
		}

		$creations = self::$models_v2->mv_creations->find( $query_args );

		$response->data = [];
		$data           = [];
		if ( wp_is_numeric_array( $creations ) ) {
			foreach ( $creations as $creation ) {
				$creation                = static::bind_creation_relationships( $creation );
				$creation->id            = intval( $creation->id );
				// thumbnail_uri is already set in bind_creation_relationships, but ensure it's set for backwards compatibility
				if ( ! isset( $creation->thumbnail_uri ) ) {
					$creation->thumbnail_uri = ! empty( $creation->thumbnail_id ) ? \wp_get_attachment_url( $creation->thumbnail_id ) : '';
				}
				if ( isset( $creation->canonical_post_id ) ) {
					$creation->canonical_post_permalink = get_permalink( $creation->canonical_post_id );
				}

				unset( $creation->published );
				$data[] = $creation;
			}
			$response->set_status( 200 );
		}

		if ( ! empty( $response->data->custom_fields ) ) {
			$response->data->custom_fields = json_decode($response->data->custom_fields ?: '{}');
		}

		// Send a total count of results based on the search params.
		// get_count() can't count custom 'sql'/'params' (only where/conditions/search),
		// so the advanced-filter branch above provides an equivalent raw COUNT(*) query.
		$response = API_Services::set_response_data( $data, $response );
		if ( ! empty( $count_query_args['sql'] ) ) {
			global $wpdb;
			$count_sql = $count_query_args['sql'];
			// wpdb::prepare() requires a placeholder to bind; skip it when there's
			// nothing to bind (e.g. missing_fields is the only advanced filter,
			// which adds a static condition with no bound value).
			if ( ! empty( $count_query_args['params'] ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
				$count_sql = $wpdb->prepare( $count_sql, $count_query_args['params'] );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
			$total_count = (int) $wpdb->get_var( $count_sql );
		} else {
			$total_count = self::$models_v2->mv_creations->get_count( $count_query_args );
		}
		$response->header( 'X-Total-Items', $total_count );

		// Send a total count of a specific card type, regardless of search params.
		// If no card type is specified, get the count of all cards.
		$count_where = [];
		$type        = ! empty( $params['type'] ) ? $params['type'] : '';
		if ( $type ) {
			$count_where['where'] = compact( 'type' );
		}
		$response->header( 'X-Card-Type-Count', self::$models_v2->mv_creations->get_count( $count_where ) );
		return $response;
	}

	public static function bind_creation_relationships( $creation ) {
		$creation->supplies  = Supplies::get_creation_supplies( $creation->id );
		$creation->nutrition = Nutrition::get_creation_nutrition( $creation->id );
		$creation->products  = Products_Map::get_creation_products_map( $creation->id );
		$creation->relations = Relations::get_creation_relations( $creation->id );

		foreach ( $creation->nutrition as $property => $value ) {
			if ( ! is_null( $value ) ) {
				continue;
			}

			$creation->nutrition->{$property} = (string) $value;
		}

		// Set proper thumbnail image
		foreach ( $creation->products as &$product ) {
			$product->thumbnail_uri = Products_Map::get_correct_thumbnail_src( $product );
		}

		return self::bind_display_fields( $creation );
	}

	/**
	 * Add the image address, term names and post titles a card's own columns point at.
	 *
	 * @param object $creation Card.
	 * @return object
	 */
	private static function bind_display_fields( $creation ) {
		$creation->thumbnail_uri       = ! empty( $creation->thumbnail_id ) ? \wp_get_attachment_url( $creation->thumbnail_id ) : '';
		$creation->category_name       = self::$api_services->get_term_name( $creation->category ?? null );
		$creation->secondary_term_name = self::$api_services->get_term_name( $creation->secondary_term ?? null );

		$posts = json_decode( $creation->associated_posts ?? '[]' );
		if ( $posts && count( $posts ) ) {
			$posts           = array_values( array_unique( $posts ) );
			$posts           = array_values( array_filter( $posts, [ self::class, 'can_expose_post_title' ] ) );
			$creation->posts = array_map(
				function( $id ) {
				return [
					'id'    => $id,
					'title' => html_entity_decode( get_the_title( $id ) ),
				];
				}, $posts
			);
		}

		return $creation;
	}

	/**
	 * Columns that are never unpublished edits: Create keeps them up to date itself.
	 */
	const LIVE_FIELDS = [
		'id',
		'object_id',
		'original_object_id',
		'original_post_id',
		'associated_posts',
		'type',
		'created',
		'rating',
		'rating_count',
		'published',
		'json_ld',
	];

	/**
	 * A card as last published, in the shape the single-card route returns.
	 *
	 * The row and its supplies, products, nutrition and list items hold edits
	 * the publisher may not have published, so readers get all of those from
	 * the published copy. A column that copy doesn't have is null, never the
	 * row's value.
	 *
	 * @param object $row Card row.
	 * @return object|null Null when the published copy can't be read.
	 */
	private static function as_published( $row ) {
		$published = json_decode( $row->published ?: '', false );
		if ( ! is_object( $published ) ) {
			return null;
		}

		$creation = new \stdClass();
		foreach ( array_keys( get_object_vars( $row ) ) as $field ) {
			$creation->{$field} = in_array( $field, self::LIVE_FIELDS, true ) ? $row->{$field} : ( $published->{$field} ?? null );
		}

		$home                        = self::current_home_post( (int) ( $published->canonical_post_id ?? 0 ), $row, 0 );
		$creation->canonical_post_id = $home ? (string) $home : null;

		// Publishing splits times into units; this route sends seconds.
		foreach ( [ 'prep_time', 'active_time', 'additional_time', 'total_time' ] as $field ) {
			if ( is_object( $creation->{$field} ?? null ) ) {
				$creation->{$field} = isset( $creation->{$field}->original ) ? (string) $creation->{$field}->original : null;
			}
		}

		// A new rating stamps the published copy with a unix time.
		if ( is_numeric( $creation->modified ?? null ) ) {
			$creation->modified = gmdate( 'Y-m-d H:i:s', (int) $creation->modified );
		}

		$creation->supplies = [];
		foreach ( [ 'ingredients', 'materials', 'tools' ] as $type ) {
			$creation->supplies = array_merge( $creation->supplies, self::ungroup_supplies( $published->{$type} ?? [] ) );
		}
		$creation->nutrition = $published->nutrition ?? [];
		$creation->products  = $published->products ?? [];
		$creation->relations = $published->list_items ?? [];

		return self::bind_display_fields( $creation );
	}

	/**
	 * Flatten published supplies (group => rows) into one list, by position.
	 *
	 * @param object|array $groups Published groups.
	 * @return object[]
	 */
	private static function ungroup_supplies( $groups ) {
		$rows = [];
		foreach ( (array) $groups as $group ) {
			foreach ( (array) $group as $row ) {
				$rows[] = (object) $row;
			}
		}

		// Rows can share a position, and PHP 7.4 doesn't keep the order of equal items.
		$positions = array_map(
			function ( $row ) {
				return (int) ( $row->position ?? 0 );
			},
			$rows
		);
		$order     = array_keys( $rows );
		array_multisort( $positions, $order, $rows );

		return $rows;
	}

	public function find_one_by_object_id( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$creation = self::$models_v2->mv_creations->find_one(
			[
				'where' => [
					'object_id' => (int) $request['id'],
				],
			]
		);
		$request->set_param( 'id', $creation->id );
		return $this->find_one( $request, $response );
	}

	/**
	 * Get pagination details for create cards neighboring given card.
	 *
	 * Only the editor uses these. The neighbors can be cards nobody else may
	 * see, so readers get an empty list.
	 *
	 * @param Request  $request
	 * @param Response $response
	 * @return Response $response
	 */
	public function get_pagination_links( Request $request, Response $response ) {
		$creation = $response->get_data();

		// Apparently some methods still return the response data incorrectly, so we have ot check for the second `data` key
		// on the response object
		if ( array_key_exists( 'data', $creation ) ) {
			$creation = $creation['data'];
		}

		$can_edit = \Mediavine\Permissions::is_user_authorized();
		$args     = [
			'table'  => 'mv_creations',
			'fields' => [ 'id', 'object_id', 'title', 'type' ],
		];

		if ( is_array( $creation ) ) {
			$args['id']        = $creation['id'];
			$args['type']      = $creation['type'];
			$creation['links'] = $can_edit ? Paginator::make_links( $args ) : [];
		}

		if ( is_object( $creation ) ) {
			$args['id']   = $creation->id;
			$args['type'] = $creation->type;

			$creation->links = $can_edit ? Paginator::make_links( $args ) : [];
		}

		return API_Services::set_response_data( $creation, $response );
	}

	public function find_one_by_original_object_id( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$creation = self::$models_v2->mv_creations->find_one(
			[
				'where' => [
					'original_object_id' => (int) $request['id'],
				],
			]
		);
		$request->set_param( 'id', $creation->id );
		return $this->find_one( $request, $response );
	}

	public function find_one( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params = $request->get_params();

		// CRE-206: This GET is public so Create Studio and crawlers can read
		// published cards, but unpublished/never-published drafts (and their
		// internal editorial metadata) must not leak to anonymous callers.
		// Authorized Create editors still receive drafts — the admin editor
		// loads them for editing. Create Studio forwards the token a
		// password-protected post gave an unlocked reader, so Interactive Mode
		// can load the card for them. Everyone but editors gets the card as last
		// published, never edits still waiting to be published.
		$creation = self::find_public( $params['id'], (string) $request->get_header( 'x-create-card-access' ) );
		if ( empty( $creation ) ) {
			return new \WP_Error( 404, __( 'The Create Card could not be found', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		$creation = \Mediavine\Create\Publish::maybe_republish( $creation );

		$can_edit = \Mediavine\Permissions::is_user_authorized();
		$creation = $can_edit ? static::bind_creation_relationships( $creation ) : self::as_published( $creation );
		if ( empty( $creation ) ) {
			return new \WP_Error( 404, __( 'The Create Card could not be found', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		if ( ! empty( $creation->pinterest_img_id ) ) {
			$creation->pinterest_img_uri = wp_get_attachment_url( $creation->pinterest_img_id );
		}

		if ( isset( $creation->canonical_post_id ) ) {
			$creation->canonical_post_permalink = get_permalink( $creation->canonical_post_id );
		}

		if ( ! empty( $creation->custom_fields ) && is_string( $creation->custom_fields ) ) {
			$creation->custom_fields = json_decode($creation->custom_fields ?: '{}');
		}

		// Set is_published flag before unsetting the published data
		$creation->is_published = ! empty( $creation->published );
		unset( $creation->published );
		unset( $creation->json_ld );

		// Add unit conversion data if feature is enabled
		// Editors always get the automatic amounts (the editor shows them next to a card set to Off, and
		// reads them while the site setting is off). Everyone else, Create Studio included, gets them
		// only when unit conversion is actually on for this card.
		if ( 'recipe' === $creation->type && ( $can_edit || $creation->supplies ) && (
			$can_edit
				? (
					GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION ) &&
					! Settings::get_setting( 'mv_create_unit_conversion_force_off', false ) &&
					( Settings::get_setting( 'mv_create_enable_unit_conversion', false ) || in_array( $creation->unit_conversion_mode ?? '', [ 'on', 'off' ], true ) )
				)
				: Creations_Views::feature_active_for_card( $creation, 'unit_conversion' )
		) ) {
			$ingredients     = $can_edit ? (array) Supplies::get_creation_supplies( intval( $creation->id ), 'ingredients' ) : $creation->supplies;
			$conversion_data = Creations_Views::get_unit_conversion_data(
				intval( $creation->id ),
				$can_edit ? null : [ array_map( 'get_object_vars', $ingredients ) ]
			);
			$conversion_data = Unit_Conversion::get_instance()->apply_overrides( $conversion_data, $ingredients );
			if ( ! empty( $conversion_data ) ) {
				$creation->unit_conversions = $conversion_data;
			}
		}

		// Ensure that creation is an integer. We can't use prepare_item_for_response because it coerces
		// empty arrays into empty strings, which breaks the UI.
		$creation->id = intval( $creation->id );
		$creation     = self::strip_scripts_for_public_reader( $creation );
		$creation     = self::unwrap_step_shortcodes_for_public_reader( $creation );
		$response     = API_Services::set_response_data( $creation, $response );
		$response->set_status( 200 );
		return $response;
	}

	/**
	 * Remove author-typed `<script>` tags from a card payload unless the reader
	 * is a Create editor.
	 *
	 * The front end strips them at render (Creations_Views::render_author_html()),
	 * but the public card routes return the raw fields, and Create Studio's
	 * Interactive Mode renders those as HTML. Editors keep the stored value so the
	 * admin editor round-trips it unchanged.
	 *
	 * @param mixed $payload Card object (or decoded published JSON).
	 * @return mixed
	 */
	private static function strip_scripts_for_public_reader( $payload ) {
		if ( \Mediavine\Permissions::is_user_authorized() ) {
			return $payload;
		}
		return Creations_Views::strip_author_scripts_deep( $payload );
	}

	/**
	 * Replace the step shortcodes ([cre_tip], [cre_product], [cre_supply]) with
	 * their enclosed words unless the reader is a Create editor.
	 *
	 * Create Studio's Interactive Mode reads the public card routes and only
	 * understands [mv_img] in instructions, so it would show these literally.
	 * Editors keep the stored value so the admin editor round-trips it.
	 *
	 * @param mixed $payload Card object (or decoded published JSON).
	 * @return mixed
	 */
	private static function unwrap_step_shortcodes_for_public_reader( $payload ) {
		if ( \Mediavine\Permissions::is_user_authorized() ) {
			return $payload;
		}
		return self::unwrap_step_shortcodes_deep( $payload );
	}

	/**
	 * Walk strings, arrays and objects and unwrap the step shortcodes in each string.
	 *
	 * @param mixed $value Any decoded value.
	 * @return mixed
	 */
	public static function unwrap_step_shortcodes_deep( $value ) {
		if ( is_string( $value ) ) {
			return Shortcodes::unwrap_step_shortcodes( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::unwrap_step_shortcodes_deep( $item );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$value->{$key} = self::unwrap_step_shortcodes_deep( $item );
			}
		}
		return $value;
	}

	public function find_published( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params   = $request->get_params();
		$creation = self::find_public( $params['id'] );

		if ( empty( $creation ) ) {
			return new \WP_Error( 404, __( 'The Create Card could not be found', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		if ( empty( $creation->published ) ) {
			return new \WP_Error( 404, __( 'The Create Card has not been published', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		$published = self::strip_scripts_for_public_reader( json_decode( $creation->published ) );
		$published = self::unwrap_step_shortcodes_for_public_reader( $published );

		$response->set_data( $published );
		$response->set_status( 200 );
		return $response;
	}

	public function find_json_ld( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params = $request->get_params();

		// CVE-2026-16992: gate on `published`, not just on the schema column being
		// populated. A draft can carry stored `json_ld` from an earlier publish,
		// which made this route only incidentally safe.
		$creation = self::find_public( $params['id'] );
		if ( empty( $creation ) ) {
			return new \WP_Error( 404, __( 'The Create Card could not be found', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		if ( empty( $creation->json_ld ) ) {
			return new \WP_Error( 404, __( 'The Create Card has no JSON-LD', 'mediavine-create' ), [ 'request_params' => $params ] );
		}

		$json_ld = json_decode( $creation->json_ld );

		$response->set_data( $json_ld );
		$response->set_status( 200 );
		return $response;
	}

	public function destroy( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params   = $request->get_params();
		$creation = ( new MV_DBI( 'mv_creations' ) )->find_one( (int) $params['id'] );
		$deleted  = self::$models_v2->mv_creations->delete( (int) $params['id'] );

		if ( ! $deleted ) {
			return new \WP_Error( 409, __( 'Entry Could Not Be Deleted', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the Creation could not be deleted', 'mediavine-create' ) ] );
		}
		$this->destroy_related_content( $creation );
		$data     = self::$api_services->prepare_item_for_response( $deleted, $request );
		$response = API_Services::set_response_data( $data, $response );
		$response->set_status( 204 );

		return $response;
	}

	public function delete( \WP_REST_Request $request, \WP_REST_Response $response ) {
		return $this->destroy( $request, $response );
	}

	/**
	 * Duplicate a given creation by id.
	 *
	 * @param \WP_REST_Request  $request
	 * @param \WP_REST_Response $response
	 * @return \WP_REST_Response $response
	 */
	public function duplicate_create_card( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$creation_id = (int) $request->get_param( 'id' );
		$model       = new MV_DBI( 'mv_creations' );

		// get the creation to duplicate
		$creation = $model->find_one( $creation_id );
		if ( ! $creation ) {
			$response->set_status( 404 );
			$data     = [
				'code'    => 404,
				'message' => __( 'Creation not found', 'mediavine-create' ),
				'data'    => [],
			];
			$response = API_Services::set_response_data( $data, $response );
			return $response->as_error();
		}
		// unset irrelevant data
		// this creation will not be attached to any posts immediately, so remove associated posts
		unset(
			$creation->id,
			$creation->object_id,
			$creation->original_post_id,
			$creation->original_object_id,
			$creation->canonical_post_id,
			$creation->associated_posts,
			$creation->created,
			$creation->modified,
			$creation->rating,
			$creation->rating_count,
			$creation->json_ld
		);
		$metadata = json_decode($creation->metadata ?: '{}', true);
		// set some historical data on the duplicated card
		$metadata['history']['duplicated'] = [
			'from_creation' => $creation_id,
			'on'            => gmdate( 'Y-m-d H:i:s' ),
		];
		$creation->metadata                = wp_json_encode( $metadata );
		$creation->title                   = "Copy of {$creation->title}";
		$new                               = $model->create( (array) $creation );
		// duplicate related content (nutrition, products_map, supplies, images, relations)
		// we specifically don't duplicate reviews because that doesn't make sense
		$this->duplicate_related_content( $creation_id, $new->id );

		Creations::publish_creation( $new->id );

		$response = API_Services::set_response_data( $new, $response );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Duplicates content related to a create card
	 * Deletes related content to keep the DB clean.
	 *
	 * @param int $creation_id
	 * @return void
	 */
	public function duplicate_related_content( $original_creation_id, $new_creation_id ) {
		$related = [
			'mv_nutrition'    => 'creation',
			'mv_products_map' => 'creation',
			'mv_supplies'     => 'creation',
			'mv_images'       => 'associated_id',
			'mv_relations'    => 'creation',
		];
		// grab the models
		$dbi = MV_DBI::get_models( array_keys( $related ) );
		foreach ( $related as $table => $col ) {
			// find each related object for each model
			$res = $dbi->{$table}->find(
				[
					'where' => [
						$col => $original_creation_id,
					],
					'limit' => 10000,
				]
			);
			if ( empty( $res ) ) {
				continue;
			}
			foreach ( $res as $item ) {
				// remove relation to old card and reset timestamps
				unset(
					$item->id,
					$item->created,
					$item->modified
				);
				// set the relation via the column name `$col`
				$item->{$col} = $new_creation_id;
				// duplicate!
				$new = $dbi->{$table}->create( (array) $item );
			}
		}
		// Cached unit conversions are keyed by supply row id, and the copy's rows
		// have new ids. Drop the copied cache so it is rebuilt for the new rows.
		Unit_Conversion::get_instance()->invalidate_cache( (object) [ 'id' => $new_creation_id ] );
	}

	/**
	 * Deletes related content to keep the DB clean.
	 *
	 * @param int $creation_id
	 * @return void
	 */
	public function destroy_related_content( $creation ) {
		// mv_relations.creation is the parent list/card id (same column duplicate_related_content
		// uses). relation_id points at the *related* entity, so deleting by it orphans list rows.
		// Pre-fix orphans (rows whose parent list was deleted while this used relation_id) are
		// not auto-migrated; a one-off DELETE of relations with no matching mv_creations.id can
		// clean them if needed.
		$related = [
			'mv_nutrition'    => 'creation',
			'mv_products_map' => 'creation',
			'mv_reviews'      => 'creation',
			'mv_supplies'     => 'creation',
			'mv_images'       => 'associated_id',
			'mv_relations'    => 'creation',
		];
		$dbi     = MV_DBI::get_models( array_keys( $related ) );
		foreach ( $related as $table => $col ) {
			$dbi->{$table}->delete(
				[
					'col' => $col,
					'key' => $creation->id,
				]
			);
		}
		$this->remove_from_previous_import( $creation );
	}

	public function remove_from_previous_import( $creation ) {
		$metadata = json_decode($creation->metadata ?: '{}', true);
		// If the creation wasn't imported, get outta here, ya punk!
		if ( empty( $metadata['import'] ) || empty( $metadata['import']['importer'] ) ) {
			return;
		}
		// Grab the importer metadata.
		$import = $metadata['import'];
		// Grab the imported recipes setting and convert it from json
		$json    = Settings::get_setting( 'mv_recipe_imported_recipes' );
		$decoded = json_decode($json ?: '{}', true);
		// Filter the previously imported recipes and get rid of the creation
		// with the same original id and importer type.
		// We have to check the importer type because original_id is _not_ unique.
		$imported = array_filter(
			$decoded, function( $item ) use ( $import, $creation ) {
				return $creation->original_post_id !== $item['original_id'] && $item['type'] !== $import['importer'];
			}
		);
		// If there was no change, no need to query the DB again. Get outta here.
		if ( count( $decoded ) === count( $imported ) ) {
			return;
		}
		// Otherwise, let's re-encode the new array of previously imported recipes and update the DB.
		$previous = wp_json_encode( array_values( $imported ) );
		$settings = [
			'slug'  => 'mv_recipe_imported_recipes',
			'value' => $previous,
		];
		Settings::create_settings( $settings );
	}

	public function publish( \WP_REST_Request $request, \WP_REST_Response $response ) {
		$params = $request->get_params();

		$result = Creations::publish_creation( (int) $params['id'] );

		if ( ! empty( $result ) ) {
			$data     = [ 'published' => true ];
			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 201 );
		}

		return $response;
	}
}
