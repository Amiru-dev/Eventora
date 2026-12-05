-- ============================================================
-- Eventora Seed Data
-- Initial administrator, test accounts and sample events
--
-- This script is idempotent: it can be re-run against an existing
-- installation without duplicating users, profiles, events or promos.
-- Existing passwords and usage counters are intentionally preserved.
-- For local/demo environments only; do not seed demo accounts in production.
-- ============================================================

USE `eventora`;

SET NAMES utf8mb4;

-- ============================================================
-- 1. SEED ACCOUNTS
-- FR-AUTH-006: Admin accounts are seeded, not self-registered
-- Passwords: Admin@123 / Student@123 / Organizer@123 (PHP password_hash)
-- ============================================================
INSERT INTO `users` (`name`, `email`, `password_hash`, `role`, `is_active`) VALUES
('System Administrator', 'admin@eventora.com', '$2y$10$9Ros91R8bSaWVSay3BJfre0nq.dBaKcQk9JP8MFyqgae57oyg6Kai', 'admin', 1),
('Test Student', 'student@eventora.com', '$2y$10$csFV3ujJljTjozCkqJ4u/O6VnGYjq4YNmrKCzYXuFET3TYrIxgrxK', 'student', 1),
('Test Organizer', 'organizer@eventora.com', '$2y$10$ZU2yGdYkEqqjFs/6L4x3tu0K0PjgwN9VMHTS3ikBgNVxSmtZxL1Uq', 'organizer', 1)
ON DUPLICATE KEY UPDATE `user_id` = `user_id`;

-- ============================================================
-- 2. SEED ORGANIZER PROFILE (Pre-approved)
-- Resolve IDs dynamically so this works regardless of AUTO_INCREMENT state.
-- ============================================================
SET @admin_id            = (SELECT `user_id` FROM `users` WHERE `email` = 'admin@eventora.com' LIMIT 1);
SET @organizer_user_id   = (SELECT `user_id` FROM `users` WHERE `email` = 'organizer@eventora.com' LIMIT 1);

INSERT INTO `organizer_profiles`
    (`user_id`, `bio`, `phone`, `organization`, `approval_status`, `approved_by`, `decided_at`)
SELECT
    @organizer_user_id,
    'Official university club event organizer.',
    '+94771234567',
    'NIIBS Tech Club',
    'approved',
    @admin_id,
    NOW()
WHERE @organizer_user_id IS NOT NULL
ON DUPLICATE KEY UPDATE `profile_id` = `profile_id`;

SET @organizer_profile_id = (
    SELECT `profile_id` FROM `organizer_profiles`
    WHERE `user_id` = @organizer_user_id LIMIT 1
);

-- ============================================================
-- 3. SAMPLE EVENT CATEGORIES (via sample events)
-- Categories: Workshop, Seminar, Social, Sports, Cultural, Tech
-- Each event is inserted only when no event with the same title exists.
-- ============================================================
INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'Introduction to Web Development',
       'Learn the basics of HTML, CSS and JavaScript in this hands-on workshop. Suitable for beginners with no prior coding experience.',
       'Workshop', 'Lab 201, IT Building',
       DATE_ADD(NOW(), INTERVAL 7 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY) + INTERVAL 3 HOUR,
       500.00, 40, 40, 'published', @admin_id, NOW(), 1, 5
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'Introduction to Web Development');

INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'AI and Machine Learning Seminar',
       'An introductory seminar on artificial intelligence and machine learning concepts, featuring guest speakers from the industry.',
       'Seminar', 'Main Auditorium',
       DATE_ADD(NOW(), INTERVAL 14 DAY), DATE_ADD(NOW(), INTERVAL 14 DAY) + INTERVAL 2 HOUR,
       0.00, 200, 200, 'published', @admin_id, NOW(), 0, 10
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'AI and Machine Learning Seminar');

INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'Inter-Faculty Cricket Tournament',
       'Annual inter-faculty cricket tournament. Register your team and compete for the championship trophy.',
       'Sports', 'University Cricket Ground',
       DATE_ADD(NOW(), INTERVAL 21 DAY), DATE_ADD(NOW(), INTERVAL 23 DAY),
       300.00, 100, 100, 'published', @admin_id, NOW(), 1, 10
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'Inter-Faculty Cricket Tournament');

INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'Cultural Night 2025',
       'Celebrate diversity with performances, food stalls and cultural exhibitions from students across all faculties.',
       'Cultural', 'University Grounds',
       DATE_ADD(NOW(), INTERVAL 30 DAY), DATE_ADD(NOW(), INTERVAL 30 DAY) + INTERVAL 5 HOUR,
       200.00, 500, 500, 'published', @admin_id, NOW(), 1, 10
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'Cultural Night 2025');

INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'Hackathon: Code for Change',
       'A 24-hour hackathon where teams build solutions for real-world community problems. Prizes for top 3 teams.',
       'Tech', 'Innovation Hub',
       DATE_ADD(NOW(), INTERVAL 10 DAY), DATE_ADD(NOW(), INTERVAL 11 DAY),
       1000.00, 60, 60, 'published', @admin_id, NOW(), 1, 4
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'Hackathon: Code for Change');

INSERT INTO `events`
    (`organizer_id`, `title`, `description`, `category`, `venue`, `start_date`, `end_date`,
     `price`, `capacity`, `seats_available`, `status`, `approved_by`, `approved_at`,
     `waitlist_enabled`, `max_per_student`)
SELECT @organizer_profile_id, 'Photography Workshop',
       'Master the art of photography with professional photographer guidance. Bring your own camera or smartphone.',
       'Workshop', 'Room 305, Arts Building',
       DATE_ADD(NOW(), INTERVAL 5 DAY), DATE_ADD(NOW(), INTERVAL 5 DAY) + INTERVAL 4 HOUR,
       750.00, 25, 25, 'published', @admin_id, NOW(), 0, 2
WHERE @organizer_profile_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM `events` WHERE `title` = 'Photography Workshop');

-- ============================================================
-- 4. SAMPLE PROMO CODES
-- Re-running keeps existing usage counters intact.
-- ============================================================
INSERT INTO `promo_codes`
    (`code`, `discount_type`, `discount_value`, `min_spend`, `max_discount`,
     `total_use_limit`, `per_user_limit`, `is_active`, `valid_from`, `valid_until`, `created_by`)
VALUES
    ('WELCOME10', 'percentage', 10.00, 500.00, 200.00, 100, 1, 1, NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY), @admin_id),
    ('FLAT100', 'fixed', 100.00, 300.00, NULL, 50, 1, 1, NOW(), DATE_ADD(NOW(), INTERVAL 60 DAY), @admin_id)
ON DUPLICATE KEY UPDATE `promo_id` = `promo_id`;
