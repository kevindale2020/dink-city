<?php
/**
 * Run: php tests/test-logic.php   (no WordPress needed)
 */

define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../includes/logic.php';

$failed = 0;
function check( string $name, $got, $want ): void {
	global $failed;
	if ( $got === $want ) {
		echo "ok   $name\n";
		return;
	}
	$failed++;
	echo "FAIL $name\n  got:  " . json_encode( $got ) . "\n  want: " . json_encode( $want ) . "\n";
}

$tz  = new DateTimeZone( 'Asia/Manila' );
$cfg = dcb_default_config();
$at  = static fn( string $s ) => new DateTimeImmutable( $s, $tz );

// Prices: 2026-12-15 is a Tuesday, 2026-12-19 a Saturday.
check( 'weekday morning is off-peak', dcb_price( $at( '2026-12-15 06:00' ), $cfg ), 350 );
check( 'weekday 15:00 is off-peak', dcb_price( $at( '2026-12-15 15:00' ), $cfg ), 350 );
check( 'weekday 16:00 is peak', dcb_price( $at( '2026-12-15 16:00' ), $cfg ), 500 );
check( 'Saturday morning is peak', dcb_price( $at( '2026-12-19 06:00' ), $cfg ), 500 );
check( 'Sunday is peak', dcb_price( $at( '2026-12-20 09:00' ), $cfg ), 500 );

// Dates and hours.
$now = $at( '2026-12-15 08:30' );
$dates = dcb_bookable_dates( $now, $cfg );
check( '7 dates from today', array( count( $dates ), $dates[0], $dates[6] ), array( 7, '2026-12-15', '2026-12-21' ) );
$hours = dcb_day_hours( '2026-12-15', $now, $cfg );
check( '16 hours, 6:00 to 21:00', array( count( $hours ), $hours[0]['time'], $hours[15]['time'] ), array( 16, '06:00', '21:00' ) );
check( '8:00 has started at 8:30', $hours[2]['past'], true );
check( '9:00 is still open at 8:30', $hours[3]['past'], false );
check( 'start keeps seconds for the database', $hours[3]['start'], '2026-12-15 09:00:00' );

// Validation.
$ok = array( 'date' => '2026-12-16', 'time' => '17:00', 'name' => '  Ana   Reyes ', 'email' => 'Ana@Example.com ', 'phone' => '+63 917 123 4567' );
list( $clean, $errors ) = dcb_validate_booking( $ok, $now, $cfg );
check( 'valid booking', $errors, array() );
check( 'cleaned', $clean, array( 'date' => '2026-12-16', 'time' => '17:00', 'start' => '2026-12-16 17:00:00', 'name' => 'Ana Reyes', 'email' => 'ana@example.com', 'phone' => '+63 917 123 4567', 'price' => 500 ) );
check( 'date too far', array_keys( dcb_validate_booking( array( 'date' => '2026-12-22' ) + $ok, $now, $cfg )[1] ), array( 'date' ) );
check( 'date in the past', array_keys( dcb_validate_booking( array( 'date' => '2026-12-14' ) + $ok, $now, $cfg )[1] ), array( 'date' ) );
check( 'hour already started', dcb_validate_booking( array( 'date' => '2026-12-15', 'time' => '08:00' ) + $ok, $now, $cfg )[1], array( 'time' => 'That hour has already started. Pick a later one.' ) );
check( 'before opening', array_keys( dcb_validate_booking( array( 'time' => '05:00' ) + $ok, $now, $cfg )[1] ), array( 'time' ) );
check( '22:00 is closed', array_keys( dcb_validate_booking( array( 'time' => '22:00' ) + $ok, $now, $cfg )[1] ), array( 'time' ) );
check( 'half hours refused', array_keys( dcb_validate_booking( array( 'time' => '17:30' ) + $ok, $now, $cfg )[1] ), array( 'time' ) );
check( 'bad email, short name, bad phone', array_keys( dcb_validate_booking( array( 'name' => 'A', 'email' => 'nope', 'phone' => 'call me' ) + $ok, $now, $cfg )[1] ), array( 'name', 'email', 'phone' ) );
check( 'phone optional', dcb_validate_booking( array( 'phone' => '' ) + $ok, $now, $cfg )[1], array() );
check( 'arrays are not strings', array_keys( dcb_validate_booking( array( 'name' => array( 'x' ), 'date' => array() ) + $ok, $now, $cfg )[1] ), array( 'date', 'name' ) );

// Cancelling.
check( 'can cancel 12h before', dcb_can_cancel( $at( '2026-12-15 20:30' ), $now, $cfg ), true );
check( 'cannot cancel 11h59 before', dcb_can_cancel( $at( '2026-12-15 20:29' ), $now, $cfg ), false );

// Next free court.
check( 'next free is the next hour', dcb_next_free( $now, array(), $cfg ), array( 'date' => '2026-12-15', 'time' => '09:00', 'free' => 4, 'price' => 350 ) );
check( 'skips full hours', dcb_next_free( $now, array( '2026-12-15 09:00:00' => 4, '2026-12-15 10:00:00' => 3 ), $cfg ), array( 'date' => '2026-12-15', 'time' => '10:00', 'free' => 1, 'price' => 350 ) );
check( 'after closing, tomorrow 6:00', dcb_next_free( $at( '2026-12-15 21:10' ), array(), $cfg )['date'] . ' ' . dcb_next_free( $at( '2026-12-15 21:10' ), array(), $cfg )['time'], '2026-12-16 06:00' );

// Reviews.
check( 'review early during the game', dcb_review_window( $at( '2026-12-15 08:30' ), $now ), 'early' );
check( 'review open at the end of the game', dcb_review_window( $at( '2026-12-15 07:30' ), $now ), 'open' );
check( 'review closed after 30 days', dcb_review_window( $at( '2026-11-14 07:00' ), $now ), 'closed' );
$rv = array( 'rating' => '5', 'text' => '  Great courts,   friendly staff. ', 'name' => ' Ana R. ' );
check( 'valid review', dcb_validate_review( $rv ), array( array( 'rating' => 5, 'text' => 'Great courts, friendly staff.', 'name' => 'Ana R.' ), array() ) );
check( 'bad review', array_keys( dcb_validate_review( array( 'rating' => 6, 'text' => 'short', 'name' => '' ) )[1] ), array( 'rating', 'text', 'name' ) );
check( 'no stars', array_keys( dcb_validate_review( array( 'rating' => 0 ) + $rv )[1] ), array( 'rating' ) );
check( 'review over 500 chars', array_keys( dcb_validate_review( array( 'text' => str_repeat( 'a', 501 ) ) + $rv )[1] ), array( 'text' ) );
check( 'short name', dcb_short_name( '  Ana  Maria Reyes ' ), 'Ana R.' );
check( 'one-word name', dcb_short_name( 'Ana' ), 'Ana' );

// Accounts.
$su = array( 'name' => ' Ana  Reyes ', 'email' => ' Ana@Example.com', 'phone' => '', 'password' => 'courtside1', 'password2' => 'courtside1' );
check( 'valid sign-up', dcb_validate_signup( $su ), array( array( 'name' => 'Ana Reyes', 'email' => 'ana@example.com', 'phone' => '', 'password' => 'courtside1' ), array() ) );
check( 'short password', dcb_validate_signup( array( 'password' => 'short', 'password2' => 'short' ) + $su )[1], array( 'password' => 'Use at least 8 characters.' ) );
check( 'passwords differ', array_keys( dcb_validate_signup( array( 'password2' => 'courtside2' ) + $su )[1] ), array( 'password2' ) );
check( 'spaces-only password', dcb_password_problem( '         ' ), 'Enter a password.' );
check( 'bad sign-up', array_keys( dcb_validate_signup( array( 'name' => 'A', 'email' => 'ana@', 'phone' => 'call', 'password' => array() ) )[1] ), array( 'name', 'email', 'phone', 'password' ) );

// Contact form.
$ct = array( 'name' => ' Ana  Reyes ', 'email' => 'Ana@Example.com ', 'phone' => '', 'topic' => 'lessons', 'message' => " Hi!\r\nIs Saturday's clinic full? " );
check( 'valid message', dcb_validate_contact( $ct ), array( array( 'name' => 'Ana Reyes', 'email' => 'ana@example.com', 'phone' => '', 'topic' => 'lessons', 'message' => "Hi!\nIs Saturday's clinic full?" ), array() ) );
check( 'bad message', array_keys( dcb_validate_contact( array( 'name' => '', 'email' => 'x', 'phone' => 'call', 'topic' => 'spam', 'message' => 'hi' ) )[1] ), array( 'name', 'email', 'phone', 'topic', 'message' ) );
check( 'message over 2000 chars', array_keys( dcb_validate_contact( array( 'message' => str_repeat( 'a', 2001 ) ) + $ct )[1] ), array( 'message' ) );
check( 'topic must be a string', array_keys( dcb_validate_contact( array( 'topic' => array( 'lessons' ) ) + $ct )[1] ), array( 'topic' ) );

// Review summary.
check( 'one review', dcb_rating_summary( 1, 5 ), '5.0 out of 5 · 1 review' );
check( 'average rounds to one decimal', dcb_rating_summary( 12, 57 ), '4.8 out of 5 · 12 reviews' );

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
