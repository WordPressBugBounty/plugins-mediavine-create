<?php

namespace Mediavine\Create;

use Mediavine\Create\API_Services;


// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'This plugin requires WordPress' );
}

if ( class_exists( 'Mediavine\Create\Supplies' ) ) {

	class Supplies_API extends Creations {

		/**
		 * Create Supplies entry
		 *
		 * @param \WP_REST_Request  $request
		 * @param \WP_REST_Response $response
		 *
		 * @return \WP_Error|\WP_REST_Response
		 */
		public function create( \WP_REST_Request $request, \WP_REST_Response $response ) {
			$params = $request->get_params();

			$supply = self::$models_v2->mv_supplies->create( $params );

			if ( empty( $supply ) ) {
				return new \WP_Error( 409, __( 'Entry Not Created', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the Supply could not be created', 'mediavine-create' ) ] );
			}
			$data     = self::$api_services->prepare_item_for_response( $supply, $request );
			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 201 );

			// Invalidate unit conversion cache when an ingredient supply is created.
			if ( ! empty( $supply->creation ) && in_array( $supply->type ?? '', [ 'ingredient', 'ingredients' ], true ) ) {
				$creation = (object) [ 'id' => $supply->creation ];
				Unit_Conversion::get_instance()->invalidate_cache( $creation );
			}

			return $response;
		}

		/**
		 * Find and return supplies for a given creation
		 *
		 * @param \WP_REST_Request  $request
		 * @param \WP_REST_Response $response
		 *
		 * @return \WP_Error|\WP_REST_Response
		 */
		public function read_creation_supplies( \WP_REST_Request $request, \WP_REST_Response $response ) {
			$params = $request->get_params();
			$data   = [];

			if ( isset( $params['id'] ) ) {
				$data = Supplies::get_creation_supplies( $params['id'], $params['type'] );
			}

			if ( ! wp_is_numeric_array( $data ) ) {
				return new \WP_Error( 404, __( 'No Entries Found', 'mediavine-create' ), [ 'message' => __( 'No Supplies were found for the given Creation', 'mediavine-create' ) ] );
			}
			foreach ( $data as &$supply ) {
				$supply = self::$api_services->prepare_item_for_response( $supply, $request );
			}
			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 200 );

			return $response;
		}

		/**
		 * Find one supply
		 *
		 * @param \WP_REST_Request  $request
		 * @param \WP_REST_Response $response
		 *
		 * @return \WP_Error|\WP_REST_Response
		 */
		public function find_one( \WP_REST_Request $request, \WP_REST_Response $response ) {
			$params = $request->get_params();
			$supply = self::$models_v2->mv_supplies->create( $params['id'] );

			if ( empty( $supply ) ) {
				return new \WP_Error( 404, __( 'Entry Not Found', 'mediavine-create' ), [ 'message' => __( 'The Supply could not be found', 'mediavine-create' ) ] );
			}

			$data     = self::$api_services->prepare_item_for_response( $supply, $request );
			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 200 );

			return $response;
		}

		/**
		 * Destroy a specific supply
		 *
		 * @param \WP_REST_Request  $request
		 * @param \WP_REST_Response $response
		 *
		 * @return \WP_Error|\WP_REST_Response
		 */
		public function destroy( \WP_REST_Request $request, \WP_REST_Response $response ) {
			$params  = $request->get_params();
			$deleted = self::$models_v2->mv_supplies->delete( $params['id'] );

			if ( ! $deleted ) {
				return new \WP_Error( 409, __( 'Entry Could Not Be Deleted', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the Supply could not be deleted', 'mediavine-create' ) ] );
			}
			$data     = self::$api_services->prepare_item_for_response( $deleted, $request );
			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 204 );

			return $response;
		}

		/**
		 * Order-independent fingerprint of the fields unit conversions depend on.
		 *
		 * @param array $rows Supply rows (objects or arrays).
		 * @return string[]
		 */
		private static function conversion_signature( $rows ) {
			$sig = [];
			foreach ( (array) $rows as $row ) {
				$row   = (array) $row;
				$sig[] = wp_json_encode(
					array_map(
						function ( $key ) use ( $row ) {
							return isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
						},
						[ 'item', 'amount', 'max_amount', 'unit', 'original_text' ]
					)
				);
			}
			sort( $sig );
			return $sig;
		}

		/**
		 * Old row id => new row id for a save that replaced the rows without changing them. Rows pair up by
		 * uid, then by identical text in order.
		 *
		 * @param array $previous Rows before the save.
		 * @param array $saved    Rows after the save.
		 * @return array|null Map, or null when the rows can't all be paired.
		 */
		private static function row_id_map( $previous, $saved ) {
			$map    = [];
			$unused = [];
			foreach ( (array) $saved as $row ) {
				$row      = (array) $row;
				$unused[] = $row;
			}
			foreach ( (array) $previous as $old ) {
				$old  = (array) $old;
				$pick = null;
				foreach ( $unused as $i => $new ) {
					if ( ! empty( $old['uid'] ) && isset( $new['uid'] ) && (string) $old['uid'] === (string) $new['uid'] ) {
						$pick = $i;
						break;
					}
				}
				if ( null === $pick ) {
					foreach ( $unused as $i => $new ) {
						if ( (string) ( $old['original_text'] ?? '' ) === (string) ( $new['original_text'] ?? '' ) ) {
							$pick = $i;
							break;
						}
					}
				}
				if ( null === $pick || empty( $old['id'] ) || empty( $unused[ $pick ]['id'] ) ) {
					return null;
				}
				$map[ (string) $old['id'] ] = (string) $unused[ $pick ]['id'];
				unset( $unused[ $pick ] );
			}
			return $map;
		}

		/**
		 * Set supplies for a given creation
		 *
		 * @param \WP_REST_Request  $request
		 * @param \WP_REST_Response $response
		 *
		 * @return \WP_REST_Response
		 *
		 */
		public function set_supplies( \WP_REST_Request $request, \WP_REST_Response $response ) {
			$params      = $request->get_params();
			$creation_id = $params['id'];
			$type        = $params['type'];

			$is_ingredients = in_array( $type, [ 'ingredient', 'ingredients' ], true );
			$previous       = $is_ingredients ? (array) Supplies::get_creation_supplies( $creation_id, $type ) : [];
			$before         = $is_ingredients ? self::conversion_signature( $previous ) : null;

			$deleted_count = Supplies::delete_all_supplies( $creation_id, $type );

			$data = $params['data'];

			if ( ! wp_is_numeric_array( $data ) ) {
				return $response;
			}

			foreach ( $data as &$supply ) {
				unset( $params['id'] );
				$supply['creation'] = $creation_id;
				$supply             = self::$models_v2->mv_supplies->create( $supply );
				$supply             = self::$api_services->prepare_item_for_response( $supply, $request );
			}

			// Conversions are cached per supply row id, and every save replaces the rows (new ids). When what
			// conversions are built from is unchanged, carry the cache over to the new ids; otherwise drop it.
			if ( $is_ingredients ) {
				$map = self::conversion_signature( $data ) === $before ? self::row_id_map( $previous, $data ) : null;
				if ( null === $map || ! Unit_Conversion::get_instance()->rekey_cache( $creation_id, $map ) ) {
					Unit_Conversion::get_instance()->invalidate_cache( (object) [ 'id' => $creation_id ] );
				}
			}

			$response = API_Services::set_response_data( $data, $response );
			$response->set_status( 201 );
			return $response;
		}

	}

}
