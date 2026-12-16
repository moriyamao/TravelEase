-- Migration 036: a plan is either a trip or an event.
-- Requires 035.
--
-- Events (birthdays, weddings, reunions, company outings) use the same
-- planner; only the wording changes: Schedule instead of Itinerary,
-- Checklist instead of Packing, Guests instead of Travelers and Venue
-- instead of Destination. Existing rows stay trips.
ALTER TABLE trips
    ADD COLUMN kind ENUM('trip', 'event') NOT NULL DEFAULT 'trip' AFTER user_id;

-- Event guest list. Guests do not need an account: each has a private RSVP
-- link whose secret is stored only as a SHA-256 hash (token_hash). Making a
-- new link replaces the old one. party_size is how many the invitation covers (the guest
-- and companions); attending is how many the guest says are coming.
CREATE TABLE IF NOT EXISTS event_guests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trip_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    party_size TINYINT UNSIGNED NOT NULL DEFAULT 1,
    attending TINYINT UNSIGNED NULL,
    rsvp ENUM('pending', 'going', 'maybe', 'declined') NOT NULL DEFAULT 'pending',
    guest_note VARCHAR(300) NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    responded_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_event_guests_token (token_hash),
    INDEX idx_event_guests_trip (trip_id, name),
    CONSTRAINT fk_event_guests_trip FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
    CONSTRAINT fk_event_guests_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
