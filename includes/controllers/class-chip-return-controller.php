<?php
/**
 * Browser return handler.
 *
 * @package FormidableCHIP
 */

defined( 'ABSPATH' ) || die();

/**
 * Handles the payer coming back from the CHIP checkout.
 *
 * The return redirect is not trustworthy on its own, so the purchase is always
 * re-checked against the CHIP API before anything is settled. Once verified, the
 * form's own configured confirmation runs, so the merchant's success message,
 * redirect and email triggers behave exactly as they would for a normal
 * submission.
 */
class FrmChipReturnController {

	/**
	 * Query arg carrying the entry ID.
	 *
	 * @var string
	 */
	const ENTRY_ARG = 'frmchip';

	/**
	 * Query arg carrying the status hint.
	 *
	 * @var string
	 */
	const STATUS_ARG = 'frmchipst';

	/**
	 * Query arg naming the subscription a card update belongs to.
	 *
	 * @var string
	 */
	const CARD_ARG = 'frmchip_card';

	/**
	 * Query arg carrying the card update key.
	 *
	 * @var string
	 */
	const CARD_KEY_ARG = 'frmchip_key';

	/**
	 * Query arg carrying the per-payment return token.
	 *
	 * @var string
	 */
	const RETURN_TOKEN_ARG = 'frmchip_rt';

	/**
	 * Maybe render the payment result instead of the form.
	 *
	 * Hooked to frm_filter_final_form, which passes the finished form HTML.
	 *
	 * @param string $html Form HTML.
	 * @return string
	 */
	public static function maybe_show_result( $html ) {
		$entry_id = absint( FrmAppHelper::simple_get( self::ENTRY_ARG, 'absint' ) );

		if ( ! $entry_id ) {
			return $html;
		}

		$entry = FrmEntry::getOne( $entry_id, true );

		if ( ! $entry ) {
			return $html;
		}

		$form = FrmForm::getOne( $entry->form_id );

		if ( ! $form ) {
			return $html;
		}

		$token        = (string) FrmAppHelper::simple_get( self::RETURN_TOKEN_ARG, 'sanitize_text_field' );
		$display_only = false;
		$payment      = self::find_return_payment( $entry_id, $token, $display_only );

		if ( ! $payment ) {
			// The entry id alone is not authority for another payer's outcome.
			return $html;
		}

		$status = (string) $payment->status;

		if ( in_array( $status, array( 'complete', 'failed', 'canceled', 'refunded' ), true ) ) {
			return self::maybe_show_final_result( $html, $payment, $form, $entry, $display_only );
		}

		// The return URL is public; bound how often one client or entry can make
		// this path call the CHIP API.
		if ( ! FrmChipHelper::allow_rate_limit( 'return', 60, 60 ) ) {
			return self::insert_message( $html, self::get_pending_message() );
		}

		$throttle_key = 'frm_chip_return_' . (int) $entry_id;

		if ( get_transient( $throttle_key ) ) {
			return self::insert_message( $html, self::get_pending_message() );
		}

		set_transient( $throttle_key, 1, 5 );

		$result = FrmChipSettlement::verify_and_settle( $payment->receipt_id );

		if ( is_wp_error( $result ) ) {
			FrmChipHelper::log( 'Return verification failed', $result->get_error_message() );

			return self::insert_message(
				$html,
				'<div class="frm_error_style">' . esc_html( $result->get_error_message() ) . '</div>'
			);
		}

		$purchase = $result['purchase'];
		$status   = isset( $purchase['status'] ) ? (string) $purchase['status'] : '';
		$settled  = ! empty( $result['payment'] ) ? $result['payment'] : $payment;

		// The purchase status can be paid while the payment row is held pending
		// for an amount mismatch. Decide the message from the settled row.
		if ( ! empty( $settled->id ) ) {
			$payments = new FrmTransLitePayment();
			$fresh    = $payments->get_one( (int) $settled->id );

			if ( $fresh ) {
				$settled = $fresh;
			}
		}

		$payment_status = isset( $settled->status ) ? (string) $settled->status : '';

		if ( 'complete' === $payment_status ) {
			return self::render_success( $html, $form, $entry, $settled, ! $display_only );
		}

		if (
			in_array( $payment_status, array( 'failed', 'canceled', 'refunded' ), true ) ||
			FrmChipSettlement::is_failed( $status )
		) {
			return self::insert_message( $html, self::get_failure_message() );
		}

		// Anything still in flight: tell the payer to wait for confirmation
		// rather than implying the payment succeeded or failed. This includes a
		// paid purchase held pending because the amount did not match.
		return self::insert_message( $html, self::get_pending_message() );
	}

	/**
	 * Find the payment row a return URL is allowed to act on.
	 *
	 * New purchases carry a random per-payment token in the return URL and the
	 * token is stored on the payment row. Requests without one are accepted for
	 * a legacy payment (created before the token existed) for display only, so a
	 * payer already mid-checkout when the plugin updates is not stranded and the
	 * confirmation actions are never replayed without a token.
	 *
	 * @param int    $entry_id     Entry ID.
	 * @param string $token        Supplied return token.
	 * @param bool   $display_only Set true when the match is a tokenless legacy payment.
	 * @return stdClass|null
	 */
	private static function find_return_payment( $entry_id, $token, &$display_only = false ) {
		$display_only    = false;
		$payments        = new FrmTransLitePayment();
		$rows            = $payments->get_all_for_entry( $entry_id );
		$legacy_pending  = null;
		$legacy_complete = null;

		foreach ( (array) $rows as $row ) {
			if ( FrmChipHooksController::GATEWAY !== (string) $row->paysys || empty( $row->receipt_id ) ) {
				continue;
			}

			$meta   = FrmChipSettlement::get_payment_meta( $row );
			$stored = isset( $meta['chip_return_token'] ) ? (string) $meta['chip_return_token'] : '';

			if ( '' !== $token ) {
				if ( '' !== $stored && hash_equals( $stored, $token ) ) {
					return $row;
				}

				continue;
			}

			if ( '' !== $stored ) {
				continue;
			}

			$status = (string) $row->status;

			if ( in_array( $status, array( 'pending', 'processing' ), true ) && null === $legacy_pending ) {
				$legacy_pending = $row;
			} elseif ( 'complete' === $status && null === $legacy_complete ) {
				$legacy_complete = $row;
			}
		}

		if ( $legacy_pending ) {
			$display_only = true;
			return $legacy_pending;
		}

		if ( $legacy_complete ) {
			$display_only = true;
			return $legacy_complete;
		}

		return null;
	}

	/**
	 * Handle a payer returning from a card update checkout.
	 *
	 * Runs on `init` rather than through a form, because the payer arrives from
	 * an email link and no form is being submitted. The link is authorised by a
	 * key derived from the site secret, so no login is required — a Formidable
	 * form has no customer account to log into.
	 *
	 * @return void
	 */
	public static function maybe_handle_card_update() {
		$subscription_id = absint( FrmAppHelper::simple_get( self::CARD_ARG, 'absint' ) );

		if ( ! $subscription_id ) {
			return;
		}

		$key          = FrmAppHelper::simple_get( self::CARD_KEY_ARG, 'sanitize_text_field' );
		$subscription = FrmChipRenewals::resolve_card_update_request( $subscription_id, $key );

		if ( is_wp_error( $subscription ) ) {
			FrmChipHelper::log( 'Card update rejected', $subscription->get_error_message() );
			self::render_notice(
				__(
					'This card update link is not valid. Please contact the site for help.',
					'chip-for-formidable-forms'
				),
				false
			);
		}

		// The purchase a previous visit created, if any. On the return leg from
		// CHIP it is the checkout the payer just completed; on a first visit
		// there is none. Its status is what distinguishes the two, because CHIP
		// only echoes back the parameters we set at creation, and the purchase
		// does not exist until after it is created.
		$pending = FrmChipRenewals::get_card_update_purchase( $subscription );

		if ( '' !== $pending && FrmChipRenewals::card_update_is_complete( $pending ) ) {
			self::finish_card_update( $subscription, $pending );
			return;
		}

		// First visit, or a previous attempt the payer did not complete: open a
		// fresh checkout. A checkout is single-use, so one is created per visit
		// rather than being baked into the emailed link.
		$url = FrmChipRenewals::create_card_update_link( $subscription );

		if ( is_wp_error( $url ) ) {
			FrmChipHelper::log( 'Card update checkout failed', $url->get_error_message() );
			self::render_notice(
				__(
					'We could not open the card update page. Please contact the site for help.',
					'chip-for-formidable-forms'
				),
				false
			);
		}

		// wp_redirect rather than wp_safe_redirect: the target is the CHIP
		// checkout on gate.chip-in.asia, and wp_safe_redirect() refuses any host
		// outside this site — it silently falls back to wp-admin, which is what
		// the payer would otherwise see. The URL is not user input: it is the
		// checkout_url CHIP just returned for a purchase this site created.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Verify the new card and store it against the subscription.
	 *
	 * @param stdClass $subscription Subscription row.
	 * @param string   $purchase_id  Purchase that captured the card.
	 * @return void
	 */
	private static function finish_card_update( $subscription, $purchase_id ) {
		$api      = FrmChipAppController::api();
		$purchase = is_wp_error( $api ) ? $api : $api->get_purchase( $purchase_id );

		if ( is_wp_error( $purchase ) ) {
			self::render_notice(
				__( 'We could not check that card. Please try the link again.', 'chip-for-formidable-forms' ),
				false
			);
		}

		$status = isset( $purchase['status'] ) ? (string) $purchase['status'] : '';

		// skip_capture means an authorised card comes back preauthorized.
		if ( ! in_array( $status, array( 'paid', 'preauthorized' ), true ) ) {
			self::render_notice(
				__(
					'That card could not be saved. Please try again with a different card.',
					'chip-for-formidable-forms'
				),
				false
			);
		}

		$done = FrmChipRenewals::replace_token( $subscription, $purchase_id );

		if ( is_wp_error( $done ) ) {
			self::render_notice( $done->get_error_message(), false );
		}

		self::render_notice(
			__(
				'Thank you. Your new card has been saved and your subscription will continue.',
				'chip-for-formidable-forms'
			),
			true
		);
	}

	/**
	 * Show a short standalone message and stop.
	 *
	 * The payer arrives from an email with no page to return to, so the message
	 * has to stand on its own rather than being injected into a form.
	 *
	 * @param string $message Message to show.
	 * @param bool   $success Whether it is good news.
	 * @return void
	 */
	private static function render_notice( $message, $success ) {
		$title = $success
			? __( 'Card updated', 'chip-for-formidable-forms' )
			: __( 'Card not updated', 'chip-for-formidable-forms' );

		$class = $success ? 'frm_message' : 'frm_error_style';

		wp_die(
			'<div class="' . esc_attr( $class ) . '">' . esc_html( $message ) . '</div>',
			esc_html( $title ),
			array(
				'response'  => 200,
				// A plain back link rather than a form action, since this did not
				// come from a form submission.
				'link_text' => esc_html__( 'Back to the site', 'chip-for-formidable-forms' ),
				'link_url'  => esc_url( home_url( '/' ) ),
			)
		);
	}

	/**
	 * Verify every unsettled CHIP payment for the entry.
	 *
	 * Only one can be the purchase the payer just completed, and that is the one
	 * whose status decides what the payer sees. The rest are verified too so an
	 * abandoned earlier attempt is not left pending forever.
	 *
	 * A failure on one payment does not stop the others: the entry's outcome is
	 * driven by whichever purchase is actually paid.
	 *
	 * @param array $payments Payment rows.
	 * @return array|WP_Error Payment/settlement info for the deciding purchase.
	 */
	private static function settle_all( $payments ) {
		$deciding   = null;
		$last_error = null;

		foreach ( $payments as $payment ) {
			$result = FrmChipSettlement::verify_and_settle( $payment->receipt_id );

			if ( is_wp_error( $result ) ) {
				$last_error = $result;
				continue;
			}

			$status = isset( $result['purchase']['status'] ) ? (string) $result['purchase']['status'] : '';

			// A paid purchase settles the outcome immediately.
			if ( FrmChipSettlement::is_paid( $status ) ) {
				return $result;
			}

			if ( null === $deciding ) {
				$deciding = $result;
			}
		}

		if ( null !== $deciding ) {
			return $deciding;
		}

		return $last_error ? $last_error : new WP_Error(
			'chip_payment_not_found',
			__( 'That payment does not match a payment recorded on this site.', 'chip-for-formidable-forms' )
		);
	}

	/**
	 * Show the stored outcome for an entry whose payments are all final.
	 *
	 * Reached when a payer reloads the return URL after the payment completed.
	 * The form is replaced rather than shown again so they are not invited to
	 * pay a second time.
	 *
	 * @param string   $html         Form HTML.
	 * @param stdClass $payment      Payment row.
	 * @param stdClass $form         Form.
	 * @param stdClass $entry        Entry.
	 * @param bool     $display_only True for a tokenless legacy payment.
	 * @return string
	 */
	private static function maybe_show_final_result( $html, $payment, $form, $entry, $display_only = false ) {
		$status = (string) $payment->status;

		if ( 'complete' === $status ) {
			return self::render_success( $html, $form, $entry, $payment, ! $display_only );
		}

		if ( in_array( $status, array( 'failed', 'canceled', 'refunded' ), true ) ) {
			return self::insert_message( $html, self::get_failure_message() );
		}

		return $html;
	}

	/**
	 * Run the form's own confirmation for a verified payment.
	 *
	 * The confirmation/email actions run once per payment; a reload of the return
	 * URL shows the generic acknowledgement instead of firing them again. The
	 * per-payment lock makes the check and the flag write atomic, and the flag is
	 * written only after the actions completed.
	 *
	 * @param string   $html       Original form HTML.
	 * @param stdClass $form       Form.
	 * @param stdClass $entry      Entry.
	 * @param stdClass $payment    Payment row.
	 * @param bool     $run_actions False for display-only legacy returns.
	 * @return string
	 */
	private static function render_success( $html, $form, $entry, $payment, $run_actions = true ) {
		if ( ! $run_actions ) {
			return self::insert_message( $html, self::get_success_message() );
		}

		$lock = FrmChipSettlement::acquire_payment_lock( (string) $payment->receipt_id );

		if ( '' === $lock ) {
			// Another request is running the actions, or settling, right now.
			return self::insert_message( $html, self::get_success_message() );
		}

		try {
			$payments = new FrmTransLitePayment();
			$fresh    = $payments->get_one( (int) $payment->id );

			if ( $fresh ) {
				$payment = $fresh;
			}

			$meta = FrmChipSettlement::get_payment_meta( $payment );

			if ( ! empty( $meta['chip_return_actions_ran'] ) ) {
				return self::insert_message( $html, self::get_success_message() );
			}

			$atts = array(
				'form'     => $form,
				'entry_id' => $entry->id,
				'fields'   => FrmFieldsHelper::get_form_fields( $form->id ),
				'entry'    => $entry,
			);

			FrmChipActionsController::set_return_replay( true );
			ob_start();

			try {
				FrmFormsController::run_on_submit_actions( $atts );
			} finally {
				$output = ob_get_clean();
				FrmChipActionsController::set_return_replay( false );
			}

			FrmChipSettlement::update_payment_meta( $payment, array( 'chip_return_actions_ran' => 1 ) );

			if ( '' !== trim( (string) $output ) ) {
				return $output;
			}

			// No configured confirmation to run, so acknowledge the payment.
			return self::insert_message( $html, self::get_success_message() );
		} finally {
			FrmChipSettlement::release_payment_lock( $lock, true );
		}
	}

	/**
	 * Get the CHIP payments for an entry that could still settle.
	 *
	 * An entry can carry more than one CHIP payment when a payer retries after a
	 * failure. The return URL identifies the entry, not the purchase, so every
	 * unsettled payment for that entry is verified rather than only the newest —
	 * otherwise a payer returning from a second attempt would leave the newest
	 * payment pending, and settling "the latest" could mark the wrong row paid.
	 *
	 * Already-final payments are skipped so a return does no needless API work
	 * and cannot disturb a completed record.
	 *
	 * @param int $entry_id Entry ID.
	 * @return array Payment rows, newest first.
	 */
	private static function get_settleable_payments( $entry_id ) {
		$payments = new FrmTransLitePayment();
		$rows     = $payments->get_all_for_entry( $entry_id );
		$final    = array( 'complete', 'refunded', 'canceled', 'failed' );
		$pending  = array();

		foreach ( (array) $rows as $row ) {
			if ( FrmChipHooksController::GATEWAY !== $row->paysys || empty( $row->receipt_id ) ) {
				continue;
			}

			if ( in_array( (string) $row->status, $final, true ) ) {
				continue;
			}

			$pending[] = $row;
		}

		return $pending;
	}

	/**
	 * Build the failure notice.
	 *
	 * @return string
	 */
	private static function get_failure_message() {
		return '<div class="frm_error_style">'
			. esc_html__( 'Your payment was not completed.', 'chip-for-formidable-forms' )
			. '</div>';
	}

	/**
	 * Notice for a payment that has not finalised yet.
	 *
	 * @return string
	 */
	private static function get_pending_message() {
		return '<div class="frm_message">' . esc_html__(
			'Your payment is still being confirmed. You will receive a notification once it completes.',
			'chip-for-formidable-forms'
		) . '</div>';
	}

	/**
	 * Notice for a payment that completed without a configured confirmation.
	 *
	 * @return string
	 */
	private static function get_success_message() {
		return '<div class="frm_message">' . esc_html__(
			'Thank you. Your payment has been received.',
			'chip-for-formidable-forms'
		) . '</div>';
	}

	/**
	 * Place a message inside the form so Formidable's styling applies.
	 *
	 * @param string $html    Form HTML.
	 * @param string $message Message markup.
	 * @return string
	 */
	private static function insert_message( $html, $message ) {
		$anchor = '<fieldset>';
		$pos    = strpos( $html, $anchor );

		if ( false === $pos ) {
			return $message;
		}

		return substr_replace( $html, $anchor . $message, $pos, strlen( $anchor ) );
	}
}
