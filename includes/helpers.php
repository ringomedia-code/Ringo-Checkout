<?php
/**
 * Global helper functions.
 *
 * @package RingoCheckout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Logging ─────────────────────────────────────────────────────────────────

if ( ! function_exists( 'ringo_log' ) ) {
	/**
	 * Write a prefixed line to the PHP error log and persist it to the DB log
	 * the admin can review (Email Logs or Boat Logs, depending on $type).
	 *
	 * Boat-activity logging (submissions, edits, background uploads, cron
	 * runs, payment/draft state) used to share the same `ringo_email_logs`
	 * option and page as genuine email send/fail records - high-frequency
	 * boat activity (a 10-minute cron heartbeat alone) crowded out real email
	 * delivery failures within the 200-entry cap well before anyone noticed
	 * a problem. Use ringo_log_email() (or pass $type = 'email' directly) for
	 * anything that is actually about sending, skipping, or failing to send
	 * an email; everything else defaults to the boat-activity log.
	 *
	 * @param string     $message Human-readable label.
	 * @param mixed|null $data    Optional context (array, object, or scalar).
	 * @param string     $type    'boat' (default) or 'email'.
	 */
	function ringo_log( $message, $data = null, $type = 'boat' ) {
		$line = '🧾 [Ringo Pay] ' . $message;
		if ( null !== $data ) {
			$line .= ' | ' . ( is_array( $data ) || is_object( $data )
				? wp_json_encode( $data )
				: (string) $data );
		}
		// Routine payment-event lines used to be written to php_errorlog on every
		// event, which bloats that file. They are still kept in the DB log below;
		// set RINGO_DEBUG (or use the filter) to also mirror them to error_log.
		if ( ( defined( 'RINGO_DEBUG' ) && RINGO_DEBUG ) || apply_filters( 'ringo_log_to_error_log', false, $message ) ) {
			error_log( $line );
		}

		// Persist to DB so the admin Email Logs / Boat Logs page can display entries.
		$entry = [
			'time'    => current_time( 'mysql' ),
			'message' => $message,
			'data'    => $data,
		];
		$option_key = ( 'email' === $type ) ? 'ringo_email_logs' : 'ringo_boat_logs';
		$logs       = get_option( $option_key, [] );
		array_unshift( $logs, $entry );         // newest first
		$logs = array_slice( $logs, 0, 200 );   // cap at 200 entries
		update_option( $option_key, $logs, false );

		// A seller-facing rejection or failure also goes to the long-lived
		// failure log and emails the site admin, so no seller is ever turned
		// away without anyone knowing.
		if ( 'boat' === $type && function_exists( 'ringo_is_submit_failure_message' ) && ringo_is_submit_failure_message( $message ) ) {
			ringo_record_submit_failure( $message, $data );
		}
	}
}

if ( ! function_exists( 'ringo_is_submit_failure_message' ) ) {
	/**
	 * Whether a boat log line means a seller's add/edit submission was turned
	 * away, failed, or was flagged.
	 *
	 * @param string $message Log label.
	 * @return bool
	 */
	function ringo_is_submit_failure_message( $message ) {
		return (bool) preg_match( '/^Native (boat )?(submit|edit)\b.*\b(rejected|flagged|failed|could not|threw)/i', (string) $message );
	}
}

if ( ! function_exists( 'ringo_submit_failure_plain_english' ) ) {
	/**
	 * Translate a raw submission-failure log message into a short, plain
	 * explanation a non-technical reader (Mo, Josh) can understand, plus
	 * whether it looks like something the team needs to act on versus a
	 * normal seller-side hiccup that resolves on its own.
	 *
	 * @param string     $message Raw log label (see ringo_is_submit_failure_message()).
	 * @param mixed|null $data    Context passed to ringo_log().
	 * @return array{text: string, action_needed: bool}
	 */
	function ringo_submit_failure_plain_english( $message, $data ) {
		$d = is_array( $data ) ? $data : [];

		if ( false !== stripos( $message, 'previous background upload still in progress' ) ) {
			return [
				'text'          => 'They tried to save their listing again while their photos were still uploading in the background. This almost always clears itself within a minute or two once the upload finishes.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'already processing (duplicate submit)' ) ) {
			return [
				'text'          => 'They clicked submit more than once in a row. We ignored the repeat click so the listing was not created or saved twice.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'nonce check failed' ) ) {
			return [
				'text'          => 'Their session had expired, usually because the page was left open too long before they clicked submit. They just need to refresh the page and try again.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'not logged in' ) ) {
			return [
				'text'          => 'Someone tried to submit the form without being signed in. This is usually just a visitor browsing the form, not a real seller being blocked.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'gallery count exceeds package limit' ) ) {
			$max  = isset( $d['max'] ) ? (int) $d['max'] : null;
			$have = isset( $d['requested'] ) ? (int) $d['requested'] : ( isset( $d['kept'] ) ? (int) $d['kept'] : null );
			$text = 'They tried to add more photos than their plan allows.';
			if ( null !== $max && null !== $have ) {
				$text .= " Their plan allows {$max} gallery photos; they had {$have}.";
			}
			return [
				'text'          => $text,
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'no cover photo selected' ) || false !== stripos( $message, 'no featured image' ) ) {
			return [
				'text'          => 'They did not pick a main (cover) photo for the listing.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'no gallery images selected' ) || false !== stripos( $message, 'no gallery images left' ) ) {
			return [
				'text'          => 'They did not add any additional (gallery) photos.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'required field missing' ) ) {
			$field = isset( $d['field'] ) ? $d['field'] : 'a required field';
			return [
				'text'          => "They left \"{$field}\" blank on the form.",
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'required boat selection missing' ) ) {
			return [
				'text'          => 'They did not choose a required option on the form (like make or model).',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'invalid email' ) ) {
			return [
				'text'          => 'The email address they entered is not a valid email.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'invalid phone format' ) ) {
			return [
				'text'          => 'The phone number they entered does not look like a valid phone number.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'terms not agreed' ) ) {
			return [
				'text'          => 'They did not check the "I agree to the terms" box.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'missing price' ) ) {
			return [
				'text'          => 'They did not enter an asking price.',
				'action_needed' => false,
			];
		}
		if ( false !== stripos( $message, 'boat listing not found' ) ) {
			return [
				'text'          => 'They tried to edit a listing that no longer exists, or the link they used was broken.',
				'action_needed' => true,
			];
		}
		if ( false !== stripos( $message, 'user cannot access this listing' ) || false !== stripos( $message, 'image upload not allowed for this listing' ) ) {
			return [
				'text'          => 'They tried to edit or upload to a listing that is not theirs. Could be an account mix-up, or someone poking at a link that is not theirs.',
				'action_needed' => true,
			];
		}
		if ( false !== stripos( $message, 'invalid package' ) ) {
			return [
				'text'          => 'The plan they had selected is not a valid option. Worth checking if this keeps happening, it may point to a stale page.',
				'action_needed' => true,
			];
		}

		// Everything else left (wp_insert_post / wp_update_post failures,
		// taxonomy or category assignment failures, cover/gallery upload
		// failures, thrown exceptions) is a genuine server-side error, not
		// something the seller did wrong.
		return [
			'text'          => 'This looks like a real technical error on our side, not something the seller did wrong.',
			'action_needed' => true,
		];
	}
}

if ( ! function_exists( 'ringo_record_submit_failure' ) ) {
	/**
	 * Keep a submission failure in its own option (up to 5000 entries or 365
	 * days, much longer than the 200-entry Boat Logs) and email the site admin.
	 * Emails are throttled to one per user and reason every 30 minutes so a
	 * seller retrying or a bot does not flood the inbox; every attempt is
	 * still stored.
	 *
	 * @param string     $message Log label.
	 * @param mixed|null $data    Context.
	 */
	function ringo_record_submit_failure( $message, $data = null ) {
		static $busy = false;
		if ( $busy ) {
			return;
		}
		$busy = true;

		$user_id = get_current_user_id();
		$entry   = [
			'time'    => current_time( 'mysql' ),
			'ts'      => time(),
			'message' => (string) $message,
			'data'    => $data,
			'user_id' => $user_id,
			'ip'      => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'agent'   => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '',
		];

		$logs = get_option( 'ringo_submit_failures', [] );
		if ( ! is_array( $logs ) ) {
			$logs = [];
		}
		array_unshift( $logs, $entry );
		$cutoff = time() - 365 * DAY_IN_SECONDS;
		$logs   = array_values(
			array_filter(
				$logs,
				function ( $row ) use ( $cutoff ) {
					return empty( $row['ts'] ) || (int) $row['ts'] >= $cutoff;
				}
			)
		);
		$logs = array_slice( $logs, 0, 5000 );
		update_option( 'ringo_submit_failures', $logs, false );

		$throttle = 'ringo_sf_mail_' . md5( $user_id . '|' . $message );
		$to       = sanitize_email( (string) get_option( 'admin_email' ) );
		if ( $to && ! get_transient( $throttle ) ) {
			set_transient( $throttle, 1, 30 * MINUTE_IN_SECONDS );
			$user         = $user_id ? get_userdata( $user_id ) : null;
			$who_friendly = $user ? sprintf( '%s (%s)', $user->display_name, $user->user_email ) : 'Not signed in';
			$who_tech     = $user ? sprintf( '%s (user %d, %s)', $user->display_name, $user_id, $user->user_email ) : 'not signed in';
			$explanation  = ringo_submit_failure_plain_english( $message, $data );

			$listing_line = '';
			$post_id      = ( is_array( $data ) && ! empty( $data['post_id'] ) ) ? (int) $data['post_id'] : 0;
			if ( $post_id ) {
				$title        = get_the_title( $post_id );
				$listing_line = 'Listing: ' . ( $title ? $title : '(untitled, post ' . $post_id . ')' ) . "\n"
					. 'Edit it here: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' ) . "\n";
			}

			$subject = $explanation['action_needed']
				? '[BassBoat4Sale] A seller had trouble listing their boat (needs a look)'
				: '[BassBoat4Sale] A seller had a hiccup listing their boat';

			$body  = "Heads up, a seller ran into a problem while adding or editing a boat listing.\n\n";
			$body .= 'What happened: ' . $explanation['text'] . "\n\n";
			$body .= 'Seller: ' . $who_friendly . "\n";
			$body .= $listing_line;
			$body .= 'When: ' . $entry['time'] . "\n\n";
			$body .= $explanation['action_needed']
				? "This one looks like it needs a developer to check it out.\n\n"
				: "No action needed, this is expected behavior and it usually sorts itself out.\n\n";
			$body .= "-----\n";
			$body .= "Technical details (for the dev team):\n";
			$body .= 'Message: ' . $message . "\n";
			$body .= 'Who: ' . $who_tech . "\n";
			$body .= 'IP: ' . $entry['ip'] . "\n";
			$body .= 'Details: ' . ( null === $data ? '-' : wp_json_encode( $data ) ) . "\n\n"
				. "Every attempt is kept in the ringo_submit_failures option (wp option get ringo_submit_failures).\n"
				. "Further emails for this same user and reason are paused for 30 minutes.\n";
			$sent = wp_mail( $to, $subject, $body );
			if ( function_exists( 'ringo_log_email' ) ) {
				ringo_log_email( $sent ? 'Submission failure alert sent to admin' : 'Submission failure alert FAILED to send', [ 'reason' => $message, 'user_id' => $user_id ] );
			}
		}

		$busy = false;
	}
}

if ( ! function_exists( 'ringo_log_email' ) ) {
	/**
	 * Same as ringo_log(), but always logs to the Email Logs page. Use this
	 * (instead of passing $type directly) for anything that is specifically
	 * about sending, skipping, or failing to send an email.
	 *
	 * @param string     $message Human-readable label.
	 * @param mixed|null $data    Optional context (array, object, or scalar).
	 */
	function ringo_log_email( $message, $data = null ) {
		ringo_log( $message, $data, 'email' );
	}
}

// ─── Boat post types and dealer billing ──────────────────────────────────────

/**
 * Post types this plugin treats as a boat listing. Regular sellers create 'boats';
 * Dealer / Dealer Plus accounts create 'dlr_boats'.
 *
 * @return string[]
 */
function ringo_boat_post_types() {
	return (array) apply_filters( 'ringo_boat_post_types', [ 'boats', 'dlr_boats' ] );
}

/**
 * @param string $post_type Post type slug.
 * @return bool
 */
function ringo_is_boat_post_type( $post_type ) {
	return in_array( (string) $post_type, ringo_boat_post_types(), true );
}

/**
 * Package keys used for dealer accounts. They are paid for outside the site, so they
 * have no listing price on the add-boat form.
 *
 * @return string[]
 */
function ringo_dealer_package_keys() {
	return [ 'dealer_plus', 'dealer' ];
}

/**
 * @param string $package_label Raw package label.
 * @return bool
 */
function ringo_package_is_dealer( $package_label ) {
	return in_array( strtolower( trim( (string) $package_label ) ), ringo_dealer_package_keys(), true );
}

/**
 * Return 'dealer' or 'dealer_plus' for a Dealer / Dealer Plus account, otherwise ''.
 * Administrators are never treated as dealers, even if they also hold a dealer role.
 *
 * @param int $user_id User ID (0 = current user).
 * @return string
 */
function ringo_user_dealer_package( $user_id = 0 ) {
	$user = $user_id ? get_userdata( (int) $user_id ) : wp_get_current_user();
	if ( ! $user || ! $user->exists() ) {
		return '';
	}
	$roles = (array) $user->roles;
	if ( in_array( 'administrator', $roles, true ) ) {
		return '';
	}
	foreach ( ringo_dealer_package_keys() as $key ) {
		if ( in_array( $key, $roles, true ) ) {
			return $key;
		}
	}
	return '';
}

/**
 * True when the listing's base package price is waived because the boat's author really
 * is a Dealer / Dealer Plus account. The package name comes from the browser, so it is
 * only honoured when the author's own role matches it.
 *
 * @param string $package_label Package label sent by the browser.
 * @param int    $post_id       Boat ID (0 = current user is the author).
 * @return bool
 */
function ringo_checkout_base_waived( $package_label, $post_id = 0 ) {
	if ( ! ringo_package_is_dealer( $package_label ) ) {
		return false;
	}
	$owner = $post_id ? (int) get_post_field( 'post_author', (int) $post_id ) : get_current_user_id();
	return ringo_user_dealer_package( $owner ) === strtolower( trim( (string) $package_label ) );
}

// ─── Access / payability guards (security) ───────────────────────────────────

/**
 * Publish a dealer listing that has nothing to pay (base waived, no paid add-ons) from a
 * payment endpoint, so an empty total completes instead of erroring. Returns the thank-you
 * URL, or '' when this listing is not eligible.
 *
 * @param int    $post_id       Boat ID.
 * @param string $package_label Package label sent by the browser.
 * @return string
 */
function ringo_checkout_publish_waived_free( $post_id, $package_label ) {
	if ( ! ringo_checkout_base_waived( $package_label, $post_id ) ) {
		return '';
	}
	if ( ! ringo_process_paid( $post_id, 'dealer', 'dealer-' . (int) $post_id, $package_label, 0 ) ) {
		return '';
	}
	update_post_meta( $post_id, '_ringo_amount', 0 );
	return home_url( '/thank-you/?provider=dealer&boat_post_id=' . (int) $post_id );
}

if ( ! function_exists( 'ringo_current_user_owns_boat' ) ) {
	/**
	 * True when the current (logged-in) user is the boat's author or an administrator.
	 * Used to stop anyone holding a public page nonce from acting on other people's listings.
	 *
	 * @param int $post_id Boat post ID.
	 * @return bool
	 */
	function ringo_current_user_owns_boat( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || ! ringo_is_boat_post_type( $post->post_type ) || ! is_user_logged_in() ) {
			return false;
		}
		return current_user_can( 'administrator' ) || (int) $post->post_author === get_current_user_id();
	}
}

if ( ! function_exists( 'ringo_boat_is_open_for_payment' ) ) {
	/**
	 * True for an existing boat draft that has not been paid yet.
	 *
	 * @param int $post_id Boat post ID.
	 * @return bool
	 */
	function ringo_boat_is_open_for_payment( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || ! ringo_is_boat_post_type( $post->post_type ) || 'draft' !== $post->post_status ) {
			return false;
		}
		return 'paid' !== get_post_meta( $post->ID, '_ringo_checkout_status', true );
	}
}

// ─── Package helpers ─────────────────────────────────────────────────────────

/**
 * Return the canonical, lower-cased package key from a raw label.
 *
 * @param  string $label Raw label from form field or meta.
 * @return string        E.g. "featured", "vip".
 */
function ringo_normalize_package_key( $label ) {
	return preg_replace( '/\s+/', ' ', strtolower( trim( (string) $label ) ) );
}

/**
 * Return the price for a package by its label.
 *
 * @param  string $package_label Raw label.
 * @return float
 */
function ringo_get_package_price( $package_label ) {
	$key      = ringo_normalize_package_key( $package_label );
	$settings = ringo_get_settings();
	$prices   = isset( $settings['prices'] ) && is_array( $settings['prices'] )
		? $settings['prices']
		: [];

	return isset( $prices[ $key ] ) ? (float) $prices[ $key ] : 0.0;
}

/**
 * Return the description for a package by its label.
 *
 * @param  string $package_label Raw label.
 * @return string
 */
function ringo_get_package_description( $package_label ) {
	$key      = ringo_normalize_package_key( $package_label );
	$settings = ringo_get_settings();
	$descs    = isset( $settings['descriptions'] ) && is_array( $settings['descriptions'] )
		? $settings['descriptions']
		: [];

	return isset( $descs[ $key ] ) ? (string) $descs[ $key ] : '';
}

// ─── Post / email helpers ────────────────────────────────────────────────────

/**
 * Retrieve the customer e-mail associated with a boat post.
 *
 * @param  int $post_id
 * @return string Sanitised e-mail, or empty string.
 */
function ringo_get_form_email( $post_id ) {
	$candidates = [
		get_post_meta( $post_id, 'email',                    true ),
		get_post_meta( $post_id, 'Email',                    true ),
		get_post_meta( $post_id, '_ringo_customer_email',    true ),
	];

	foreach ( $candidates as $v ) {
		$v = sanitize_email( (string) $v );
		if ( $v && is_email( $v ) ) {
			return $v;
		}
	}

	return '';
}

/**
 * Persist a customer e-mail on the boat post (without overwriting an existing one).
 *
 * @param int    $post_id
 * @param string $email
 */
function ringo_save_customer_email_if_provided( $post_id, $email ) {
	$email = sanitize_email( (string) $email );
	if ( ! $email || ! is_email( $email ) ) {
		return;
	}

	update_post_meta( $post_id, '_ringo_customer_email', $email );

	if ( ! get_post_meta( $post_id, 'email', true ) ) {
		update_post_meta( $post_id, 'email', $email );
	}
}

/**
 * Build the URL for a user to return and complete/edit their draft listing.
 *
 * @param  int $post_id
 * @return string
 */
function ringo_get_draft_edit_url( $post_id ) {
	$post_id = (int) $post_id;
	return $post_id
		? home_url( '/account/edit-post/?_post_id=' . $post_id )
		: home_url( '/account/edit-post/' );
}

// ─── Payment meta helpers ────────────────────────────────────────────────────

/**
 * Write initial payment metadata to a boat post.
 *
 * @param int    $post_id
 * @param string $provider       "stripe" | "paypal"
 * @param string $status         "unpaid" | "paid" | "followed_up"
 * @param string $package
 * @param float  $amount
 * @param string $provider_id    Payment-intent ID or PayPal order ID.
 * @param string $checkout_url   Optional URL saved for abandoned follow-up display.
 * @param string $form_id
 */
function ringo_set_payment_meta(
	$post_id,
	$provider,
	$status,
	$package,
	$amount,
	$provider_id   = '',
	$checkout_url  = '',
	$form_id       = ''
) {
	update_post_meta( $post_id, '_ringo_payment_provider',  sanitize_text_field( (string) $provider ) );
	update_post_meta( $post_id, '_ringo_checkout_status',   sanitize_text_field( (string) $status ) );

	if ( $form_id ) {
		update_post_meta( $post_id, '_ringo_form_id', sanitize_text_field( (string) $form_id ) );
	}
	if ( $package ) {
		update_post_meta( $post_id, '_ringo_package', sanitize_text_field( (string) $package ) );
	}
	if ( (float) $amount > 0 ) {
		update_post_meta( $post_id, '_ringo_amount', (float) $amount );
	}

	if ( $provider === 'stripe' && $provider_id ) {
		update_post_meta( $post_id, '_ringo_stripe_payment_intent', sanitize_text_field( (string) $provider_id ) );
	} elseif ( $provider === 'paypal' && $provider_id ) {
		update_post_meta( $post_id, '_ringo_paypal_order_id', sanitize_text_field( (string) $provider_id ) );
	}

	if ( $checkout_url ) {
		update_post_meta( $post_id, '_ringo_checkout_url', esc_url_raw( $checkout_url ) );
	}
}
