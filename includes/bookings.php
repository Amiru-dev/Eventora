<?php
/**
 * Eventora - Booking & Seat Management Engine
 * 
 * Implements:
 * - FR-BKG-001: Student requests whole-number seat quantity within limits
 * - FR-BKG-002: Authoritative server-side pricing recalculation (never trust client)
 * - FR-BKG-003: Pending-payment booking and time-limited seat hold for paid events
 * - FR-BKG-004: Concurrent overbooking prevention via conditional update and transactions
 * - FR-BKG-005: Paid booking confirmation gated by verified server callback
 * - FR-BKG-006: Instant confirmation and ticket issuance for free events
 * - FR-BKG-007: Scoped student booking viewing
 * - FR-BKG-008: Transactional booking cancellation and capacity release
 * - FR-BKG-009: Itemized summary (ref, event, seats, discount breakdown, total)
 * - FR-BKG-010: Automatic expiration of abandoned pending seat holds
 * - BR-02, BR-04, BR-05, BR-07, BR-08, BR-09, BR-12, BR-18, BR-20
 * - NFR-REL-001 & NFR-REL-002: Transactional integrity and concurrency protection
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';

/**
 * Recalculate price authoritatively on the server
 * Section 5.1, FR-BKG-002, BR-05, BR-09, BR-12
 * 
 * @param float $unitPrice
 * @param int $seats
 * @param string|null $promoCode
 * @param int|null $userId
 * @return array ['subtotal' => float, 'discount_type' => string|null, 'discount_amount' => float, 'promo_id' => int|null, 'total' => float, 'promo_error' => string|null]
 */
function calculate_booking_price(float $unitPrice, int $seats, ?string $promoCode = null, ?int $userId = null): array
{
    $unitPrice = round(max(0.00, $unitPrice), 2);
    $seats     = max(1, $seats);

    // subtotal = unit_price * quantity
    $subtotal = round($unitPrice * $seats, 2);

    $bulkDiscount = 0.00;
    // BR-05: 10% off for bookings of 5 or more seats
    if ($seats >= BULK_DISCOUNT_MIN_SEATS && $subtotal > 0.00) {
        $bulkDiscount = round($subtotal * BULK_DISCOUNT_PERCENTAGE, 2);
    }

    $promoDiscount = 0.00;
    $promoId = null;
    $promoError = null;

    if (!empty($promoCode) && $subtotal > 0.00) {
        $code = strtoupper(trim($promoCode));
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("
                SELECT * FROM promo_codes
                WHERE code = :code
                LIMIT 1
            ");
            $stmt->execute([':code' => $code]);
            $promo = $stmt->fetch();

            if (!$promo) {
                $promoError = "Promo code '{$code}' does not exist.";
            } elseif ((int)$promo['is_active'] !== 1) {
                $promoError = "Promo code '{$code}' is inactive.";
            } else {
                $now = time();
                $validFrom = strtotime($promo['valid_from']);
                $validUntil = strtotime($promo['valid_until']);

                if ($now < $validFrom || $now > $validUntil) {
                    $promoError = "Promo code '{$code}' has expired or is not yet valid.";
                } elseif ($promo['min_spend'] !== null && $subtotal < (float)$promo['min_spend']) {
                    $minSpendFmt = format_currency($promo['min_spend']);
                    $promoError = "Promo code '{$code}' requires a minimum spend of {$minSpendFmt}.";
                } elseif ($promo['total_use_limit'] !== null && (int)$promo['times_used'] >= (int)$promo['total_use_limit']) {
                    $promoError = "Promo code '{$code}' has reached its maximum global usage limit.";
                } else {
                    // Check per-user limit if user ID provided (FR-PROMO-006)
                    $userAllowed = true;
                    if ($userId && $promo['per_user_limit'] !== null) {
                        $userUsageStmt = $pdo->prepare("
                            SELECT COUNT(*) FROM bookings
                            WHERE user_id = :uid AND promo_code_id = :pid AND status IN ('confirmed', 'pending_payment')
                        ");
                        $userUsageStmt->execute([':uid' => $userId, ':pid' => $promo['promo_id']]);
                        $timesUsedByUser = (int)$userUsageStmt->fetchColumn();

                        if ($timesUsedByUser >= (int)$promo['per_user_limit']) {
                            $promoError = "You have already reached the usage limit for code '{$code}'.";
                            $userAllowed = false;
                        }
                    }

                    if ($userAllowed) {
                        $promoId = (int)$promo['promo_id'];
                        if ($promo['discount_type'] === 'percentage') {
                            $calc = $subtotal * ((float)$promo['discount_value'] / 100.0);
                            if ($promo['max_discount'] !== null && $calc > (float)$promo['max_discount']) {
                                $calc = (float)$promo['max_discount'];
                            }
                            $promoDiscount = round($calc, 2);
                        } else {
                            // Fixed discount
                            $promoDiscount = round(min($subtotal, (float)$promo['discount_value']), 2);
                        }

                        // A code that yields no actual reduction must never be
                        // consumed or block the booking as if it had worked.
                        if ($promoDiscount <= 0.00) {
                            $promoDiscount = 0.00;
                            $promoId = null;
                            $promoError = "Promo code '{$code}' does not reduce the price for this booking.";
                        }
                    }
                }
            }
        } catch (Exception $e) {
            // Promo check fallback
            $promoError = "Could not verify promo code at this moment.";
        }
    }

    // BR-12: Non-stacking rule — Apply single best eligible discount
    $selectedDiscountType = null;
    $selectedDiscountAmount = 0.00;

    if ($bulkDiscount > 0.00 && $promoDiscount > 0.00) {
        if ($bulkDiscount >= $promoDiscount) {
            $selectedDiscountType   = 'bulk';
            $selectedDiscountAmount = $bulkDiscount;
            $promoId                = null; // Bulk chosen, promo discarded
        } else {
            $selectedDiscountType   = 'promo';
            $selectedDiscountAmount = $promoDiscount;
        }
    } elseif ($bulkDiscount > 0.00) {
        $selectedDiscountType   = 'bulk';
        $selectedDiscountAmount = $bulkDiscount;
    } elseif ($promoDiscount > 0.00) {
        $selectedDiscountType   = 'promo';
        $selectedDiscountAmount = $promoDiscount;
    }

    // A promo may only be recorded/consumed when it is actually the chosen discount.
    if ($selectedDiscountType !== 'promo' || $selectedDiscountAmount <= 0.00) {
        $promoId = null;
    }

    // Discount cannot exceed subtotal
    $selectedDiscountAmount = min($subtotal, $selectedDiscountAmount);
    $total = round(max(0.00, $subtotal - $selectedDiscountAmount), 2);

    return [
        'subtotal'        => $subtotal,
        'discount_type'   => $selectedDiscountType,
        'discount_amount' => $selectedDiscountAmount,
        'promo_id'        => $promoId,
        'total'           => $total,
        'promo_error'     => $promoError
    ];
}

/**
 * Generate a unique non-guessable booking reference
 * 
 * @return string
 */
function generate_booking_reference(): string
{
    return 'EVT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

/**
 * Create a reservation with database transaction and overbooking prevention
 * FR-BKG-001, FR-BKG-003, FR-BKG-004, FR-BKG-006, BR-02, BR-04, BR-07, BR-08, BR-20
 * 
 * @param int $userId
 * @param int $eventId
 * @param int $seats
 * @param string|null $promoCode
 * @return array ['success' => bool, 'error' => string|null, 'booking' => array|null]
 */
function create_booking(int $userId, int $eventId, int $seats, ?string $promoCode = null): array
{
    $seats = (int)$seats;
    if ($seats < 1) {
        return ['success' => false, 'error' => 'You must book at least 1 seat.'];
    }

    try {
        $pdo = getDBConnection();

        // 1. Fetch event and check booking eligibility (BR-06)
        $evtStmt = $pdo->prepare("
            SELECT * FROM events
            WHERE event_id = :id
            LIMIT 1
        ");
        $evtStmt->execute([':id' => $eventId]);
        $event = $evtStmt->fetch();

        if (!$event) {
            return ['success' => false, 'error' => 'The selected event was not found.'];
        }

        if ($event['status'] !== 'published') {
            return ['success' => false, 'error' => 'This event is not currently accepting bookings.'];
        }

        $now = date('Y-m-d H:i:s');
        if ($event['start_date'] <= $now) {
            return ['success' => false, 'error' => 'This event has already started or concluded.'];
        }

        // Max seats per student check (BR-04, FR-BKG-001)
        $maxAllowed = min((int)$event['max_per_student'], MAX_SEATS_PER_STUDENT);
        if ($seats > $maxAllowed) {
            return ['success' => false, 'error' => "You can book a maximum of {$maxAllowed} seats for this event."];
        }

        // Check active seats already booked by this student for this event (BR-04)
        $userSeatCheck = $pdo->prepare("
            SELECT COALESCE(SUM(seats), 0) FROM bookings
            WHERE user_id = :uid AND event_id = :eid AND status IN ('confirmed', 'pending_payment')
        ");
        $userSeatCheck->execute([':uid' => $userId, ':eid' => $eventId]);
        $existingSeats = (int)$userSeatCheck->fetchColumn();

        if (($existingSeats + $seats) > $maxAllowed) {
            $remaining = max(0, $maxAllowed - $existingSeats);
            return [
                'success' => false,
                'error'   => "Booking exceeds your per-student limit. You already have {$existingSeats} active seats; you may book at most {$remaining} more."
            ];
        }

        // 2. Authoritative price calculation (FR-BKG-002, BR-05, BR-12, BR-20)
        $unitPrice = (float)$event['price'];
        $pricing = calculate_booking_price($unitPrice, $seats, $promoCode, $userId);

        if (!empty($promoCode) && !empty($pricing['promo_error'])) {
            return ['success' => false, 'error' => $pricing['promo_error']];
        }

        $subtotal       = $pricing['subtotal'];
        $discountType   = $pricing['discount_type'];
        $discountAmount = $pricing['discount_amount'];
        $promoId        = $pricing['promo_id'];
        $total          = $pricing['total'];
        $isFree         = ($total <= 0.00);

        // 3. Database Transaction & Conditional Overbooking Prevention (FR-BKG-004, NFR-REL-001, NFR-REL-002)
        $pdo->beginTransaction();

        // Serialize bookings per student. The earlier limit check happens
        // before the transaction, so re-check it under a user-row lock to stop
        // two concurrent requests from each consuming the full seat allowance.
        $userLock = $pdo->prepare("SELECT user_id FROM users WHERE user_id = :uid FOR UPDATE");
        $userLock->execute([':uid' => $userId]);

        $userSeatCheckTx = $pdo->prepare("
            SELECT COALESCE(SUM(seats), 0) FROM bookings
            WHERE user_id = :uid AND event_id = :eid AND status IN ('confirmed', 'pending_payment')
        ");
        $userSeatCheckTx->execute([':uid' => $userId, ':eid' => $eventId]);
        $existingSeatsTx = (int)$userSeatCheckTx->fetchColumn();

        if (($existingSeatsTx + $seats) > $maxAllowed) {
            $remainingTx = max(0, $maxAllowed - $existingSeatsTx);
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => "Booking exceeds your per-student limit. You already have {$existingSeatsTx} active seats; you may book at most {$remainingTx} more."
            ];
        }

        // Re-validate promo limits while holding a row lock. This prevents a
        // global/per-user limit race between two separate students.
        if ($promoId) {
            $promoLock = $pdo->prepare("
                SELECT promo_id, per_user_limit, total_use_limit, times_used,
                       is_active, valid_from, valid_until
                FROM promo_codes WHERE promo_id = :pid LIMIT 1 FOR UPDATE
            ");
            $promoLock->execute([':pid' => $promoId]);
            $promoRow = $promoLock->fetch();

            if (!$promoRow) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'The promo code is no longer available.'];
            }

            // Recheck activation window while the row is locked.
            $promoNow = time();
            if ((int)$promoRow['is_active'] !== 1
                || $promoNow < strtotime((string)$promoRow['valid_from'])
                || $promoNow > strtotime((string)$promoRow['valid_until'])
            ) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'The promo code has expired or is no longer active.'];
            }

            if ($promoRow['total_use_limit'] !== null && (int)$promoRow['times_used'] >= (int)$promoRow['total_use_limit']) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'The promo code has reached its usage limit. Please try again without it.'];
            }

            if ($promoRow['per_user_limit'] !== null) {
                $usageTx = $pdo->prepare("
                    SELECT COUNT(*) FROM bookings
                    WHERE user_id = :uid AND promo_code_id = :pid AND status IN ('confirmed', 'pending_payment')
                ");
                $usageTx->execute([':uid' => $userId, ':pid' => $promoId]);
                if ((int)$usageTx->fetchColumn() >= (int)$promoRow['per_user_limit']) {
                    $pdo->rollBack();
                    return ['success' => false, 'error' => 'You have already reached the usage limit for this promo code.'];
                }
            }
        }

        // Atomic conditional decrement: prevents overselling under concurrent requests (FR-BKG-004, BR-02)
        // Note: PDO with emulate_prepares=false requires unique named parameters per query.
        $capUpdate = $pdo->prepare("
            UPDATE events
            SET seats_available = seats_available - :seats_dec, updated_at = NOW()
            WHERE event_id = :event_id AND seats_available >= :seats_check
              AND status = 'published' AND start_date > NOW()
        ");
        $capUpdate->execute([
            ':seats_dec'   => $seats,
            ':seats_check' => $seats,
            ':event_id'    => $eventId
        ]);

        if ($capUpdate->rowCount() === 0) {
            // Distinguish a closed event from a genuinely sold-out one.
            $stateStmt = $pdo->prepare("SELECT status, start_date, seats_available FROM events WHERE event_id = :eid LIMIT 1");
            $stateStmt->execute([':eid' => $eventId]);
            $state = $stateStmt->fetch();
            $pdo->rollBack();

            if (!$state || $state['status'] !== 'published' || strtotime((string)$state['start_date']) <= time()) {
                return ['success' => false, 'error' => 'This event is no longer accepting bookings.'];
            }

            return [
                'success' => false,
                'error'   => 'Sorry, there are not enough seats available to fulfill your request.'
            ];
        }

        $bookingRef = generate_booking_reference();

        if ($isFree) {
            // Free Event: Instant confirmation and ticket issuance (FR-BKG-006, BR-07)
            $status = 'confirmed';
            $holdExpiresAt = null;

            $bkgStmt = $pdo->prepare("
                INSERT INTO bookings (
                    booking_ref, user_id, event_id, seats, unit_price,
                    subtotal, discount_type, discount_amount, promo_code_id,
                    total, status, hold_expires_at, created_at
                ) VALUES (
                    :ref, :uid, :eid, :seats, :uprice,
                    :subtotal, :dtype, :damt, :pid,
                    :total, :status, :hold, NOW()
                )
            ");
            $bkgStmt->execute([
                ':ref'      => $bookingRef,
                ':uid'      => $userId,
                ':eid'      => $eventId,
                ':seats'    => $seats,
                ':uprice'   => $unitPrice,
                ':subtotal' => $subtotal,
                ':dtype'    => $discountType,
                ':damt'     => $discountAmount,
                ':pid'      => $promoId,
                ':total'    => 0.00,
                ':status'   => $status,
                ':hold'     => $holdExpiresAt
            ]);
            $bookingId = (int)$pdo->lastInsertId();

            // Issue unique opaque QR ticket token (FR-TKT-001, NFR-SEC-007)
            $ticketToken = 'TKT-' . bin2hex(random_bytes(16));
            $tktStmt = $pdo->prepare("
                INSERT INTO tickets (token, booking_id, event_id, status, created_at)
                VALUES (:token, :bid, :eid, 'active', NOW())
            ");
            $tktStmt->execute([
                ':token' => $ticketToken,
                ':bid'   => $bookingId,
                ':eid'   => $eventId
            ]);

        } else {
            // Paid Event: Pending payment and 10-minute seat hold (FR-BKG-003, BR-08)
            $status = 'pending_payment';
            $holdMinutes = defined('SEAT_HOLD_MINUTES') ? SEAT_HOLD_MINUTES : 10;
            $holdExpiresAt = date('Y-m-d H:i:s', strtotime("+{$holdMinutes} minutes"));

            $bkgStmt = $pdo->prepare("
                INSERT INTO bookings (
                    booking_ref, user_id, event_id, seats, unit_price,
                    subtotal, discount_type, discount_amount, promo_code_id,
                    total, status, hold_expires_at, created_at
                ) VALUES (
                    :ref, :uid, :eid, :seats, :uprice,
                    :subtotal, :dtype, :damt, :pid,
                    :total, :status, :hold, NOW()
                )
            ");
            $bkgStmt->execute([
                ':ref'      => $bookingRef,
                ':uid'      => $userId,
                ':eid'      => $eventId,
                ':seats'    => $seats,
                ':uprice'   => $unitPrice,
                ':subtotal' => $subtotal,
                ':dtype'    => $discountType,
                ':damt'     => $discountAmount,
                ':pid'      => $promoId,
                ':total'    => $total,
                ':status'   => $status,
                ':hold'     => $holdExpiresAt
            ]);
            $bookingId = (int)$pdo->lastInsertId();

            // Create initial pending payment attempt record (FR-PAY-003)
            $orderRef = 'ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $payStmt = $pdo->prepare("
                INSERT INTO payments (order_ref, booking_id, amount, currency, status, created_at)
                VALUES (:oref, :bid, :amt, 'LKR', 'pending', NOW())
            ");
            $payStmt->execute([
                ':oref' => $orderRef,
                ':bid'  => $bookingId,
                ':amt'  => $total
            ]);
        }

        // Increment promo code usage atomically if applied (respecting total_use_limit)
        if ($promoId) {
            $promoUpd = $pdo->prepare("
                UPDATE promo_codes
                SET times_used = times_used + 1
                WHERE promo_id = :pid
                  AND (total_use_limit IS NULL OR times_used < total_use_limit)
            ");
            $promoUpd->execute([':pid' => $promoId]);
            if ($promoUpd->rowCount() === 0) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'The promo code has reached its usage limit. Please try again without it.'];
            }
        }

        $pdo->commit();

        log_audit_action($userId, 'booking.created', 'booking', $bookingId, [
            'booking_ref' => $bookingRef,
            'seats'       => $seats,
            'total'       => $total,
            'status'      => $status
        ]);

        // Dispatch booking confirmation email for free events (FR-MAIL-001)
        if ($isFree && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                send_booking_confirmation_email($bookingId);
            } catch (\Throwable $me) {
                error_log('Free booking confirmation email error: ' . $me->getMessage());
            }
        }

        return [
            'success' => true,
            'error'   => null,
            'booking' => [
                'booking_id'      => $bookingId,
                'booking_ref'     => $bookingRef,
                'event_id'        => $eventId,
                'event_title'     => $event['title'],
                'seats'           => $seats,
                'unit_price'      => $unitPrice,
                'subtotal'        => $subtotal,
                'discount_type'   => $discountType,
                'discount_amount' => $discountAmount,
                'total'           => $total,
                'status'          => $status,
                'is_free'         => $isFree,
                'hold_expires_at' => $holdExpiresAt
            ]
        ];

    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Booking creation error: " . $e->getMessage());
        return ['success' => false, 'error' => 'A database error occurred while creating your booking.'];
    }
}

/**
 * Retrieve bookings for the authenticated student
 * FR-BKG-007
 * 
 * @param int $userId
 * @return array
 */
function get_student_bookings(int $userId): array
{
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            SELECT b.*, e.title as event_title, e.category, e.venue, e.start_date, e.end_date,
                   t.token as ticket_token, t.status as ticket_status,
                   p.order_ref, p.status as payment_status
            FROM bookings b
            JOIN events e ON b.event_id = e.event_id
            LEFT JOIN tickets t ON t.ticket_id = COALESCE(
                (SELECT MAX(t2.ticket_id) FROM tickets t2 WHERE t2.booking_id = b.booking_id AND t2.status <> 'cancelled'),
                (SELECT MAX(t3.ticket_id) FROM tickets t3 WHERE t3.booking_id = b.booking_id)
            )
            LEFT JOIN payments p ON p.payment_id = COALESCE(
                (SELECT MAX(p2.payment_id) FROM payments p2 WHERE p2.booking_id = b.booking_id AND p2.status = 'success'),
                (SELECT MAX(p3.payment_id) FROM payments p3 WHERE p3.booking_id = b.booking_id)
            )
            WHERE b.user_id = :uid
            ORDER BY b.created_at DESC
        ");
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Retrieve booking details by reference with authorization verification
 * FR-BKG-009, FR-BKG-007
 * 
 * @param string $bookingRef
 * @param int|null $userId
 * @return array|null
 */
function get_booking_by_ref(string $bookingRef, ?int $userId = null): ?array
{
    try {
        $pdo = getDBConnection();
        $sql = "
            SELECT b.*, e.title as event_title, e.category, e.venue, e.start_date, e.end_date, e.organizer_id,
                   t.token as ticket_token, t.status as ticket_status,
                   p.order_ref, p.status as payment_status, p.payhere_tx_ref,
                   u.name as student_name, u.email as student_email
            FROM bookings b
            JOIN events e ON b.event_id = e.event_id
            JOIN users u ON b.user_id = u.user_id
            LEFT JOIN tickets t ON t.ticket_id = COALESCE(
                (SELECT MAX(t2.ticket_id) FROM tickets t2 WHERE t2.booking_id = b.booking_id AND t2.status <> 'cancelled'),
                (SELECT MAX(t3.ticket_id) FROM tickets t3 WHERE t3.booking_id = b.booking_id)
            )
            LEFT JOIN payments p ON p.payment_id = COALESCE(
                (SELECT MAX(p2.payment_id) FROM payments p2 WHERE p2.booking_id = b.booking_id AND p2.status = 'success'),
                (SELECT MAX(p3.payment_id) FROM payments p3 WHERE p3.booking_id = b.booking_id)
            )
            WHERE b.booking_ref = :ref
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':ref' => trim($bookingRef)]);
        $booking = $stmt->fetch();

        if (!$booking) return null;

        // Verify authorization: booking owner, global admin, or the event's organizer.
        if ($userId !== null) {
            $currentUser = current_user();
            if ($currentUser) {
                $role = $currentUser['role'] ?? '';
                if ($role === 'admin') {
                    // Global access (BR-15)
                } elseif ($role === 'organizer') {
                    if ((int)$booking['organizer_id'] !== (int)($currentUser['profile_id'] ?? 0)) {
                        return null;
                    }
                } elseif ((int)$booking['user_id'] !== $userId) {
                    return null; // Forbidden
                }
            } elseif ((int)$booking['user_id'] !== $userId) {
                return null;
            }
        }

        return $booking;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Cancel an eligible booking transactionally and release seats
 * FR-BKG-008, BR-18, NFR-REL-001
 * 
 * @param int $bookingId
 * @param int $userId
 * @return array ['success' => bool, 'error' => string|null]
 */
function cancel_booking(int $bookingId, int $userId): array
{
    try {
        $pdo = getDBConnection();

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT b.*, e.start_date
            FROM bookings b
            JOIN events e ON b.event_id = e.event_id
            WHERE b.booking_id = :bid AND b.user_id = :uid
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':bid' => $bookingId, ':uid' => $userId]);
        $booking = $stmt->fetch();

        if (!$booking) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Booking not found or access denied.'];
        }

        if ($booking['status'] === 'cancelled') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'This booking has already been cancelled.'];
        }

        if (!in_array($booking['status'], ['confirmed', 'pending_payment'], true)) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Expired or inactive bookings cannot be cancelled.'];
        }

        // Cannot cancel past events (FR-BKG-008, BR-18)
        if (strtotime($booking['start_date']) <= time()) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Cannot cancel a booking for an event that has already started.'];
        }

        // 1. Update booking status conditionally
        $cancelStmt = $pdo->prepare("
            UPDATE bookings
            SET status = 'cancelled', cancelled_at = NOW()
            WHERE booking_id = :bid AND status IN ('confirmed', 'pending_payment')
        ");
        $cancelStmt->execute([':bid' => $bookingId]);
        if ($cancelStmt->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Booking could not be cancelled.'];
        }

        // 2. Cancel active tickets (a used ticket is an attendance record and
        //    cannot exist before the event start guard above, but keep it safe).
        $tktCancel = $pdo->prepare("
            UPDATE tickets
            SET status = 'cancelled'
            WHERE booking_id = :bid AND status = 'active'
        ");
        $tktCancel->execute([':bid' => $bookingId]);

        // 3. Cancel pending attempts and move successful payments into the
        //    manual refund queue. Only an admin-confirmed refund becomes
        //    'refunded', so the ledger never claims money was returned early.
        $payCancel = $pdo->prepare("
            UPDATE payments
            SET status = 'cancelled', updated_at = NOW()
            WHERE booking_id = :bid AND status = 'pending'
        ");
        $payCancel->execute([':bid' => $bookingId]);

        $payRefund = $pdo->prepare("
            UPDATE payments
            SET status = 'refund_pending', updated_at = NOW()
            WHERE booking_id = :bid AND status = 'success'
        ");
        $payRefund->execute([':bid' => $bookingId]);
        $refundPending = $payRefund->rowCount() > 0;

        // 4. Decrement promo code usage if one was applied
        if (!empty($booking['promo_code_id'])) {
            $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                ->execute([':pid' => (int)$booking['promo_code_id']]);
        }

        // 5. Release capacity transactionally (FR-BKG-008)
        $relCap = $pdo->prepare("
            UPDATE events
            SET seats_available = LEAST(capacity, seats_available + :seats), updated_at = NOW()
            WHERE event_id = :eid
        ");
        $relCap->execute([
            ':seats' => (int)$booking['seats'],
            ':eid'   => (int)$booking['event_id']
        ]);

        $pdo->commit();

        notify_waitlist_for_released_seats((int)$booking['event_id'], (int)$booking['seats']);

        log_audit_action($userId, 'booking.cancelled', 'booking', $bookingId, [
            'booking_ref'      => $booking['booking_ref'],
            'seats'            => (int)$booking['seats'],
            'refund_pending'   => $refundPending
        ]);

        return ['success' => true, 'error' => null, 'refund_pending' => $refundPending];

    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Booking cancellation error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Database error while cancelling booking.'];
    }
}

/**
 * Automatically expire abandoned pending-payment holds and release held seats
 * FR-BKG-010, BR-08, NFR-REL-001
 * 
 * @return int Number of expired bookings released
 */
function expire_abandoned_seat_holds(): int
{
    $releasedCount = 0;
    try {
        $pdo = getDBConnection();
        $now = date('Y-m-d H:i:s');

        // Find expired pending-payment bookings
        $stmt = $pdo->prepare("
            SELECT booking_id
            FROM bookings
            WHERE status = 'pending_payment' AND hold_expires_at IS NOT NULL AND hold_expires_at < :now
        ");
        $stmt->execute([':now' => $now]);
        $expiredIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($expiredIds as $bid) {
            $pdo->beginTransaction();

            $lockStmt = $pdo->prepare("
                SELECT booking_id, event_id, seats, promo_code_id
                FROM bookings
                WHERE booking_id = :bid AND status = 'pending_payment' AND hold_expires_at IS NOT NULL AND hold_expires_at < :now
                FOR UPDATE
            ");
            $lockStmt->execute([':bid' => (int)$bid, ':now' => $now]);
            $item = $lockStmt->fetch();

            if (!$item) {
                $pdo->rollBack();
                continue;
            }

            // Mark booking as expired
            $upd = $pdo->prepare("UPDATE bookings SET status = 'expired' WHERE booking_id = :bid AND status = 'pending_payment'");
            $upd->execute([':bid' => $item['booking_id']]);

            if ($upd->rowCount() === 0) {
                $pdo->rollBack();
                continue;
            }

            // Release held capacity
            $rel = $pdo->prepare("UPDATE events SET seats_available = LEAST(capacity, seats_available + :seats), updated_at = NOW() WHERE event_id = :eid");
            $rel->execute([
                ':seats' => (int)$item['seats'],
                ':eid'   => (int)$item['event_id']
            ]);

            // Decrement promo code usage if one was held
            if (!empty($item['promo_code_id'])) {
                $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                    ->execute([':pid' => (int)$item['promo_code_id']]);
            }

            // Mark payment as failed / expired
            $pUpd = $pdo->prepare("UPDATE payments SET status = 'failed', updated_at = NOW() WHERE booking_id = :bid AND status = 'pending'");
            $pUpd->execute([':bid' => $item['booking_id']]);

            $pdo->commit();
            notify_waitlist_for_released_seats((int)$item['event_id'], (int)$item['seats']);
            $releasedCount++;
        }

        if ($releasedCount > 0) {
            log_audit_action(null, 'booking.holds_expired', 'system', null, [
                'count' => $releasedCount
            ]);
        }
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Hold expiration error: " . $e->getMessage());
    }

    return $releasedCount;
}

/**
 * Offer newly released seats to waiting students in FIFO order.
 */
function notify_waitlist_for_released_seats(int $eventId, int $seats): void
{
    if ($eventId <= 0 || $seats <= 0) {
        return;
    }
    if (file_exists(__DIR__ . '/waitlist.php')) {
        require_once __DIR__ . '/waitlist.php';
        if (function_exists('offer_seats_to_waitlist')) {
            offer_seats_to_waitlist($eventId, $seats);
        }
    }
}
