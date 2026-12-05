-- ============================================================
-- PUP-SPOT APPLICATION ROLES (SAMPLE)
--
-- Run this script as a PostgreSQL administrator.
-- Replace both placeholder passwords before running it.
-- ============================================================

-- ADMIN API ROLE
CREATE ROLE lostandfound_app WITH LOGIN PASSWORD 'enter_your_password_here';

DO $$
BEGIN
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), 'lostandfound_app');
END $$;

GRANT USAGE ON SCHEMA public TO lostandfound_app;

GRANT SELECT, INSERT, UPDATE, DELETE
ON ALL TABLES IN SCHEMA public
TO lostandfound_app;

GRANT USAGE, SELECT
ON ALL SEQUENCES IN SCHEMA public
TO lostandfound_app;

-- PUBLIC API ROLE
CREATE ROLE lostandfound_public WITH LOGIN PASSWORD 'enter_your_password_here';

DO $$
BEGIN
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), 'lostandfound_public');
END $$;

GRANT USAGE ON SCHEMA public
TO lostandfound_public;

-- Public browsing, account data, and claim data.
GRANT SELECT ON TABLE
    categories,
    locations,
    items,
    item_images,
    users,
    lost_reports,
    lost_report_images,
    claims,
    claim_images,
    claim_evidence,
    claim_evidence_images,
    potential_matches,
    notifications,
    settings,
    password_reset_tokens
TO lostandfound_public;

-- Public submissions.
GRANT INSERT ON TABLE
    users,
    student_id_images,
    lost_reports,
    lost_report_images,
    claims,
    claim_images,
    claim_evidence,
    claim_evidence_images,
    potential_matches,
    notifications,
    password_reset_tokens
TO lostandfound_public;

-- Public updates.
--
-- registration_status, reviewed_by, and reviewed_at are intentionally absent.
-- Account approval is administrative only. Rejected students resubmit through
-- the resubmit_registration() function instead.
GRANT UPDATE (full_name, student_number, email, phone_number, default_contact_pref, password)
ON TABLE users
TO lostandfound_public;

-- Public read of its own student ID image metadata. This is a column-level
-- grant, not a table-wide SELECT: the surrogate key stays private to the
-- administrative interface.
GRANT SELECT (user_id, storage_key, mime_type, created_at)
ON TABLE student_id_images
TO lostandfound_public;

GRANT UPDATE (storage_key, mime_type, created_at)
ON TABLE student_id_images
TO lostandfound_public;

-- One narrow write path for rejected registrations.
GRANT EXECUTE ON FUNCTION resubmit_registration(INT, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT)
TO lostandfound_public;

GRANT UPDATE (status)
ON TABLE lost_reports
TO lostandfound_public;

GRANT UPDATE (status)
ON TABLE notifications
TO lostandfound_public;

GRANT UPDATE (semantic_score)
ON TABLE potential_matches
TO lostandfound_public;

-- Public removal of irrelevant potential matches.
GRANT DELETE ON TABLE potential_matches
TO lostandfound_public;

-- Password reset codes are created, read, and consumed by the public API.
-- They are single-use and expire, so the public role also needs DELETE to
-- clear older codes when a new request is made.
GRANT UPDATE (used_at)
ON TABLE password_reset_tokens
TO lostandfound_public;

GRANT DELETE ON TABLE password_reset_tokens
TO lostandfound_public;

-- Sequences used by public submissions.
GRANT USAGE, SELECT ON SEQUENCE
    users_user_id_seq,
    student_id_images_student_id_image_id_seq,
    lost_reports_lost_report_id_seq,
    lost_report_images_lost_report_image_id_seq,
    claims_claim_id_seq,
    claim_images_claim_image_id_seq,
    claim_evidence_evidence_id_seq,
    claim_evidence_images_ev_image_id_seq,
    potential_matches_match_id_seq,
    notifications_notification_id_seq,
    password_reset_tokens_password_reset_token_id_seq
TO lostandfound_public;
