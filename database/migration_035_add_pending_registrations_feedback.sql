-- Migration 035: pending sign-ups, account IP addresses, site feedback and updates.
-- Requires 034.

-- New email/password sign-ups wait here until the email link is opened;
-- only then is a users row created. Unverified rows are removed after 48 hours.
CREATE TABLE IF NOT EXISTS pending_registrations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    token_hash CHAR(64) NULL,
    token_expires_at DATETIME NULL,
    registration_ip VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    send_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_sent_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verified_at DATETIME NULL,
    user_id INT UNSIGNED NULL,
    UNIQUE KEY uq_pending_email (email),
    UNIQUE KEY uq_pending_token (token_hash),
    INDEX idx_pending_created (verified_at, created_at),
    CONSTRAINT fk_pending_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
    ADD COLUMN registration_ip VARCHAR(45) NULL AFTER notify_email,
    ADD COLUMN last_login_ip VARCHAR(45) NULL AFTER registration_ip,
    ADD COLUMN last_login_at DATETIME NULL AFTER last_login_ip;

-- One rating (1 to 5) and optional comment per user about the website.
CREATE TABLE IF NOT EXISTS site_reviews (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    rating TINYINT UNSIGNED NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment VARCHAR(500) NULL,
    hidden_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_site_reviews_user (user_id),
    INDEX idx_site_reviews_visible (hidden_at, updated_at),
    CONSTRAINT fk_site_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- News and release notes posted by administrators, shown to everyone.
CREATE TABLE IF NOT EXISTS site_updates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    body VARCHAR(2000) NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_site_updates_created (created_at),
    CONSTRAINT fk_site_updates_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
