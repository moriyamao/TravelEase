-- Migration 034: an append-only audit log for administrator review (NFR-14,
-- UC-17) and automatic reminders beyond activities (FR-15): trip start,
-- booking dates and unsettled shared expenses.

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id INT UNSIGNED NULL,
    actor_role VARCHAR(20) NULL,
    action VARCHAR(50) NOT NULL,
    target_type VARCHAR(30) NULL,
    target_id INT UNSIGNED NULL,
    trip_id INT UNSIGNED NULL,
    details VARCHAR(255) NULL,
    outcome ENUM('success', 'denied', 'failed') NOT NULL DEFAULT 'success',
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_created (created_at),
    INDEX idx_audit_action (action, created_at),
    INDEX idx_audit_actor (actor_id, created_at),
    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE trip_reminders
    ADD COLUMN auto_key VARCHAR(60) NULL AFTER itinerary_item_id,
    ADD UNIQUE KEY uq_reminders_auto (user_id, auto_key);
