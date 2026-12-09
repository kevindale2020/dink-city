<?php
/**
 * The booking form's API, under /wp-json/dinkcity/v1/. Public: anyone may
 * book, so there is no login, but there is a hidden spam field and a limit per
 * visitor.
 */

defined( 'ABSPATH' ) || exit;

function dcb_now(): DateTimeImmutable {
	return new DateTimeImmutable( 'now', wp_timezone() );
}

function dcb_day_label( string $date ): array {
	$ts = ( new DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp();
	return array(
		'date'    => $date,
		'weekday' => wp_date( 'D', $ts ),
		'day'     => wp_date( 'j', $ts ),
		'month'   => wp_date( 'M', $ts ),
	);
}

/**
 * Counts an attempt from this IP address in a bucket (booking, login, signup…)
 * and says whether it is over the limit: by default 10 an hour.
 */
function dcb_rate_limited( string $bucket = 'book', int $max = 10, int $window = HOUR_IN_SECONDS ): bool {
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$key = 'dcb_rl_' . $bucket . '_' . md5( $ip . wp_salt( 'nonce' ) );
	$n   = (int) get_transient( $key );
	if ( $n >= $max ) {
		return true;
	}
	set_transient( $key, $n + 1, $window );
	return false;
}

function dcb_rest_availability( WP_REST_Request $req ) {
	$cfg   = dcb_config();
	$now   = dcb_now();
	$dates = dcb_bookable_dates( $now, $cfg );
	$date  = (string) $req->get_param( 'date' );
	if ( ! in_array( $date, $dates, true ) ) {
		$date = $dates[0];
	}
	$counts = dcb_counts( $date . ' 00:00:00', $date . ' 23:59:59' );
	$hours  = array();
	foreach ( dcb_day_hours( $date, $now, $cfg ) as $hour ) {
		$free    = max( 0, $cfg['courts'] - (int) ( $counts[ $hour['start'] ] ?? 0 ) );
		$ts      = ( new DateTimeImmutable( $hour['start'], wp_timezone() ) )->getTimestamp();
		$hours[] = array(
			'time'      => $hour['time'],
			'label'     => wp_date( 'g:i A', $ts ),
			'price'     => $hour['price'],
			'peak'      => $hour['peak'],
			'free'      => $free,
			'past'      => $hour['past'],
			'available' => ! $hour['past'] && $free > 0,
		);
	}
	return rest_ensure_response(
		array(
			'date'   => $date,
			'dates'  => array_map( 'dcb_day_label', $dates ),
			'courts' => $cfg['courts'],
			'hours'  => $hours,
		)
	);
}

function dcb_rest_book( WP_REST_Request $req ) {
	// The hidden "website" field is empty for people and filled in by most spam bots.
	if ( '' !== trim( (string) $req->get_param( 'website' ) ) ) {
		return new WP_Error( 'spam', 'Something went wrong. Please try again.', array( 'status' => 400 ) );
	}
	if ( dcb_rate_limited() ) {
		return new WP_Error( 'rate', 'Too many tries. Please wait a while, or call us.', array( 'status' => 429 ) );
	}

	$cfg  = dcb_config();
	$now  = dcb_now();
	$in   = (array) $req->get_json_params() + (array) $req->get_body_params();
	$user = wp_get_current_user();
	if ( $user->exists() ) {
		// Logged in: the booking uses the account's details and shows in My bookings.
		$in['name']  = $user->display_name;
		$in['email'] = $user->user_email;
		$in['phone'] = (string) get_user_meta( $user->ID, 'dcb_phone', true );
	}
	list( $clean, $errors ) = dcb_validate_booking( $in, $now, $cfg );
	if ( $errors ) {
		return new WP_Error( 'invalid', 'Please check the form.', array( 'status' => 400, 'fields' => $errors ) );
	}
	if ( ! is_email( $clean['email'] ) ) {
		return new WP_Error( 'invalid', 'Please check the form.', array( 'status' => 400, 'fields' => array( 'email' => 'Enter a valid email address.' ) ) );
	}
	if ( dcb_active_count_for_email( $clean['email'], $now->format( 'Y-m-d H:i:s' ) ) >= $cfg['max_active'] ) {
		return new WP_Error( 'limit', 'You already have ' . $cfg['max_active'] . ' upcoming bookings. Cancel one, or call us.', array( 'status' => 409 ) );
	}

	$clean['user_id'] = $user->exists() ? $user->ID : null;
	$booking          = dcb_create_booking( $clean, (int) $cfg['courts'] );
	if ( is_wp_error( $booking ) ) {
		$booking->add_data( array( 'status' => 'full' === $booking->get_error_code() ? 409 : 500 ) );
		return $booking;
	}
	$emailed = dcb_notify( 'booking.created', $booking );
	return rest_ensure_response( dcb_public_booking( $booking ) + array( 'emailed' => $emailed ) );
}

function dcb_rest_lookup( WP_REST_Request $req ) {
	$booking = dcb_get_booking_by_token( (string) $req->get_param( 'token' ) );
	if ( ! $booking ) {
		return new WP_Error( 'not_found', 'We could not find that booking.', array( 'status' => 404 ) );
	}
	$start = new DateTimeImmutable( $booking->start_at, wp_timezone() );
	return rest_ensure_response(
		dcb_public_booking( $booking ) + array( 'can_cancel' => 'confirmed' === $booking->status && dcb_can_cancel( $start, dcb_now(), dcb_config() ) )
	);
}

function dcb_rest_cancel( WP_REST_Request $req ) {
	$booking = dcb_get_booking_by_token( (string) $req->get_param( 'token' ) );
	if ( ! $booking ) {
		return new WP_Error( 'not_found', 'We could not find that booking.', array( 'status' => 404 ) );
	}
	if ( 'confirmed' !== $booking->status ) {
		return new WP_Error( 'already', 'This booking is already cancelled.', array( 'status' => 409 ) );
	}
	$cfg   = dcb_config();
	$start = new DateTimeImmutable( $booking->start_at, wp_timezone() );
	if ( ! dcb_can_cancel( $start, dcb_now(), $cfg ) ) {
		return new WP_Error( 'too_late', 'Free cancellation ends ' . $cfg['cancel_hours'] . ' hours before your game. Please call the front desk.', array( 'status' => 409 ) );
	}
	dcb_cancel_booking( (int) $booking->id );
	$booking = dcb_get_booking( (int) $booking->id );
	dcb_notify( 'booking.cancelled', $booking );
	return rest_ensure_response( dcb_public_booking( $booking ) );
}

add_action(
	'rest_api_init',
	static function (): void {
		$public = '__return_true';
		register_rest_route( 'dinkcity/v1', '/availability', array( 'methods' => 'GET', 'callback' => 'dcb_rest_availability', 'permission_callback' => $public ) );
		register_rest_route( 'dinkcity/v1', '/bookings', array( 'methods' => 'POST', 'callback' => 'dcb_rest_book', 'permission_callback' => $public ) );
		register_rest_route( 'dinkcity/v1', '/bookings/(?P<token>[a-f0-9]{32})', array( 'methods' => 'GET', 'callback' => 'dcb_rest_lookup', 'permission_callback' => $public ) );
		register_rest_route( 'dinkcity/v1', '/bookings/(?P<token>[a-f0-9]{32})/cancel', array( 'methods' => 'POST', 'callback' => 'dcb_rest_cancel', 'permission_callback' => $public ) );
	}
);
