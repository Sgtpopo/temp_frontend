-- ============================================================
-- PUP-SPOT LOST & FOUND DATABASE SCHEMA
-- PostgreSQL | grp05_lostandfounddb
--
-- Run this script first, then the necessary-data script.
-- ============================================================

-- 1. CATEGORIES
CREATE TABLE categories (
    category_id SERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL
);

-- 2. LOCATIONS
CREATE TABLE locations (
    location_id SERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL UNIQUE
);

-- 3. USERS (student accounts)
CREATE TABLE users (
    user_id SERIAL PRIMARY KEY,
    full_name VARCHAR(150) NOT NULL,
    student_number VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(150),
    phone_number VARCHAR(50),
    default_contact_pref VARCHAR(10) NOT NULL DEFAULT 'email'
        CHECK (default_contact_pref IN ('email', 'sms')),
    password VARCHAR(255) NOT NULL,
    registration_status VARCHAR(20) NOT NULL DEFAULT 'pending'
        CHECK (registration_status IN ('pending', 'approved', 'rejected')),
    reviewed_by INT,
    reviewed_at TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT chk_users_contact
    CHECK (email IS NOT NULL OR phone_number IS NOT NULL)
);

-- 4. ADMINS
CREATE TABLE admins (
    admin_id SERIAL PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,
    role VARCHAR(50) NOT NULL DEFAULT 'admin'
        CHECK (role IN ('admin', 'ac_reviewer', 'super_admin')),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE users
ADD CONSTRAINT fk_users_reviewed_by
FOREIGN KEY (reviewed_by) REFERENCES admins(admin_id) ON DELETE SET NULL;

-- 5. STUDENT ID IMAGES (one uploaded ID per student account)
CREATE TABLE student_id_images (
    student_id_image_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL UNIQUE REFERENCES users(user_id) ON DELETE CASCADE,
    storage_key VARCHAR(100) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 6. ITEMS (found items)
CREATE TABLE items (
    item_id SERIAL PRIMARY KEY,
    category_id INT REFERENCES categories(category_id) ON DELETE SET NULL,
    location_id INT REFERENCES locations(location_id) ON DELETE SET NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    date_found DATE,
    time_found TIME,
    status VARCHAR(50) DEFAULT 'unclaimed'
        CHECK (status IN ('unclaimed', 'claimed', 'archived')),
    logged_by INT REFERENCES admins(admin_id) ON DELETE SET NULL,
    submitted_by VARCHAR(150),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 7. LOST_REPORTS
CREATE TABLE lost_reports (
    lost_report_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    category_id INT REFERENCES categories(category_id) ON DELETE SET NULL,
    location_id INT REFERENCES locations(location_id) ON DELETE SET NULL,
    report_code VARCHAR(50) UNIQUE NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    date_lost DATE,
    time_lost TIME,
    status VARCHAR(50) DEFAULT 'active'
        CHECK (status IN ('active', 'resolved', 'cancelled')),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 8. CLAIMS
CREATE TABLE claims (
    claim_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    item_id INT REFERENCES items(item_id) ON DELETE CASCADE,
    claim_code VARCHAR(50) UNIQUE NOT NULL,
    status VARCHAR(50) DEFAULT 'pending'
        CHECK (status IN ('pending', 'approved', 'rejected')),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT REFERENCES admins(admin_id) ON DELETE SET NULL,
    reviewed_at TIMESTAMP
);

-- 9. CLAIM_EVIDENCE
-- question_id values are defined in the application code.
CREATE TABLE claim_evidence (
    evidence_id SERIAL PRIMARY KEY,
    claim_id INT NOT NULL REFERENCES claims(claim_id) ON DELETE CASCADE,
    question_id INT NOT NULL CHECK (question_id BETWEEN 1 AND 6),
    answer TEXT,

    CONSTRAINT uq_claim_evidence_question
    UNIQUE (claim_id, question_id)
);

-- 10. CLAIM_EVIDENCE_IMAGES
CREATE TABLE claim_evidence_images (
    ev_image_id SERIAL PRIMARY KEY,
    evidence_id INT NOT NULL REFERENCES claim_evidence(evidence_id) ON DELETE CASCADE,
    storage_key VARCHAR(100) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 11. POTENTIAL_MATCHES
-- semantic_score is the final matching score produced by the
-- PHP matching service.
CREATE TABLE potential_matches (
    match_id SERIAL PRIMARY KEY,
    report_id INT NOT NULL REFERENCES lost_reports(lost_report_id) ON DELETE CASCADE,
    item_id INT NOT NULL REFERENCES items(item_id) ON DELETE CASCADE,
    semantic_score NUMERIC(5, 2) NOT NULL DEFAULT 0
        CHECK (semantic_score >= 0 AND semantic_score <= 100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT uq_potential_matches_report_item
    UNIQUE (report_id, item_id)
);

-- 12. ITEM_IMAGES
CREATE TABLE item_images (
    item_image_id SERIAL PRIMARY KEY,
    item_id INT NOT NULL REFERENCES items(item_id) ON DELETE CASCADE,
    storage_key VARCHAR(100) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 13. LOST_REPORT_IMAGES
CREATE TABLE lost_report_images (
    lost_report_image_id SERIAL PRIMARY KEY,
    report_id INT NOT NULL REFERENCES lost_reports(lost_report_id) ON DELETE CASCADE,
    storage_key VARCHAR(100) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 14. CLAIM_IMAGES
CREATE TABLE claim_images (
    claim_image_id SERIAL PRIMARY KEY,
    claim_id INT NOT NULL REFERENCES claims(claim_id) ON DELETE CASCADE,
    storage_key VARCHAR(100) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 15. SETTINGS
CREATE TABLE settings (
    settings_id SERIAL PRIMARY KEY,
    settings_key VARCHAR(100) UNIQUE NOT NULL,
    settings_val TEXT,
    updated_by INT REFERENCES admins(admin_id) ON DELETE SET NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 16. NOTIFICATIONS
CREATE TABLE notifications (
    notification_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    description TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(20) NOT NULL DEFAULT 'unread'
        CHECK (status IN ('unread', 'read'))
);

-- 17. PASSWORD_RESET_TOKENS
-- Only the SHA-256 hash of a reset code is stored. Rows are single-use and
-- expire, and a new request removes any older unused codes for that user.
CREATE TABLE password_reset_tokens (
    password_reset_token_id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    token_hash VARCHAR(64) NOT NULL UNIQUE,
    expires_at TIMESTAMP NOT NULL,
    used_at TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Helpful lookup indexes.
CREATE INDEX idx_items_category ON items(category_id);
CREATE INDEX idx_items_location ON items(location_id);
CREATE INDEX idx_items_status ON items(status);
CREATE INDEX idx_users_registration_status ON users(registration_status);
CREATE INDEX idx_lost_reports_user ON lost_reports(user_id);
CREATE INDEX idx_lost_reports_status ON lost_reports(status);
CREATE INDEX idx_claims_user ON claims(user_id);
CREATE INDEX idx_claims_status ON claims(status);
CREATE INDEX idx_claim_evidence_claim ON claim_evidence(claim_id);
CREATE INDEX idx_notifications_user ON notifications(user_id);
CREATE INDEX idx_notifications_status ON notifications(status);
CREATE INDEX idx_password_reset_tokens_user ON password_reset_tokens(user_id);
CREATE INDEX idx_password_reset_tokens_expires ON password_reset_tokens(expires_at);

-- Controlled resubmission for rejected registrations.
--
-- The public database role is not allowed to update registration_status,
-- reviewed_by, or reviewed_at directly. This SECURITY DEFINER function gives
-- it one narrow, auditable operation: reset a rejected account to pending.
CREATE OR REPLACE FUNCTION resubmit_registration(
    p_user_id INT,
    p_full_name TEXT,
    p_student_number TEXT,
    p_email TEXT,
    p_phone_number TEXT,
    p_default_contact_pref TEXT,
    p_password TEXT
) RETURNS BOOLEAN
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public
AS $$
DECLARE
    updated_rows INT;
BEGIN
    UPDATE users
    SET full_name = p_full_name,
        student_number = p_student_number,
        email = p_email,
        phone_number = p_phone_number,
        default_contact_pref = p_default_contact_pref,
        password = p_password,
        registration_status = 'pending',
        reviewed_by = NULL,
        reviewed_at = NULL
    WHERE user_id = p_user_id
      AND registration_status = 'rejected';

    GET DIAGNOSTICS updated_rows = ROW_COUNT;
    RETURN updated_rows > 0;
END;
$$;
