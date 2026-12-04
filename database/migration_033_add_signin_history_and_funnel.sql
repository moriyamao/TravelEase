-- Migration 033: sign-in history (with cached IP locations) and daily funnel counts.
-- Sign-in events are kept for 90 days and cached locations for 30 days.

CREATE TABLE IF NOT EXISTS login_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    method ENUM('password', 'google') NOT NULL,
    outcome ENUM('success', 'wrong_password', 'unverified') NOT NULL,
    ip_address VARCHAR(45) NULL,
    ip_verified TINYINT(1) NOT NULL DEFAULT 0,
    user_agent VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_events_user (user_id, created_at),
    INDEX idx_login_events_created (created_at),
    CONSTRAINT fk_login_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ip_locations (
    ip_address VARCHAR(45) NOT NULL PRIMARY KEY,
    city VARCHAR(100) NULL,
    region VARCHAR(100) NULL,
    country VARCHAR(100) NULL,
    country_code CHAR(2) NULL,
    looked_up_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip_locations_looked_up (looked_up_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS funnel_daily (
    day DATE NOT NULL,
    event ENUM('landing_view', 'demo_view', 'signup', 'email_verified', 'first_trip') NOT NULL,
    count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
