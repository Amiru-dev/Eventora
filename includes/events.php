<?php
/**
 * Eventora - Event Management & Approval Workflow
 * 
 * Implements:
 * - FR-EVT-006: Organizers create and edit owned events
 * - FR-EVT-007: Administrators approve, reject, publish, suspend, cancel and archive events
 * - FR-EVT-008: Record approving admin, decision timestamp and rejection reason
 * - FR-EVT-009: Reject capacity changes lower than seats already committed/held
 * - FR-EVT-010: Hide unpublished, rejected, suspended and cancelled events from public catalog
 * - FR-ORG-001 to FR-ORG-007: Multiple organizers, approval, suspension and access scoping
 * - BR-02: Seat capacity enforcement
 * - BR-06: Future approved event rules
 * - BR-14 & BR-15: Organizer ownership and admin global access
 * - UC-03: Detailed organizer and event approval lifecycle
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';

/**
 * Create a new event draft / submission by an organizer
 * FR-EVT-006, FR-ORG-003, UC-03
 * 
 * @param int $organizerProfileId
 * @param array $data
 * @return array ['success' => bool, 'error' => string|null, 'event_id' => int|null]
 */
function create_event(int $organizerProfileId, array $data): array
{
    $title           = sanitize_input($data['title'] ?? '');
    $category        = sanitize_input($data['category'] ?? '');
    $venue           = sanitize_input($data['venue'] ?? '');
    $startDate       = trim($data['start_date'] ?? '');
    $endDate         = trim($data['end_date'] ?? '');
    $price           = (float)($data['price'] ?? 0.00);
    $capacity        = (int)($data['capacity'] ?? 0);
    $maxPerStudent   = (int)($data['max_per_student'] ?? 5);
    $waitlistEnabled = !empty($data['waitlist_enabled']) ? 1 : 0;
    $description     = trim($data['description'] ?? '');
    $imageUrl        = sanitize_input($data['image_url'] ?? '');

    // Server-side validations (FR-VAL-002)
    if (mb_strlen($title) < 5) {
        return ['success' => false, 'error' => 'Event title must be at least 5 characters long.'];
    }
    if (empty($category)) {
        return ['success' => false, 'error' => 'Please select an event category.'];
    }
    if (empty($venue)) {
        return ['success' => false, 'error' => 'Campus venue is required.'];
    }
    if (empty($startDate) || empty($endDate)) {
        return ['success' => false, 'error' => 'Both start and end date/times are required.'];
    }

    $startTs = strtotime($startDate);
    $endTs   = strtotime($endDate);
    if ($startTs === false || $endTs === false) {
        return ['success' => false, 'error' => 'Invalid date format provided.'];
    }
    if ($startTs <= time()) {
        return ['success' => false, 'error' => 'Event start date/time must be in the future.'];
    }
    if ($endTs <= $startTs) {
        return ['success' => false, 'error' => 'End date/time must be after the event start time.'];
    }

    if ($price < 0.00) {
        return ['success' => false, 'error' => 'Price cannot be negative (enter 0 for free events).'];
    }
    if ($capacity < 1) {
        return ['success' => false, 'error' => 'Capacity must be at least 1 seat.'];
    }
    if ($maxPerStudent < 1 || $maxPerStudent > MAX_SEATS_PER_STUDENT) {
        $maxLimit = MAX_SEATS_PER_STUDENT;
        return ['success' => false, 'error' => "Max seats per student must be between 1 and {$maxLimit}."];
    }
    if (mb_strlen($description) < 20) {
        return ['success' => false, 'error' => 'Event description must be at least 20 characters long.'];
    }

    try {
        $pdo = getDBConnection();

        // Verify organizer is approved before creating publishable event (BR-14)
        $orgCheck = $pdo->prepare("SELECT approval_status FROM organizer_profiles WHERE profile_id = :id LIMIT 1");
        $orgCheck->execute([':id' => $organizerProfileId]);
        $org = $orgCheck->fetch();

        if (!$org || $org['approval_status'] !== 'approved') {
            return ['success' => false, 'error' => 'Organizer profile is not approved to submit events.'];
        }

        // Initially submitted with 'pending_approval' status (UC-03 Step 2)
        $sql = "
            INSERT INTO events (
                organizer_id, title, description, category, venue,
                start_date, end_date, price, capacity, seats_available,
                status, waitlist_enabled, max_per_student, image_url, created_at
            ) VALUES (
                :organizer_id, :title, :description, :category, :venue,
                :start_date, :end_date, :price, :capacity, :seats_available,
                'pending_approval', :waitlist_enabled, :max_per_student, :image_url, NOW()
            )
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':organizer_id'     => $organizerProfileId,
            ':title'            => $title,
            ':description'      => $description,
            ':category'         => $category,
            ':venue'            => $venue,
            ':start_date'       => $startDate,
            ':end_date'         => $endDate,
            ':price'            => round($price, 2),
            ':capacity'         => $capacity,
            ':seats_available'  => $capacity, // Initially all seats are open
            ':waitlist_enabled' => $waitlistEnabled,
            ':max_per_student'  => $maxPerStudent,
            ':image_url'        => $imageUrl
        ]);

        $eventId = (int)$pdo->lastInsertId();
        return ['success' => true, 'error' => null, 'event_id' => $eventId];

    } catch (PDOException $e) {
        error_log("Event creation error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Database error while saving event. Please try again.'];
    }
}

/**
 * Update an existing event with capacity enforcement and ownership checks
 * FR-EVT-006, FR-EVT-009, FR-AUTH-007, BR-02
 * 
 * @param int $eventId
 * @param int $organizerProfileId
 * @param array $data
 * @param bool $isAdmin
 * @return array ['success' => bool, 'error' => string|null]
 */
function update_event(int $eventId, int $organizerProfileId, array $data, bool $isAdmin = false): array
{
    try {
        $pdo = getDBConnection();

        // 1. Fetch current event details
        $stmt = $pdo->prepare("SELECT * FROM events WHERE event_id = :id LIMIT 1");
        $stmt->execute([':id' => $eventId]);
        $current = $stmt->fetch();

        if (!$current) {
            return ['success' => false, 'error' => 'Event not found.'];
        }

        // Ownership enforcement (FR-AUTH-007, BR-15)
        if (!$isAdmin && (int)$current['organizer_id'] !== $organizerProfileId) {
            return ['success' => false, 'error' => 'Access denied: You can only edit your own events.'];
        }

        // Defense in depth: a suspended/rejected organizer must not be able to
        // edit events even if a stale session somehow reaches this point. The
        // primary guard is the session revalidation in current_user(), which
        // revokes suspended organizers before they can load the edit form.
        if (!$isAdmin && $organizerProfileId > 0) {
            $apStmt = $pdo->prepare("SELECT approval_status FROM organizer_profiles WHERE profile_id = :pid LIMIT 1");
            $apStmt->execute([':pid' => $organizerProfileId]);
            if ($apStmt->fetchColumn() !== 'approved') {
                return ['success' => false, 'error' => 'Your organizer account is not approved to manage events.'];
            }
        }

        $newCapacity = isset($data['capacity']) ? (int)$data['capacity'] : (int)$current['capacity'];

        // 2. Capacity change is validated again under the event row lock just
        //    before the update, so a concurrent booking cannot be lost.

        $title           = sanitize_input($data['title'] ?? $current['title']);
        $category        = sanitize_input($data['category'] ?? $current['category']);
        $venue           = sanitize_input($data['venue'] ?? $current['venue']);
        $startDate       = trim($data['start_date'] ?? $current['start_date']);
        $endDate         = trim($data['end_date'] ?? $current['end_date']);
        $price           = isset($data['price']) ? round((float)$data['price'], 2) : (float)$current['price'];
        $maxPerStudent   = isset($data['max_per_student']) ? (int)$data['max_per_student'] : (int)$current['max_per_student'];
        $waitlistEnabled = isset($data['waitlist_enabled']) ? (!empty($data['waitlist_enabled']) ? 1 : 0) : (int)$current['waitlist_enabled'];
        $description     = trim($data['description'] ?? $current['description']);
        $imageUrl        = isset($data['image_url']) ? sanitize_input($data['image_url']) : $current['image_url'];

        // Server-side validation (FR-VAL-002)
        if (mb_strlen($title) < 5) {
            return ['success' => false, 'error' => 'Event title must be at least 5 characters long.'];
        }
        if (empty($category)) {
            return ['success' => false, 'error' => 'Please select an event category.'];
        }
        if (empty($venue)) {
            return ['success' => false, 'error' => 'Campus venue is required.'];
        }
        $startTs = strtotime($startDate);
        $endTs   = strtotime($endDate);
        if ($startTs === false || $endTs === false) {
            return ['success' => false, 'error' => 'Invalid date format provided.'];
        }
        if ($startTs <= time()) {
            return ['success' => false, 'error' => 'Event start date/time must be in the future.'];
        }
        if ($endTs <= $startTs) {
            return ['success' => false, 'error' => 'End date/time must be after the event start time.'];
        }
        if ($price < 0.00) {
            return ['success' => false, 'error' => 'Price cannot be negative (enter 0 for free events).'];
        }
        if ($newCapacity < 1) {
            return ['success' => false, 'error' => 'Capacity must be at least 1 seat.'];
        }
        if ($maxPerStudent < 1 || $maxPerStudent > MAX_SEATS_PER_STUDENT) {
            $maxLimit = MAX_SEATS_PER_STUDENT;
            return ['success' => false, 'error' => "Max seats per student must be between 1 and {$maxLimit}."];
        }
        if (mb_strlen($description) < 20) {
            return ['success' => false, 'error' => 'Event description must be at least 20 characters long.'];
        }

        // When organizer edits a published or rejected/draft event, submit/return to 'pending_approval' (UC-03)
        $newStatus = $current['status'];
        $rejectionReason = $current['rejection_reason'];
        if (!$isAdmin && in_array($current['status'], ['published', 'draft'], true)) {
            $newStatus = 'pending_approval';
            $rejectionReason = null;
        }

        // 3. Lock the event row, recompute committed inventory from live
        //    bookings + held waitlist offers, then update atomically.
        $pdo->beginTransaction();

        $lockStmt = $pdo->prepare("SELECT capacity FROM events WHERE event_id = :id LIMIT 1 FOR UPDATE");
        $lockStmt->execute([':id' => $eventId]);
        $lockedCapacity = $lockStmt->fetchColumn();

        if ($lockedCapacity === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Event not found.'];
        }

        $bookedStmt = $pdo->prepare("
            SELECT COALESCE(SUM(seats), 0) FROM bookings
            WHERE event_id = :eid AND status IN ('confirmed', 'pending_payment')
        ");
        $bookedStmt->execute([':eid' => $eventId]);
        $committedBookings = (int)$bookedStmt->fetchColumn();

        $heldStmt = $pdo->prepare("
            SELECT COALESCE(SUM(seats_requested), 0) FROM waitlist
            WHERE event_id = :eid AND status = 'offered'
        ");
        $heldStmt->execute([':eid' => $eventId]);
        $heldOfferSeats = (int)$heldStmt->fetchColumn();

        $committedSeats = $committedBookings + $heldOfferSeats;
        if ($newCapacity < $committedSeats) {
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => "Cannot reduce capacity to {$newCapacity}. There are already {$committedSeats} seats committed or reserved by students."
            ];
        }

        $newSeatsAvailable = $newCapacity - $committedSeats;

        $updateSql = "
            UPDATE events SET
                title = :title,
                category = :category,
                venue = :venue,
                start_date = :start_date,
                end_date = :end_date,
                price = :price,
                capacity = :capacity,
                seats_available = :seats_available,
                max_per_student = :max_per_student,
                waitlist_enabled = :waitlist_enabled,
                description = :description,
                image_url = :image_url,
                status = :status,
                rejection_reason = :rejection_reason,
                updated_at = NOW()
            WHERE event_id = :event_id
        ";
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute([
            ':title'            => $title,
            ':category'         => $category,
            ':venue'            => $venue,
            ':start_date'       => $startDate,
            ':end_date'         => $endDate,
            ':price'            => $price,
            ':capacity'         => $newCapacity,
            ':seats_available'  => $newSeatsAvailable,
            ':max_per_student'  => $maxPerStudent,
            ':waitlist_enabled' => $waitlistEnabled,
            ':description'      => $description,
            ':image_url'        => $imageUrl,
            ':status'           => $newStatus,
            ':rejection_reason' => $rejectionReason,
            ':event_id'         => $eventId
        ]);

        $pdo->commit();

        return ['success' => true, 'error' => null];

    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Event update error: " . $e->getMessage());
        return ['success' => false, 'error' => 'Database error during event update.'];
    }
}

/**
 * Retrieve organizer profile by user ID
 *
 * @param int $userId
 * @return array|null
 */
function get_organizer_profile(int $userId): ?array
{
    $pdo = get_db_connection();
    if (!$pdo) {
        // Demo fallback is only safe in a local environment; production must
        // fail closed rather than grant an arbitrary organizer profile.
        if (!app_is_local()) {
            return null;
        }
        return [
            'profile_id'        => 1,
            'user_id'           => $userId,
            'organization'      => 'NIIBS Tech Club',
            'organization_name' => 'NIIBS Tech Club',
            'approval_status'   => 'approved'
        ];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT op.*, op.organization AS organization_name, u.name AS user_name, u.email AS user_email
            FROM organizer_profiles op
            JOIN users u ON op.user_id = u.user_id
            WHERE op.user_id = :uid
            LIMIT 1
        ");
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (PDOException $e) {
        error_log('get_organizer_profile error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Retrieve single event by ID with organizer metadata
 * 
 * @param int $eventId
 * @param bool $publishedOnly
 * @return array|null
 */
function get_event_by_id(int $eventId, bool $publishedOnly = false): ?array
{
    try {
        $pdo = getDBConnection();
        $sql = "
            SELECT e.*, op.organization as organizer_name, op.bio as organizer_bio, u.name as organizer_contact
            FROM events e
            LEFT JOIN organizer_profiles op ON e.organizer_id = op.profile_id
            LEFT JOIN users u ON op.user_id = u.user_id
            WHERE e.event_id = :id
        ";
        if ($publishedOnly) {
            $sql .= " AND e.status = 'published'";
        }
        $sql .= " LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $eventId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Recalculate an event's sellable inventory from authoritative state.
 *
 * seats_available = capacity - active bookings - seats held by waitlist offers.
 * Must be called while holding (or immediately after acquiring) the event row
 * lock inside a transaction.
 *
 * @param int $eventId
 * @return bool
 */
function recalculate_event_availability(int $eventId): bool
{
    $pdo = get_db_connection();
    if (!$pdo) {
        return false;
    }

    $ownsTransaction = !$pdo->inTransaction();

    try {
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        $evtStmt = $pdo->prepare("SELECT capacity FROM events WHERE event_id = :eid LIMIT 1 FOR UPDATE");
        $evtStmt->execute([':eid' => $eventId]);
        $capacity = $evtStmt->fetchColumn();

        if ($capacity === false) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            return false;
        }

        $bookedStmt = $pdo->prepare("
            SELECT COALESCE(SUM(seats), 0) FROM bookings
            WHERE event_id = :eid AND status IN ('confirmed', 'pending_payment')
        ");
        $bookedStmt->execute([':eid' => $eventId]);
        $booked = (int)$bookedStmt->fetchColumn();

        $heldStmt = $pdo->prepare("
            SELECT COALESCE(SUM(seats_requested), 0) FROM waitlist
            WHERE event_id = :eid AND status = 'offered'
        ");
        $heldStmt->execute([':eid' => $eventId]);
        $held = (int)$heldStmt->fetchColumn();

        $available = max(0, (int)$capacity - $booked - $held);

        $upd = $pdo->prepare("UPDATE events SET seats_available = :avail, updated_at = NOW() WHERE event_id = :eid");
        $upd->execute([':avail' => $available, ':eid' => $eventId]);

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return true;
    } catch (\PDOException $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('recalculate_event_availability error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Get all events belonging to a specific organizer
 * FR-ORG-005
 * 
 * @param int $organizerProfileId
 * @return array
 */
function get_events_by_organizer(int $organizerProfileId): array
{
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            SELECT * FROM events
            WHERE organizer_id = :org_id
            ORDER BY created_at DESC
        ");
        $stmt->execute([':org_id' => $organizerProfileId]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Get all events for administrator management
 * FR-EVT-007
 * 
 * @param string|null $statusFilter
 * @return array
 */
function get_all_events_admin(?string $statusFilter = null): array
{
    try {
        $pdo = getDBConnection();
        $sql = "
            SELECT e.*, op.organization as organizer_name, u.name as admin_approver_name
            FROM events e
            LEFT JOIN organizer_profiles op ON e.organizer_id = op.profile_id
            LEFT JOIN users u ON e.approved_by = u.user_id
        ";
        if ($statusFilter && $statusFilter !== 'all') {
            $sql .= " WHERE e.status = :status";
        }
        $sql .= " ORDER BY e.created_at DESC";

        $stmt = $pdo->prepare($sql);
        if ($statusFilter && $statusFilter !== 'all') {
            $stmt->execute([':status' => $statusFilter]);
        } else {
            $stmt->execute();
        }
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Administrator approves event and publishes it
 * FR-EVT-007, FR-EVT-008, UC-03
 * 
 * @param int $eventId
 * @param int $adminUserId
 * @return bool
 */
function admin_approve_event(int $eventId, int $adminUserId): bool
{
    try {
        $pdo = getDBConnection();
        $pdo->beginTransaction();

        // Lock the event so approval cannot race with a booking or capacity edit.
        $lockStmt = $pdo->prepare("SELECT event_id, start_date FROM events WHERE event_id = :event_id LIMIT 1 FOR UPDATE");
        $lockStmt->execute([':event_id' => $eventId]);
        $eventToApprove = $lockStmt->fetch();
        if (!$eventToApprove) {
            $pdo->rollBack();
            return false;
        }

        // Never publish an event whose start date has already passed.
        if (strtotime((string)$eventToApprove['start_date']) <= time()) {
            $pdo->rollBack();
            return false;
        }

        $stmt = $pdo->prepare("
            UPDATE events SET
                status = 'published',
                approved_by = :admin_id,
                approved_at = NOW(),
                rejection_reason = NULL
            WHERE event_id = :event_id
        ");
        $stmt->execute([
            ':admin_id' => $adminUserId,
            ':event_id' => $eventId
        ]);
        $ok = $stmt->rowCount() > 0;

        // Approval (re)publishes the event: rebuild sellable inventory from
        // live bookings and waitlist holds before exposing it to students.
        // Roll back rather than publish with stale inventory.
        if ($ok && !recalculate_event_availability($eventId)) {
            $pdo->rollBack();
            return false;
        }

        $pdo->commit();

        if ($ok) {
            log_audit_action($adminUserId, 'event.approved', 'event', $eventId);
        }

        // Dispatch event approval notification (FR-MAIL-004)
        if ($ok && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                send_event_approval_email($eventId, 'published');
            } catch (\Throwable $me) {
                error_log('Event approval email error: ' . $me->getMessage());
            }
        }

        // Capacity may have expanded while the event waited for re-approval;
        // give the FIFO waitlist first refusal on any newly open seats.
        if ($ok && file_exists(__DIR__ . '/waitlist.php')) {
            $event = get_event_by_id($eventId);
            if ($event
                && (int)($event['waitlist_enabled'] ?? 0) === 1
                && (int)($event['seats_available'] ?? 0) > 0
            ) {
                require_once __DIR__ . '/waitlist.php';
                if (function_exists('offer_seats_to_waitlist')) {
                    offer_seats_to_waitlist($eventId, (int)$event['seats_available']);
                }
            }
        }

        return $ok;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Administrator rejects event with reason
 * FR-EVT-007, FR-EVT-008, UC-03
 * 
 * @param int $eventId
 * @param int $adminUserId
 * @param string $rejectionReason
 * @return bool
 */
function admin_reject_event(int $eventId, int $adminUserId, string $rejectionReason): bool
{
    try {
        $pdo = getDBConnection();
        $pdo->beginTransaction();

        // Lock the event row so a booking cannot slip in between the active
        // reservation check and the status change.
        $lockStmt = $pdo->prepare("SELECT event_id FROM events WHERE event_id = :event_id LIMIT 1 FOR UPDATE");
        $lockStmt->execute([':event_id' => $eventId]);
        if ($lockStmt->fetchColumn() === false) {
            $pdo->rollBack();
            return false;
        }

        // Never strand paid/held bookings by returning an event that has
        // active reservations to draft. Administrators should suspend/cancel
        // such an event instead.
        $activeStmt = $pdo->prepare("
            SELECT COUNT(*) FROM bookings
            WHERE event_id = :event_id AND status IN ('confirmed', 'pending_payment')
        ");
        $activeStmt->execute([':event_id' => $eventId]);
        if ((int)$activeStmt->fetchColumn() > 0) {
            $pdo->rollBack();
            error_log("admin_reject_event blocked: event {$eventId} has active bookings.");
            return false;
        }

        $stmt = $pdo->prepare("
            UPDATE events SET
                status = 'draft',
                approved_by = :admin_id,
                rejection_reason = :reason,
                approved_at = NOW()
            WHERE event_id = :event_id
        ");
        $stmt->execute([
            ':admin_id' => $adminUserId,
            ':reason'   => sanitize_input($rejectionReason),
            ':event_id' => $eventId
        ]);
        $ok = $stmt->rowCount() > 0;

        $pdo->commit();

        if ($ok) {
            log_audit_action($adminUserId, 'event.rejected', 'event', $eventId, ['reason' => $rejectionReason]);
        }

        // Dispatch event rejection notification (FR-MAIL-004)
        if ($ok && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                send_event_approval_email($eventId, 'rejected', $rejectionReason);
            } catch (\Throwable $me) {
                error_log('Event rejection email error: ' . $me->getMessage());
            }
        }

        return $ok;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Administrator updates event status (suspend, cancel, archive)
 * FR-EVT-007
 * 
 * @param int $eventId
 * @param string $status
 * @param int $adminUserId
 * @return bool
 */
function admin_set_event_status(int $eventId, string $status, int $adminUserId): bool
{
    $validStatuses = ['published', 'suspended', 'cancelled', 'archived', 'draft'];
    if (!in_array($status, $validStatuses, true)) {
        return false;
    }

    $releasedSeats = 0;
    $cancelledPending = 0;
    $cancelledConfirmed = 0;

    try {
        $pdo = getDBConnection();
        $pdo->beginTransaction();

        $evtStmt = $pdo->prepare("SELECT * FROM events WHERE event_id = :event_id LIMIT 1 FOR UPDATE");
        $evtStmt->execute([':event_id' => $eventId]);
        $event = $evtStmt->fetch();

        if (!$event) {
            $pdo->rollBack();
            return false;
        }

        // Publishing a past event would make it invisible to the public API and
        // unbookable. Only guard a real transition into the published state.
        if ($status === 'published'
            && $event['status'] !== 'published'
            && strtotime((string)$event['start_date']) <= time()
        ) {
            $pdo->rollBack();
            return false;
        }

        $stmt = $pdo->prepare("
            UPDATE events SET
                status = :status,
                updated_at = NOW()
            WHERE event_id = :event_id
        ");
        $stmt->execute([
            ':status'   => $status,
            ':event_id' => $eventId
        ]);

        $closingStatuses = ['suspended', 'cancelled', 'archived'];

        if (in_array($status, $closingStatuses, true)) {
            // 1. Release temporary holds: a closed/suspended event must not keep
            //    students' pending-payment seats locked or payment attempts alive.
            $pendingStmt = $pdo->prepare("
                SELECT booking_id, seats, promo_code_id
                FROM bookings
                WHERE event_id = :event_id AND status = 'pending_payment'
                FOR UPDATE
            ");
            $pendingStmt->execute([':event_id' => $eventId]);

            foreach ($pendingStmt->fetchAll() as $pending) {
                $cancel = $pdo->prepare("
                    UPDATE bookings SET status = 'cancelled', cancelled_at = NOW()
                    WHERE booking_id = :bid AND status = 'pending_payment'
                ");
                $cancel->execute([':bid' => (int)$pending['booking_id']]);

                if ($cancel->rowCount() === 0) {
                    continue;
                }

                $cancelledPending++;
                $releasedSeats += (int)$pending['seats'];

                if (!empty($pending['promo_code_id'])) {
                    $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                        ->execute([':pid' => (int)$pending['promo_code_id']]);
                }

                $pdo->prepare("
                    UPDATE payments SET status = 'cancelled', updated_at = NOW()
                    WHERE booking_id = :bid AND status = 'pending'
                ")->execute([':bid' => (int)$pending['booking_id']]);
            }

            if ($releasedSeats > 0) {
                $pdo->prepare("
                    UPDATE events SET seats_available = LEAST(capacity, seats_available + :seats)
                    WHERE event_id = :event_id
                ")->execute([':seats' => $releasedSeats, ':event_id' => $eventId]);
            }

            // 2. A cancelled event can no longer admit confirmed attendees.
            //    Queue verified payments for a manual refund and void active
            //    tickets. Archived or suspended historical bookings remain
            //    intact for reporting.
            if ($status === 'cancelled') {
                $confirmedStmt = $pdo->prepare("
                    SELECT booking_id, promo_code_id
                    FROM bookings
                    WHERE event_id = :event_id AND status = 'confirmed'
                    FOR UPDATE
                ");
                $confirmedStmt->execute([':event_id' => $eventId]);

                foreach ($confirmedStmt->fetchAll() as $confirmed) {
                    $cancel = $pdo->prepare("
                        UPDATE bookings SET status = 'cancelled', cancelled_at = NOW()
                        WHERE booking_id = :bid AND status = 'confirmed'
                    ");
                    $cancel->execute([':bid' => (int)$confirmed['booking_id']]);

                    if ($cancel->rowCount() === 0) {
                        continue;
                    }

                    $cancelledConfirmed++;

                    $pdo->prepare("
                        UPDATE payments SET status = 'refund_pending', updated_at = NOW()
                        WHERE booking_id = :bid AND status = 'success'
                    ")->execute([':bid' => (int)$confirmed['booking_id']]);

                    if (!empty($confirmed['promo_code_id'])) {
                        $pdo->prepare("UPDATE promo_codes SET times_used = GREATEST(0, times_used - 1) WHERE promo_id = :pid AND times_used > 0")
                            ->execute([':pid' => (int)$confirmed['promo_code_id']]);
                    }
                }

                $pdo->prepare("
                    UPDATE tickets SET status = 'cancelled'
                    WHERE event_id = :event_id AND status = 'active'
                ")->execute([':event_id' => $eventId]);
            }
        }

        // Republishing must rebuild available inventory from live bookings
        // plus seats currently held by waitlist offers while still in the
        // transaction, so no student sees stale capacity.
        if ($status === 'published' && !recalculate_event_availability($eventId)) {
            $pdo->rollBack();
            return false;
        }

        $pdo->commit();

        log_audit_action($adminUserId, 'event.status_changed', 'event', $eventId, [
            'status'              => $status,
            'cancelled_pending'   => $cancelledPending,
            'cancelled_confirmed' => $cancelledConfirmed,
            'seats_released'      => $releasedSeats
        ]);

        // If the event is republished with open capacity, let the FIFO queue
        // fill it. (The offer path itself rechecks event status/timing.)
        if ($status === 'published') {
            $freshEvent = get_event_by_id($eventId);
            if ($freshEvent
                && (int)($freshEvent['waitlist_enabled'] ?? 0) === 1
                && (int)($freshEvent['seats_available'] ?? 0) > 0
            ) {
                if (file_exists(__DIR__ . '/waitlist.php')) {
                    require_once __DIR__ . '/waitlist.php';
                    if (function_exists('offer_seats_to_waitlist')) {
                        offer_seats_to_waitlist($eventId, (int)$freshEvent['seats_available']);
                    }
                }
            }
        }

        return true;
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_set_event_status error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Retrieve all organizer profiles for administrator review
 * FR-ORG-001, FR-ORG-002
 * 
 * @param string|null $statusFilter
 * @return array
 */
function get_all_organizers(?string $statusFilter = null): array
{
    try {
        $pdo = getDBConnection();
        $sql = "
            SELECT op.*, u.name as user_name, u.email as user_email, u.is_active,
                   admin_u.name as approver_name
            FROM organizer_profiles op
            JOIN users u ON op.user_id = u.user_id
            LEFT JOIN users admin_u ON op.approved_by = admin_u.user_id
        ";
        if ($statusFilter && $statusFilter !== 'all') {
            $sql .= " WHERE op.approval_status = :status";
        }
        $sql .= " ORDER BY op.created_at DESC";

        $stmt = $pdo->prepare($sql);
        if ($statusFilter && $statusFilter !== 'all') {
            $stmt->execute([':status' => $statusFilter]);
        } else {
            $stmt->execute();
        }
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Administrator approves organizer account
 * FR-AUTH-004, FR-ORG-002
 * 
 * @param int $profileId
 * @param int $adminUserId
 * @return bool
 */
function admin_approve_organizer(int $profileId, int $adminUserId): bool
{
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            UPDATE organizer_profiles SET
                approval_status = 'approved',
                approved_by = :admin_id,
                decided_at = NOW(),
                rejection_reason = NULL
            WHERE profile_id = :id
        ");
        $stmt->execute([
            ':admin_id' => $adminUserId,
            ':id'       => $profileId
        ]);
        $ok = $stmt->rowCount() > 0;

        if ($ok) {
            log_audit_action($adminUserId, 'organizer.approved', 'organizer_profile', $profileId);
        }

        // Dispatch organizer approval notification (FR-MAIL-004)
        if ($ok && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                $uidStmt = $pdo->prepare("SELECT user_id FROM organizer_profiles WHERE profile_id = :id");
                $uidStmt->execute([':id' => $profileId]);
                $uid = (int)$uidStmt->fetchColumn();
                if ($uid > 0) {
                    send_organizer_approval_email($uid, 'approved');
                }
            } catch (\Throwable $me) {
                error_log('Organizer approval email error: ' . $me->getMessage());
            }
        }

        return $ok;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Administrator rejects organizer account
 * FR-ORG-002
 * 
 * @param int $profileId
 * @param int $adminUserId
 * @param string $reason
 * @return bool
 */
function admin_reject_organizer(int $profileId, int $adminUserId, string $reason): bool
{
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            UPDATE organizer_profiles SET
                approval_status = 'rejected',
                approved_by = :admin_id,
                rejection_reason = :reason,
                decided_at = NOW()
            WHERE profile_id = :id
        ");
        $stmt->execute([
            ':admin_id' => $adminUserId,
            ':reason'   => sanitize_input($reason),
            ':id'       => $profileId
        ]);
        $ok = $stmt->rowCount() > 0;

        if ($ok) {
            log_audit_action($adminUserId, 'organizer.rejected', 'organizer_profile', $profileId, ['reason' => $reason]);
        }

        // Dispatch organizer rejection notification (FR-MAIL-004)
        if ($ok && file_exists(__DIR__ . '/mailer.php')) {
            require_once __DIR__ . '/mailer.php';
            try {
                $uidStmt = $pdo->prepare("SELECT user_id FROM organizer_profiles WHERE profile_id = :id");
                $uidStmt->execute([':id' => $profileId]);
                $uid = (int)$uidStmt->fetchColumn();
                if ($uid > 0) {
                    send_organizer_approval_email($uid, 'rejected', $reason);
                }
            } catch (\Throwable $me) {
                error_log('Organizer rejection email error: ' . $me->getMessage());
            }
        }

        return $ok;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Administrator suspends organizer account (FR-ORG-006)
 * 
 * @param int $profileId
 * @return bool
 */
function admin_suspend_organizer(int $profileId): bool
{
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            UPDATE organizer_profiles SET
                approval_status = 'suspended'
            WHERE profile_id = :id
        ");
        $stmt->execute([':id' => $profileId]);
        $ok = $stmt->rowCount() > 0;
        if ($ok) {
            log_audit_action(null, 'organizer.suspended', 'organizer_profile', $profileId);
        }
        return $ok;
    } catch (PDOException $e) {
        return false;
    }
}
