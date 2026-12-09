<?php
/**
 * Player accounts on the [dinkcity_account] page: sign up, log in, forgot
 * password, and for a logged-in player My bookings, Profile and Password.
 *
 * Accounts are ordinary WordPress users with the Player role, so passwords,
 * sessions and reset keys use WordPress's own code. Players never see
 * wp-admin. Guest bookings made with the same email join an account only once
 * its email is verified, so nobody can sign up with another person's email and
 * see their bookings.
 */

defined( 'ABSPATH' ) || exit;

/* ---------- Helpers ---------- */

function dcb_account_url( array $args = array() ): string {
	$page = (int) get_option( 'dcb_account_page_id', 0 );
	$base = $page ? get_permalink( $page ) : home_url( '/my-account/' );
	return $args ? add_query_arg( $args, $base ) : $base;
}

function dcb_booking_page_url(): string {
	$page = (int) get_option( 'dcb_booking_page_id', 0 );
	return $page ? get_permalink( $page ) : home_url( '/book-a-court/' );
}

function dcb_is_player( ?WP_User $user = null ): bool {
	$user = $user ?: wp_get_current_user();
	return $user->exists() && in_array( 'dcb_player', (array) $user->roles, true ) && ! user_can( $user, 'edit_posts' );
}

/**
 * Whether the account's email is confirmed. Accounts not made through the
 * sign-up form (admins, staff) have no flag and count as confirmed: the site
 * owner set their email.
 */
function dcb_user_verified( int $user_id ): bool {
	$user = get_user_by( 'id', $user_id );
	if ( ! $user ) {
		return false;
	}
	$flag = get_user_meta( $user_id, 'dcb_verified', true );
	return '1' === $flag || ( '' === $flag && ! dcb_is_player( $user ) );
}

/** Messages shown after a redirect (?dcb_msg=…). */
function dcb_account_messages(): array {
	return array(
		'welcome'       => 'Welcome to Dink City! We sent you an email: click the link in it to confirm your address.',
		'verified'      => 'Email confirmed. Bookings you made with this email are now in My bookings.',
		'verify_sent'   => 'We sent a new confirmation link. It works for 3 days.',
		'bad_link'      => 'That link has expired or was already used.',
		'profile_saved' => 'Profile saved.',
		'email_changed' => 'Profile saved. We sent a confirmation link to your new email.',
		'password_done' => 'Password changed.',
		'reset_sent'    => 'If there is an account with that email, we sent it a link to choose a new password. Check your inbox and spam folder.',
		'reset_done'    => 'Your new password is set, and you are logged in.',
		'cancelled'     => 'Booking cancelled. Nothing to pay.',
		'logged_in'     => '',
	);
}

/** What the current request's form left behind: errors per field, old values, a general error. */
function dcb_account_state( ?array $set = null ): array {
	static $state = array( 'errors' => array(), 'old' => array(), 'error' => '', 'form' => '' );
	if ( null !== $set ) {
		$state = array_merge( $state, $set );
	}
	return $state;
}

function dcb_account_fail( string $form, string $error, array $fields = array(), array $old = array() ): void {
	dcb_account_state( array( 'form' => $form, 'error' => $error, 'errors' => $fields, 'old' => $old ) );
}

function dcb_account_redirect( string $msg, array $args = array() ): void {
	wp_safe_redirect( dcb_account_url( array( 'dcb_msg' => $msg ) + $args ) );
	exit;
}

/**
 * The forms call the name field "player_name": a field called "name" in a POST
 * makes WordPress look for a post with that name and answer 404.
 */
function dcb_rename_name_error( array $errors ): array {
	if ( isset( $errors['name'] ) ) {
		$errors['player_name'] = $errors['name'];
		unset( $errors['name'] );
	}
	return $errors;
}

/** Sends the "confirm your email" link (valid 3 days). */
function dcb_send_verification( WP_User $user ): bool {
	$token = bin2hex( random_bytes( 16 ) );
	update_user_meta( $user->ID, 'dcb_verify_hash', hash( 'sha256', $token ) );
	update_user_meta( $user->ID, 'dcb_verify_at', time() );
	$link = dcb_account_url( array( 'dcb_verify' => $token, 'u' => $user->ID ) );
	$site = get_bloginfo( 'name' );
	return wp_mail(
		$user->user_email,
		"Confirm your email for {$site}",
		"Hi {$user->first_name},\n\nPlease confirm your email address for your {$site} account:\n\n{$link}\n\n"
		. "Once you confirm, bookings you made with this email show in My bookings.\n\nThe link works for 3 days. If you did not sign up, you can ignore this email.\n\n{$site}"
	);
}

/** Marks the email as verified and brings in the guest bookings made with it. */
function dcb_mark_verified( WP_User $user ): void {
	global $wpdb;
	update_user_meta( $user->ID, 'dcb_verified', '1' );
	delete_user_meta( $user->ID, 'dcb_verify_hash' );
	delete_user_meta( $user->ID, 'dcb_verify_at' );
	dcb_claim_guest_bookings( $user->ID, $user->user_email );
	// Reminders for upcoming games go to the (new) confirmed email.
	$table = dcb_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET email = %s WHERE user_id = %d AND status = 'confirmed' AND start_at > %s", strtolower( $user->user_email ), $user->ID, dcb_now()->format( 'Y-m-d H:i:s' ) ) );
}

/** A login name from the email, made unique ("ana.reyes", "ana.reyes2"…). Players log in with their email. */
function dcb_new_login( string $email ): string {
	$base  = sanitize_user( strstr( $email, '@', true ), true );
	$base  = substr( '' !== $base ? $base : 'player', 0, 50 );
	$login = $base;
	for ( $i = 2; username_exists( $login ); $i++ ) {
		$login = $base . $i;
	}
	return $login;
}

/* ---------- Players stay out of wp-admin ---------- */

add_action(
	'admin_init',
	static function (): void {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ! dcb_is_player() ) {
			return;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
		if ( 'admin-post.php' !== $script ) {
			wp_safe_redirect( dcb_account_url() );
			exit;
		}
	}
);
add_filter( 'show_admin_bar', static fn( $show ) => dcb_is_player() ? false : $show );
add_filter( 'login_redirect', static fn( $to, $requested, $user ) => $user instanceof WP_User && dcb_is_player( $user ) ? dcb_account_url() : $to, 10, 3 );
// WordPress emails the site admin whenever someone resets a password; not needed for players.
add_action(
	'after_password_reset',
	static function ( $user ): void {
		if ( $user instanceof WP_User && dcb_is_player( $user ) ) {
			remove_action( 'after_password_reset', 'wp_password_change_notification' );
		}
	},
	1
);

/* ---------- Form handling (before the page is drawn, so cookies and redirects work) ---------- */

add_action(
	'template_redirect',
	static function (): void {
		// The link in the confirmation email works whether or not the player is logged in.
		if ( isset( $_GET['dcb_verify'], $_GET['u'] ) ) {
			$user  = get_user_by( 'id', absint( $_GET['u'] ) );
			$token = sanitize_text_field( wp_unslash( $_GET['dcb_verify'] ) );
			$hash  = $user ? (string) get_user_meta( $user->ID, 'dcb_verify_hash', true ) : '';
			$at    = $user ? (int) get_user_meta( $user->ID, 'dcb_verify_at', true ) : 0;
			if ( $user && '' !== $hash && hash_equals( $hash, hash( 'sha256', $token ) ) && time() - $at < 3 * DAY_IN_SECONDS ) {
				dcb_mark_verified( $user );
				dcb_account_redirect( 'verified' );
			}
			dcb_account_redirect( 'bad_link' );
		}

		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['dcb_action'] ) ) {
			return;
		}
		$action = sanitize_key( $_POST['dcb_action'] );
		if ( ! isset( $_POST['_dcbnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_dcbnonce'] ) ), 'dcb_account_' . $action ) ) {
			dcb_account_fail( $action, 'This page was open too long. Please try again.' );
			return;
		}
		$post = wp_unslash( $_POST );
		$fn   = 'dcb_account_do_' . $action;
		if ( function_exists( $fn ) ) {
			$fn( $post );
		}
	}
);

function dcb_account_do_signup( array $post ): void {
	$post['name'] = (string) ( $post['player_name'] ?? '' );
	$old          = array_intersect_key( $post, array_flip( array( 'player_name', 'email', 'phone' ) ) );
	if ( '' !== trim( (string) ( $post['website'] ?? '' ) ) ) {
		dcb_account_fail( 'signup', 'Something went wrong. Please try again.', array(), $old );
		return;
	}
	if ( dcb_rate_limited( 'signup', 5 ) ) {
		dcb_account_fail( 'signup', 'Too many sign-ups from here. Please try again later.', array(), $old );
		return;
	}
	list( $clean, $errors ) = dcb_validate_signup( $post );
	if ( ! $errors && ! is_email( $clean['email'] ) ) {
		$errors['email'] = 'Enter a valid email address.';
	}
	if ( ! $errors && email_exists( $clean['email'] ) ) {
		$errors['email'] = 'There is already an account with this email. Log in, or use "Forgot your password?".';
	}
	if ( $errors ) {
		dcb_account_fail( 'signup', 'Please check the form.', dcb_rename_name_error( $errors ), $old );
		return;
	}
	$parts = explode( ' ', $clean['name'], 2 );
	$id    = wp_insert_user(
		array(
			'user_login'   => dcb_new_login( $clean['email'] ),
			'user_email'   => $clean['email'],
			'user_pass'    => $clean['password'],
			'display_name' => $clean['name'],
			'nickname'     => $parts[0],
			'first_name'   => $parts[0],
			'last_name'    => $parts[1] ?? '',
			'role'         => 'dcb_player',
		)
	);
	if ( is_wp_error( $id ) ) {
		dcb_account_fail( 'signup', 'The account could not be made. Please try again.', array(), $old );
		return;
	}
	update_user_meta( $id, 'dcb_phone', $clean['phone'] );
	update_user_meta( $id, 'dcb_verified', '0' );
	wp_set_current_user( $id );
	wp_set_auth_cookie( $id, true, is_ssl() );
	dcb_send_verification( get_user_by( 'id', $id ) );
	dcb_account_redirect( 'welcome' );
}

function dcb_account_do_login( array $post ): void {
	$old = array( 'email' => (string) ( $post['email'] ?? '' ) );
	if ( dcb_rate_limited( 'login', 10, 15 * MINUTE_IN_SECONDS ) ) {
		dcb_account_fail( 'login', 'Too many tries. Please wait 15 minutes, or reset your password.', array(), $old );
		return;
	}
	$user = wp_signon(
		array(
			'user_login'    => trim( (string) ( $post['email'] ?? '' ) ),
			'user_password' => (string) ( $post['password'] ?? '' ),
			'remember'      => ! empty( $post['remember'] ),
		),
		is_ssl()
	);
	if ( is_wp_error( $user ) ) {
		dcb_account_fail( 'login', 'That email and password do not match an account.', array(), $old );
		return;
	}
	if ( dcb_user_verified( $user->ID ) ) {
		dcb_claim_guest_bookings( $user->ID, $user->user_email );
	}
	$to = isset( $post['redirect_to'] ) ? wp_validate_redirect( (string) $post['redirect_to'], '' ) : '';
	if ( $to ) {
		wp_safe_redirect( $to );
		exit;
	}
	dcb_account_redirect( 'logged_in' );
}

function dcb_account_do_forgot( array $post ): void {
	$email = strtolower( trim( (string) ( $post['email'] ?? '' ) ) );
	if ( dcb_rate_limited( 'forgot', 5 ) ) {
		dcb_account_fail( 'forgot', 'Too many tries. Please try again later.', array(), array( 'email' => $email ) );
		return;
	}
	$user = is_email( $email ) ? get_user_by( 'email', $email ) : false;
	if ( $user ) {
		$key = get_password_reset_key( $user );
		if ( ! is_wp_error( $key ) ) {
			$link = dcb_account_url( array( 'dcb_reset' => $key, 'login' => rawurlencode( $user->user_login ) ) );
			$site = get_bloginfo( 'name' );
			wp_mail( $user->user_email, "Choose a new password for {$site}", "Hi {$user->first_name},\n\nSomeone asked to reset the password for your {$site} account. To choose a new one, open this link:\n\n{$link}\n\nThe link works for 24 hours. If you did not ask for this, ignore this email: your password stays the same.\n\n{$site}" );
		}
	}
	// The same answer either way, so the form does not tell strangers who has an account.
	dcb_account_redirect( 'reset_sent', array( 'view' => 'login' ) );
}

function dcb_account_do_reset( array $post ): void {
	$key   = (string) ( $post['key'] ?? '' );
	$login = (string) ( $post['login'] ?? '' );
	$user  = check_password_reset_key( $key, $login );
	if ( is_wp_error( $user ) ) {
		dcb_account_redirect( 'bad_link', array( 'view' => 'forgot' ) );
	}
	$problem = dcb_password_problem( $post['password'] ?? null );
	if ( ! $problem && ( $post['password'] ?? null ) !== ( $post['password2'] ?? null ) ) {
		dcb_account_fail( 'reset', 'Please check the form.', array( 'password2' => 'The two passwords are not the same.' ) );
		return;
	}
	if ( $problem ) {
		dcb_account_fail( 'reset', 'Please check the form.', array( 'password' => $problem ) );
		return;
	}
	reset_password( $user, (string) $post['password'] );
	// Opening the emailed link proves the email is theirs.
	dcb_mark_verified( $user );
	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, false, is_ssl() );
	dcb_account_redirect( 'reset_done' );
}

function dcb_account_do_resend( array $post ): void {
	$user = wp_get_current_user();
	if ( ! $user->exists() ) {
		return;
	}
	if ( dcb_rate_limited( 'verify', 3 ) ) {
		dcb_account_fail( 'resend', 'We already sent a few links. Please check your inbox and spam folder, or try again later.' );
		return;
	}
	dcb_send_verification( $user );
	dcb_account_redirect( 'verify_sent' );
}

function dcb_account_do_profile( array $post ): void {
	$user = wp_get_current_user();
	if ( ! $user->exists() ) {
		return;
	}
	$name   = trim( preg_replace( '/\s+/u', ' ', (string) ( $post['player_name'] ?? '' ) ) );
	$phone  = trim( (string) ( $post['phone'] ?? '' ) );
	$email  = strtolower( trim( (string) ( $post['email'] ?? '' ) ) );
	$old    = array( 'player_name' => $name, 'phone' => $phone, 'email' => $email );
	$errors = array();
	$check  = dcb_validate_signup( array( 'name' => $name, 'email' => $email, 'phone' => $phone, 'password' => 'xxxxxxxx', 'password2' => 'xxxxxxxx' ) )[1];
	$errors = array_intersect_key( $check, array_flip( array( 'name', 'email', 'phone' ) ) );
	$change = $email !== strtolower( $user->user_email );
	if ( $change && ! isset( $errors['email'] ) ) {
		if ( ! is_email( $email ) ) {
			$errors['email'] = 'Enter a valid email address.';
		} elseif ( email_exists( $email ) ) {
			$errors['email'] = 'Another account already uses this email.';
		} elseif ( ! wp_check_password( (string) ( $post['current_password'] ?? '' ), $user->user_pass, $user->ID ) ) {
			$errors['current_password'] = 'Enter your current password to change your email.';
		}
	}
	if ( $errors ) {
		dcb_account_fail( 'profile', 'Please check the form.', dcb_rename_name_error( $errors ), $old );
		return;
	}
	$parts  = explode( ' ', $name, 2 );
	$update = array(
		'ID'           => $user->ID,
		'display_name' => $name,
		'first_name'   => $parts[0],
		'last_name'    => $parts[1] ?? '',
	);
	if ( $change ) {
		$update['user_email'] = $email;
	}
	// WordPress emails the old address when the email changes.
	$result = wp_update_user( $update );
	if ( is_wp_error( $result ) ) {
		dcb_account_fail( 'profile', 'Your profile could not be saved. Please try again.', array(), $old );
		return;
	}
	update_user_meta( $user->ID, 'dcb_phone', $phone );
	if ( $change ) {
		update_user_meta( $user->ID, 'dcb_verified', '0' );
		dcb_send_verification( get_user_by( 'id', $user->ID ) );
		dcb_account_redirect( 'email_changed', array( 'tab' => 'profile' ) );
	}
	dcb_account_redirect( 'profile_saved', array( 'tab' => 'profile' ) );
}

function dcb_account_do_password( array $post ): void {
	$user = wp_get_current_user();
	if ( ! $user->exists() ) {
		return;
	}
	$errors = array();
	if ( ! wp_check_password( (string) ( $post['current_password'] ?? '' ), $user->user_pass, $user->ID ) ) {
		$errors['current_password'] = 'That is not your current password.';
	}
	$problem = dcb_password_problem( $post['password'] ?? null );
	if ( $problem ) {
		$errors['password'] = $problem;
	} elseif ( ( $post['password'] ?? null ) !== ( $post['password2'] ?? null ) ) {
		$errors['password2'] = 'The two passwords are not the same.';
	}
	if ( $errors ) {
		dcb_account_fail( 'password', 'Please check the form.', $errors );
		return;
	}
	// wp_update_user keeps the player logged in on this device and emails them that the password changed.
	wp_update_user( array( 'ID' => $user->ID, 'user_pass' => (string) $post['password'] ) );
	dcb_account_redirect( 'password_done', array( 'tab' => 'password' ) );
}

function dcb_account_do_cancel( array $post ): void {
	$user    = wp_get_current_user();
	$booking = dcb_get_booking( absint( $post['id'] ?? 0 ) );
	if ( ! $user->exists() || ! $booking || (int) $booking->user_id !== $user->ID ) {
		dcb_account_fail( 'cancel', 'We could not find that booking.' );
		return;
	}
	$cfg = dcb_config();
	if ( 'confirmed' !== $booking->status ) {
		dcb_account_fail( 'cancel', 'This booking is already cancelled.' );
		return;
	}
	if ( ! dcb_can_cancel( new DateTimeImmutable( $booking->start_at, wp_timezone() ), dcb_now(), $cfg ) ) {
		dcb_account_fail( 'cancel', 'Free cancellation ends ' . $cfg['cancel_hours'] . ' hours before your game. Please call the front desk.' );
		return;
	}
	dcb_cancel_booking( (int) $booking->id );
	dcb_notify( 'booking.cancelled', dcb_get_booking( (int) $booking->id ) );
	dcb_account_redirect( 'cancelled' );
}

/* ---------- The page ---------- */

function dcb_form_open( string $action, string $class = 'dcb-form' ): string {
	return '<form method="post" class="' . esc_attr( $class ) . '" novalidate><input type="hidden" name="dcb_action" value="' . esc_attr( $action ) . '">'
		. '<input type="hidden" name="_dcbnonce" value="' . esc_attr( wp_create_nonce( 'dcb_account_' . $action ) ) . '">';
}

function dcb_form_field( string $form, string $name, string $label, string $type = 'text', array $attrs = array(), string $value = '' ): string {
	$state = dcb_account_state();
	$err   = $state['form'] === $form ? (string) ( $state['errors'][ $name ] ?? '' ) : '';
	if ( $state['form'] === $form && isset( $state['old'][ $name ] ) && 'password' !== $type ) {
		$value = (string) $state['old'][ $name ];
	}
	$id   = 'dcb-' . $form . '-' . $name;
	$html = '<div class="dcb-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"';
	foreach ( $attrs as $k => $v ) {
		$html .= true === $v ? ' ' . esc_attr( $k ) : ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
	}
	if ( $err ) {
		$html .= ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error"';
	}
	$html .= '>';
	if ( $err ) {
		$html .= '<span class="dcb-field-error" id="' . esc_attr( $id ) . '-error">' . esc_html( $err ) . '</span>';
	}
	return $html . '</div>';
}

function dcb_form_error( string $form ): string {
	$state = dcb_account_state();
	return $state['form'] === $form && $state['error'] ? '<p class="dcb-error" role="alert">' . esc_html( $state['error'] ) . '</p>' : '';
}

function dcb_honeypot(): string {
	return '<div class="dcb-hp" aria-hidden="true"><label for="dcb-hp-website">Leave this empty</label><input id="dcb-hp-website" name="website" type="text" tabindex="-1" autocomplete="off"></div>';
}

function dcb_account_tabs( array $tabs, string $current, string $param ): string {
	$html = '<nav class="dcb-tabs" aria-label="Account">';
	foreach ( $tabs as $key => $label ) {
		$on    = $key === $current;
		$html .= '<a href="' . esc_url( dcb_account_url( array( $param => $key ) ) ) . '" class="dcb-tab' . ( $on ? ' is-on' : '' ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	return $html . '</nav>';
}

add_shortcode(
	'dinkcity_account',
	static function (): string {
		wp_enqueue_style( 'dcb-booking' );
		$msgs = dcb_account_messages();
		$msg  = isset( $_GET['dcb_msg'] ) ? sanitize_key( $_GET['dcb_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$out  = '<div class="dcb dcb-account">';
		if ( ! empty( $msgs[ $msg ] ) ) {
			$out .= '<p class="' . ( 'bad_link' === $msg ? 'dcb-error' : 'dcb-notice' ) . '" role="status">' . esc_html( $msgs[ $msg ] ) . '</p>';
		}

		// The emailed "choose a new password" link.
		if ( isset( $_GET['dcb_reset'], $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key   = sanitize_text_field( wp_unslash( $_GET['dcb_reset'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$login = sanitize_user( wp_unslash( $_GET['login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_wp_error( check_password_reset_key( $key, $login ) ) ) {
				return $out . '<p class="dcb-error">That link has expired or was already used.</p><p><a href="' . esc_url( dcb_account_url( array( 'view' => 'forgot' ) ) ) . '">Send a new link</a></p></div>';
			}
			return $out . '<h3 class="dcb-step">Choose a new password</h3>' . dcb_form_open( 'reset' )
				. '<input type="hidden" name="key" value="' . esc_attr( $key ) . '"><input type="hidden" name="login" value="' . esc_attr( $login ) . '">'
				. dcb_form_field( 'reset', 'password', 'New password', 'password', array( 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => true ) )
				. dcb_form_field( 'reset', 'password2', 'New password again', 'password', array( 'autocomplete' => 'new-password', 'required' => true ) )
				. dcb_form_error( 'reset' ) . '<button type="submit" class="dcb-submit">Save new password</button></form></div>';
		}

		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return $out . dcb_account_logged_out() . '</div>';
		}
		return $out . dcb_account_logged_in( $user ) . '</div>';
	}
);

function dcb_account_logged_out(): string {
	$view  = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'login'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$state = dcb_account_state();
	if ( in_array( $state['form'], array( 'login', 'signup', 'forgot' ), true ) ) {
		$view = $state['form'];
	}
	if ( 'forgot' === $view ) {
		return '<h3 class="dcb-step">Forgot your password?</h3><p class="dcb-muted">Enter the email you signed up with, and we will send you a link to choose a new password.</p>'
			. dcb_form_open( 'forgot' ) . dcb_form_field( 'forgot', 'email', 'Email', 'email', array( 'autocomplete' => 'email', 'required' => true ) )
			. dcb_form_error( 'forgot' ) . '<button type="submit" class="dcb-submit">Send the link</button></form>'
			. '<p class="dcb-muted"><a href="' . esc_url( dcb_account_url() ) . '">Back to log in</a></p>';
	}
	$html = dcb_account_tabs( array( 'login' => 'Log in', 'signup' => 'Sign up' ), 'signup' === $view ? 'signup' : 'login', 'view' );
	if ( 'signup' === $view ) {
		return $html . '<p class="dcb-muted dcb-intro">An account is optional: you can always book as a guest. With one, your bookings are in one place and booking is one tap.</p>'
			. dcb_form_open( 'signup' )
			. dcb_form_field( 'signup', 'player_name', 'Name', 'text', array( 'autocomplete' => 'name', 'maxlength' => 80, 'required' => true ) )
			. dcb_form_field( 'signup', 'email', 'Email', 'email', array( 'autocomplete' => 'email', 'maxlength' => 100, 'required' => true ) )
			. dcb_form_field( 'signup', 'phone', 'Mobile (optional)', 'tel', array( 'autocomplete' => 'tel', 'maxlength' => 20 ) )
			. dcb_form_field( 'signup', 'password', 'Password (at least 8 characters)', 'password', array( 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => true ) )
			. dcb_form_field( 'signup', 'password2', 'Password again', 'password', array( 'autocomplete' => 'new-password', 'required' => true ) )
			. dcb_honeypot() . dcb_form_error( 'signup' ) . '<button type="submit" class="dcb-submit">Create account</button></form>';
	}
	$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ), '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	return $html . dcb_form_open( 'login' )
		. ( $redirect ? '<input type="hidden" name="redirect_to" value="' . esc_attr( $redirect ) . '">' : '' )
		. dcb_form_field( 'login', 'email', 'Email', 'email', array( 'autocomplete' => 'email', 'required' => true ) )
		. dcb_form_field( 'login', 'password', 'Password', 'password', array( 'autocomplete' => 'current-password', 'required' => true ) )
		. '<label class="dcb-check"><input type="checkbox" name="remember" value="1" checked> Keep me logged in on this device</label>'
		. dcb_form_error( 'login' ) . '<button type="submit" class="dcb-submit">Log in</button></form>'
		. '<p class="dcb-muted"><a href="' . esc_url( dcb_account_url( array( 'view' => 'forgot' ) ) ) . '">Forgot your password?</a> · New here? <a href="' . esc_url( dcb_account_url( array( 'view' => 'signup' ) ) ) . '">Sign up</a></p>';
}

function dcb_account_logged_in( WP_User $user ): string {
	$tab   = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'bookings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$state = dcb_account_state();
	if ( in_array( $state['form'], array( 'profile', 'password' ), true ) ) {
		$tab = $state['form'];
	}
	if ( ! in_array( $tab, array( 'bookings', 'profile', 'password' ), true ) ) {
		$tab = 'bookings';
	}
	$html = '<div class="dcb-account-head"><p>Hi, <strong>' . esc_html( $user->first_name ?: $user->display_name ) . '</strong></p><a class="dcb-logout" href="' . esc_url( wp_logout_url( dcb_account_url() ) ) . '">Log out</a></div>';
	if ( ! dcb_user_verified( $user->ID ) ) {
		$html .= '<div class="dcb-banner"><p><strong>Please confirm your email.</strong> We sent a link to ' . esc_html( $user->user_email ) . '. Until you confirm, bookings you made as a guest stay out of your account.</p>'
			. dcb_form_open( 'resend', 'dcb-inline' ) . '<button type="submit" class="dcb-link">Send the link again</button></form>' . dcb_form_error( 'resend' ) . '</div>';
	}
	$html .= dcb_account_tabs( array( 'bookings' => 'My bookings', 'profile' => 'Profile', 'password' => 'Password' ), $tab, 'tab' );

	if ( 'profile' === $tab ) {
		return $html . dcb_form_open( 'profile' )
			. dcb_form_field( 'profile', 'player_name', 'Name', 'text', array( 'autocomplete' => 'name', 'maxlength' => 80, 'required' => true ), $user->display_name )
			. dcb_form_field( 'profile', 'phone', 'Mobile (optional)', 'tel', array( 'autocomplete' => 'tel', 'maxlength' => 20 ), (string) get_user_meta( $user->ID, 'dcb_phone', true ) )
			. dcb_form_field( 'profile', 'email', 'Email', 'email', array( 'autocomplete' => 'email', 'maxlength' => 100, 'required' => true ), $user->user_email )
			. dcb_form_field( 'profile', 'current_password', 'Current password (only to change your email)', 'password', array( 'autocomplete' => 'current-password' ) )
			. dcb_form_error( 'profile' ) . '<button type="submit" class="dcb-submit">Save profile</button></form>';
	}
	if ( 'password' === $tab ) {
		return $html . dcb_form_open( 'password' )
			. '<input type="text" name="username" value="' . esc_attr( $user->user_email ) . '" autocomplete="username" hidden>'
			. dcb_form_field( 'password', 'current_password', 'Current password', 'password', array( 'autocomplete' => 'current-password', 'required' => true ) )
			. dcb_form_field( 'password', 'password', 'New password (at least 8 characters)', 'password', array( 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => true ) )
			. dcb_form_field( 'password', 'password2', 'New password again', 'password', array( 'autocomplete' => 'new-password', 'required' => true ) )
			. dcb_form_error( 'password' ) . '<button type="submit" class="dcb-submit">Change password</button></form>';
	}
	return $html . dcb_form_error( 'cancel' ) . dcb_account_bookings( $user );
}

function dcb_account_bookings( WP_User $user ): string {
	$cfg   = dcb_config();
	$now   = dcb_now();
	$lists = dcb_user_bookings( $user->ID, $now->format( 'Y-m-d H:i:s' ) );
	$book  = '<a class="dcb-submit dcb-submit-inline" href="' . esc_url( dcb_booking_page_url() ) . '">Book a court</a>';
	$html  = '<div class="dcb-list-head"><h3 class="dcb-step">Upcoming</h3>' . $book . '</div>';

	if ( ! $lists['upcoming'] ) {
		$html .= '<p class="dcb-muted">No upcoming games.</p>';
	}
	foreach ( $lists['upcoming'] as $b ) {
		$data  = dcb_public_booking( $b );
		$start = new DateTimeImmutable( $b->start_at, wp_timezone() );
		$html .= '<div class="dcb-card"><div><p class="dcb-card-title">' . esc_html( $data['label'] ) . '</p><p class="dcb-muted">Court ' . (int) $b->court . ' · ₱' . esc_html( number_format( (int) $b->price ) ) . ' at the desk</p></div>';
		if ( dcb_can_cancel( $start, $now, $cfg ) ) {
			$html .= dcb_form_open( 'cancel', 'dcb-inline' ) . '<input type="hidden" name="id" value="' . (int) $b->id . '"><button type="submit" class="dcb-link dcb-link-danger" onclick="return confirm(\'Cancel this booking?\')">Cancel</button></form>';
		} else {
			$html .= '<p class="dcb-muted dcb-small">Free cancellation ended. Call the desk to change.</p>';
		}
		$html .= '</div>';
	}

	$html .= '<h3 class="dcb-step">Past and cancelled</h3>';
	if ( ! $lists['past'] ) {
		$html .= '<p class="dcb-muted">Nothing yet.' . ( dcb_user_verified( $user->ID ) ? '' : ' Confirm your email to bring in bookings you made as a guest.' ) . '</p>';
	}
	foreach ( $lists['past'] as $b ) {
		$data   = dcb_public_booking( $b );
		$status = 'confirmed' === $b->status ? 'Played' : 'Cancelled';
		$side   = '';
		if ( 'confirmed' === $b->status ) {
			$review = dcb_get_review_for_booking( (int) $b->id );
			if ( $review ) {
				$side = '<p class="dcb-small"><span class="dcb-stars-inline" aria-label="' . (int) $review->rating . ' out of 5 stars">' . str_repeat( '★', (int) $review->rating ) . '</span> ' . ( 'approved' === $review->status ? 'On the homepage' : 'Your review' ) . '</p>';
			} elseif ( 'open' === dcb_review_window( new DateTimeImmutable( $b->start_at, wp_timezone() ), $now ) ) {
				$side = '<a class="dcb-link" href="' . esc_url( dcb_review_url( $b ) ) . '">Leave a review</a>';
			}
		}
		$html .= '<div class="dcb-card is-past"><div><p class="dcb-card-title">' . esc_html( $data['label'] ) . '</p><p class="dcb-muted">Court ' . (int) $b->court . ' · ' . esc_html( $status ) . '</p></div>' . $side . '</div>';
	}
	return $html;
}
