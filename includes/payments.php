<?php
/**
 * Eventora - PayHere Sandbox Payment Processing Engine
 * 
 * Implements:
 * - FR-PAY-001: Initiate checkout using PayHere's sandbox environment only
 * - FR-PAY-002: Transmit merchant, order, amount, currency and callback parameters
 * - FR-PAY-003: Associate unique order reference with booking and payment attempt
 * - FR-PAY-004: Cryptographic hash signature verification using merchant secret
 * - FR-PAY-005: Update status strictly from verified server-side notification (not browser alone)
 * - FR-PAY-006: Idempotent payment callback processing (safe against duplicate posts)
 * - FR-PAY-007: Record transaction ref, order ref, amount, currency, status, response code, timestamp
 * - FR-PAY-008: Release seat hold if payment is failed, cancelled or expired
 * - FR-PAY-009: Clear sandbox mode indicator (no card credential storage)
 * - FR-PAY-010: Display clear pending state when verification is in-flight
 * - BR-07, BR-19
 * - NFR-SEC-006 & NFR-SEC-008
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/payhere.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';

/**
 * Generate PayHere Checkout Security Hash
 * Formula: strtoupper(md5(merchant_id + order_id + amountFormatted + currency + strtoupper(md5(merchant_secret))))
 * FR-PAY-004, NFR-SEC-006
 * 
 * @param string $orderId
 * @param float $amount
 * @param string $currency
 * @return string
 */
function generate_payhere_hash(string $orderId, float $amount, string $currency = 'LKR'): string
{
    $formattedAmount = number_format($amount, 2, '.', '');
    $secretHash = strtoupper(md5(PAYHERE_MERCHANT_SECRET));
    $rawString = PAYHERE_MERCHANT_ID . $orderId . $formattedAmount . $currency . $secretHash;
    return strtoupper(md5($rawString));
}

/**
 * Verify PayHere Server Callback Signature
 * Formula: strtoupper(md5(merchant_id + order_id + payhere_amount + payhere_currency + status_code + strtoupper(md5(merchant_secret))))
 * FR-PAY-004, NFR-SEC-006
 * 
 * @param array $postData
 * @return bool
 */
function verify_payhere_signature(array $postData): bool
{
    $merchantId      = (string)($postData['merchant_id'] ?? '');
    $orderId         = (string)($postData['order_id'] ?? '');
    $payhereAmount   = (string)($postData['payhere_amount'] ?? '');
    $payhereCurrency = (string)($postData['payhere_currency'] ?? '');
    $statusCode      = (string)($postData['status_code'] ?? '');
    $md5sig          = (string)($postData['md5sig'] ?? '');

    // Without real credentials, any MD5 comparison would be forgeable
    // (md5('') is public knowledge). Refuse all callbacks instead.
    if (!payhere_is_configured() || $md5sig === '' || $orderId === '') {
        return false;
    }

    // The callback must be for our own merchant account.
    if (!hash_equals(PAYHERE_MERCHANT_ID, $merchantId)) {
        return false;
    }

    $secretHash  = strtoupper(md5(PAYHERE_MERCHANT_SECRET));
    $computedSig = strtoupper(md5($merchantId . $orderId . $payhereAmount . $payhereCurrency . $statusCode . $secretHash));

    return hash_equals($computedSig, $md5sig);
}

/**
 * Get or create a unique order payment record for a booking
 * FR-PAY-003, FR-PAY-007
 * 
 * @param int $bookingId
 * @param float $amount
 * @return array ['success' => bool, 'order_ref' => string, 'payment_id' => int, 'error' => string|null]
 */
function get_or_create_payment_order(int $bookingId, float $amount): array
{
    $amount = round($amount, 2);

    try {
        $pdo = getDBConnection();

        // Reuse an existing pending attempt so retries keep the same order reference.
        $stmt = $pdo->prepare("
            SELECT payment_id, order_ref, status, amount FROM payments
            WHERE booking_id = :bid AND status = 'pending'
            ORDER BY created_at DESC, payment_id DESC LIMIT 1
        ");
        $stmt->execute([':bid' => $bookingId]);
        $existing = $stmt->fetch();

        if ($existing) {
            // Keep the gateway amount aligned with the authoritative booking total.
            if (abs((float)$existing['amount'] - $amount) > 0.001) {
                $upd = $pdo->prepare("UPDATE payments SET amount = :amt, updated_at = NOW() WHERE payment_id = :pid");
                $upd->execute([':amt' => $amount, ':pid' => (int)$existing['payment_id']]);
            }

            return [
                'success'    => true,
                'payment_id' => (int)$existing['payment_id'],
                'order_ref'  => (string)$existing['order_ref'],
                'error'      => null
            ];
        }

        // Generate unique order reference (FR-PAY-003)
        $orderRef = 'ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

        $ins = $pdo->prepare("
            INSERT INTO payments (order_ref, booking_id, amount, currency, status, created_at)
            VALUES (:oref, :bid, :amt, 'LKR', 'pending', NOW())
        ");
        $ins->execute([
            ':oref' => $orderRef,
            ':bid'  => $bookingId,
            ':amt'  => $amount
        ]);

        return [
            'success'    => true,
            'payment_id' => (int)$pdo->lastInsertId(),
            'order_ref'  => $orderRef,
            'error'      => null
        ];
    } catch (PDOException $e) {
        error_log("Payment order creation error: " . $e->getMessage());
        // Never hand a fabricated order reference back to the caller: an
        // unpersisted order can never be verified by a later IPN.
        return [
            'success'    => false,
            'payment_id' => 0,
            'order_ref'  => '',
            'error'      => 'Could not create a payment order. Please try again.'
        ];
    }
}

/**
 * Idempotent PayHere Server Notification Processing
 * FR-PAY-004, FR-PAY-005, FR-PAY-006, FR-PAY-007, FR-PAY-008, BR-07, BR-19
 * 
 * PayHere status codes:
 *   2  = success
 *   0  = pending
 *  -1  = cancelled
 *  -2  = failed
 *  -3  = chargeback
 * 
 * @param array $postData
 * @return array ['success' => bool, 'message' => string, 'http_code' => int]
 */
function process_payhere_notification(array $postData): array
{
    // 1. Verify Cryptographic Signature (FR-PAY-004, NFR-SEC-006)
    if (!verify_payhere_signature($postData)) {
        error_log("PayHere notification signature verification failed for order: " . ($postData['order_id'] ?? 'unknown'));
        return ['success' => false, 'message' => 'Invalid signature verification.', 'http_code' => 400];
    }

    $orderRef     = (string)($postData['order_id'] ?? '');
    $payhereTxRef = substr((string)($postData['payment_id'] ?? ''), 0, 100);
    $statusCode   = (isset($postData['status_code']) && is_numeric($postData['status_code']))
        ? (int)$postData['status_code']
        : -99;
    $paidAmount   = round((float)($postData['payhere_amount'] ?? 0.0), 2);
    $currency     = strtoupper((string)($postData['payhere_currency'] ?? ''));

    try {
        $pdo = getDBConnection();
        $pdo->beginTransaction();

        // 2. Lock the payment, booking and event rows so callback/expiry/cancel
        //    races cannot confirm or resurrect a stale booking.
        $stmt = $pdo->prepare("
            SELECT p.*,
                   b.booking_id, b.booking_ref, b.user_id, b.event_id, b.seats,
                   b.promo_code_id, b.status AS booking_status, b.total AS booking_total,
                   e.status AS event_status, e.start_date AS event_start
            FROM payments p
            JOIN bookings b ON p.booking_id = b.booking_id
            JOIN events e ON b.event_id = e.event_id
            WHERE p.order_ref = :oref
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':oref' => $orderRef]);
        $payment = $stmt->fetch();

        if (!$payment) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Order reference not found.', 'http_code' => 404];
        }

        $paymentId     = (int)$payment['payment_id'];
        $bookingId     = (int)$payment['booking_id'];
        $bookingRef    = $payment['booking_ref'] ?? null;
        $bookingStatus = (string)$payment['booking_status'];
        $bookingTotal  = (float)$payment['booking_total'];
        $userId        = (int)$payment['user_id'];
        $eventId       = (int)$payment['event_id'];
        $seats         = (int)$payment['seats'];
        $promoCodeId   = !empty($payment['promo_code_id']) ? (int)$payment['promo_code_id'] : null;
        $eventStatus   = (string)$payment['event_status'];
        $eventStart    = (string)$payment['event_start'];
        // An organizer edit temporarily moves a published event to
        // pending_approval; bookings made before that edit must still be able
        // to complete payment. Suspended/cancelled/archived events may not.
        $eventIsOpen   = (in_array($eventStatus, ['published', 'pending_approval'], true)
                          && strtotime($eventStart) > time());

        // 3. IDEMPOTENCY (FR-PAY-006): a verified success, a pending manual
        //    refund, or a completed refund is terminal for duplicate
        //    success/pending/failure callbacks, but a chargeback (-3) must
        //    still be allowed to reverse the booking.
        if (in_array($payment['status'], ['success', 'refund_pending', 'refunded'], true) && $statusCode !== -3) {
            $pdo->commit();
            return ['success' => true, 'message' => 'Duplicate notification ignored (payment already finalized).', 'http_code' => 200];
        }

        // 4. PENDING (status_code = 0): acknowledge without touching booking state.
        if ($statusCode === 0) {
            if ($payment['status'] === 'pending') {
                $updPay = $pdo->prepare("
                    UPDATE payments SET
                        response_code = 0,
                        hash_verified = 1,
                        payhere_tx_ref = COALESCE(NULLIF(:txref, ''), payhere_tx_ref),
                        updated_at = NOW()
                    WHERE payment_id = :pid
                ");
                $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
            }
            $pdo->commit();
            return ['success' => true, 'message' => 'Pending payment notification recorded.', 'http_code' => 200];
        }

        // 5. SUCCESS (status_code = 2)
        if ($statusCode === 2) {
            // Amount/currency must match the authoritative booking snapshot.
            if ($currency !== 'LKR' || abs($paidAmount - $bookingTotal) > 0.01) {
                $pdo->rollBack();
                log_audit_action($userId, 'payment.amount_mismatch', 'payment', $paymentId, [
                    'order_ref' => $orderRef,
                    'expected'  => $bookingTotal,
                    'received'  => $paidAmount,
                    'currency'  => $currency
                ]);
                return ['success' => false, 'message' => 'Payment amount or currency mismatch.', 'http_code' => 400];
            }

            // A second successful attempt on an already-confirmed booking is a
            // duplicate charge. Record it as refund-required, never re-confirm.
            if ($bookingStatus === 'confirmed') {
                $updPay = $pdo->prepare("
                    UPDATE payments SET
                        status = 'refund_pending',
                        payhere_tx_ref = :txref,
                        response_code = 2,
                        hash_verified = 1,
                        updated_at = NOW()
                    WHERE payment_id = :pid
                ");
                $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                $pdo->commit();
                log_audit_action($userId, 'payment.duplicate_charge', 'payment', $paymentId, [
                    'order_ref' => $orderRef,
                    'booking_ref' => $bookingRef
                ]);
                return ['success' => true, 'message' => 'Duplicate charge recorded for refund.', 'http_code' => 200];
            }

            // A cancelled booking must never be resurrected by a late callback.
            if ($bookingStatus === 'cancelled') {
                $updPay = $pdo->prepare("
                    UPDATE payments SET
                        status = 'refund_pending',
                        payhere_tx_ref = :txref,
                        response_code = 2,
                        hash_verified = 1,
                        updated_at = NOW()
                    WHERE payment_id = :pid
                ");
                $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                $pdo->commit();
                log_audit_action($userId, 'payment.late_after_cancel', 'payment', $paymentId, [
                    'order_ref' => $orderRef,
                    'booking_ref' => $bookingRef
                ]);
                return ['success' => true, 'message' => 'Booking was cancelled; payment recorded for refund.', 'http_code' => 200];
            }

            $seatsWereHeld = false;

            if ($bookingStatus === 'expired') {
                // Late success after the seat hold expired: only revive it if
                // the event is still open and seats are genuinely available.
                if (!$eventIsOpen) {
                    $updPay = $pdo->prepare("
                        UPDATE payments SET
                            status = 'refund_pending',
                            payhere_tx_ref = :txref,
                            response_code = 2,
                            hash_verified = 1,
                            updated_at = NOW()
                        WHERE payment_id = :pid
                    ");
                    $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                    $pdo->commit();
                    log_audit_action($userId, 'payment.late_event_closed', 'payment', $paymentId, [
                        'order_ref' => $orderRef,
                        'event_status' => $eventStatus
                    ]);
                    return ['success' => true, 'message' => 'Event is no longer open; payment recorded for refund.', 'http_code' => 200];
                }

                // Conditionally re-acquire the released seats.
                $reAlloc = $pdo->prepare("
                    UPDATE events
                    SET seats_available = seats_available - :seats_dec, updated_at = NOW()
                    WHERE event_id = :eid AND seats_available >= :seats_check
                      AND status IN ('published', 'pending_approval')
                ");
                $reAlloc->execute([
                    ':seats_dec'   => $seats,
                    ':seats_check' => $seats,
                    ':eid'         => $eventId
                ]);

                if ($reAlloc->rowCount() === 0) {
                    $updPay = $pdo->prepare("
                        UPDATE payments SET
                            status = 'refund_pending',
                            payhere_tx_ref = :txref,
                            response_code = 2,
                            hash_verified = 1,
                            updated_at = NOW()
                        WHERE payment_id = :pid
                    ");
                    $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                    $pdo->commit();
                    log_audit_action($userId, 'payment.late_sold_out', 'payment', $paymentId, [
                        'order_ref'      => $orderRef,
                        'booking_status' => $bookingStatus
                    ]);
                    return ['success' => true, 'message' => 'Seat hold expired and event is now sold out; payment recorded for refund.', 'http_code' => 200];
                }

                // Expiry released the promo usage; re-consume it for the revival.
                if ($promoCodeId) {
                    $pdo->prepare("UPDATE promo_codes SET times_used = times_used + 1 WHERE promo_id = :pid")
                        ->execute([':pid' => $promoCodeId]);
                }
                $seatsWereHeld = true;
            } elseif ($bookingStatus === 'pending_payment') {
                // Seats were decremented when the booking was created and are
                // still held by this booking; no extra capacity change needed.
                if (!$eventIsOpen) {
                    $cancel = $pdo->prepare("
                        UPDATE bookings SET status = 'cancelled', cancelled_at = NOW()
                        WHERE booking_id = :bid AND status = 'pending_payment'
                    ");
                    $cancel->execute([':bid' => $bookingId]);

                    if ($cancel->rowCount() > 0) {
                        $pdo->prepare("
                            UPDATE events SET seats_available = LEAST(capacity, seats_available + :seats), updated_at = NOW()
                            WHERE event_id = :eid
                        ")->execute([':seats' => $seats, ':eid' => $eventId]);

                        if ($promoCodeId) {
                            $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                                ->execute([':pid' => $promoCodeId]);
                        }
                    }

                    $updPay = $pdo->prepare("
                        UPDATE payments SET
                            status = 'refund_pending',
                            payhere_tx_ref = :txref,
                            response_code = 2,
                            hash_verified = 1,
                            updated_at = NOW()
                        WHERE payment_id = :pid
                    ");
                    $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                    $pdo->commit();
                    log_audit_action($userId, 'payment.event_unavailable', 'payment', $paymentId, [
                        'order_ref' => $orderRef,
                        'event_status' => $eventStatus
                    ]);
                    return ['success' => true, 'message' => 'Event is no longer accepting bookings; payment recorded for refund.', 'http_code' => 200];
                }
                $seatsWereHeld = true;
            } else {
                // Unknown/terminal booking state: never guess, refund instead.
                $updPay = $pdo->prepare("
                    UPDATE payments SET
                        status = 'refund_pending',
                        payhere_tx_ref = :txref,
                        response_code = 2,
                        hash_verified = 1,
                        updated_at = NOW()
                    WHERE payment_id = :pid
                ");
                $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);
                $pdo->commit();
                log_audit_action($userId, 'payment.unexpected_booking_state', 'payment', $paymentId, [
                    'order_ref' => $orderRef,
                    'booking_status' => $bookingStatus
                ]);
                return ['success' => true, 'message' => 'Unexpected booking state; payment recorded for refund.', 'http_code' => 200];
            }

            if (!$seatsWereHeld) {
                // Defensive: should be unreachable, but never confirm without a hold.
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Seat hold could not be established.', 'http_code' => 409];
            }

            // Update payment record (FR-PAY-007)
            $updPay = $pdo->prepare("
                UPDATE payments SET
                    status = 'success',
                    payhere_tx_ref = :txref,
                    response_code = 2,
                    hash_verified = 1,
                    paid_at = NOW(),
                    updated_at = NOW()
                WHERE payment_id = :pid
            ");
            $updPay->execute([':txref' => $payhereTxRef, ':pid' => $paymentId]);

            // Confirm booking and clear seat hold (FR-BKG-005, BR-07)
            $updBkg = $pdo->prepare("
                UPDATE bookings SET
                    status = 'confirmed',
                    hold_expires_at = NULL,
                    cancelled_at = NULL
                WHERE booking_id = :bid
            ");
            $updBkg->execute([':bid' => $bookingId]);

            // Issue (or reactivate) the unique opaque QR ticket (FR-TKT-001, NFR-SEC-007)
            $tktCheck = $pdo->prepare("SELECT ticket_id, status FROM tickets WHERE booking_id = :bid ORDER BY ticket_id ASC LIMIT 1");
            $tktCheck->execute([':bid' => $bookingId]);
            $ticket = $tktCheck->fetch();

            if ($ticket) {
                if ($ticket['status'] !== 'active') {
                    $pdo->prepare("UPDATE tickets SET status = 'active' WHERE ticket_id = :tid")
                        ->execute([':tid' => (int)$ticket['ticket_id']]);
                }
            } else {
                $ticketToken = 'TKT-' . bin2hex(random_bytes(16));
                $insTkt = $pdo->prepare("
                    INSERT INTO tickets (token, booking_id, event_id, status, created_at)
                    VALUES (:token, :bid, :eid, 'active', NOW())
                ");
                $insTkt->execute([
                    ':token' => $ticketToken,
                    ':bid'   => $bookingId,
                    ':eid'   => $eventId
                ]);
            }

            $pdo->commit();

            log_audit_action($userId, 'payment.verified', 'payment', $paymentId, [
                'order_ref'     => $orderRef,
                'amount'        => $paidAmount,
                'status'        => 'success',
                'booking_ref'   => $bookingRef,
                'md5_verified'  => true
            ]);

            // Dispatch booking confirmation email for paid booking (FR-MAIL-001)
            if (file_exists(__DIR__ . '/mailer.php')) {
                require_once __DIR__ . '/mailer.php';
                try {
                    send_booking_confirmation_email($bookingId);
                } catch (\Throwable $me) {
                    error_log('Paid booking confirmation email error: ' . $me->getMessage());
                }
            }

            return ['success' => true, 'message' => 'Payment verified and booking confirmed.', 'http_code' => 200];
        }

        // 6. FAILED (-2), CANCELLED (-1), CHARGEBACK (-3) AND UNKNOWN CODES
        $isChargeback = ($statusCode === -3);
        $payStatus    = $isChargeback ? 'refunded' : (($statusCode === -1) ? 'cancelled' : 'failed');

        $updPay = $pdo->prepare("
            UPDATE payments SET
                status = :pstatus,
                payhere_tx_ref = COALESCE(NULLIF(:txref, ''), payhere_tx_ref),
                response_code = :rcode,
                hash_verified = 1,
                updated_at = NOW()
            WHERE payment_id = :pid
        ");
        $updPay->execute([
            ':pstatus' => $payStatus,
            ':txref'   => $payhereTxRef,
            ':rcode'   => $statusCode,
            ':pid'     => $paymentId
        ]);

        $releasedSeats = 0;
        $shouldCancel  = false;
        $expectedFrom  = null;

        if ($isChargeback && $bookingStatus === 'confirmed') {
            $shouldCancel = true;
            $expectedFrom = 'confirmed';
        } elseif (in_array($statusCode, [-1, -2], true) && $bookingStatus === 'pending_payment') {
            $shouldCancel = true;
            $expectedFrom = 'pending_payment';
        }

        if ($shouldCancel) {
            $cancel = $pdo->prepare("
                UPDATE bookings SET status = 'cancelled', cancelled_at = NOW()
                WHERE booking_id = :bid AND status = :expected
            ");
            $cancel->execute([':bid' => $bookingId, ':expected' => $expectedFrom]);

            if ($cancel->rowCount() > 0) {
                // Cancel any active ticket so a reversed payment cannot admit.
                $pdo->prepare("UPDATE tickets SET status = 'cancelled' WHERE booking_id = :bid AND status = 'active'")
                    ->execute([':bid' => $bookingId]);

                // Return capacity only while the event can still be booked.
                if ($eventIsOpen) {
                    $relSeats = $pdo->prepare("
                        UPDATE events SET seats_available = LEAST(capacity, seats_available + :seats), updated_at = NOW()
                        WHERE event_id = :eid
                    ");
                    $relSeats->execute([':seats' => $seats, ':eid' => $eventId]);
                    $releasedSeats = $seats;
                }

                if ($promoCodeId) {
                    $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                        ->execute([':pid' => $promoCodeId]);
                }
            }
        }

        $pdo->commit();

        // Offer released seats to FIFO waitlist if enabled
        if ($releasedSeats > 0 && file_exists(__DIR__ . '/bookings.php')) {
            require_once __DIR__ . '/bookings.php';
            if (function_exists('notify_waitlist_for_released_seats')) {
                notify_waitlist_for_released_seats($eventId, $releasedSeats);
            }
        }

        log_audit_action($userId, $isChargeback ? 'payment.chargeback' : 'payment.failed', 'payment', $paymentId, [
            'order_ref'     => $orderRef,
            'status'        => $payStatus,
            'response_code' => $statusCode,
            'seats_released'=> $releasedSeats
        ]);

        $message = $isChargeback
            ? 'Chargeback recorded and booking reversed.'
            : 'Payment failed/cancelled. Seat hold released.';

        return ['success' => true, 'message' => $message, 'http_code' => 200];

    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("PayHere notification processing error: " . $e->getMessage());
        return ['success' => false, 'message' => 'Internal database error.', 'http_code' => 500];
    }
}

/**
 * Local simulation of a PayHere Sandbox callback for assessment testing.
 * Generates a valid cryptographic hash and executes the authoritative handler.
 *
 * Disabled automatically outside local environments unless PAYHERE_SIMULATION
 * is explicitly enabled, so a public deployment can never self-confirm payments.
 * 
 * @param string $orderRef
 * @param float $amount
 * @param int $statusCode (2 = Success, 0 = Pending, -1 = Cancelled, -2 = Failed, -3 = Chargeback)
 * @return array
 */
function simulate_sandbox_payment_callback(string $orderRef, float $amount, int $statusCode = 2): array
{
    if (!defined('PAYHERE_SIMULATION_ENABLED') || !PAYHERE_SIMULATION_ENABLED) {
        error_log('Blocked PayHere simulation attempt: simulation is disabled in this environment.');
        return [
            'success' => false,
            'message' => 'Payment simulation is disabled in this environment. A verified PayHere server notification is required.',
            'http_code' => 403
        ];
    }

    if ($orderRef === '' || !payhere_is_configured()) {
        return ['success' => false, 'message' => 'Payment order or gateway credentials are not configured.', 'http_code' => 400];
    }

    $formattedAmount = number_format($amount, 2, '.', '');
    $currency = 'LKR';
    $merchantId = PAYHERE_MERCHANT_ID;
    $secretHash = strtoupper(md5(PAYHERE_MERCHANT_SECRET));

    // Calculate genuine signature formula
    $computedSig = strtoupper(md5($merchantId . $orderRef . $formattedAmount . $currency . $statusCode . $secretHash));

    $simulatedPost = [
        'merchant_id'      => $merchantId,
        'order_id'         => $orderRef,
        'payment_id'       => 'PAYHERE-TEST-' . strtoupper(bin2hex(random_bytes(4))),
        'payhere_amount'   => $formattedAmount,
        'payhere_currency' => $currency,
        'status_code'      => $statusCode,
        'md5sig'           => $computedSig
    ];

    return process_payhere_notification($simulatedPost);
}

/**
 * Complete a refund after the money has actually been returned via PayHere.
 * Only payments already in the 'refund_pending' queue can be completed, so a
 * cancellation or duplicate charge never claims a refund that did not happen.
 *
 * @param int $paymentId
 * @param int $adminUserId
 * @return array ['success' => bool, 'message' => string, 'retry' => bool]
 */
function mark_payment_refunded(int $paymentId, int $adminUserId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['success' => false, 'message' => 'The refund service is temporarily unavailable.', 'retry' => true];
    }

    try {
        $pdo->beginTransaction();

        $lookup = $pdo->prepare("
            SELECT order_ref FROM payments
            WHERE payment_id = :pid AND status = 'refund_pending'
            LIMIT 1 FOR UPDATE
        ");
        $lookup->execute([':pid' => $paymentId]);
        $orderRef = $lookup->fetchColumn();

        if ($orderRef === false) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Payment not found or not awaiting a refund.', 'retry' => false];
        }

        $upd = $pdo->prepare("
            UPDATE payments
            SET status = 'refunded', refunded_at = NOW(), updated_at = NOW()
            WHERE payment_id = :pid AND status = 'refund_pending'
        ");
        $upd->execute([':pid' => $paymentId]);

        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That payment is no longer awaiting a refund.', 'retry' => false];
        }

        $pdo->commit();

        log_audit_action($adminUserId, 'payment.refund_completed', 'payment', $paymentId, [
            'order_ref' => $orderRef
        ]);

        return ['success' => true, 'message' => 'Payment marked as refunded: ' . $orderRef, 'retry' => false];

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('mark_payment_refunded error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Could not update the refund status. Please try again.', 'retry' => true];
    }
}
