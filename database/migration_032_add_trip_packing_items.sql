-- Migration 032: a shared packing checklist per trip.

CREATE TABLE IF NOT EXISTS trip_packing_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trip_id INT UNSIGNED NOT NULL,
    label VARCHAR(120) NOT NULL,
    assignee_id INT UNSIGNED NULL,
    packed_at TIMESTAMP NULL,
    packed_by INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_packing_trip (trip_id),
    CONSTRAINT fk_packing_trip FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
    CONSTRAINT fk_packing_assignee FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_packing_packed_by FOREIGN KEY (packed_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_packing_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
