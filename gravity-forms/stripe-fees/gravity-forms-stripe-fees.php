<?php
/**
 * Gravity Forms - Save Stripe Fee and Net Amount to entries
 *
 * Records the actual Stripe processing fee and the net amount (charge less fee) on each paid
 * entry, in two Administrative Number fields, and backfills existing entries with WP-CLI.
 *
 * Author: Blake Miller
 * Copyright (C) 2026 Blake Miller
 * License: GPL-2.0-or-later
 * Requires: Gravity Forms and the Gravity Forms Stripe Add-On
 *
 * How it works
 *   - gform_post_payment_completed queues a WP-Cron event. Nothing calls Stripe during checkout.
 *   - The event retrieves the PaymentIntent with latest_charge.balance_transaction expanded,
 *     through the Stripe add-on's own API connection (no keys in this snippet).
 *   - balance_transaction can be null right after payment, so the event retries
 *     (about 1 min, 5 min, 15 min, 1 h and 6 h after payment), then gives up and logs an error.
 *   - Idempotent: an entry with both fields filled is skipped.
 *   - Never changes payment status and never sends notifications.
 *
 * Scope: one form; one-time Stripe payments (PaymentIntent IDs, pi_...); payment status Paid;
 * active entries only (trashed entries are skipped). $0 (100% coupon) entries never reach
 * Stripe, and failed or pending payments aren't Paid, so those stay blank.
 * Refunds and disputes are out of scope: Net Amount = original charge less the processing fee.
 * Amounts are converted from cents, so this assumes a two-decimal currency (USD).
 *
 * Backfill (dry run unless --apply):
 *   wp gf-stripe-fees backfill                  Dry run: shows what would be written
 *   wp gf-stripe-fees backfill --apply          Writes the values
 *   wp gf-stripe-fees backfill --entry=12,34     Only these entries
 *
 * Setup per site
 *   1. Add two Number fields to the form, Visibility "Administrative": "Stripe Fee" and "Net Amount".
 *   2. Set the three constants, either below or with define() in wp-config.php.
 *   3. WP-Cron must run reliably. A server cron job is best, since WP-Cron otherwise waits for a visit.
 *
 * Logging: "gf-stripe-fees:" lines in the Gravity Forms Core log (Forms > Settings > Logging).
 * Errors also go to the PHP error log.
 */

// v1.1 - 2026-12-11 - Public release. The form ID has no default.
// v1.0 - 2026-12-04 - First version.

defined( 'MITO_GFSF_FORM_ID' )      || define( 'MITO_GFSF_FORM_ID', 0 ); // Your form's ID. 0 = not set up yet.
defined( 'MITO_GFSF_FEE_FIELD_ID' ) || define( 'MITO_GFSF_FEE_FIELD_ID', 0 ); // "Stripe Fee" field ID. 0 = not set up yet.
defined( 'MITO_GFSF_NET_FIELD_ID' ) || define( 'MITO_GFSF_NET_FIELD_ID', 0 ); // "Net Amount" field ID. 0 = not set up yet.

define( 'MITO_GFSF_CRON_HOOK', 'mito_gfsf_fetch_fees' );

/**
 * Seconds before each attempt. Attempt 1 is queued at payment; the list length is the attempt limit.
 */
function mito_gfsf_retry_delays() {
	return array( 60, 300, 900, 3600, 21600 );
}

function mito_gfsf_log( $message, $is_error = false ) {
	$message = 'gf-stripe-fees: ' . $message;

	if ( $is_error ) {
		GFCommon::log_error( $message );
		error_log( $message );
	} else {
		GFCommon::log_debug( $message );
	}
}

/**
 * Why an entry is out of scope, or '' when it is in scope.
 * The one place that decides which entries get fees, for both the payment hook and the backfill.
 */
function mito_gfsf_ineligible_reason( $entry ) {
	if ( (int) rgar( $entry, 'form_id' ) !== (int) MITO_GFSF_FORM_ID ) {
		return 'other form';
	}
	if ( rgar( $entry, 'status' ) !== 'active' ) {
		return 'entry status ' . rgar( $entry, 'status' );
	}
	if ( rgar( $entry, 'payment_status' ) !== 'Paid' ) {
		return 'payment status ' . ( rgar( $entry, 'payment_status' ) ?: 'empty' );
	}
	if ( (int) rgar( $entry, 'transaction_type' ) !== 1 ) {
		return 'not a one-time payment';
	}
	if ( strpos( (string) rgar( $entry, 'transaction_id' ), 'pi_' ) !== 0 ) {
		return 'no PaymentIntent ID';
	}
	if ( (float) rgar( $entry, 'payment_amount' ) <= 0 ) {
		return 'no payment amount';
	}

	// No payment_gateway meta check: entries whose payment details were filled in by hand lack it.
	// The Stripe lookup and the amount match in mito_gfsf_process_entry() confirm the payment instead.
	return '';
}

/**
 * '' when both field constants point at Number fields on the form, otherwise what's wrong.
 */
function mito_gfsf_fields_error() {
	if ( ! MITO_GFSF_FORM_ID ) {
		return 'MITO_GFSF_FORM_ID is not set';
	}

	$fields = array(
		'MITO_GFSF_FEE_FIELD_ID' => MITO_GFSF_FEE_FIELD_ID,
		'MITO_GFSF_NET_FIELD_ID' => MITO_GFSF_NET_FIELD_ID,
	);

	foreach ( $fields as $name => $field_id ) {
		if ( ! $field_id ) {
			return "{$name} is not set";
		}

		$field = GFAPI::get_field( MITO_GFSF_FORM_ID, $field_id );

		if ( ! $field || $field->type !== 'number' ) {
			return "{$name} ({$field_id}) is not a Number field on form " . MITO_GFSF_FORM_ID;
		}
	}

	return '';
}

function mito_gfsf_has_values( $entry ) {
	return MITO_GFSF_FEE_FIELD_ID
		&& MITO_GFSF_NET_FIELD_ID
		&& rgar( $entry, (string) MITO_GFSF_FEE_FIELD_ID ) !== ''
		&& rgar( $entry, (string) MITO_GFSF_NET_FIELD_ID ) !== '';
}

function mito_gfsf_cents_to_amount( $cents ) {
	return number_format( (int) $cents / 100, 2, '.', '' );
}

/**
 * Retrieves the charge and its balance transaction from Stripe.
 *
 * @return array status 'ok' with charge, amount, fee, net; or status 'pending'/'error' with
 *               message, and retry = whether trying again later can succeed.
 */
function mito_gfsf_fetch( $payment_intent_id ) {
	if ( ! function_exists( 'gf_stripe' ) ) {
		return array( 'status' => 'error', 'retry' => false, 'message' => 'Stripe add-on not active' );
	}

	// The add-on's own connection, in the add-on's API mode (live or test).
	$api = gf_stripe()->include_stripe_api();

	$intent = $api->make_request(
		'payment_intents/' . rawurlencode( $payment_intent_id ),
		array( 'expand' => array( 'latest_charge.balance_transaction' ) )
	);

	if ( is_wp_error( $intent ) ) {
		$code = (int) $intent->get_error_code();

		// A 4xx (not found in this mode, bad request, auth) won't fix itself; 429, 5xx and network errors may.
		return array(
			'status'  => 'error',
			'retry'   => ! ( $code >= 400 && $code < 500 && $code !== 429 ),
			'message' => 'Stripe API error ' . $intent->get_error_code() . ': ' . $intent->get_error_message(),
		);
	}

	$charge = rgar( $intent, 'latest_charge' );

	if ( rgar( $intent, 'status' ) !== 'succeeded' || ! is_array( $charge ) ) {
		return array(
			'status'  => 'error',
			'retry'   => false,
			'message' => 'PaymentIntent status ' . rgar( $intent, 'status' ) . ', no succeeded charge',
		);
	}

	$balance = rgar( $charge, 'balance_transaction' );

	if ( ! is_array( $balance ) ) {
		return array(
			'status'  => 'pending',
			'retry'   => true,
			'charge'  => rgar( $charge, 'id' ),
			'message' => 'balance_transaction not available yet',
		);
	}

	return array(
		'status' => 'ok',
		'charge' => rgar( $charge, 'id' ),
		'amount' => mito_gfsf_cents_to_amount( rgar( $charge, 'amount' ) ),
		'fee'    => mito_gfsf_cents_to_amount( rgar( $balance, 'fee' ) ),
		'net'    => mito_gfsf_cents_to_amount( rgar( $balance, 'net' ) ),
	);
}

/**
 * Fetches and (when $apply) saves the fee and net for one entry. Shared by the cron event and the backfill.
 *
 * @return array result: written | would write | skip | pending | error; plus charge, fee, net,
 *               message and retry where they apply.
 */
function mito_gfsf_process_entry( $entry_id, $apply ) {
	$entry = GFAPI::get_entry( $entry_id );

	if ( is_wp_error( $entry ) ) {
		return array( 'result' => 'skip', 'message' => 'entry not found' );
	}

	$reason = mito_gfsf_ineligible_reason( $entry );

	if ( $reason ) {
		return array( 'result' => 'skip', 'message' => $reason );
	}

	if ( mito_gfsf_has_values( $entry ) ) {
		return array(
			'result'  => 'skip',
			'fee'     => rgar( $entry, (string) MITO_GFSF_FEE_FIELD_ID ),
			'net'     => rgar( $entry, (string) MITO_GFSF_NET_FIELD_ID ),
			'message' => 'already set',
		);
	}

	$data = mito_gfsf_fetch( $entry['transaction_id'] );

	if ( $data['status'] !== 'ok' ) {
		return array(
			'result'  => $data['status'],
			'charge'  => rgar( $data, 'charge' ),
			'message' => $data['message'],
			'retry'   => $data['retry'],
		);
	}

	$result = array(
		'charge' => $data['charge'],
		'amount' => $data['amount'],
		'fee'    => $data['fee'],
		'net'    => $data['net'],
	);

	$entry_amount = number_format( (float) $entry['payment_amount'], 2, '.', '' );

	if ( $data['amount'] !== $entry_amount ) {
		return $result + array(
			'result'  => 'error',
			'retry'   => false,
			'message' => "charge amount {$data['amount']} does not match entry payment amount {$entry_amount}",
		);
	}

	if ( ! $apply ) {
		return $result + array( 'result' => 'would write' );
	}

	$saved_fee = GFAPI::update_entry_field( $entry['id'], MITO_GFSF_FEE_FIELD_ID, $data['fee'] );
	$saved_net = GFAPI::update_entry_field( $entry['id'], MITO_GFSF_NET_FIELD_ID, $data['net'] );

	if ( ! $saved_fee || is_wp_error( $saved_fee ) || ! $saved_net || is_wp_error( $saved_net ) ) {
		return $result + array( 'result' => 'error', 'retry' => true, 'message' => 'could not save the fields' );
	}

	return $result + array( 'result' => 'written' );
}

function mito_gfsf_schedule( $entry_id, $attempt ) {
	$delays = mito_gfsf_retry_delays();
	$args   = array( (int) $entry_id, (int) $attempt );

	if ( wp_next_scheduled( MITO_GFSF_CRON_HOOK, $args ) ) {
		return;
	}

	$scheduled = wp_schedule_single_event( time() + $delays[ $attempt - 1 ], MITO_GFSF_CRON_HOOK, $args );

	if ( ! $scheduled || is_wp_error( $scheduled ) ) {
		mito_gfsf_log( "entry {$entry_id}: could not schedule attempt {$attempt}", true );
	}
}

// Payment completed: queue the lookup. Runs inside checkout, so it only schedules and never throws.
add_action( 'gform_post_payment_completed', function ( $entry, $action ) {
	try {
		if ( (int) rgar( $entry, 'form_id' ) !== (int) MITO_GFSF_FORM_ID || mito_gfsf_ineligible_reason( $entry ) ) {
			return;
		}

		mito_gfsf_schedule( $entry['id'], 1 );
	} catch ( \Throwable $e ) {
		mito_gfsf_log( 'entry ' . rgar( $entry, 'id' ) . ': ' . $e->getMessage(), true );
	}
}, 10, 2 );

// Cron: fetch and save, retrying while Stripe hasn't settled the balance transaction.
add_action( MITO_GFSF_CRON_HOOK, function ( $entry_id, $attempt = 1 ) {
	if ( ! class_exists( 'GFAPI' ) ) {
		return;
	}

	$config_error = mito_gfsf_fields_error();

	if ( $config_error ) {
		mito_gfsf_log( "entry {$entry_id}: not saved, {$config_error}", true );
		return;
	}

	try {
		$result = mito_gfsf_process_entry( $entry_id, true );
	} catch ( \Throwable $e ) {
		$result = array( 'result' => 'error', 'retry' => true, 'message' => $e->getMessage() );
	}

	$summary = "entry {$entry_id}, attempt {$attempt}: {$result['result']}"
		. ( isset( $result['fee'] ) ? " fee {$result['fee']} net {$result['net']}" : '' )
		. ( isset( $result['message'] ) ? " ({$result['message']})" : '' );

	if ( in_array( $result['result'], array( 'written', 'skip' ), true ) ) {
		mito_gfsf_log( $summary );
		return;
	}

	if ( ! empty( $result['retry'] ) && $attempt < count( mito_gfsf_retry_delays() ) ) {
		mito_gfsf_log( $summary . ', will retry' );
		mito_gfsf_schedule( $entry_id, $attempt + 1 );
		return;
	}

	mito_gfsf_log( $summary . ', giving up', true );
}, 10, 2 );

/**
 * Backfills Stripe Fee and Net Amount on existing paid entries.
 *
 * ## OPTIONS
 *
 * [--apply]
 * : Write the values. Without it, nothing is saved.
 *
 * [--entry=<ids>]
 * : Comma-separated entry IDs. Default: every active Paid entry on the form.
 */
function mito_gfsf_cli_backfill( $args, $assoc_args ) {
	$apply = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'apply', false );

	// A dry run doesn't need the fields yet, but it does need a form.
	if ( ! MITO_GFSF_FORM_ID ) {
		\WP_CLI::error( 'MITO_GFSF_FORM_ID is not set' );
	}

	if ( $apply ) {
		$config_error = mito_gfsf_fields_error();

		if ( $config_error ) {
			\WP_CLI::error( $config_error );
		}
	}

	if ( ! empty( $assoc_args['entry'] ) ) {
		$entry_ids = array_filter( array_map( 'intval', explode( ',', $assoc_args['entry'] ) ) );
	} else {
		$entry_ids = GFAPI::get_entry_ids(
			MITO_GFSF_FORM_ID,
			array(
				'status'        => 'active',
				'field_filters' => array( array( 'key' => 'payment_status', 'value' => 'Paid' ) ),
			),
			array( 'key' => 'id', 'direction' => 'ASC', 'is_numeric' => true ),
			array( 'offset' => 0, 'page_size' => 5000 )
		);
	}

	$rows   = array();
	$counts = array();

	foreach ( $entry_ids as $entry_id ) {
		$result = mito_gfsf_process_entry( $entry_id, $apply );

		$rows[] = array(
			'entry'   => $entry_id,
			'charge'  => rgar( $result, 'charge' ),
			'amount'  => rgar( $result, 'amount' ),
			'fee'     => rgar( $result, 'fee' ),
			'net'     => rgar( $result, 'net' ),
			'result'  => $result['result'],
			'message' => rgar( $result, 'message' ),
		);

		$counts[ $result['result'] ] = rgar( $counts, $result['result'], 0 ) + 1;
	}

	\WP_CLI\Utils\format_items( 'table', $rows, array( 'entry', 'charge', 'amount', 'fee', 'net', 'result', 'message' ) );

	$totals = array();
	foreach ( $counts as $result => $count ) {
		$totals[] = "{$result}: {$count}";
	}

	\WP_CLI::log( count( $rows ) . ' entries. ' . implode( ', ', $totals ) . '.' );

	if ( ! $apply ) {
		\WP_CLI::log( 'Dry run: nothing saved. Run again with --apply to write.' );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'gf-stripe-fees backfill', 'mito_gfsf_cli_backfill' );
}
