<?php
/**
 * Plugin Name:  Dink City Booking
 * Description:  Court booking for Dink City: 4 courts, 1-hour slots, peak and off-peak prices, free cancellation up to 12 hours before, a day sheet for staff, player reviews, player accounts, a contact form, and n8n hooks for emails. Shortcodes: [dinkcity_booking], [dinkcity_next_free], [dinkcity_reviews], [dinkcity_account], [dinkcity_contact].
 * Version:      1.3.2
 * Author:       kevindale2020
 * Plugin URI:   https://github.com/kevindale2020/dink-city
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * License:      GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

const DCB_VERSION    = '1.3.2';
const DCB_DB_VERSION = '3';

require_once __DIR__ . '/includes/logic.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/reviews.php';
require_once __DIR__ . '/includes/n8n.php';
require_once __DIR__ . '/includes/mail.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/contact.php';
require_once __DIR__ . '/includes/hardening.php';
require_once __DIR__ . '/includes/admin.php';

/** The venue's rules (includes/logic.php), changeable with the dcb_config filter. */
function dcb_config(): array {
	return (array) apply_filters( 'dcb_config', dcb_default_config() );
}

register_activation_hook( __FILE__, 'dcb_install' );
add_action(
	'plugins_loaded',
	static function (): void {
		if ( get_option( 'dcb_db_version' ) !== DCB_DB_VERSION ) {
			dcb_install();
		}
	}
);

// Registered on init, not wp_enqueue_scripts: block themes run shortcodes before wp_enqueue_scripts fires.
add_action(
	'init',
	static function (): void {
		wp_register_style( 'dcb-booking', plugins_url( 'assets/booking.css', __FILE__ ), array(), DCB_VERSION . '.' . filemtime( __DIR__ . '/assets/booking.css' ) );
		wp_register_script( 'dcb-booking', plugins_url( 'assets/booking.js', __FILE__ ), array(), DCB_VERSION . '.' . filemtime( __DIR__ . '/assets/booking.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}
);

/** [dinkcity_booking]: the booking form, or the cancel screen when the link from the email is opened. */
add_shortcode(
	'dinkcity_booking',
	static function (): string {
		wp_enqueue_style( 'dcb-booking' );
		wp_enqueue_script( 'dcb-booking' );
		$cfg = dcb_config();
		wp_localize_script(
			'dcb-booking',
			'DCB',
			array(
				'api'         => esc_url_raw( rest_url( 'dinkcity/v1/' ) ),
				'cancelHours' => (int) $cfg['cancel_hours'],
				'account'     => dcb_account_url(),
				// Logged in: the form books with the account (the REST call needs this nonce to know who it is).
				'user'        => is_user_logged_in() ? array( 'name' => wp_get_current_user()->display_name, 'email' => wp_get_current_user()->user_email ) : null,
				'nonce'       => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			)
		);
		return '<div class="dcb" id="dcb-app" aria-live="polite"><noscript>Booking needs JavaScript. Please turn it on, or call the front desk.</noscript><p class="dcb-loading">Loading open courts…</p></div>';
	}
);

/** [dinkcity_next_free]: "Next free court: today at 5:00 PM". */
add_shortcode(
	'dinkcity_next_free',
	static function (): string {
		$cfg    = dcb_config();
		$now    = dcb_now();
		$dates  = dcb_bookable_dates( $now, $cfg );
		$counts = dcb_counts( $dates[0] . ' 00:00:00', end( $dates ) . ' 23:59:59' );
		$next   = dcb_next_free( $now, $counts, $cfg );
		if ( ! $next ) {
			return '<span class="dcb-next">All courts are booked this week.</span>';
		}
		$ts   = ( new DateTimeImmutable( $next['date'] . ' ' . $next['time'], wp_timezone() ) )->getTimestamp();
		$diff = (int) ( new DateTimeImmutable( $next['date'], wp_timezone() ) )->diff( $now->setTime( 0, 0 ) )->days;
		$day  = 0 === $diff ? 'today' : ( 1 === $diff ? 'tomorrow' : wp_date( 'l', $ts ) );
		return '<span class="dcb-next">Next free court: ' . esc_html( $day . ' at ' . wp_date( 'g:i A', $ts ) ) . '</span>';
	}
);
