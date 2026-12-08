<?php
/**
 * Eventora - Waitlist Business Logic
 * FR-WAIT-001 to FR-WAIT-005, BR-13, UC-11
 *
 * FIFO queue: positions assigned on join, seat offers issued on cancellation/expansion,
 * 30-minute offer window (BR-13), automatic expiry handled by cron/expire_waitlist.php.
 *
 * Offers hold capacity: the requested seats are removed from events.seats_available
 * when offered and returned if the offer is declined/expired/withdrawn. Accepting an
 * offer converts the held seats into a real booking (and payment attempt if paid).
 */

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/audit.php';

/**
 * Join the waitlist for a sold-out event (FR-WAIT-001, BR-13)
 *
 * @param int $userId
 * @param int $eventId
 * @param int $seatsRequested
 * @return array ['success' => bool, 'position' => int|null, 'error' => string|null]
 */
function join_waitlist(int $userId, int $eventId, int $seatsRequested = 1): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['success' => false, 'position' => null, 'error' => 'The waitlist service is temporarily unavailable. Please try again.'];
    }

    try {
        $pdo->beginTransaction();

        // Lock the event so FIFO position assignment and the sold-out check are atomic.
        $evtStmt = $pdo->prepare("
            SELECT event_id, title, waitlist_enabled, seats_available, status, max_per_student, start_date
            FROM events WHERE event_id = :id LIMIT 1 FOR UPDATE
        ");
        $evtStmt->execute([':id' => $eventId]);
        $event = $evtStmt->fetch();

        if (!$event) {
            $pdo->rollBack();
            return ['success' => false, 'position' => null, 'error' => 'Event not found.'];
        }
        if ($event['status'] !== 'published') {
            $pdo->rollBack();
            return ['success' => false, 'position' => null, 'error' => 'This event is not accepting waitlist registrations.'];
        }
        if (!(int)$event['waitlist_enabled']) {
            $pdo->rollBack();
            return ['success' => false, 'position' => null, 'error' => 'The waitlist is not enabled for this event.'];
        }
        if ((int)$event['seats_available'] > 0) {
            $pdo->rollBack();
            return ['success' => false, 'position' => null, 'error' => 'Seats are still available — book directly instead of joining the waitlist.'];
        }

        $maxSeats = min(
            defined('MAX_SEATS_PER_STUDENT') ? MAX_SEATS_PER_STUDENT : 10,
            max(1, (int)$event['max_per_student'])
        );
        $seatsRequested = max(1, min($seatsRequested, $maxSeats));

        // Check if already on waitlist (active entry)
        $existStmt = $pdo->prepare("
            SELECT entry_id FROM waitlist
            WHERE user_id = :uid AND event_id = :eid AND status IN ('waiting', 'offered')
            LIMIT 1
        ");
        $existStmt->execute([':uid' => $userId, ':eid' => $eventId]);
        if ($existStmt->fetch()) {
            $pdo->rollBack();
            return ['success' => false, 'position' => null, 'error' => 'You are already on the waitlist for this event.'];
        }

        // Assign next FIFO position
        $posStmt = $pdo->prepare("
            SELECT COALESCE(MAX(position), 0) + 1 AS next_pos
            FROM waitlist
            WHERE event_id = :eid AND status IN ('waiting', 'offered')
        ");
        $posStmt->execute([':eid' => $eventId]);
        $nextPos = (int)$posStmt->fetchColumn();

        // Insert waitlist entry
        $insStmt = $pdo->prepare("
            INSERT INTO waitlist (user_id, event_id, position, seats_requested, status, created_at)
            VALUES (:uid, :eid, :pos, :seats, 'waiting', NOW())
        ");
        $insStmt->execute([
            ':uid'   => $userId,
            ':eid'   => $eventId,
            ':pos'   => $nextPos,
            ':seats' => $seatsRequested
        ]);

        $pdo->commit();

        return ['success' => true, 'position' => $nextPos, 'error' => null];

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Duplicate key — already on waitlist
        if ($e->getCode() == 23000) {
            return ['success' => false, 'position' => null, 'error' => 'You are already on the waitlist for this event.'];
        }
        error_log('join_waitlist error: ' . $e->getMessage());
        return ['success' => false, 'position' => null, 'error' => 'An unexpected error occurred. Please try again.'];
    }
}

/**
 * Clear older terminal waitlist rows for the same user/event/status so legacy
 * databases with uk_waitlist_user_event never hit duplicate-key errors.
 */
function clear_prior_waitlist_status(PDO $pdo, int $userId, int $eventId, string $status): void
{
    $stmt = $pdo->prepare("
        DELETE FROM waitlist
        WHERE user_id = :uid AND event_id = :eid AND status = :status
    ");
    $stmt->execute([':uid' => $userId, ':eid' => $eventId, ':status' => $status]);
}

/**
 * Return capacity held by a waitlist offer.
 *
 * @param PDO $pdo
 * @param int $eventId
 * @param int $seats
 * @return void
 */
function release_waitlist_hold(PDO $pdo, int $eventId, int $seats): void
{
    if ($seats <= 0) {
        return;
    }
    $stmt = $pdo->prepare("
        UPDATE events
        SET seats_available = LEAST(capacity, seats_available + :seats), updated_at = NOW()
        WHERE event_id = :eid
    ");
    $stmt->execute([':seats' => $seats, ':eid' => $eventId]);
}

/**
 * Leave (withdraw from) the waitlist (FR-WAIT-003)
 *
 * @param int $userId
 * @param int $eventId
 * @return array ['success' => bool, 'error' => string|null]
 */
function leave_waitlist(int $userId, int $eventId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['success' => false, 'error' => 'The waitlist service is temporarily unavailable. Please try again.'];
    }

    $releasedSeats = 0;

    try {
        $pdo->beginTransaction();

        // Canonical lock order: event first, then the waitlist row.
        $evtStmt = $pdo->prepare("SELECT event_id FROM events WHERE event_id = :eid LIMIT 1 FOR UPDATE");
        $evtStmt->execute([':eid' => $eventId]);
        if ($evtStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active waitlist entry found for this event.'];
        }

        $stmt = $pdo->prepare("
            SELECT entry_id, status, seats_requested
            FROM waitlist
            WHERE user_id = :uid AND event_id = :eid AND status IN ('waiting', 'offered')
            ORDER BY entry_id DESC LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':uid' => $userId, ':eid' => $eventId]);
        $entry = $stmt->fetch();

        if (!$entry) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active waitlist entry found for this event.'];
        }

        clear_prior_waitlist_status($pdo, $userId, $eventId, 'left');

        $upd = $pdo->prepare("
            UPDATE waitlist
            SET status = 'left', offer_expires_at = NULL
            WHERE entry_id = :eid AND status IN ('waiting', 'offered')
        ");
        $upd->execute([':eid' => (int)$entry['entry_id']]);

        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active waitlist entry found for this event.'];
        }

        // An offered entry is holding real seats; return them to the event.
        if ($entry['status'] === 'offered') {
            $releasedSeats = (int)$entry['seats_requested'];
            release_waitlist_hold($pdo, $eventId, $releasedSeats);
        }

        $pdo->commit();

        // Resequence positions for remaining waiters
        resequence_waitlist($eventId);

        // Pass withdrawn offer seats to the next eligible waiter.
        if ($releasedSeats > 0) {
            offer_seats_to_waitlist($eventId, $releasedSeats);
        }

        return ['success' => true, 'error' => null];

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('leave_waitlist error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Could not remove from waitlist. Please try again.'];
    }
}

/**
 * Create the booking record for an accepted waitlist offer.
 * Capacity was already removed from the event when the offer was issued.
 *
 * @param PDO $pdo
 * @param array $event
 * @param int $userId
 * @param int $seats
 * @param array $pricing
 * @return array ['booking_id' => int, 'booking_ref' => string, 'status' => string, 'is_free' => bool, 'hold_expires_at' => string|null]
 */
function create_waitlist_booking(PDO $pdo, array $event, int $userId, int $seats, array $pricing): array
{
    $bookingRef     = generate_booking_reference();
    $eventId        = (int)$event['event_id'];
    $unitPrice      = (float)$event['price'];
    $subtotal       = (float)$pricing['subtotal'];
    $discountType   = $pricing['discount_type'];
    $discountAmount = (float)$pricing['discount_amount'];
    $total          = (float)$pricing['total'];
    $isFree         = ($total <= 0.00);
    $status         = $isFree ? 'confirmed' : 'pending_payment';
    $holdExpiresAt  = null;

    if (!$isFree) {
        $holdMinutes   = defined('SEAT_HOLD_MINUTES') ? SEAT_HOLD_MINUTES : 10;
        $holdExpiresAt = date('Y-m-d H:i:s', strtotime("+{$holdMinutes} minutes"));
    }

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
        ':pid'      => null,
        ':total'    => $total,
        ':status'   => $status,
        ':hold'     => $holdExpiresAt
    ]);
    $bookingId = (int)$pdo->lastInsertId();

    if ($isFree) {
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

    return [
        'booking_id'      => $bookingId,
        'booking_ref'     => $bookingRef,
        'status'          => $status,
        'is_free'         => $isFree,
        'hold_expires_at' => $holdExpiresAt
    ];
}

/**
 * Accept a waitlist seat offer (FR-WAIT-004)
 * Converts the held seats into a real confirmed/pending-payment booking.
 *
 * @param int $userId
 * @param int $entryId
 * @return array ['success' => bool, 'event_id' => int|null, 'seats' => int, 'booking_ref' => string|null, 'booking_status' => string|null, 'error' => string|null]
 */
function accept_waitlist_offer(int $userId, int $entryId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'The waitlist service is temporarily unavailable. Please try again.'];
    }

    $releasedSeats = 0;
    $eventId = 0;

    try {
        $pdo->beginTransaction();

        // Resolve the event without locking, then acquire locks in the
        // canonical order used by every waitlist path: events before waitlist
        // rows. This matches offer_seats_to_waitlist() and avoids deadlocks
        // with concurrent offer promotions.
        $lookupStmt = $pdo->prepare("
            SELECT event_id FROM waitlist
            WHERE entry_id = :eid AND user_id = :uid
            LIMIT 1
        ");
        $lookupStmt->execute([':eid' => $entryId, ':uid' => $userId]);
        $lookup = $lookupStmt->fetch();

        if (!$lookup) {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'Waitlist entry not found.'];
        }

        $eventId = (int)$lookup['event_id'];

        $evtStmt = $pdo->prepare("SELECT * FROM events WHERE event_id = :id LIMIT 1 FOR UPDATE");
        $evtStmt->execute([':id' => $eventId]);
        $event = $evtStmt->fetch();

        if (!$event) {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'This event is no longer accepting bookings.'];
        }

        $fetchStmt = $pdo->prepare("
            SELECT entry_id, event_id, seats_requested, status, offer_expires_at
            FROM waitlist
            WHERE entry_id = :eid AND user_id = :uid
            LIMIT 1 FOR UPDATE
        ");
        $fetchStmt->execute([':eid' => $entryId, ':uid' => $userId]);
        $entry = $fetchStmt->fetch();

        if (!$entry) {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'Waitlist entry not found.'];
        }
        if ($entry['status'] !== 'offered') {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'No active seat offer found on this entry.'];
        }

        $seats = max(1, (int)$entry['seats_requested']);

        if (!empty($entry['offer_expires_at']) && strtotime($entry['offer_expires_at']) < time()) {
            // Release the held seats and let the next waiter take over.
            $upd = $pdo->prepare("UPDATE waitlist SET status = 'expired', offer_expires_at = NULL WHERE entry_id = :id AND status = 'offered'");
            $upd->execute([':id' => $entryId]);
            $releasedSeats = $seats;
            release_waitlist_hold($pdo, $eventId, $releasedSeats);
            $pdo->commit();

            offer_seats_to_waitlist($eventId, $releasedSeats);

            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'Your offer has expired. Please re-join the waitlist.'];
        }

        // The event row is already locked; revalidate it before creating the booking.
        if ($event['status'] !== 'published' || strtotime($event['start_date']) <= time()) {
            $upd = $pdo->prepare("UPDATE waitlist SET status = 'expired', offer_expires_at = NULL WHERE entry_id = :id AND status = 'offered'");
            $upd->execute([':id' => $entryId]);
            release_waitlist_hold($pdo, $eventId, $seats);
            $pdo->commit();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'This event is no longer accepting bookings.'];
        }

        // Enforce the per-student seat allowance before converting the hold.
        $maxAllowed = min(
            defined('MAX_SEATS_PER_STUDENT') ? MAX_SEATS_PER_STUDENT : 10,
            max(1, (int)$event['max_per_student'])
        );
        $seatSum = $pdo->prepare("
            SELECT COALESCE(SUM(seats), 0) FROM bookings
            WHERE user_id = :uid AND event_id = :eid AND status IN ('confirmed', 'pending_payment')
        ");
        $seatSum->execute([':uid' => $userId, ':eid' => $eventId]);
        if ((int)$seatSum->fetchColumn() + $seats > $maxAllowed) {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'Accepting this offer would exceed your per-student seat limit. Cancel an existing booking or reduce your request first.'];
        }

        // Waitlist acceptance recalculates pricing from the event snapshot.
        require_once __DIR__ . '/bookings.php';
        $pricing = calculate_booking_price((float)$event['price'], $seats, null, $userId);

        $booking = create_waitlist_booking($pdo, $event, $userId, $seats, $pricing);

        $upd = $pdo->prepare("
            UPDATE waitlist
            SET status = 'accepted', offer_expires_at = NULL
            WHERE entry_id = :id AND status = 'offered'
        ");
        $upd->execute([':id' => $entryId]);

        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'The offer could not be accepted. Please try again.'];
        }

        $pdo->commit();

        log_audit_action($userId, 'waitlist.accepted', 'waitlist', $entryId, [
            'event_id'    => $eventId,
            'seats'       => $seats,
            'booking_ref' => $booking['booking_ref']
        ]);

        if ($booking['is_free'] && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                send_booking_confirmation_email((int)$booking['booking_id']);
            } catch (\Throwable $me) {
                error_log('Waitlist free-booking email error: ' . $me->getMessage());
            }
        }

        return [
            'success'        => true,
            'event_id'       => $eventId,
            'seats'          => $seats,
            'booking_ref'    => $booking['booking_ref'],
            'booking_status' => $booking['status'],
            'error'          => null
        ];

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('accept_waitlist_offer error: ' . $e->getMessage());
        return ['success' => false, 'event_id' => null, 'seats' => 0, 'booking_ref' => null, 'booking_status' => null, 'error' => 'Could not accept offer. Please try again.'];
    }
}

/**
 * Decline a waitlist offer (FR-WAIT-004)
 *
 * @param int $userId
 * @param int $entryId
 * @return array ['success' => bool, 'error' => string|null]
 */
function decline_waitlist_offer(int $userId, int $entryId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['success' => false, 'error' => 'The waitlist service is temporarily unavailable. Please try again.'];
    }

    $releasedSeats = 0;
    $eventId = 0;

    try {
        $pdo->beginTransaction();

        // Lock the event first (canonical order), then the waitlist entry.
        $lookupStmt = $pdo->prepare("
            SELECT event_id FROM waitlist
            WHERE entry_id = :eid AND user_id = :uid
            LIMIT 1
        ");
        $lookupStmt->execute([':eid' => $entryId, ':uid' => $userId]);
        $lookup = $lookupStmt->fetch();

        if (!$lookup) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active offer found to decline.'];
        }

        $eventId = (int)$lookup['event_id'];

        $evtStmt = $pdo->prepare("SELECT event_id FROM events WHERE event_id = :eid LIMIT 1 FOR UPDATE");
        $evtStmt->execute([':eid' => $eventId]);
        if ($evtStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'This event is no longer available.'];
        }

        $evStmt = $pdo->prepare("
            SELECT entry_id, event_id, seats_requested, status
            FROM waitlist
            WHERE entry_id = :eid AND user_id = :uid
            LIMIT 1 FOR UPDATE
        ");
        $evStmt->execute([':eid' => $entryId, ':uid' => $userId]);
        $entry = $evStmt->fetch();

        if (!$entry || $entry['status'] !== 'offered') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active offer found to decline.'];
        }

        $seats = (int)$entry['seats_requested'];

        clear_prior_waitlist_status($pdo, $userId, $eventId, 'declined');

        $stmt = $pdo->prepare("
            UPDATE waitlist SET status = 'declined', offer_expires_at = NULL
            WHERE entry_id = :eid AND user_id = :uid AND status = 'offered'
        ");
        $stmt->execute([':eid' => $entryId, ':uid' => $userId]);

        if ($stmt->rowCount() === 0) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'No active offer found to decline.'];
        }

        $releasedSeats = $seats;
        release_waitlist_hold($pdo, $eventId, $releasedSeats);

        $pdo->commit();

        resequence_waitlist($eventId);
        offer_seats_to_waitlist($eventId, $releasedSeats);

        return ['success' => true, 'error' => null];

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('decline_waitlist_offer error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Could not decline offer.'];
    }
}

/**
 * Offer freed seats to waiting students in FIFO order (FR-WAIT-002, BR-13)
 * The offered quantity is held out of events.seats_available until the offer
 * is accepted, declined, withdrawn or expired.
 *
 * @param int $eventId
 * @param int $seatsFreed  How many seats just became available
 * @return int  Number of offers made
 */
function offer_seats_to_waitlist(int $eventId, int $seatsFreed = 1): int
{
    $pdo = get_db_connection();
    if (!$pdo || $seatsFreed <= 0) {
        return 0;
    }

    $offeredEntries = [];

    try {
        $pdo->beginTransaction();

        $evtStmt = $pdo->prepare("
            SELECT event_id, seats_available, capacity, status, start_date, waitlist_enabled
            FROM events WHERE event_id = :eid LIMIT 1 FOR UPDATE
        ");
        $evtStmt->execute([':eid' => $eventId]);
        $event = $evtStmt->fetch();

        if (!$event
            || $event['status'] !== 'published'
            || !(int)$event['waitlist_enabled']
            || strtotime($event['start_date']) <= time()
        ) {
            $pdo->commit();
            return 0;
        }

        $pool = min((int)$seatsFreed, (int)$event['seats_available']);
        if ($pool <= 0) {
            $pdo->commit();
            return 0;
        }

        $fetchStmt = $pdo->prepare("
            SELECT entry_id, user_id, seats_requested
            FROM waitlist
            WHERE event_id = :eid AND status = 'waiting'
            ORDER BY position ASC, created_at ASC
            FOR UPDATE
        ");
        $fetchStmt->execute([':eid' => $eventId]);
        $waiters = $fetchStmt->fetchAll();

        $offerExpiry = date('Y-m-d H:i:s', time() + (WAITLIST_OFFER_MINUTES * 60));
        $totalOffered = 0;

        foreach ($waiters as $waiter) {
            $need = max(1, (int)$waiter['seats_requested']);

            // Never partially fulfil an offer; skip to a smaller request.
            if ($need > $pool) {
                continue;
            }

            $updStmt = $pdo->prepare("
                UPDATE waitlist
                SET status = 'offered', offer_expires_at = :exp
                WHERE entry_id = :id AND status = 'waiting'
            ");
            $updStmt->execute([':exp' => $offerExpiry, ':id' => (int)$waiter['entry_id']]);

            if ($updStmt->rowCount() === 0) {
                continue;
            }

            $pool         -= $need;
            $totalOffered += $need;
            $offeredEntries[] = (int)$waiter['entry_id'];

            if ($pool <= 0) {
                break;
            }
        }

        if ($totalOffered > 0) {
            $holdStmt = $pdo->prepare("
                UPDATE events
                SET seats_available = seats_available - :held, updated_at = NOW()
                WHERE event_id = :eid AND seats_available >= :held_check
            ");
            $holdStmt->execute([
                ':held'       => $totalOffered,
                ':held_check' => $totalOffered,
                ':eid'        => $eventId
            ]);

            if ($holdStmt->rowCount() === 0) {
                $pdo->rollBack();
                return 0;
            }
        }

        $pdo->commit();

        // Dispatch waitlist offer emails only after the hold is committed.
        if (!empty($offeredEntries) && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            foreach ($offeredEntries as $waitlistEntryId) {
                try {
                    send_waitlist_offer_email($waitlistEntryId);
                } catch (\Throwable $me) {
                    error_log('Waitlist offer email error: ' . $me->getMessage());
                }
            }
        }

        return count($offeredEntries);

    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('offer_seats_to_waitlist error: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Expire overdue offers, return their held seats and promote next waiters.
 * Called by cron/expire_waitlist.php (FR-WAIT-005, BR-13)
 *
 * @return array ['expired' => int, 'promoted' => int]
 */
function expire_waitlist_offers(): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return ['expired' => 0, 'promoted' => 0];
    }

    $expiredCount = 0;
    $releasedByEvent = [];

    try {
        // Find candidate events without taking row locks first. Each event is
        // processed in its own transaction, locking the event before its
        // waitlist rows to match the canonical lock order.
        $candidateStmt = $pdo->query("
            SELECT DISTINCT event_id
            FROM waitlist
            WHERE status = 'offered' AND offer_expires_at IS NOT NULL AND offer_expires_at <= NOW()
        ");
        $candidateEventIds = $candidateStmt->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($candidateEventIds as $candidateEventId) {
            $eventId = (int)$candidateEventId;
            $pdo->beginTransaction();

            $evtStmt = $pdo->prepare("SELECT event_id FROM events WHERE event_id = :eid LIMIT 1 FOR UPDATE");
            $evtStmt->execute([':eid' => $eventId]);
            if ($evtStmt->fetchColumn() === false) {
                $pdo->commit();
                continue;
            }

            $expiredStmt = $pdo->prepare("
                SELECT entry_id, user_id, event_id, seats_requested
                FROM waitlist
                WHERE event_id = :eid
                  AND status = 'offered'
                  AND offer_expires_at IS NOT NULL
                  AND offer_expires_at <= NOW()
                FOR UPDATE
            ");
            $expiredStmt->execute([':eid' => $eventId]);
            $expiredEntries = $expiredStmt->fetchAll();

            $releasedSeats = 0;

            foreach ($expiredEntries as $exp) {
                clear_prior_waitlist_status($pdo, (int)$exp['user_id'], $eventId, 'expired');

                $upd = $pdo->prepare("
                    UPDATE waitlist
                    SET status = 'expired', offer_expires_at = NULL
                    WHERE entry_id = :id AND status = 'offered'
                ");
                $upd->execute([':id' => (int)$exp['entry_id']]);

                if ($upd->rowCount() === 0) {
                    continue;
                }

                $expiredCount++;
                $seats = (int)$exp['seats_requested'];
                release_waitlist_hold($pdo, $eventId, $seats);
                $releasedSeats += $seats;
            }

            $pdo->commit();

            if ($releasedSeats > 0) {
                $releasedByEvent[$eventId] = ($releasedByEvent[$eventId] ?? 0) + $releasedSeats;
            }
        }
    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('expire_waitlist_offers error: ' . $e->getMessage());
    }

    $promotedCount = 0;
    foreach ($releasedByEvent as $eventId => $seats) {
        $promotedCount += offer_seats_to_waitlist((int)$eventId, (int)$seats);
    }

    return ['expired' => $expiredCount, 'promoted' => $promotedCount];
}

/**
 * Resequence FIFO positions after a member leaves (FR-WAIT-001)
 *
 * @param int $eventId
 */
function resequence_waitlist(int $eventId): void
{
    $pdo = get_db_connection();
    if (!$pdo) return;

    try {
        $rows = $pdo->prepare("
            SELECT entry_id FROM waitlist
            WHERE event_id = :eid AND status IN ('waiting', 'offered')
            ORDER BY position ASC, created_at ASC
        ");
        $rows->execute([':eid' => $eventId]);
        $entries = $rows->fetchAll(\PDO::FETCH_COLUMN);

        $upd = $pdo->prepare("UPDATE waitlist SET position = :pos WHERE entry_id = :id");
        foreach ($entries as $newPos => $entryId) {
            $upd->execute([':pos' => $newPos + 1, ':id' => $entryId]);
        }
    } catch (\PDOException $e) {
        error_log('resequence_waitlist error: ' . $e->getMessage());
    }
}

/**
 * Get all active waitlist entries for a student (FR-WAIT-001, FR-WAIT-002)
 *
 * @param int $userId
 * @return array
 */
function get_student_waitlist(int $userId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return []; // No DB — return empty waitlist
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                w.entry_id, w.position, w.seats_requested, w.status,
                w.offer_expires_at, w.created_at,
                e.event_id, e.title AS event_title, e.category, e.venue,
                e.start_date, e.price, e.seats_available
            FROM waitlist w
            JOIN events e ON w.event_id = e.event_id
            WHERE w.user_id = :uid AND w.status IN ('waiting', 'offered')
            ORDER BY w.created_at DESC
        ");
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    } catch (\PDOException $e) {
        error_log('get_student_waitlist error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Get all waitlist entries for an event (Organizer view) (FR-WAIT-001)
 *
 * @param int $eventId
 * @return array
 */
function get_event_waitlist(int $eventId): array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                w.entry_id, w.position, w.seats_requested, w.status,
                w.offer_expires_at, w.created_at,
                u.user_id, u.name AS student_name, u.email AS student_email
            FROM waitlist w
            JOIN users u ON w.user_id = u.user_id
            WHERE w.event_id = :eid AND w.status IN ('waiting', 'offered')
            ORDER BY w.position ASC
        ");
        $stmt->execute([':eid' => $eventId]);
        return $stmt->fetchAll();
    } catch (\PDOException $e) {
        error_log('get_event_waitlist error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Check if a user is on the waitlist for a given event
 *
 * @param int $userId
 * @param int $eventId
 * @return array|null  Waitlist entry or null
 */
function get_waitlist_entry(int $userId, int $eventId): ?array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT entry_id, position, seats_requested, status, offer_expires_at, created_at
            FROM waitlist
            WHERE user_id = :uid AND event_id = :eid AND status IN ('waiting', 'offered')
            LIMIT 1
        ");
        $stmt->execute([':uid' => $userId, ':eid' => $eventId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (\PDOException $e) {
        error_log('get_waitlist_entry error: ' . $e->getMessage());
        return null;
    }
}

// ============================================================
// MOCK FALLBACKS (local UI preview only; never used for state changes)
// ============================================================

function get_mock_student_waitlist(): array
{
    return [
        [
            'entry_id'        => 1,
            'position'        => 2,
            'seats_requested' => 1,
            'status'          => 'waiting',
            'offer_expires_at'=> null,
            'created_at'      => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'event_id'        => 6,
            'event_title'     => 'Photography Workshop',
            'category'        => 'Workshop',
            'venue'           => 'Room 305, Arts Building',
            'start_date'      => date('Y-m-d H:i:s', strtotime('+5 days')),
            'price'           => 750.00,
            'seats_available' => 0
        ],
        [
            'entry_id'        => 2,
            'position'        => 1,
            'seats_requested' => 2,
            'status'          => 'offered',
            'offer_expires_at'=> date('Y-m-d H:i:s', strtotime('+18 minutes')),
            'created_at'      => date('Y-m-d H:i:s', strtotime('-2 hours')),
            'event_id'        => 5,
            'event_title'     => 'Hackathon: Code for Change',
            'category'        => 'Tech',
            'venue'           => 'Innovation Hub',
            'start_date'      => date('Y-m-d H:i:s', strtotime('+10 days')),
            'price'           => 1000.00,
            'seats_available' => 0
        ]
    ];
}
