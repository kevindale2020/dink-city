<?php
/**
 * [dinkcity_contact]: a contact form that emails the venue (Settings, "Venue
 * email"). It is a plain form, so it works without JavaScript; the form
 * handling in accounts.php checks its nonce and calls dcb_account_do_contact().
 * The email goes through wp_mail, so through n8n when that is turned on.
 * Nothing is sent to the address the visitor types: that would let anyone use
 * the form to send email to strangers.
 */

defined( 'ABSPATH' ) || exit;

function dcb_account_do_contact( array $post ): void {
	$post['name'] = (string) ( $post['player_name'] ?? '' );
	$old          = array_intersect_key( $post, array_flip( array( 'player_name', 'email', 'phone', 'topic', 'message' ) ) );
	if ( '' !== trim( (string) ( $post['website'] ?? '' ) ) ) {
		dcb_account_fail( 'contact', 'Something went wrong. Please try again.', array(), $old );
		return;
	}
	list( $clean, $errors ) = dcb_validate_contact( $post );
	if ( ! $errors && ! is_email( $clean['email'] ) ) {
		$errors['email'] = 'Enter a valid email address, so we can reply.';
	}
	if ( $errors ) {
		dcb_account_fail( 'contact', 'Please check the form.', dcb_rename_name_error( $errors ), $old );
		return;
	}
	// Counted only for messages that would be sent, so typos do not use up the limit.
	if ( dcb_rate_limited( 'contact', 5 ) ) {
		dcb_account_fail( 'contact', 'Too many messages from here. Please try again in an hour, or call the front desk.', array(), $old );
		return;
	}

	$topic = dcb_contact_topics()[ $clean['topic'] ];
	$body  = "New message from the website.\n\n"
		. 'Name: ' . $clean['name'] . "\n"
		. 'Email: ' . $clean['email'] . "\n"
		. ( '' !== $clean['phone'] ? 'Mobile: ' . $clean['phone'] . "\n" : '' )
		. 'About: ' . $topic . "\n\n"
		. $clean['message'] . "\n\n"
		. '(To answer, write to ' . $clean['email'] . '.)';
	$sent  = wp_mail(
		dcb_notify_email(),
		'New message from ' . $clean['name'] . ': ' . $topic,
		$body,
		array( 'Reply-To: ' . $clean['name'] . ' <' . $clean['email'] . '>' )
	);
	if ( ! $sent ) {
		dcb_account_fail( 'contact', 'We could not send your message just now. Please try again in a few minutes, or call the front desk.', array(), $old );
		return;
	}
	$page = get_queried_object_id();
	wp_safe_redirect( add_query_arg( 'dcb_sent', '1', $page ? get_permalink( $page ) : home_url( '/' ) ) . '#dcb-contact' );
	exit;
}

add_shortcode(
	'dinkcity_contact',
	static function (): string {
		wp_enqueue_style( 'dcb-booking' );
		$html = '<div class="dcb dcb-contact" id="dcb-contact">';
		if ( isset( $_GET['dcb_sent'] ) ) {
			return $html . '<p class="dcb-notice" role="status"><strong>Thanks, we got your message.</strong> We reply within the day, by email.</p>'
				. '<p><a class="dcb-submit dcb-submit-inline" href="' . esc_url( remove_query_arg( 'dcb_sent' ) ) . '#dcb-contact">Send another message</a></p></div>';
		}

		$user  = wp_get_current_user();
		$name  = $user->exists() ? $user->display_name : '';
		$email = $user->exists() ? $user->user_email : '';
		$phone = $user->exists() ? (string) get_user_meta( $user->ID, 'dcb_phone', true ) : '';
		$state = dcb_account_state();
		$mine  = 'contact' === $state['form'];
		$old   = static fn( string $k, string $default = '' ) => $mine && isset( $state['old'][ $k ] ) ? (string) $state['old'][ $k ] : $default;
		$err   = static fn( string $k ) => $mine ? (string) ( $state['errors'][ $k ] ?? '' ) : '';
		$aria  = static fn( string $k, string $id ) => $err( $k ) ? ' aria-invalid="true" aria-describedby="' . $id . '-error"' : '';
		$msg   = static fn( string $k, string $id ) => $err( $k ) ? '<span class="dcb-field-error" id="' . $id . '-error">' . esc_html( $err( $k ) ) . '</span>' : '';

		$topic   = $old( 'topic', sanitize_key( wp_unslash( $_GET['topic'] ?? '' ) ) );
		$options = '<option value="">Choose one</option>';
		foreach ( dcb_contact_topics() as $value => $label ) {
			$options .= '<option value="' . esc_attr( $value ) . '"' . selected( $topic, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		$html .= dcb_form_open( 'contact' ) . dcb_form_error( 'contact' )
			. dcb_form_field( 'contact', 'player_name', 'Your name', 'text', array( 'autocomplete' => 'name', 'required' => true, 'maxlength' => 80 ), $name )
			. dcb_form_field( 'contact', 'email', 'Email', 'email', array( 'autocomplete' => 'email', 'required' => true, 'maxlength' => 100 ), $email )
			. dcb_form_field( 'contact', 'phone', 'Mobile (optional)', 'tel', array( 'autocomplete' => 'tel', 'maxlength' => 20 ), $phone )
			. '<div class="dcb-field"><label for="dcb-contact-topic">What is it about?</label><select id="dcb-contact-topic" name="topic" required' . $aria( 'topic', 'dcb-contact-topic' ) . '>' . $options . '</select>' . $msg( 'topic', 'dcb-contact-topic' ) . '</div>'
			. '<div class="dcb-field"><label for="dcb-contact-message">Your message</label><textarea id="dcb-contact-message" name="message" rows="6" required maxlength="2000"' . $aria( 'message', 'dcb-contact-message' ) . '>' . esc_textarea( $old( 'message' ) ) . '</textarea>' . $msg( 'message', 'dcb-contact-message' ) . '</div>'
			. dcb_honeypot()
			. '<button type="submit" class="dcb-submit">Send message</button>'
			. '<p class="dcb-small">We reply within the day, by email. We only use your details to answer you.</p></form>';
		return $html . '</div>';
	}
);
