<?php
/**
 * wp-admin → Court bookings: a day sheet of courts by hour, cancelling, and
 * the settings (notification email, webhook for n8n).
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'admin_menu',
	static function (): void {
		add_menu_page( 'Court bookings', 'Court bookings', 'manage_options', 'dcb-bookings', 'dcb_admin_page', 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'dcb-bookings', 'Day sheet', 'Day sheet', 'manage_options', 'dcb-bookings', 'dcb_admin_page' );
		add_submenu_page( 'dcb-bookings', 'Booking settings', 'Settings', 'manage_options', 'dcb-settings', 'dcb_settings_page' );
	}
);

add_action(
	'admin_init',
	static function (): void {
		register_setting( 'dcb_settings', 'dcb_notify_email', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( 'dcb_settings', 'dcb_send_emails', array( 'type' => 'string', 'sanitize_callback' => static fn( $v ) => $v ? '1' : '' ) );
		register_setting( 'dcb_settings', 'dcb_webhook_url', array( 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ) );
		register_setting( 'dcb_settings', 'dcb_booking_page_id', array( 'type' => 'integer', 'sanitize_callback' => 'absint' ) );
		register_setting( 'dcb_settings', 'dcb_account_page_id', array( 'type' => 'integer', 'sanitize_callback' => 'absint' ) );
		register_setting( 'dcb_settings', 'dcb_mail_via_n8n', array( 'type' => 'string', 'sanitize_callback' => static fn( $v ) => $v ? '1' : '' ) );
	}
);

add_action(
	'admin_post_dcb_new_key',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'dcb_new_key' ) ) {
			wp_die( 'Not allowed.' );
		}
		update_option( 'dcb_api_key', bin2hex( random_bytes( 24 ) ), false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'dcb-settings', 'settings-updated' => 'true' ), admin_url( 'admin.php' ) ) );
		exit;
	}
);

/** Cancels from the day sheet (no time limit for staff). */
add_action(
	'admin_post_dcb_admin_cancel',
	static function (): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'dcb_admin_cancel_' . $id ) ) {
			wp_die( 'Not allowed.' );
		}
		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		if ( $id && dcb_cancel_booking( $id ) ) {
			dcb_notify( 'booking.cancelled', dcb_get_booking( $id ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'dcb-bookings', 'date' => $date, 'cancelled' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}
);

function dcb_admin_page(): void {
	$cfg   = dcb_config();
	$today = dcb_now()->format( 'Y-m-d' );
	$date  = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : $today; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
		$date = $today;
	}
	$day   = new DateTimeImmutable( $date, wp_timezone() );
	$sheet = array();
	$total = 0;
	$count = 0;
	foreach ( dcb_list_bookings( $date . ' 00:00:00', $date . ' 23:59:59' ) as $b ) {
		$sheet[ substr( $b->start_at, 11, 5 ) ][ (int) $b->court ] = $b;
		$total += (int) $b->price;
		$count++;
	}
	$nav = static fn( string $d ) => esc_url( add_query_arg( array( 'page' => 'dcb-bookings', 'date' => $d ), admin_url( 'admin.php' ) ) );
	?>
	<div class="wrap">
		<h1>Court bookings</h1>
		<?php if ( isset( $_GET['cancelled'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success is-dismissible"><p>Booking cancelled.</p></div>
		<?php endif; ?>
		<div style="display:flex;gap:8px;align-items:center;margin:12px 0">
			<a class="button" href="<?php echo $nav( $day->modify( '-1 day' )->format( 'Y-m-d' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">&larr; Previous day</a>
			<form method="get" style="display:inline-flex;gap:6px">
				<input type="hidden" name="page" value="dcb-bookings">
				<input type="date" name="date" value="<?php echo esc_attr( $date ); ?>">
				<button class="button">Show</button>
			</form>
			<a class="button" href="<?php echo $nav( $day->modify( '+1 day' )->format( 'Y-m-d' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">Next day &rarr;</a>
			<a class="button" href="<?php echo $nav( $today ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">Today</a>
		</div>
		<h2><?php echo esc_html( wp_date( 'l, F j, Y', $day->getTimestamp() ) ); ?></h2>
		<p><?php echo (int) $count; ?> <?php echo 1 === $count ? 'booking' : 'bookings'; ?> &middot; &#8369;<?php echo esc_html( number_format( $total ) ); ?> to collect at the desk</p>
		<table class="widefat striped" style="max-width:1100px">
			<thead><tr><th style="width:110px">Hour</th>
			<?php for ( $c = 1; $c <= $cfg['courts']; $c++ ) : ?>
				<th>Court <?php echo (int) $c; ?></th>
			<?php endfor; ?>
			</tr></thead>
			<tbody>
			<?php for ( $h = $cfg['open_hour']; $h < $cfg['close_hour']; $h++ ) : ?>
				<?php
				$time  = sprintf( '%02d:00', $h );
				$start = new DateTimeImmutable( $date . ' ' . $time, wp_timezone() );
				?>
				<tr>
					<td><strong><?php echo esc_html( wp_date( 'g:i A', $start->getTimestamp() ) ); ?></strong><br><small>&#8369;<?php echo (int) dcb_price( $start, $cfg ); ?></small></td>
					<?php for ( $c = 1; $c <= $cfg['courts']; $c++ ) : ?>
						<td>
						<?php if ( isset( $sheet[ $time ][ $c ] ) ) : ?>
							<?php $b = $sheet[ $time ][ $c ]; ?>
							<strong><?php echo esc_html( $b->name ); ?></strong><br>
							<small><a href="mailto:<?php echo esc_attr( $b->email ); ?>"><?php echo esc_html( $b->email ); ?></a><?php echo $b->phone ? '<br>' . esc_html( $b->phone ) : ''; ?></small>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Cancel this booking? The player gets an email.');" style="margin-top:4px">
								<input type="hidden" name="action" value="dcb_admin_cancel">
								<input type="hidden" name="id" value="<?php echo (int) $b->id; ?>">
								<input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
								<?php wp_nonce_field( 'dcb_admin_cancel_' . (int) $b->id ); ?>
								<button class="button-link button-link-delete">Cancel</button>
							</form>
						<?php else : ?>
							<span style="color:#8c8f94">Free</span>
						<?php endif; ?>
						</td>
					<?php endfor; ?>
				</tr>
			<?php endfor; ?>
			</tbody>
		</table>
	</div>
	<?php
}

function dcb_settings_page(): void {
	?>
	<div class="wrap">
		<h1>Booking settings</h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'dcb_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dcb_booking_page_id">Booking page</label></th>
					<td><?php wp_dropdown_pages( array( 'name' => 'dcb_booking_page_id', 'id' => 'dcb_booking_page_id', 'selected' => (int) get_option( 'dcb_booking_page_id' ), 'show_option_none' => '— Choose —', 'option_none_value' => 0 ) ); ?>
					<p class="description">The page with the [dinkcity_booking] form. Cancel links in emails point here.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="dcb_account_page_id">My account page</label></th>
					<td><?php wp_dropdown_pages( array( 'name' => 'dcb_account_page_id', 'id' => 'dcb_account_page_id', 'selected' => (int) get_option( 'dcb_account_page_id' ), 'show_option_none' => '— Choose —', 'option_none_value' => 0 ) ); ?>
					<p class="description">The page with the [dinkcity_account] shortcode: log in, sign up, My bookings. Links in account emails point here.</p></td>
				</tr>
				<tr>
					<th scope="row">Account emails</th>
					<td><label><input type="checkbox" name="dcb_mail_via_n8n" value="1" <?php checked( get_option( 'dcb_mail_via_n8n', '1' ) ); ?>> Send WordPress's own emails through n8n</label>
					<p class="description">Email confirmation, password resets and "password changed" notices go to the webhook as <code>mail.send</code>, and n8n sends them. Needs the Webhook URL below.</p></td>
				</tr>
				<tr>
					<th scope="row">Emails</th>
					<td><label><input type="checkbox" name="dcb_send_emails" value="1" <?php checked( get_option( 'dcb_send_emails', '1' ) ); ?>> WordPress sends the emails itself</label>
					<p class="description">Turn this off when n8n sends them (and if the server cannot send mail).</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="dcb_notify_email">Venue email</label></th>
					<td><input type="email" class="regular-text" id="dcb_notify_email" name="dcb_notify_email" value="<?php echo esc_attr( get_option( 'dcb_notify_email', get_option( 'admin_email' ) ) ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dcb_webhook_url">Webhook URL</label></th>
					<td><input type="url" class="large-text" id="dcb_webhook_url" name="dcb_webhook_url" value="<?php echo esc_attr( get_option( 'dcb_webhook_url', '' ) ); ?>" placeholder="https://n8n.example.com/webhook/...">
					<p class="description">New and cancelled bookings and new reviews are sent here as JSON, for n8n. Leave empty to turn off.</p></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2>n8n key</h2>
		<p>The site sends this key to n8n in the <code>X-DinkCity-Key</code> header, and n8n must send it back to read reminders and the daily summary. In n8n, make a <strong>Header Auth</strong> credential with the name <code>X-DinkCity-Key</code> and this value.</p>
		<p><input type="text" class="large-text code" id="dcb_api_key" readonly value="<?php echo esc_attr( (string) get_option( 'dcb_api_key', '' ) ); ?>" onclick="this.select()"></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Make a new key? n8n stops working until you paste the new one into its credential.')">
			<?php wp_nonce_field( 'dcb_new_key' ); ?>
			<input type="hidden" name="action" value="dcb_new_key">
			<button class="button">Make a new key</button>
		</form>
	</div>
	<?php
}
