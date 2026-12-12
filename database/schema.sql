-- ============================================================================
-- DEE MESSAGING - Complete MySQL / MariaDB Database Schema
-- Compatible with MySQL 8.0+ and MariaDB 10.4+
-- Charset: utf8mb4 (full Unicode + Emoji support)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. users
-- Case-sensitive 5-character alphanumeric user_code enforced via utf8mb4_bin
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    google_id VARCHAR(128) NOT NULL,
    user_code VARCHAR(5) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    email VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    status ENUM('active', 'suspended', 'banned') NOT NULL DEFAULT 'active',
    suspension_reason VARCHAR(500) NULL,
    suspended_until DATETIME NULL,
    is_online TINYINT(1) NOT NULL DEFAULT 0,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_google_id (google_id),
    UNIQUE KEY uq_users_user_code (user_code),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_status (status),
    KEY idx_users_online (is_online),
    KEY idx_users_display_name (display_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. user_profiles
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_profiles (
    user_id BIGINT UNSIGNED NOT NULL,
    avatar_path VARCHAR(255) NULL,
    google_avatar_url VARCHAR(500) NULL,
    bio VARCHAR(300) NOT NULL DEFAULT 'Hey there! I am using DEE MESSAGING.',
    status_message VARCHAR(120) NOT NULL DEFAULT '',
    theme_mode ENUM('light', 'dark', 'system') NOT NULL DEFAULT 'dark',
    show_last_seen TINYINT(1) NOT NULL DEFAULT 1,
    show_read_receipts TINYINT(1) NOT NULL DEFAULT 1,
    chat_lock_enabled TINYINT(1) NOT NULL DEFAULT 0,
    chat_lock_pin_hash VARCHAR(255) NULL,
    chat_lock_recovery_hash VARCHAR(255) NULL,
    chat_lock_failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    chat_lock_locked_until DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_profiles_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. devices
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    device_fingerprint VARCHAR(64) NOT NULL,
    device_name VARCHAR(150) NOT NULL,
    device_type ENUM('mobile', 'tablet', 'desktop', 'unknown') NOT NULL DEFAULT 'unknown',
    browser VARCHAR(100) NOT NULL DEFAULT 'Unknown',
    os VARCHAR(100) NOT NULL DEFAULT 'Unknown',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    country VARCHAR(100) NULL,
    country_code VARCHAR(8) NULL,
    continent VARCHAR(64) NULL,
    continent_code VARCHAR(8) NULL,
    asn VARCHAR(32) NULL,
    as_name VARCHAR(200) NULL,
    as_domain VARCHAR(150) NULL,
    location_updated_at DATETIME NULL,
    user_agent VARCHAR(500) NOT NULL DEFAULT '',
    is_banned TINYINT(1) NOT NULL DEFAULT 0,
    ban_reason VARCHAR(500) NULL,
    banned_at DATETIME NULL,
    last_active_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_devices_user_fp (user_id, device_fingerprint),
    KEY idx_devices_fp_banned (device_fingerprint, is_banned),
    KEY idx_devices_banned (is_banned),
    KEY idx_devices_last_active (last_active_at),
    KEY idx_devices_country_code (country_code),
    CONSTRAINT fk_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. user_sessions
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NOT NULL,
    session_token_hash VARCHAR(64) NOT NULL,
    ws_token_hash VARCHAR(64) NULL,
    php_session_id VARCHAR(128) NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    is_revoked TINYINT(1) NOT NULL DEFAULT 0,
    revoked_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    last_activity_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sessions_token (session_token_hash),
    KEY idx_sessions_ws_token (ws_token_hash),
    KEY idx_sessions_user_active (user_id, is_revoked, expires_at),
    KEY idx_sessions_device (device_id),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_sessions_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. conversations
-- Supports both 1-on-1 private chats and multi-user groups
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    type ENUM('private', 'group') NOT NULL DEFAULT 'private',
    direct_pair_key VARCHAR(64) NULL,
    name VARCHAR(100) NULL,
    description VARCHAR(300) NULL,
    group_avatar_path VARCHAR(255) NULL,
    invite_code VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NULL,
    last_message_id BIGINT UNSIGNED NULL,
    last_message_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_conversations_pair (direct_pair_key),
    UNIQUE KEY uq_conversations_invite_code (invite_code),
    KEY idx_conversations_last_msg_at (last_message_at),
    KEY idx_conversations_group_discover (type, is_public, name),
    CONSTRAINT fk_conversations_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. conversation_members
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conversation_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('owner', 'admin', 'member') NOT NULL DEFAULT 'member',
    unread_count INT UNSIGNED NOT NULL DEFAULT 0,
    is_muted TINYINT(1) NOT NULL DEFAULT 0,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    last_read_message_id BIGINT UNSIGNED NULL,
    joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_conv_member (conversation_id, user_id),
    KEY idx_conv_members_user (user_id),
    CONSTRAINT fk_cm_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_cm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. stickers
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS stickers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    pack_name VARCHAR(60) NOT NULL DEFAULT 'DEE Originals',
    slug VARCHAR(60) NOT NULL,
    title VARCHAR(80) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    is_animated TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stickers_slug (slug),
    KEY idx_stickers_active (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. messages
-- Automatic 3-day expiration tracked via created_at and expires_at
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,
    reply_to_message_id BIGINT UNSIGNED NULL,
    sticker_id INT UNSIGNED NULL,
    message_type ENUM('text', 'image', 'video', 'file', 'voice', 'sticker', 'call', 'system') NOT NULL DEFAULT 'text',
    body TEXT NULL,
    status ENUM('sent', 'delivered', 'read') NOT NULL DEFAULT 'sent',
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL,
    deleted_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_messages_conv_created (conversation_id, created_at),
    KEY idx_messages_sender (sender_id),
    KEY idx_messages_expires (expires_at),
    KEY idx_messages_reply (reply_to_message_id),
    CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_reply FOREIGN KEY (reply_to_message_id) REFERENCES messages (id) ON DELETE SET NULL,
    CONSTRAINT fk_messages_sticker FOREIGN KEY (sticker_id) REFERENCES stickers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. message_attachments
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS message_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    message_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL,
    storage_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    duration_seconds INT UNSIGNED NULL,
    width INT UNSIGNED NULL,
    height INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attachments_message (message_id),
    CONSTRAINT fk_attachments_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. message_reactions
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS message_reactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    emoji VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reaction_msg_user (message_id, user_id),
    KEY idx_reactions_message (message_id),
    CONSTRAINT fk_reactions_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT fk_reactions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. message_reads
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS message_reads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    delivered_at DATETIME NULL,
    read_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_read_msg_user (message_id, user_id),
    KEY idx_reads_user (user_id),
    CONSTRAINT fk_reads_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT fk_reads_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. admin_users
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(60) NOT NULL,
    email VARCHAR(255) NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('super_admin', 'moderator', 'support') NOT NULL DEFAULT 'moderator',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    last_login_ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admin_username (username),
    UNIQUE KEY uq_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. message_reports
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS message_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_id BIGINT UNSIGNED NOT NULL,
    reported_user_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    conversation_id BIGINT UNSIGNED NULL,
    reason VARCHAR(120) NOT NULL,
    details TEXT NULL,
    status ENUM('pending', 'reviewed', 'action_taken', 'dismissed') NOT NULL DEFAULT 'pending',
    admin_notes TEXT NULL,
    reviewed_by INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reports_status (status, created_at),
    KEY idx_reports_reported_user (reported_user_id),
    CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_reports_reported FOREIGN KEY (reported_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_reports_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE SET NULL,
    CONSTRAINT fk_reports_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE SET NULL,
    CONSTRAINT fk_reports_admin FOREIGN KEY (reviewed_by) REFERENCES admin_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. calls
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS calls (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    call_uuid VARCHAR(36) NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    caller_id BIGINT UNSIGNED NOT NULL,
    callee_id BIGINT UNSIGNED NOT NULL,
    call_type ENUM('voice', 'video') NOT NULL DEFAULT 'voice',
    status ENUM('ringing', 'ongoing', 'ended', 'rejected', 'missed', 'busy', 'failed') NOT NULL DEFAULT 'ringing',
    started_at DATETIME NULL,
    ended_at DATETIME NULL,
    duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_calls_uuid (call_uuid),
    KEY idx_calls_conv (conversation_id, created_at),
    KEY idx_calls_caller (caller_id),
    KEY idx_calls_callee (callee_id),
    CONSTRAINT fk_calls_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_calls_caller FOREIGN KEY (caller_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_calls_callee FOREIGN KEY (callee_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 15. call_participants
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS call_participants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    call_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('caller', 'callee') NOT NULL,
    joined_at DATETIME NULL,
    left_at DATETIME NULL,
    is_muted TINYINT(1) NOT NULL DEFAULT 0,
    is_camera_off TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_call_participant (call_id, user_id),
    CONSTRAINT fk_cp_call FOREIGN KEY (call_id) REFERENCES calls (id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16. verification_badges
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS verification_badges (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(50) NOT NULL,
    name VARCHAR(80) NOT NULL,
    tag_label VARCHAR(40) NOT NULL,
    color_hex VARCHAR(16) NOT NULL DEFAULT '#0A84FF',
    icon_name VARCHAR(40) NOT NULL DEFAULT 'badge-check',
    description VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_badges_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 17. user_badges
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_badges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    badge_id INT UNSIGNED NOT NULL,
    assigned_by INT UNSIGNED NULL,
    note VARCHAR(255) NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_badge (user_id, badge_id),
    KEY idx_user_badges_user (user_id),
    CONSTRAINT fk_ub_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ub_badge FOREIGN KEY (badge_id) REFERENCES verification_badges (id) ON DELETE CASCADE,
    CONSTRAINT fk_ub_admin FOREIGN KEY (assigned_by) REFERENCES admin_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 18. blocked_users
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS blocked_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    blocker_id BIGINT UNSIGNED NOT NULL,
    blocked_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_blocked_pair (blocker_id, blocked_id),
    KEY idx_blocked_target (blocked_id),
    CONSTRAINT fk_blocked_blocker FOREIGN KEY (blocker_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_blocked_blocked FOREIGN KEY (blocked_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 19. locked_chats
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS locked_chats (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    conversation_id BIGINT UNSIGNED NOT NULL,
    lock_pin_hash VARCHAR(255) NULL,
    locked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_locked_chat (user_id, conversation_id),
    KEY idx_locked_user (user_id),
    CONSTRAINT fk_locked_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_locked_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 20. admin_actions
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_actions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id INT UNSIGNED NOT NULL,
    action_type VARCHAR(80) NOT NULL,
    target_type VARCHAR(50) NOT NULL,
    target_id VARCHAR(64) NOT NULL,
    description VARCHAR(500) NOT NULL,
    metadata_json TEXT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_admin_actions_admin (admin_id, created_at),
    KEY idx_admin_actions_type (action_type, created_at),
    CONSTRAINT fk_admin_actions_admin FOREIGN KEY (admin_id) REFERENCES admin_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 21. notifications
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    body VARCHAR(500) NOT NULL,
    is_masked TINYINT(1) NOT NULL DEFAULT 0,
    reference_type VARCHAR(50) NULL,
    reference_id BIGINT UNSIGNED NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, is_read, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Supporting Tables: app_settings & rate_limits
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(80) NOT NULL,
    setting_value VARCHAR(500) NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    CONSTRAINT fk_settings_admin FOREIGN KEY (updated_by) REFERENCES admin_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    rate_key VARCHAR(128) NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 1,
    window_start INT UNSIGNED NOT NULL,
    PRIMARY KEY (rate_key),
    KEY idx_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 22. device_login_locations
-- Approximate IP-based country/network sign-in history (admin security only)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS device_login_locations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NULL,
    session_id BIGINT UNSIGNED NULL,
    ip_address VARCHAR(45) NOT NULL,
    country VARCHAR(100) NULL,
    country_code VARCHAR(8) NULL,
    continent VARCHAR(64) NULL,
    continent_code VARCHAR(8) NULL,
    asn VARCHAR(32) NULL,
    as_name VARCHAR(200) NULL,
    as_domain VARCHAR(150) NULL,
    lookup_status ENUM('ok', 'private_ip', 'not_configured', 'rate_limited', 'failed') NOT NULL DEFAULT 'ok',
    login_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_dll_user_login (user_id, login_at),
    KEY idx_dll_device_seen (device_id, last_seen_at),
    KEY idx_dll_session (session_id),
    KEY idx_dll_country_login (country_code, login_at),
    KEY idx_dll_ip (ip_address),
    KEY idx_dll_last_seen (last_seen_at),
    CONSTRAINT fk_dll_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_dll_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE SET NULL,
    CONSTRAINT fk_dll_session FOREIGN KEY (session_id) REFERENCES user_sessions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 23. ip_location_cache
-- Backend cache for IPinfo Lite API responses to avoid redundant HTTP calls
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ip_location_cache (
    ip_address VARCHAR(45) NOT NULL,
    country VARCHAR(100) NULL,
    country_code VARCHAR(8) NULL,
    continent VARCHAR(64) NULL,
    continent_code VARCHAR(8) NULL,
    asn VARCHAR(32) NULL,
    as_name VARCHAR(200) NULL,
    as_domain VARCHAR(150) NULL,
    lookup_status ENUM('ok', 'private_ip', 'rate_limited', 'failed') NOT NULL DEFAULT 'ok',
    fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (ip_address),
    KEY idx_ip_cache_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
