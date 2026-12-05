<?php
/**
 * Look up a LINE binding, for connectors: by LINE user id, or by WordPress
 * user id. The answer is only ever the two ids and when they were bound --
 * never an email address, a name or a picture.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Data\Users;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class LinksController {

	const NAMESPACE_V1 = 'mofoline/v1';

	/** Bumped only when a field is added; fields are never renamed or removed. */
	const SCHEMA_VERSION = 1;

	/** Bindings per page in a full listing, at most. */
	const PER_PAGE_MAX = 500;

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/links/by-line/(?P<line_user_id>[^/]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'by_line' ),
				'permission_callback' => Gate::permission( array( 'line:links:read' ), 'lookup' ),
				'args'                => array(
					'line_user_id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/links',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_links' ),
				'permission_callback' => Gate::permission( array( 'line:links:read' ), 'lookup' ),
				'args'                => array(
					'after_user_id' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'per_page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::PER_PAGE_MAX,
						'default' => 100,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/links/events',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'events' ),
				'permission_callback' => Gate::permission( array( 'line:links:read' ), 'lookup' ),
				'args'                => array(
					'since_id' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'limit'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => EventLog::LIMIT_MAX,
						'default' => EventLog::LIMIT_BASE,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => Gate::permission( array( 'line:links:read' ), 'lookup' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/links/by-user/(?P<wp_user_id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'by_user' ),
				'permission_callback' => Gate::permission( array( 'line:links:read' ), 'lookup' ),
				'args'                => array(
					'wp_user_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function by_line( WP_REST_Request $request ) {
		$line_user_id = (string) $request->get_param( 'line_user_id' );

		if ( ! self::is_line_user_id( $line_user_id ) ) {
			return new WP_Error( 'mofoline_invalid_line_user_id', __( 'A LINE user id is U followed by 32 lowercase hexadecimal characters.', 'moksa-for-line' ), array( 'status' => 400 ) );
		}

		return self::respond( self::find_by_line( $line_user_id ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function by_user( WP_REST_Request $request ) {
		return self::respond( self::find_by_user( (int) $request->get_param( 'wp_user_id' ) ) );
	}

	/**
	 * Every binding, in WordPress user id order, a page at a time. Also
	 * returns where the event log stood when the page was read: keep the
	 * value from the first page, and once the listing is done, read events
	 * from there so nothing that changed meanwhile is missed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_links( WP_REST_Request $request ): WP_REST_Response {
		$per_page = max( 1, min( self::PER_PAGE_MAX, (int) $request->get_param( 'per_page' ) ) );
		$cursor   = EventLog::cursor();
		$rows     = Users::linked_after( (int) $request->get_param( 'after_user_id' ), $per_page + 1 );
		$has_more = count( $rows ) > $per_page;
		$rows     = array_slice( $rows, 0, $per_page );
		$ids      = array_map( 'intval', wp_list_pluck( $rows, 'wp_user_id' ) );

		cache_users( $ids );
		update_meta_cache( 'user', $ids );

		$links = array();

		foreach ( $rows as $row ) {
			$link = self::shape( (int) $row->wp_user_id, (string) $row->line_user_id );

			if ( null !== $link ) {
				unset( $link['schema_version'] );
				$links[] = $link;
			}
		}

		return new WP_REST_Response(
			array(
				'items'              => $links,
				'next_after_user_id' => $ids ? (int) end( $ids ) : (int) $request->get_param( 'after_user_id' ),
				'has_more'           => $has_more,
				'events_cursor'      => $cursor,
				'schema_version'     => self::SCHEMA_VERSION,
			),
			200
		);
	}

	/**
	 * Binding changes after an event id, oldest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function events( WP_REST_Request $request ) {
		$since = $request->get_param( 'since_id' );
		$read  = EventLog::read( null === $since ? null : (int) $since, (int) $request->get_param( 'limit' ) );

		if ( is_wp_error( $read ) ) {
			return $read;
		}

		$read['schema_version'] = self::SCHEMA_VERSION;

		return new WP_REST_Response( $read, 200 );
	}

	/**
	 * A 200 here means this key, its connector and its scope work right now.
	 *
	 * @return WP_REST_Response
	 */
	public function health(): WP_REST_Response {
		$connector = Gate::current();

		return new WP_REST_Response(
			array(
				'ok'             => true,
				'plugin_version' => MOFOLINE_VERSION,
				'api_version'    => Webhooks::API_VERSION,
				'connector'      => array(
					'id'      => (string) ( $connector['id'] ?? '' ),
					'enabled' => ! empty( $connector['enabled'] ),
					'scopes'  => array_values( (array) ( $connector['scopes'] ?? array() ) ),
				),
				'time'           => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'schema_version' => self::SCHEMA_VERSION,
			),
			200
		);
	}

	/**
	 * The binding for a LINE user id, or null when it is not bound to an
	 * account that still exists.
	 *
	 * @param string $line_user_id LINE user id.
	 * @return array|null
	 */
	public static function find_by_line( string $line_user_id ) {
		$record = Users::by_line_id( $line_user_id );

		if ( ! $record || (int) $record->wp_user_id <= 0 ) {
			return null;
		}

		return self::shape( (int) $record->wp_user_id, (string) $record->line_user_id );
	}

	/**
	 * The binding for a WordPress account, or null.
	 *
	 * @param int $wp_user_id WordPress user id.
	 * @return array|null
	 */
	public static function find_by_user( int $wp_user_id ) {
		$record = Users::by_wp_id( $wp_user_id );

		if ( ! $record ) {
			return null;
		}

		return self::shape( $wp_user_id, (string) $record->line_user_id );
	}

	public static function is_line_user_id( string $value ): bool {
		return 1 === preg_match( '/^U[0-9a-f]{32}$/', $value );
	}

	/**
	 * @param int    $wp_user_id   WordPress user id.
	 * @param string $line_user_id LINE user id.
	 * @return array|null
	 */
	private static function shape( int $wp_user_id, string $line_user_id ) {
		if ( ! get_userdata( $wp_user_id ) ) {
			return null;
		}

		$linked_at = (int) get_user_meta( $wp_user_id, Users::LINKED_AT_KEY, true );

		return array(
			'wp_user_id'     => $wp_user_id,
			'line_user_id'   => $line_user_id,
			'linked_at'      => $linked_at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $linked_at ) : null,
			'schema_version' => self::SCHEMA_VERSION,
		);
	}

	/**
	 * @param array|null $link Binding.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function respond( $link ) {
		if ( null === $link ) {
			return new WP_Error( 'mofoline_not_found', __( 'No LINE binding was found.', 'moksa-for-line' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $link, 200 );
	}
}
