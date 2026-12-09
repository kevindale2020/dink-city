<?php
/**
 * Endpoints n8n calls on a schedule, under /wp-json/dinkcity/v1/n8n/. They
 * need the site's key (Court bookings → Settings) in the X-DinkCity-Key header.
 *
 * POST n8n/due {"kind":"reminder"|"review"}  bookings to email now, each once
 * GET  n8n/summary?date=YYYY-MM-DD           the day's bookings for the owner
 */

defined( 'ABSPATH' ) || exit;

function dcb_n8n_allowed( WP_REST_Request $req ): bool {
	$key = (string) get_option( 'dcb_api_key', '' );
	return strlen( $key ) >= 32 && hash_equals( $key, (string) $req->get_header( 'x-dinkcity-key' ) );
}

function dcb_n8n_booking( object $booking ): array {
	return dcb_public_booking( $booking ) + array(
		'email'      => $booking->email,
		'phone'      => $booking->phone,
		'first_name' => strtok( $booking->name, ' ' ),
		'review_url' => dcb_review_url( $booking ),
	);
}

function dcb_rest_n8n_due( WP_REST_Request $req ) {
	$kind = (string) $req->get_param( 'kind' );
	if ( ! in_array( $kind, array( 'reminder', 'review' ), true ) ) {
		return new WP_Error( 'kind', 'kind must be reminder or review.', array( 'status' => 400 ) );
	}
	return rest_ensure_response(
		array(
			'kind'     => $kind,
			'bookings' => array_values( array_map( 'dcb_n8n_booking', dcb_claim_due( $kind, dcb_now() ) ) ),
		)
	);
}

function dcb_rest_n8n_summary( WP_REST_Request $req ) {
	global $wpdb;
	$cfg  = dcb_config();
	$now  = dcb_now();
	$date = (string) $req->get_param( 'date' );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
		$date = $now->format( 'Y-m-d' );
	}
	$day      = new DateTimeImmutable( $date, wp_timezone() );
	$bookings = dcb_list_bookings( $date . ' 00:00:00', $date . ' 23:59:59' );
	$tomorrow = $day->modify( '+1 day' )->format( 'Y-m-d' );
	$table    = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cancelled = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'cancelled' AND start_at BETWEEN %s AND %s", $date . ' 00:00:00', $date . ' 23:59:59' ) );
	$rtable    = dcb_reviews_table();
	$pending   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rtable} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$slots     = (int) $cfg['courts'] * ( (int) $cfg['close_hour'] - (int) $cfg['open_hour'] );

	return rest_ensure_response(
		array(
			'date'            => $date,
			'label'           => wp_date( 'l, F j', $day->getTimestamp() ),
			'count'           => count( $bookings ),
			'total'           => array_sum( array_map( static fn( $b ) => (int) $b->price, $bookings ) ),
			'cancelled'       => $cancelled,
			'court_hours'     => $slots,
			'occupancy'       => $slots ? round( 100 * count( $bookings ) / $slots ) : 0,
			'tomorrow_count'  => count( dcb_list_bookings( $tomorrow . ' 00:00:00', $tomorrow . ' 23:59:59' ) ),
			'pending_reviews' => $pending,
			'admin_url'       => admin_url( 'admin.php?page=dcb-bookings&date=' . $date ),
			'reviews_url'     => admin_url( 'admin.php?page=dcb-reviews' ),
			'notify_email'    => dcb_notify_email(),
			'bookings'        => array_map(
				static fn( $b ) => array(
					'time'  => wp_date( 'g:i A', ( new DateTimeImmutable( $b->start_at, wp_timezone() ) )->getTimestamp() ),
					'court' => (int) $b->court,
					'name'  => $b->name,
					'phone' => $b->phone,
					'price' => (int) $b->price,
				),
				$bookings
			),
		)
	);
}

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route( 'dinkcity/v1', '/n8n/due', array( 'methods' => 'POST', 'callback' => 'dcb_rest_n8n_due', 'permission_callback' => 'dcb_n8n_allowed' ) );
		register_rest_route( 'dinkcity/v1', '/n8n/summary', array( 'methods' => 'GET', 'callback' => 'dcb_rest_n8n_summary', 'permission_callback' => 'dcb_n8n_allowed' ) );
	}
);
