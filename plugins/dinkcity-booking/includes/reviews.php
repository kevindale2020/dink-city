<?php
/**
 * Player reviews. Only a player with a real booking can review, through the
 * link n8n emails them after the game (?dcb_review=TOKEN on the booking page).
 * Reviews wait in wp-admin → Court bookings → Reviews until staff approve them,
 * and [dinkcity_reviews] shows the approved ones.
 */

defined( 'ABSPATH' ) || exit;

function dcb_review_url( object $booking ): string {
	$page = (int) get_option( 'dcb_booking_page_id', 0 );
	$base = $page ? get_permalink( $page ) : home_url( '/book-a-court/' );
	return add_query_arg( 'dcb_review', $booking->token, $base );
}

/** The booking behind a review link, or a WP_Error. */
function dcb_reviewable_booking( string $token ) {
	$booking = dcb_get_booking_by_token( $token );
	if ( ! $booking || 'confirmed' !== $booking->status ) {
		return new WP_Error( 'not_found', 'We could not find that game. Reviews are only for games that were played.', array( 'status' => 404 ) );
	}
	return $booking;
}

function dcb_rest_review_lookup( WP_REST_Request $req ) {
	$booking = dcb_reviewable_booking( (string) $req->get_param( 'token' ) );
	if ( is_wp_error( $booking ) ) {
		return $booking;
	}
	$start = new DateTimeImmutable( $booking->start_at, wp_timezone() );
	$data  = dcb_public_booking( $booking );
	return rest_ensure_response(
		array(
			'label'    => $data['label'],
			'court'    => $data['court'],
			'window'   => dcb_review_window( $start, dcb_now() ),
			'reviewed' => (bool) dcb_get_review_for_booking( (int) $booking->id ),
			'name'     => dcb_short_name( $booking->name ),
		)
	);
}

function dcb_rest_review_create( WP_REST_Request $req ) {
	if ( '' !== trim( (string) $req->get_param( 'website' ) ) ) {
		return new WP_Error( 'spam', 'Something went wrong. Please try again.', array( 'status' => 400 ) );
	}
	if ( dcb_rate_limited( 'review' ) ) {
		return new WP_Error( 'rate', 'Too many tries. Please wait a while.', array( 'status' => 429 ) );
	}
	$booking = dcb_reviewable_booking( (string) $req->get_param( 'token' ) );
	if ( is_wp_error( $booking ) ) {
		return $booking;
	}
	$window = dcb_review_window( new DateTimeImmutable( $booking->start_at, wp_timezone() ), dcb_now() );
	if ( 'open' !== $window ) {
		return new WP_Error( $window, 'early' === $window ? 'You can review once your game is over.' : 'Reviews close 30 days after the game.', array( 'status' => 409 ) );
	}
	list( $clean, $errors ) = dcb_validate_review( (array) $req->get_json_params() + (array) $req->get_body_params() );
	if ( $errors ) {
		return new WP_Error( 'invalid', 'Please check the form.', array( 'status' => 400, 'fields' => $errors ) );
	}
	$id = dcb_create_review( (int) $booking->id, $clean );
	if ( ! $id ) {
		return new WP_Error( 'already', 'You already reviewed this game. Thank you!', array( 'status' => 409 ) );
	}
	dcb_send_webhook(
		'review.created',
		array(
			'review'  => $clean + array( 'id' => $id, 'admin_url' => admin_url( 'admin.php?page=dcb-reviews' ) ),
			'booking' => dcb_public_booking( $booking ),
		)
	);
	return rest_ensure_response( array( 'ok' => true ) );
}

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route( 'dinkcity/v1', '/reviews/(?P<token>[a-f0-9]{32})', array( 'methods' => 'GET', 'callback' => 'dcb_rest_review_lookup', 'permission_callback' => '__return_true' ) );
		register_rest_route( 'dinkcity/v1', '/reviews/(?P<token>[a-f0-9]{32})', array( 'methods' => 'POST', 'callback' => 'dcb_rest_review_create', 'permission_callback' => '__return_true' ) );
	}
);

/** The cards shown before any real review is approved. Always labelled as samples. */
function dcb_sample_reviews(): array {
	return array(
		array( 'rating' => 0, 'text' => 'Booked a 6 AM court on my phone in under a minute. The courts were dry even after a night of rain.', 'name' => 'Sample review · Weekday regular' ),
		array( 'rating' => 0, 'text' => 'I had never played before. The Saturday clinic had me rallying by the end of the morning.', 'name' => 'Sample review · Clinic beginner' ),
		array( 'rating' => 0, 'text' => 'Open Play on Thursday is the best part of my week. Good lights, good people.', 'name' => 'Sample review · Open Play regular' ),
	);
}

/**
 * [dinkcity_reviews count="3"]: the newest approved reviews. Until there is
 * one, the sample cards with a line saying they are samples.
 */
add_shortcode(
	'dinkcity_reviews',
	static function ( $atts ): string {
		$atts  = shortcode_atts( array( 'count' => 3 ), $atts );
		$count = max( 1, min( 12, (int) $atts['count'] ) );
		wp_enqueue_style( 'dcb-booking' );

		$real  = dcb_list_reviews( 'approved', $count );
		$cards = array();
		foreach ( $real as $r ) {
			$cards[] = array(
				'rating' => (int) $r->rating,
				'text'   => $r->text,
				'name'   => $r->name . ' · Played ' . wp_date( 'M Y', ( new DateTimeImmutable( (string) $r->start_at, wp_timezone() ) )->getTimestamp() ),
			);
		}
		$note = '';
		if ( ! $cards ) {
			$cards = dcb_sample_reviews();
			$note  = '<p class="dcb-reviews-note">Sample reviews. Dink City is a demo venue, so these are written as examples, not by real customers. Players can review after their game.</p>';
		}

		$out = $note . '<div class="dcb-reviews">';
		foreach ( $cards as $c ) {
			$stars = $c['rating'] ? '<p class="dcb-stars" aria-label="' . esc_attr( $c['rating'] . ' out of 5 stars' ) . '">' . str_repeat( '★', $c['rating'] ) . '<span>' . str_repeat( '★', 5 - $c['rating'] ) . '</span></p>' : '';
			$out  .= '<figure class="dcb-review">' . $stars . '<blockquote>“' . esc_html( $c['text'] ) . '”</blockquote><figcaption>' . esc_html( $c['name'] ) . '</figcaption></figure>';
		}
		return $out . '</div>';
	}
);

add_action(
	'admin_menu',
	static function (): void {
		global $wpdb;
		$table   = dcb_reviews_table();
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$bubble  = $pending ? ' <span class="awaiting-mod">' . $pending . '</span>' : '';
		add_submenu_page( 'dcb-bookings', 'Reviews', 'Reviews' . $bubble, 'manage_options', 'dcb-reviews', 'dcb_reviews_page' );
	},
	11
);

add_action(
	'admin_post_dcb_review_status',
	static function (): void {
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'dcb_review_' . $id ) || ! in_array( $status, array( 'approved', 'hidden', 'delete' ), true ) ) {
			wp_die( 'Not allowed.' );
		}
		dcb_set_review_status( $id, $status );
		wp_safe_redirect( add_query_arg( array( 'page' => 'dcb-reviews', 'done' => $status ), admin_url( 'admin.php' ) ) );
		exit;
	}
);

function dcb_reviews_page(): void {
	$labels = array( 'approved' => 'Review approved: it shows on the homepage.', 'hidden' => 'Review hidden.', 'delete' => 'Review deleted.' );
	$done   = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	echo '<div class="wrap"><h1>Reviews</h1>';
	if ( isset( $labels[ $done ] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $labels[ $done ] ) . '</p></div>';
	}
	echo '<p>Players get a review link by email after their game. New reviews wait here until you approve them; approved ones show on the homepage, newest first.</p>';
	$rows = dcb_list_reviews( '', 200 );
	if ( ! $rows ) {
		echo '<p><em>No reviews yet.</em></p></div>';
		return;
	}
	echo '<table class="widefat striped"><thead><tr><th>Stars</th><th style="width:40%">Review</th><th>Shown as</th><th>Game</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
	foreach ( $rows as $r ) {
		$game = $r->start_at ? wp_date( 'M j, g:i A', ( new DateTimeImmutable( $r->start_at, wp_timezone() ) )->getTimestamp() ) : '';
		echo '<tr><td style="color:#c9a100;white-space:nowrap">' . esc_html( str_repeat( '★', (int) $r->rating ) . str_repeat( '☆', 5 - (int) $r->rating ) ) . '</td>';
		echo '<td>' . esc_html( $r->text ) . '</td><td>' . esc_html( $r->name ) . '<br><small>' . esc_html( (string) $r->email ) . '</small></td><td>' . esc_html( $game ) . '</td>';
		echo '<td><strong>' . esc_html( ucfirst( $r->status ) ) . '</strong></td><td>';
		$actions = array( 'approved' => 'Approve', 'hidden' => 'Hide', 'delete' => 'Delete' );
		unset( $actions[ $r->status ] );
		foreach ( $actions as $status => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 4px 0"' . ( 'delete' === $status ? ' onsubmit="return confirm(\'Delete this review for good?\')"' : '' ) . '>';
			wp_nonce_field( 'dcb_review_' . $r->id );
			echo '<input type="hidden" name="action" value="dcb_review_status"><input type="hidden" name="id" value="' . (int) $r->id . '"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
			echo '<button class="button' . ( 'approved' === $status ? ' button-primary' : '' ) . '"' . ( 'delete' === $status ? ' style="color:#b32d2e"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table></div>';
}
