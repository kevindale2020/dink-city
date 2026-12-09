<?php
/**
 * WordPress's own emails (account verification, password resets, "your
 * password was changed") sent through n8n, because the server cannot send
 * mail itself. Each wp_mail() call becomes a "mail.send" webhook event, and n8n
 * sends it from the venue's Gmail.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, array $atts ) {
		if ( null !== $short_circuit || ! get_option( 'dcb_mail_via_n8n', '1' ) || '' === trim( (string) get_option( 'dcb_webhook_url', '' ) ) ) {
			return $short_circuit;
		}
		$to = $atts['to'];
		if ( ! is_array( $to ) ) {
			$to = explode( ',', (string) $to );
		}
		$to = array_values( array_filter( array_map( static fn( $a ) => sanitize_email( trim( (string) $a ) ), $to ), 'is_email' ) );
		if ( ! $to ) {
			return false;
		}
		$headers = is_array( $atts['headers'] ) ? implode( "\n", $atts['headers'] ) : (string) $atts['headers'];
		$sent    = dcb_send_webhook(
			'mail.send',
			array(
				'mail' => array(
					'to'      => implode( ', ', $to ),
					'subject' => wp_specialchars_decode( (string) $atts['subject'], ENT_QUOTES ),
					'message' => (string) $atts['message'],
					'is_html' => false !== stripos( $headers, 'text/html' ),
				),
			)
		);
		if ( ! $sent ) {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'n8n did not accept the email.', $atts ) );
		}
		return $sent;
	},
	10,
	2
);

// The site name in WordPress's own subjects, like "[Dink City] Password Reset".
add_filter( 'wp_mail_from_name', static fn() => get_bloginfo( 'name' ) );
