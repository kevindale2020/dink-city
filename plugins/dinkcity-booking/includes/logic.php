<?php
/**
 * Booking rules with no WordPress or database calls, so tests/test-logic.php
 * can check them on their own. Times are the venue's local time.
 */

defined( 'ABSPATH' ) || exit;

/** The venue's rules. Filterable in WordPress through dcb_config(). */
function dcb_default_config(): array {
	return array(
		'courts'         => 4,
		'open_hour'      => 6,   // First game starts 6:00.
		'close_hour'     => 22,  // Last game ends 22:00.
		'days_ahead'     => 7,   // Today plus the next 6 days.
		'offpeak_price'  => 350,
		'peak_price'     => 500,
		'peak_from_hour' => 16,  // Weekdays from 16:00; weekends all day.
		'cancel_hours'   => 12,  // Free cancellation up to this many hours before.
		'max_active'     => 3,   // Upcoming bookings one email may hold.
	);
}

function dcb_is_peak( DateTimeImmutable $start, array $cfg ): bool {
	$weekend = (int) $start->format( 'N' ) >= 6;
	return $weekend || (int) $start->format( 'G' ) >= $cfg['peak_from_hour'];
}

function dcb_price( DateTimeImmutable $start, array $cfg ): int {
	return dcb_is_peak( $start, $cfg ) ? (int) $cfg['peak_price'] : (int) $cfg['offpeak_price'];
}

/** The dates that can be booked now, as "Y-m-d". */
function dcb_bookable_dates( DateTimeImmutable $now, array $cfg ): array {
	$dates = array();
	$day   = $now->setTime( 0, 0 );
	for ( $i = 0; $i < $cfg['days_ahead']; $i++ ) {
		$dates[] = $day->modify( "+{$i} day" )->format( 'Y-m-d' );
	}
	return $dates;
}

/**
 * The hours of one date: [time "06:00", start "Y-m-d H:i:s", price, peak, past].
 * An hour is past once it has started.
 */
function dcb_day_hours( string $date, DateTimeImmutable $now, array $cfg ): array {
	$hours = array();
	for ( $h = $cfg['open_hour']; $h < $cfg['close_hour']; $h++ ) {
		$start   = new DateTimeImmutable( sprintf( '%s %02d:00:00', $date, $h ), $now->getTimezone() );
		$hours[] = array(
			'time'  => $start->format( 'H:i' ),
			'start' => $start->format( 'Y-m-d H:i:s' ),
			'price' => dcb_price( $start, $cfg ),
			'peak'  => dcb_is_peak( $start, $cfg ),
			'past'  => $start <= $now,
		);
	}
	return $hours;
}

/**
 * Checks what the booking form sent. Returns [clean data, errors keyed by field].
 * Clean data has date, time, start ("Y-m-d H:i:s"), name, email, phone, price.
 */
function dcb_validate_booking( array $in, DateTimeImmutable $now, array $cfg ): array {
	$errors = array();
	$date   = is_string( $in['date'] ?? null ) ? trim( $in['date'] ) : '';
	$time   = is_string( $in['time'] ?? null ) ? trim( $in['time'] ) : '';
	$name   = is_string( $in['name'] ?? null ) ? trim( preg_replace( '/\s+/u', ' ', $in['name'] ) ) : '';
	$email  = is_string( $in['email'] ?? null ) ? strtolower( trim( $in['email'] ) ) : '';
	$phone  = is_string( $in['phone'] ?? null ) ? trim( $in['phone'] ) : '';

	$start = null;
	if ( ! in_array( $date, dcb_bookable_dates( $now, $cfg ), true ) ) {
		$errors['date'] = 'Pick a date in the next ' . $cfg['days_ahead'] . ' days.';
	} elseif ( ! preg_match( '/^(\d{2}):00$/', $time, $m ) || (int) $m[1] < $cfg['open_hour'] || (int) $m[1] >= $cfg['close_hour'] ) {
		$errors['time'] = 'Pick an hour between ' . $cfg['open_hour'] . ':00 and ' . ( $cfg['close_hour'] - 1 ) . ':00.';
	} else {
		$start = new DateTimeImmutable( $date . ' ' . $time . ':00', $now->getTimezone() );
		if ( $start <= $now ) {
			$errors['time'] = 'That hour has already started. Pick a later one.';
		}
	}

	$name_length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
	if ( $name_length < 2 || $name_length > 80 ) {
		$errors['name'] = 'Enter your name.';
	}
	if ( strlen( $email ) > 120 || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
		$errors['email'] = 'Enter a valid email address.';
	}
	if ( '' !== $phone && ! preg_match( '/^\+?[0-9 ()-]{7,20}$/', $phone ) ) {
		$errors['phone'] = 'Enter a valid phone number, or leave it empty.';
	}

	if ( $errors ) {
		return array( null, $errors );
	}
	return array(
		array(
			'date'  => $date,
			'time'  => $time,
			'start' => $start->format( 'Y-m-d H:i:s' ),
			'name'  => $name,
			'email' => $email,
			'phone' => $phone,
			'price' => dcb_price( $start, $cfg ),
		),
		array(),
	);
}

/** Free cancellation is allowed until cancel_hours before the start. */
function dcb_can_cancel( DateTimeImmutable $start, DateTimeImmutable $now, array $cfg ): bool {
	return $now <= $start->modify( '-' . (int) $cfg['cancel_hours'] . ' hours' );
}

/**
 * The first hour, from now on, with a free court: [date, time, free] or null.
 * $counts maps "Y-m-d H:i:s" to booked courts.
 */
function dcb_next_free( DateTimeImmutable $now, array $counts, array $cfg ): ?array {
	foreach ( dcb_bookable_dates( $now, $cfg ) as $date ) {
		foreach ( dcb_day_hours( $date, $now, $cfg ) as $hour ) {
			$free = $cfg['courts'] - (int) ( $counts[ $hour['start'] ] ?? 0 );
			if ( ! $hour['past'] && $free > 0 ) {
				return array( 'date' => $date, 'time' => $hour['time'], 'free' => $free, 'price' => $hour['price'] );
			}
		}
	}
	return null;
}

/**
 * Whether a player can review a booking: "early" before the game has ended,
 * "open" from the end of the game for 30 days, then "closed".
 */
function dcb_review_window( DateTimeImmutable $start, DateTimeImmutable $now ): string {
	$end = $start->modify( '+1 hour' );
	if ( $now < $end ) {
		return 'early';
	}
	return $now <= $end->modify( '+30 days' ) ? 'open' : 'closed';
}

/** Checks a review. Returns [clean data, errors keyed by field]. */
function dcb_validate_review( array $in ): array {
	$errors = array();
	$rating = isset( $in['rating'] ) && is_numeric( $in['rating'] ) ? (int) $in['rating'] : 0;
	$text   = is_string( $in['text'] ?? null ) ? trim( preg_replace( '/[ \t]+/u', ' ', $in['text'] ) ) : '';
	$name   = is_string( $in['name'] ?? null ) ? trim( preg_replace( '/\s+/u', ' ', $in['name'] ) ) : '';
	$len    = static fn( string $s ) => function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );

	if ( $rating < 1 || $rating > 5 ) {
		$errors['rating'] = 'Pick 1 to 5 stars.';
	}
	if ( $len( $text ) < 10 || $len( $text ) > 500 ) {
		$errors['text'] = 'Write between 10 and 500 characters.';
	}
	if ( $len( $name ) < 2 || $len( $name ) > 40 ) {
		$errors['name'] = 'Enter the name to show, like "Ana R."';
	}
	return $errors ? array( null, $errors ) : array( array( 'rating' => $rating, 'text' => $text, 'name' => $name ), array() );
}

/** "Ana Reyes" -> "Ana R.", the default name shown on a review. */
function dcb_short_name( string $full ): string {
	$parts = preg_split( '/\s+/u', trim( $full ) );
	$first = $parts[0] ?? '';
	if ( count( $parts ) < 2 ) {
		return $first;
	}
	$last = end( $parts );
	return $first . ' ' . ( function_exists( 'mb_substr' ) ? mb_substr( $last, 0, 1 ) : substr( $last, 0, 1 ) ) . '.';
}

/** A new password: 8 to 200 characters, not only spaces. Returns an error or ''. */
function dcb_password_problem( $password ): string {
	if ( ! is_string( $password ) || '' === trim( $password ) ) {
		return 'Enter a password.';
	}
	$len = function_exists( 'mb_strlen' ) ? mb_strlen( $password ) : strlen( $password );
	if ( $len < 8 ) {
		return 'Use at least 8 characters.';
	}
	return $len > 200 ? 'Use at most 200 characters.' : '';
}

/**
 * Checks the sign-up form (name, email, mobile, password, password2). The
 * email's format is checked here; whether it is free is checked by the caller.
 * Returns [clean data, errors keyed by field].
 */
function dcb_validate_signup( array $in ): array {
	$errors = array();
	$str    = static fn( $k ) => is_string( $in[ $k ] ?? null ) ? $in[ $k ] : '';
	$name   = trim( preg_replace( '/\s+/u', ' ', $str( 'name' ) ) );
	$email  = strtolower( trim( $str( 'email' ) ) );
	$phone  = trim( $str( 'phone' ) );
	$len    = static fn( string $s ) => function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );

	if ( $len( $name ) < 2 || $len( $name ) > 80 ) {
		$errors['name'] = 'Enter your name.';
	}
	if ( ! preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email ) || strlen( $email ) > 100 ) {
		$errors['email'] = 'Enter a valid email address.';
	}
	if ( '' !== $phone && ! preg_match( '/^\+?[0-9 ()-]{7,20}$/', $phone ) ) {
		$errors['phone'] = 'Enter a mobile number, like 0917 123 4567.';
	}
	$problem = dcb_password_problem( $in['password'] ?? null );
	if ( $problem ) {
		$errors['password'] = $problem;
	} elseif ( ( $in['password'] ?? null ) !== ( $in['password2'] ?? null ) ) {
		$errors['password2'] = 'The two passwords are not the same.';
	}
	return $errors ? array( null, $errors ) : array( array( 'name' => $name, 'email' => $email, 'phone' => $phone, 'password' => $in['password'] ), array() );
}

/** The topics on the contact form: value => label. */
function dcb_contact_topics(): array {
	return array(
		'booking' => 'A court booking',
		'lessons' => 'Lessons or the beginner clinic',
		'events'  => 'Open Play and events',
		'private' => 'A private or team event',
		'pass'    => 'The Dink Pass',
		'other'   => 'Something else',
	);
}

/**
 * Checks the contact form (name, email, phone, topic, message).
 * Returns [clean data, errors keyed by field].
 */
function dcb_validate_contact( array $in ): array {
	$errors  = array();
	$str     = static fn( $k ) => is_string( $in[ $k ] ?? null ) ? $in[ $k ] : '';
	$len     = static fn( string $s ) => function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
	$name    = trim( preg_replace( '/\s+/u', ' ', $str( 'name' ) ) );
	$email   = strtolower( trim( $str( 'email' ) ) );
	$phone   = trim( $str( 'phone' ) );
	$topic   = $str( 'topic' );
	$message = trim( preg_replace( "/\r\n?/", "\n", $str( 'message' ) ) );

	if ( $len( $name ) < 2 || $len( $name ) > 80 ) {
		$errors['name'] = 'Enter your name.';
	}
	if ( ! preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email ) || strlen( $email ) > 100 ) {
		$errors['email'] = 'Enter a valid email address, so we can reply.';
	}
	if ( '' !== $phone && ! preg_match( '/^\+?[0-9 ()-]{7,20}$/', $phone ) ) {
		$errors['phone'] = 'Enter a mobile number, like 0917 123 4567.';
	}
	if ( ! isset( dcb_contact_topics()[ $topic ] ) ) {
		$errors['topic'] = 'Pick what your message is about.';
	}
	if ( $len( $message ) < 10 || $len( $message ) > 2000 ) {
		$errors['message'] = 'Write between 10 and 2,000 characters.';
	}
	return $errors ? array( null, $errors ) : array( compact( 'name', 'email', 'phone', 'topic', 'message' ), array() );
}

/** "4.8 out of 5 · 12 reviews": the line above the reviews. */
function dcb_rating_summary( int $count, int $sum ): string {
	$avg = $count ? $sum / $count : 0;
	return number_format( $avg, 1 ) . ' out of 5 · ' . $count . ( 1 === $count ? ' review' : ' reviews' );
}
