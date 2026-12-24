<?php
/**
 * Payment settlement.
 *
 * @package FormidableCHIP
 */

defined( 'ABSPATH' ) || die();

/**
 * Turns a CHIP purchase state into a Formidable payment state.
 *
 * CHIP uses a hosted checkout, so nothing settles during the request that starts
 * the payment. The outcome arrives twice: once as a browser redirect when the
 * payer returns, and once as a signed server callback. Both paths land here, and
 * the work is idempotent so whichever arrives first wins and the other is a
 * no-op.
 */
class FrmChipSettlement {

	/**
	 * Map a CHIP purchase status onto a Formidable payment status.
	 *
	 * Formidable understands: pending, processing, authorized, complete, failed,
	 * refunded and canceled.
	 *
	 * @param string $status CHIP purchase status.
	 * @return string
	 */
	public static function map_status( $status ) {
		$map = array(
			'paid'            => 'complete',
			'cleared'         => 'complete',
			'settled'         => 'complete',
			'hold'            => 'authorized',
			'preauthorized'   => 'authorized',
			'refunded'        => 'refunded',
			'pending_refund'  => 'processing',
			'pending_capture' => 'processing',
			'pending_release' => 'processing',
			'pending_charge'  => 'processing',
			'pending_execute' => 'processing',
			'cancelled'       => 'canceled',
			'released'        => 'canceled',
			'error'           => 'failed',
			'expired'         => 'failed',
			'overdue'         => 'failed',
			'blocked'         => 'failed',
			'chargeback'      => 'failed',
			'created'         => 'pending',
			'sent'            => 'pending',
			'viewed'          => 'pending',
		);

		return isset( $map[ $status ] ) ? $map[ $status ] : 'pending';
	}

	/**
	 * Whether a status means the payer's money was taken.
	 *
	 * @param string $status CHIP purchase status.
	 * @return bool
	 */
	public static function is_paid( $status ) {
		return in_array( $status, array( 'paid', 'cleared', 'settled' ), true );
	}

	/**
	 * Whether a status is final and unsuccessful.
	 *
	 * @param string $status CHIP purchase status.
	 * @return bool
	 */
	public static function is_failed( $status ) {
		$failed = array( 'error', 'expired', 'overdue', 'blocked', 'chargeback', 'cancelled', 'released' );

		return in_array( $status, $failed, true );
	}

	/**
	 * Apply a CHIP purchase to the payment record it belongs to.
	 *
	 * @param array    $purchase Decoded CHIP purchase.
	 * @param stdClass $payment  Formidable payment row.
	 * @return bool True when the payment reached a new state.
	 */
	public static function apply( $purchase, $payment ) {
		if ( empty( $purchase['status'] ) ) {
			return false;
		}

		$chip_status = (string) $purchase['status'];
		$new_status  = self::map_status( $chip_status );

		// Guard against settling a payment from a different purchase.
		if ( isset( $purchase['id'] ) && (string) $purchase['id'] !== (string) $payment->receipt_id ) {
			return false;
		}

		// A purchase paid for less than the order is a partial payment, not a
		// completed one. It is recorded as held rather than complete so the order
		// is not treated as fulfilled, and the merchant can see why. This check
		// runs before any subscription side effect below.
		if ( self::is_paid( $chip_status ) && ! self::amount_matches( $purchase, $payment ) ) {
			$new_status             = 'pending';
			$payment->chip_mismatch = true;

			FrmChipHelper::log(
				'Underpaid purchase held',
				array(
					'payment'  => $payment->id,
					'expected' => $payment->amount,
					'paid'     => isset( $purchase['purchase']['total'] ) ? $purchase['purchase']['total'] : '',
				)
			);
		}

		if ( $new_status === $payment->status ) {
			// Nothing changed, so no triggers should run again. Clear any
			// pending-charge marker once the payment reached a final state.
			if ( in_array( (string) $payment->status, array( 'complete', 'failed', 'canceled', 'refunded' ), true ) ) {
				FrmChipRenewals::clear_pending_payment( $payment->sub_id, $payment->receipt_id );
			}

			return false;
		}

		// Settle the subscription only after the guard and amount checks. A
		// subscription that was already active is a renewal and moves forward one
		// period; one activated by this payment (a first payment) must not move.
		if ( self::is_paid( $chip_status ) && 'complete' === $new_status ) {
			$subscription_state = self::settle_subscription( $purchase, $payment );

			if ( 'active' === $subscription_state ) {
				self::advance_renewal( $payment );
			}
		}

		// Record the raw CHIP payload so the payment screen shows the history.
		self::update_payment_meta(
			$payment,
			array(
				'chip_status'   => $chip_status,
				'chip_purchase' => self::summarise( $purchase ),
			)
		);

		// change_payment_status persists the status and fires the payment status
		// triggers, which is what lets merchant emails react to the outcome.
		FrmTransLitePaymentsController::change_payment_status( $payment, $new_status );

		if ( in_array( $new_status, array( 'complete', 'failed', 'canceled', 'refunded' ), true ) ) {
			FrmChipRenewals::clear_pending_payment( $payment->sub_id, $payment->receipt_id );
		}

		return true;
	}

	/**
	 * Read the plugin's meta from a payment row.
	 *
	 * @param stdClass|int $payment Payment row or ID.
	 * @return array
	 */
	public static function get_payment_meta( $payment ) {
		if ( is_numeric( $payment ) ) {
			$payments = new FrmTransLitePayment();
			$payment  = $payments->get_one( (int) $payment );
		}

		if ( ! is_object( $payment ) || empty( $payment->meta_value ) ) {
			return array();
		}

		$decoded = maybe_unserialize( $payment->meta_value );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Merge fields into the plugin meta on a payment row.
	 *
	 * The return token and the one-time confirmation marker share the payment's
	 * meta_value with the CHIP status history, so existing keys must be kept.
	 *
	 * @param stdClass|int $payment Payment row or ID.
	 * @param array        $updates Fields to merge.
	 * @return void
	 */
	public static function update_payment_meta( $payment, $updates ) {
		$payment_id = is_object( $payment ) ? (int) $payment->id : (int) $payment;

		if ( ! $payment_id ) {
			return;
		}

		$row = is_object( $payment ) && isset( $payment->meta_value ) ? $payment : null;

		if ( ! $row ) {
			$payments = new FrmTransLitePayment();
			$row      = $payments->get_one( $payment_id );
		}

		$meta = self::get_payment_meta( $row );
		$meta = array_merge( $meta, (array) $updates );

		$payment_row = new FrmTransLitePayment();
		$payment_row->update(
			$payment_id,
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- writing meta, not querying it.
				'meta_value' => $meta,
			)
		);

		if ( is_object( $payment ) ) {
			$payment->meta_value = maybe_serialize( $meta );
		}
	}

	/**
	 * Mark a pending renewal payment failed after a confirmed charge error.
	 *
	 * @param string $purchase_id CHIP purchase ID.
	 * @param string $reason      Failure message for the stored summary.
	 * @return void
	 */
	public static function mark_failed( $purchase_id, $reason = '' ) {
		$payment = self::get_payment_by_purchase( $purchase_id );

		if ( ! $payment ) {
			return;
		}

		self::apply(
			array(
				'id'               => (string) $purchase_id,
				'status'           => 'error',
				'transaction_data' => array(
					'error' => array( 'message' => (string) $reason ),
				),
			),
			$payment
		);
	}

	/**
	 * Whether the amount CHIP reports matches the amount this site asked for.
	 *
	 * The purchase is created with the amount calculated here, so a lower total
	 * means the payer paid less than the order. CHIP reports the purchase total
	 * in minor units (RM 10.00 is 1000), while the payment row holds a decimal
	 * string, so only the expected side is converted.
	 *
	 * A missing or unreadable total is treated as a match: this is a safety net
	 * against a tampered or partial amount, not a second source of truth, and
	 * refusing to settle on absent data would strand legitimate payments.
	 *
	 * @param array    $purchase Decoded CHIP purchase.
	 * @param stdClass $payment  Formidable payment row.
	 * @return bool
	 */
	private static function amount_matches( $purchase, $payment ) {
		if ( ! isset( $purchase['purchase']['total'] ) || '' === $purchase['purchase']['total'] ) {
			return true;
		}

		if ( ! is_numeric( $purchase['purchase']['total'] ) ) {
			return true;
		}

		// Already minor units, so this is a cast rather than a conversion.
		$paid = (int) round( (float) $purchase['purchase']['total'] );

		if ( ! is_numeric( $payment->amount ) ) {
			return true;
		}

		$expected = FrmChipHelper::to_minor_units( $payment->amount );

		// A paid total below the order is a partial payment. Paying more is not
		// blocked: an overpayment is not a shortfall, and the payer may have been
		// stepped up by 3-D Secure.
		return $paid >= $expected;
	}

	/**
	 * Advance a subscription's billing date after a paid renewal.
	 *
	 * Only applies to renewal payments: the first payment of a subscription
	 * activates it (see settle_subscription) rather than moving the date.
	 *
	 * @param stdClass $payment Payment row.
	 * @return void
	 */
	private static function advance_renewal( $payment ) {
		if ( empty( $payment->sub_id ) ) {
			return;
		}

		$subscriptions = new FrmTransLiteSubscription();
		$subscription  = $subscriptions->get_one( $payment->sub_id );

		if ( ! $subscription || FrmChipHooksController::GATEWAY !== $subscription->paysys ) {
			return;
		}

		// Only an active subscription renews; a pending one is being activated
		// by this very payment, and a cancelled one should not be re-dated.
		if ( 'active' !== (string) $subscription->status ) {
			return;
		}

		FrmChipRenewals::advance_schedule( $subscription );
	}

	/**
	 * Reduce a purchase to the fields worth storing on the payment row.
	 *
	 * @param array $purchase Decoded CHIP purchase.
	 * @return array
	 */
	private static function summarise( $purchase ) {
		$transaction = isset( $purchase['transaction_data'] ) && is_array( $purchase['transaction_data'] )
			? $purchase['transaction_data']
			: array();

		return array(
			'id'             => isset( $purchase['id'] ) ? $purchase['id'] : '',
			'status'         => isset( $purchase['status'] ) ? $purchase['status'] : '',
			'payment_method' => isset( $transaction['payment_method'] ) ? $transaction['payment_method'] : '',
			'total'          => isset( $purchase['purchase']['total'] ) ? $purchase['purchase']['total'] : '',
			'currency'       => isset( $purchase['purchase']['currency'] ) ? $purchase['purchase']['currency'] : '',
			'is_test'        => ! empty( $purchase['is_test'] ),
			'reference'      => isset( $purchase['reference'] ) ? $purchase['reference'] : '',
			'updated_at'     => current_time( 'mysql', 1 ),
		);
	}

	/**
	 * Activate the subscription attached to a paid purchase.
	 *
	 * CHIP stores the reusable token on the purchase that was actually paid, so
	 * a successful first payment is what makes the subscription live.
	 *
	 * @param array    $purchase Decoded CHIP purchase.
	 * @param stdClass $payment  Formidable payment row.
	 * @return string activated|active|skipped.
	 */
	private static function settle_subscription( $purchase, $payment ) {
		if ( empty( $payment->sub_id ) ) {
			return 'skipped';
		}

		$subscriptions = new FrmTransLiteSubscription();
		$subscription  = $subscriptions->get_one( $payment->sub_id );

		if (
			! $subscription ||
			FrmChipHooksController::GATEWAY !== (string) $subscription->paysys
		) {
			return 'skipped';
		}

		if ( 'active' === (string) $subscription->status ) {
			return 'active';
		}

		// A cancelled subscription must not be revived by a late settlement.
		if ( in_array( (string) $subscription->status, array( 'future_cancel', 'canceled' ), true ) ) {
			return 'skipped';
		}

		$updates = array( 'status' => 'active' );

		// Anchor the next charge to when this payment's access period ends.
		if ( ! empty( $payment->expire_date ) && '0000-00-00' !== $payment->expire_date ) {
			$updates['next_bill_date'] = $payment->expire_date;
		}

		$subscriptions->update( $subscription->id, $updates );

		return 'activated';
	}

	/**
	 * Find the payment row for a CHIP purchase ID.
	 *
	 * @param string $purchase_id CHIP purchase ID.
	 * @return stdClass|null
	 */
	public static function get_payment_by_purchase( $purchase_id ) {
		global $wpdb;

		$purchase_id = sanitize_text_field( (string) $purchase_id );

		if ( '' === $purchase_id ) {
			return null;
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM ' . $wpdb->prefix . 'frm_payments WHERE receipt_id = %s ORDER BY created_at DESC',
				$purchase_id
			)
		);

		return $row ? $row : null;
	}

	/**
	 * How long to wait for the per-payment lock, in seconds.
	 *
	 * @var int
	 */
	const LOCK_TIMEOUT = 15;

	/**
	 * Verify a purchase with CHIP and settle it.
	 *
	 * Used by both the return handler and the callback handler. The server side
	 * lookup is what makes the outcome trustworthy: a payer could otherwise
	 * hand-craft a return URL.
	 *
	 * The whole settle runs under a per-payment lock. The two paths can arrive
	 * at the same moment — a payer returning while a callback is still being
	 * processed, or CHIP redelivering a callback it thinks failed — and without
	 * the lock both would read the same starting status and both would apply the
	 * outcome, firing the merchant's payment triggers twice.
	 *
	 * @param string     $purchase_id      CHIP purchase ID.
	 * @param array|null $trusted_purchase Purchase already verified by signature,
	 *                                     or null to fetch it from the API.
	 * @return array|WP_Error {
	 *     @type stdClass $payment  Payment row.
	 *     @type array    $purchase Decoded CHIP purchase.
	 *     @type bool     $settled  Whether the status changed.
	 * }
	 */
	public static function verify_and_settle( $purchase_id, $trusted_purchase = null ) {
		$purchase = $trusted_purchase;

		if ( null === $purchase ) {
			$api = FrmChipAppController::api();

			if ( is_wp_error( $api ) ) {
				return $api;
			}

			$purchase = $api->get_purchase( $purchase_id );

			if ( is_wp_error( $purchase ) ) {
				return $purchase;
			}

			if ( empty( $purchase['id'] ) ) {
				return new WP_Error(
					'chip_purchase_not_found',
					__( 'CHIP could not find that payment.', 'chip-for-formidable-forms' )
				);
			}
		}

		$lock = self::lock_name( $purchase_id );
		$held = self::acquire_lock( $lock );

		if ( ! $held ) {
			// Another request is settling this purchase and did not finish in
			// time. Do not settle alongside it: two applies would fire the
			// merchant's payment triggers twice. Report a retryable failure so
			// CHIP redelivers the callback later, by which point the other
			// request will have finished.
			return new WP_Error(
				'chip_settle_busy',
				__(
					'This payment is already being processed. The result will be confirmed shortly.',
					'chip-for-formidable-forms'
				)
			);
		}

		try {
			// Re-read under the lock: a concurrent delivery may have settled it
			// already, in which case apply() sees no change and does nothing.
			$payment = self::get_payment_by_purchase( $purchase_id );

			if ( ! $payment ) {
				return new WP_Error(
					'chip_payment_not_found',
					__( 'That payment does not match a payment recorded on this site.', 'chip-for-formidable-forms' )
				);
			}

			$settled = self::apply( $purchase, $payment );

			return array(
				'payment'  => $payment,
				'purchase' => $purchase,
				'settled'  => $settled,
			);
		} finally {
			self::release_lock( $lock, $held );
		}
	}

	/**
	 * Build the advisory lock name for a purchase.
	 *
	 * MySQL caps lock names at 64 characters, so the purchase ID is reduced to
	 * characters that are safe in a lock name and truncated.
	 *
	 * @param string $purchase_id CHIP purchase ID.
	 * @return string
	 */
	private static function lock_name( $purchase_id ) {
		$safe = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $purchase_id );

		return 'frm_chip_payment_' . substr( (string) $safe, 0, 40 );
	}

	/**
	 * Take the MySQL advisory lock for a payment.
	 *
	 * The lock is held per database connection, so it serialises the browser
	 * return and the server callback even though they are separate requests.
	 *
	 * GET_LOCK returns 1 when the lock was taken, 0 when the wait timed out and
	 * NULL on error. Only 1 means the caller is protected, so the result is
	 * checked: on a timeout the caller must not settle, otherwise the lock would
	 * silently do nothing precisely when two settles are racing.
	 *
	 * @param string $lock Lock name.
	 * @return bool True when the lock is held.
	 */
	private static function acquire_lock( $lock ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );

		return '1' === (string) $acquired;
	}

	/**
	 * Take the per-payment lock for a caller outside settlement.
	 *
	 * Used by the return handler to make the once-only confirmation actions
	 * atomic with the flag that records them.
	 *
	 * @param string $purchase_id CHIP purchase ID.
	 * @return string Lock name, or empty string when the lock was busy.
	 */
	public static function acquire_payment_lock( $purchase_id ) {
		$lock = self::lock_name( $purchase_id );

		return self::acquire_lock( $lock ) ? $lock : '';
	}

	/**
	 * Release a lock taken with acquire_payment_lock().
	 *
	 * @param string $lock Lock name.
	 * @param bool   $held Whether this request took the lock.
	 * @return void
	 */
	public static function release_payment_lock( $lock, $held ) {
		self::release_lock( (string) $lock, (bool) $held );
	}

	/**
	 * Release the MySQL advisory lock for a payment.
	 *
	 * @param string $lock    Lock name.
	 * @param bool   $held    Whether this request actually took the lock.
	 * @return void
	 */
	private static function release_lock( $lock, $held ) {
		if ( ! $held ) {
			// Releasing a lock this request never took would release someone
			// else's, letting a third request in alongside them.
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
