<?php
/**
 * After a booking or a cancellation: WordPress's own emails (if the server can
 * send mail), and the webhook n8n listens on.
 */

defined( 'ABSPATH' ) || exit;

function dcb_cancel_url( object $booking ): string {
	$page = (int) get_option( 'dcb_booking_page_id', 0 );
	$base = $page ? get_permalink( $page ) : home_url( '/book-a-court/' );
	return add_query_arg( 'dcb_cancel', $booking->token, $base );
}

/** What a booking looks like to the outside: emails, the webhook, the REST answers. */
function dcb_public_booking( object $booking ): array {
	$start = new DateTimeImmutable( $booking->start_at, wp_timezone() );
	return array(
		'id'         => (int) $booking->id,
		'court'      => (int) $booking->court,
		'date'       => $start->format( 'Y-m-d' ),
		'time'       => $start->format( 'H:i' ),
		'start'      => $start->format( DATE_ATOM ),
		'end'        => $start->modify( '+1 hour' )->format( DATE_ATOM ),
		'label'      => wp_date( 'l, F j', $start->getTimestamp() ) . ', ' . wp_date( 'g:i A', $start->getTimestamp() ) . ' to ' . wp_date( 'g:i A', $start->modify( '+1 hour' )->getTimestamp() ),
		'price'      => (int) $booking->price,
		'status'     => $booking->status,
		'name'       => $booking->name,
		'cancel_url' => dcb_cancel_url( $booking ),
	);
}

/** Returns whether the player's email was handed to the mail server. */
function dcb_notify( string $event, object $booking ): bool {
	$sent  = false;
	$data  = dcb_public_booking( $booking );
	$site  = get_bloginfo( 'name' );
	$admin = dcb_notify_email();
	$peso  = '₱' . number_format( $data['price'] );

	if ( get_option( 'dcb_send_emails', '1' ) ) {
		if ( 'booking.created' === $event ) {
			$sent = wp_mail(
				$booking->email,
				"Your court is booked: {$data['label']}",
				"Hi {$booking->name},\n\nYour court at {$site} is booked.\n\n"
				. "When: {$data['label']}\nCourt: {$data['court']}\nPrice: {$peso}, paid at the front desk\n\n"
				. "Please check in 10 minutes before your time.\n\n"
				. "Need to cancel? It's free up to 12 hours before:\n{$data['cancel_url']}\n\n{$site}"
			);
			wp_mail( $admin, "New booking: {$data['label']}, court {$data['court']}", "{$booking->name} ({$booking->email}" . ( $booking->phone ? ", {$booking->phone}" : '' ) . ")\n{$data['label']}\nCourt {$data['court']}, {$peso}" );
		} elseif ( 'booking.cancelled' === $event ) {
			$sent = wp_mail( $booking->email, "Booking cancelled: {$data['label']}", "Hi {$booking->name},\n\nYour booking for {$data['label']} (court {$data['court']}) is cancelled. Nothing to pay.\n\n{$site}" );
			wp_mail( $admin, "Cancelled: {$data['label']}, court {$data['court']}", "{$booking->name} ({$booking->email}) cancelled {$data['label']}, court {$data['court']}." );
		}
	}

	// n8n answers 200 once it has the booking, and then sends the player's email itself.
	$hooked = dcb_send_webhook( $event, array( 'booking' => $data + array( 'email' => $booking->email, 'phone' => $booking->phone ) ) );

	do_action( 'dcb_' . str_replace( '.', '_', $event ), $booking );
	return (bool) $sent || $hooked;
}

/**
 * POSTs an event to the n8n webhook (Settings → Webhook URL) with the site's
 * key in X-DinkCity-Key. Returns whether n8n took it (a 2xx answer).
 */
function dcb_send_webhook( string $event, array $payload ): bool {
	$url = trim( (string) get_option( 'dcb_webhook_url', '' ) );
	if ( '' === $url || ! wp_http_validate_url( $url ) ) {
		return false;
	}
	$body     = wp_json_encode( array( 'event' => $event, 'site' => home_url(), 'notify_email' => dcb_notify_email() ) + $payload );
	$key      = (string) get_option( 'dcb_api_key', '' );
	$response = wp_remote_post(
		$url,
		array(
			'body'    => $body,
			'timeout' => 5,
			'headers' => array(
				'Content-Type'         => 'application/json',
				'X-DinkCity-Key'       => $key,
				'X-DinkCity-Signature' => hash_hmac( 'sha256', $body, $key ),
			),
		)
	);
	$code = (int) wp_remote_retrieve_response_code( $response );
	return $code >= 200 && $code < 300;
}

/** Where the venue's own emails go (Settings → Venue email). */
function dcb_notify_email(): string {
	return (string) ( get_option( 'dcb_notify_email' ) ?: get_option( 'admin_email' ) );
}
