<?php
/**
 * The bookings table. One row is one court for one hour.
 *
 * A confirmed booking has slot_lock = 1 and a cancelled one NULL, so the
 * unique key (court, start_at, slot_lock) lets the database itself refuse two
 * confirmed bookings of the same court and hour, even if two people press
 * Book at the same moment.
 */

defined( 'ABSPATH' ) || exit;

function dcb_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'dcb_bookings';
}

function dcb_install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = dcb_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			court tinyint(3) unsigned NOT NULL,
			start_at datetime NOT NULL,
			price int(10) unsigned NOT NULL,
			name varchar(80) NOT NULL,
			email varchar(120) NOT NULL,
			phone varchar(20) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'confirmed',
			slot_lock tinyint(1) DEFAULT 1,
			token char(32) NOT NULL,
			created_at datetime NOT NULL,
			cancelled_at datetime DEFAULT NULL,
			reminded_at datetime DEFAULT NULL,
			review_asked_at datetime DEFAULT NULL,
			user_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY court_slot (court,start_at,slot_lock),
			UNIQUE KEY token (token),
			KEY start_at (start_at),
			KEY email (email),
			KEY user_id (user_id)
		) {$charset};"
	);
	$reviews = dcb_reviews_table();
	dbDelta(
		"CREATE TABLE {$reviews} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			booking_id bigint(20) unsigned NOT NULL,
			rating tinyint(1) unsigned NOT NULL,
			text text NOT NULL,
			name varchar(40) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL,
			approved_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY booking_id (booking_id),
			KEY status (status)
		) {$charset};"
	);
	// Players can only read: they never get into wp-admin (includes/accounts.php).
	if ( ! get_role( 'dcb_player' ) ) {
		add_role( 'dcb_player', 'Player', array( 'read' => true ) );
	}
	// The key n8n sends in X-DinkCity-Key, and the site sends to n8n.
	if ( ! get_option( 'dcb_api_key' ) ) {
		update_option( 'dcb_api_key', bin2hex( random_bytes( 24 ) ), false );
	}
	update_option( 'dcb_db_version', DCB_DB_VERSION );
}

/** Confirmed courts per start ("Y-m-d H:i:s") between two local datetimes. */
function dcb_counts( string $from, string $to ): array {
	global $wpdb;
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT start_at, COUNT(*) AS n FROM {$table} WHERE status = 'confirmed' AND start_at BETWEEN %s AND %s GROUP BY start_at", $from, $to ) );
	$out  = array();
	foreach ( (array) $rows as $row ) {
		$out[ $row->start_at ] = (int) $row->n;
	}
	return $out;
}

function dcb_active_count_for_email( string $email, string $now ): int {
	global $wpdb;
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'confirmed' AND email = %s AND start_at > %s", $email, $now ) );
}

/**
 * Books the lowest-numbered free court. Returns the new row, or a WP_Error
 * ("full" when every court is taken).
 */
function dcb_create_booking( array $clean, int $courts ) {
	global $wpdb;
	$table = dcb_table();
	$now   = current_time( 'mysql' );

	$suppress = $wpdb->suppress_errors( true );
	try {
		for ( $court = 1; $court <= $courts; $court++ ) {
			$token = bin2hex( random_bytes( 16 ) );
			$ok    = $wpdb->insert(
				$table,
				array(
					'court'      => $court,
					'start_at'   => $clean['start'],
					'price'      => $clean['price'],
					'name'       => $clean['name'],
					'email'      => $clean['email'],
					'phone'      => $clean['phone'],
					'status'     => 'confirmed',
					'slot_lock'  => 1,
					'token'      => $token,
					'created_at' => $now,
					'user_id'    => empty( $clean['user_id'] ) ? null : (int) $clean['user_id'],
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d' )
			);
			if ( $ok ) {
				return dcb_get_booking( (int) $wpdb->insert_id );
			}
			if ( false === stripos( (string) $wpdb->last_error, 'Duplicate' ) ) {
				return new WP_Error( 'db', 'The booking could not be saved. Please try again.' );
			}
		}
	} finally {
		$wpdb->suppress_errors( $suppress );
	}
	return new WP_Error( 'full', 'All courts are booked at this time. Pick another hour.' );
}

function dcb_get_booking( int $id ): ?object {
	global $wpdb;
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) ?: null;
}

function dcb_get_booking_by_token( string $token ): ?object {
	global $wpdb;
	if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
		return null;
	}
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ) ) ?: null;
}

function dcb_cancel_booking( int $id ): bool {
	global $wpdb;
	return (bool) $wpdb->update(
		dcb_table(),
		array( 'status' => 'cancelled', 'slot_lock' => null, 'cancelled_at' => current_time( 'mysql' ) ),
		array( 'id' => $id, 'status' => 'confirmed' ),
		array( '%s', null, '%s' ),
		array( '%d', '%s' )
	);
}

/** Bookings between two local datetimes, earliest first. */
function dcb_list_bookings( string $from, string $to, bool $include_cancelled = false ): array {
	global $wpdb;
	$table  = dcb_table();
	$status = $include_cancelled ? '' : "AND status = 'confirmed'";
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE start_at BETWEEN %s AND %s {$status} ORDER BY start_at, court", $from, $to ) );
}

/**
 * Hands n8n the bookings due a reminder (game in the next 2 hours, booked at
 * least 3 hours ahead) or a review request (game ended at least an hour ago,
 * within the last 3 days), and marks them so each is sent once.
 */
function dcb_claim_due( string $kind, DateTimeImmutable $now ): array {
	global $wpdb;
	$table = dcb_table();
	$fmt   = 'Y-m-d H:i:s';
	if ( 'reminder' === $kind ) {
		$col = 'reminded_at';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'confirmed' AND reminded_at IS NULL AND start_at > %s AND start_at <= %s AND created_at <= DATE_SUB(start_at, INTERVAL 3 HOUR) ORDER BY start_at LIMIT 50", $now->format( $fmt ), $now->modify( '+2 hours' )->format( $fmt ) ) );
	} elseif ( 'review' === $kind ) {
		$col = 'review_asked_at';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'confirmed' AND review_asked_at IS NULL AND start_at <= %s AND start_at >= %s ORDER BY start_at LIMIT 50", $now->modify( '-2 hours' )->format( $fmt ), $now->modify( '-3 days' )->format( $fmt ) ) );
	} else {
		return array();
	}
	$out = array();
	foreach ( (array) $ids as $id ) {
		// Only the call that sets the column gets the booking, so two runs at once never both send.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$col} = %s WHERE id = %d AND {$col} IS NULL", $now->format( $fmt ), $id ) ) ) {
			$out[] = dcb_get_booking( (int) $id );
		}
	}
	return array_filter( $out );
}

function dcb_reviews_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'dcb_reviews';
}

function dcb_get_review_for_booking( int $booking_id ): ?object {
	global $wpdb;
	$table = dcb_reviews_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d", $booking_id ) ) ?: null;
}

/** Saves a pending review. False when the booking already has one. */
function dcb_create_review( int $booking_id, array $clean ) {
	global $wpdb;
	$suppress = $wpdb->suppress_errors( true );
	$ok       = $wpdb->insert(
		dcb_reviews_table(),
		array(
			'booking_id' => $booking_id,
			'rating'     => $clean['rating'],
			'text'       => $clean['text'],
			'name'       => $clean['name'],
			'status'     => 'pending',
			'created_at' => current_time( 'mysql' ),
		),
		array( '%d', '%d', '%s', '%s', '%s', '%s' )
	);
	$wpdb->suppress_errors( $suppress );
	return $ok ? (int) $wpdb->insert_id : false;
}

function dcb_set_review_status( int $id, string $status ): bool {
	global $wpdb;
	if ( 'delete' === $status ) {
		return (bool) $wpdb->delete( dcb_reviews_table(), array( 'id' => $id ), array( '%d' ) );
	}
	return false !== $wpdb->update(
		dcb_reviews_table(),
		array( 'status' => $status, 'approved_at' => 'approved' === $status ? current_time( 'mysql' ) : null ),
		array( 'id' => $id ),
		array( '%s', '%s' ),
		array( '%d' )
	);
}

/** Reviews with their booking's date, newest first. $status '' lists all. */
function dcb_list_reviews( string $status = 'approved', int $limit = 50 ): array {
	global $wpdb;
	$r     = dcb_reviews_table();
	$b     = dcb_table();
	$where = '' === $status ? '' : $wpdb->prepare( 'WHERE r.status = %s', $status );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.*, b.start_at, b.email, b.name AS booking_name FROM {$r} r LEFT JOIN {$b} b ON b.id = r.booking_id {$where} ORDER BY r.created_at DESC LIMIT %d", $limit ) );
}

/** How many reviews are approved, and their stars added up (for the average). */
function dcb_review_stats(): array {
	global $wpdb;
	$r   = dcb_reviews_table();
	$row = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(rating), 0) AS s FROM {$r} WHERE status = 'approved'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return array( 'count' => (int) ( $row->n ?? 0 ), 'sum' => (int) ( $row->s ?? 0 ) );
}

/** An account's bookings: upcoming ones first (soonest first), then past ones (latest first). */
function dcb_user_bookings( int $user_id, string $now, int $limit = 50 ): array {
	global $wpdb;
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$upcoming = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND status = 'confirmed' AND start_at > %s ORDER BY start_at", $user_id, $now ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$past = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND (status <> 'confirmed' OR start_at <= %s) ORDER BY start_at DESC LIMIT %d", $user_id, $now, $limit ) );
	return array( 'upcoming' => (array) $upcoming, 'past' => (array) $past );
}

/** Gives an account the guest bookings made with its (verified) email. */
function dcb_claim_guest_bookings( int $user_id, string $email ): int {
	global $wpdb;
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET user_id = %d WHERE user_id IS NULL AND email = %s", $user_id, strtolower( $email ) ) );
}
