-- Private Telegram-compatible backend — schema v2 (MySQL 8.4 / MariaDB 10.6+ compatible)
-- Mirrors the Telegram Bot API 10.5 data model. Convention:
--   messages.id        = internal auto-increment PK
--   messages.message_id = per-chat Telegram message id (UNIQUE with chat_id)
--   chats.id           = Telegram signed chat id (private = peer user id, supergroup/channel = -100...)
--   tables like message_reactions / pinned_messages / polls reference messages.id (internal)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- =====================================================
-- Users & sessions
-- =====================================================
CREATE TABLE IF NOT EXISTS users (
    id BIGINT NOT NULL PRIMARY KEY,
    username VARCHAR(64) NULL,
    phone VARCHAR(32) NULL,
    first_name VARCHAR(255) NOT NULL DEFAULT '',
    last_name VARCHAR(255) NULL,
    password_hash VARCHAR(255) NULL,
    avatar_file_id VARCHAR(128) NULL,
    bio TEXT NULL,
    is_bot TINYINT(1) NOT NULL DEFAULT 0,
    is_premium TINYINT(1) NOT NULL DEFAULT 0,
    language_code VARCHAR(16) NULL DEFAULT 'en',
    added_to_attachment_menu TINYINT(1) NOT NULL DEFAULT 0,
    can_join_groups TINYINT(1) NOT NULL DEFAULT 1,
    can_read_all_group_messages TINYINT(1) NOT NULL DEFAULT 0,
    supports_inline_queries TINYINT(1) NOT NULL DEFAULT 0,
    can_connect_to_business TINYINT(1) NOT NULL DEFAULT 0,
    has_main_web_app TINYINT(1) NOT NULL DEFAULT 0,
    emoji_status_custom_emoji_id VARCHAR(64) NULL,
    emoji_status_expiration_date INT NULL,
    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    is_scam TINYINT(1) NOT NULL DEFAULT 0,
    is_fake TINYINT(1) NOT NULL DEFAULT 0,
    star_balance BIGINT NOT NULL DEFAULT 0,
    extra JSON NULL,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_phone (phone),
    KEY idx_users_is_bot (is_bot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    token VARCHAR(128) NOT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sessions_token (token),
    KEY idx_sessions_user (user_id),
    KEY idx_sessions_expires (expires_at),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Chats, members, permissions, join requests
-- =====================================================
CREATE TABLE IF NOT EXISTS chats (
    id BIGINT NOT NULL PRIMARY KEY,
    type ENUM('private', 'group', 'supergroup', 'channel') NOT NULL DEFAULT 'private',
    title VARCHAR(255) NULL,
    username VARCHAR(64) NULL,
    first_name VARCHAR(255) NULL,
    last_name VARCHAR(255) NULL,
    description TEXT NULL,
    photo_file_id VARCHAR(128) NULL,
    photo JSON NULL,
    is_forum TINYINT(1) NOT NULL DEFAULT 0,
    is_direct_messages TINYINT(1) NOT NULL DEFAULT 0,
    member_count INT UNSIGNED NOT NULL DEFAULT 0,
    next_message_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
    owner_id BIGINT NULL,
    invite_link VARCHAR(128) NULL,
    sticker_set_name VARCHAR(128) NULL,
    accent_color_id INT NOT NULL DEFAULT 0,
    max_reaction_count INT NOT NULL DEFAULT 11,
    accepted_gift_types JSON NULL,
    permissions JSON NULL,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chats_username (username),
    KEY idx_chats_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    status ENUM('creator', 'administrator', 'member', 'restricted', 'left', 'kicked') NOT NULL DEFAULT 'member',
    role VARCHAR(20) NOT NULL DEFAULT 'member',
    custom_title VARCHAR(64) NULL,
    tag VARCHAR(64) NULL,
    permissions JSON NULL,
    until_date INT NULL,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
    is_sender_chat TINYINT(1) NOT NULL DEFAULT 0,
    is_member TINYINT(1) NOT NULL DEFAULT 1,
    last_read_message_id BIGINT NULL,
    joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_chat_member (chat_id, user_id),
    KEY idx_cm_user (user_id),
    KEY idx_cm_chat (chat_id),
    KEY idx_cm_status (chat_id, status),
    CONSTRAINT fk_cm_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_join_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    user_chat_id BIGINT NULL,
    date INT NOT NULL DEFAULT 0,
    bio TEXT NULL,
    invite_link VARCHAR(512) NULL,
    status ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_join_request (chat_id, user_id),
    KEY idx_jr_chat (chat_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_permissions (
    chat_id BIGINT NOT NULL PRIMARY KEY,
    can_send_messages TINYINT(1) NOT NULL DEFAULT 1,
    can_send_audios TINYINT(1) NOT NULL DEFAULT 1,
    can_send_documents TINYINT(1) NOT NULL DEFAULT 1,
    can_send_photos TINYINT(1) NOT NULL DEFAULT 1,
    can_send_videos TINYINT(1) NOT NULL DEFAULT 1,
    can_send_video_notes TINYINT(1) NOT NULL DEFAULT 1,
    can_send_voice_notes TINYINT(1) NOT NULL DEFAULT 1,
    can_send_polls TINYINT(1) NOT NULL DEFAULT 1,
    can_send_other_messages TINYINT(1) NOT NULL DEFAULT 1,
    can_add_web_page_previews TINYINT(1) NOT NULL DEFAULT 1,
    can_react_to_messages TINYINT(1) NOT NULL DEFAULT 1,
    can_edit_tag TINYINT(1) NOT NULL DEFAULT 0,
    can_change_info TINYINT(1) NOT NULL DEFAULT 0,
    can_invite_users TINYINT(1) NOT NULL DEFAULT 1,
    can_pin_messages TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_topics TINYINT(1) NOT NULL DEFAULT 0,
    can_send_media TINYINT(1) NOT NULL DEFAULT 1,
    can_send_other TINYINT(1) NOT NULL DEFAULT 1,
    can_add_members TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_cp_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Messages
-- =====================================================
CREATE TABLE IF NOT EXISTS messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT NULL,
    sender_chat_id BIGINT NULL,
    date INT NOT NULL DEFAULT 0,
    business_connection_id VARCHAR(128) NULL,
    message_thread_id BIGINT NULL,
    direct_messages_topic_id BIGINT NULL,
    reply_to_message_id BIGINT NULL,
    reply_parameters JSON NULL,
    media_group_id VARCHAR(64) NULL,
    content_type VARCHAR(32) NOT NULL DEFAULT 'text',
    text MEDIUMTEXT NULL,
    caption MEDIUMTEXT NULL,
    content_data JSON NULL,
    entities JSON NULL,
    caption_entities JSON NULL,
    reply_markup JSON NULL,
    link_preview_options JSON NULL,
    edit_date INT NULL,
    is_topic_message TINYINT(1) NOT NULL DEFAULT 0,
    is_automatic_forward TINYINT(1) NOT NULL DEFAULT 0,
    has_protected_content TINYINT(1) NOT NULL DEFAULT 0,
    has_media_spoiler TINYINT(1) NOT NULL DEFAULT 0,
    show_caption_above_media TINYINT(1) NOT NULL DEFAULT 0,
    author_signature VARCHAR(255) NULL,
    via_bot_id BIGINT NULL,
    sender_boost_count INT NULL,
    sender_business_bot_id BIGINT NULL,
    forward_origin JSON NULL,
    quote JSON NULL,
    external_reply JSON NULL,
    reply_to_story JSON NULL,
    effect_id VARCHAR(128) NULL,
    ephemeral_message_id BIGINT NULL,
    is_paid_post TINYINT(1) NOT NULL DEFAULT 0,
    paid_star_count INT NULL,
    sender_tag VARCHAR(64) NULL,
    extra JSON NULL,
    views INT UNSIGNED NOT NULL DEFAULT 0,
    is_protected TINYINT(1) NOT NULL DEFAULT 0,
    is_ephemeral TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_msg_chat_message (chat_id, message_id),
    KEY idx_msg_chat (chat_id, message_id),
    KEY idx_msg_sender (sender_id),
    KEY idx_msg_media_group (media_group_id),
    KEY idx_msg_created (created_at),
    FULLTEXT KEY ft_msg_text (text),
    CONSTRAINT fk_msg_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ephemeral_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    ephemeral_message_id BIGINT UNSIGNED NOT NULL,
    receiver_user_id BIGINT NULL,
    callback_query_id VARCHAR(128) NULL,
    content_type VARCHAR(32) NOT NULL DEFAULT 'text',
    text MEDIUMTEXT NULL,
    caption MEDIUMTEXT NULL,
    content_data JSON NULL,
    entities JSON NULL,
    caption_entities JSON NULL,
    reply_markup JSON NULL,
    link_preview_options JSON NULL,
    payload JSON NULL,
    deleted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ephemeral (chat_id, ephemeral_message_id),
    KEY idx_ephemeral_receiver (receiver_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS media (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_bot_id BIGINT NULL,
    user_id BIGINT NULL,
    file_id VARCHAR(128) NOT NULL,
    file_unique_id VARCHAR(64) NOT NULL,
    media_type VARCHAR(32) NULL,
    file_path VARCHAR(512) NULL,
    file_name VARCHAR(255) NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    mime_type VARCHAR(128) NULL,
    width INT UNSIGNED NULL,
    height INT UNSIGNED NULL,
    duration INT UNSIGNED NULL,
    performer VARCHAR(255) NULL,
    title VARCHAR(255) NULL,
    thumb_file_id VARCHAR(128) NULL,
    thumbnail JSON NULL,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_media_file_id (file_id),
    KEY idx_media_unique (file_unique_id),
    KEY idx_media_user (user_id),
    KEY idx_media_bot (owner_bot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_reactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    chat_id BIGINT NULL,
    user_id BIGINT NULL,
    actor_chat_id BIGINT NULL,
    reactions JSON NULL,
    is_big TINYINT(1) NOT NULL DEFAULT 0,
    date INT NOT NULL DEFAULT 0,
    UNIQUE KEY uk_reaction (message_id, user_id, actor_chat_id),
    KEY idx_reactions_msg (message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pinned_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    pinned_by BIGINT NULL,
    disable_notification TINYINT(1) NOT NULL DEFAULT 0,
    business_connection_id VARCHAR(128) NULL,
    pinned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_pinned (chat_id, message_id),
    KEY idx_pm_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Polls
-- =====================================================
CREATE TABLE IF NOT EXISTS polls (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NULL,
    chat_id BIGINT NULL,
    question TEXT NOT NULL,
    question_entities JSON NULL,
    options JSON NOT NULL,
    total_voter_count INT UNSIGNED NOT NULL DEFAULT 0,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 1,
    type ENUM('regular', 'quiz') NOT NULL DEFAULT 'regular',
    allows_multiple_answers TINYINT(1) NOT NULL DEFAULT 0,
    allows_revoting TINYINT(1) NOT NULL DEFAULT 1,
    members_only TINYINT(1) NOT NULL DEFAULT 0,
    correct_option_id INT NULL,
    correct_option_ids JSON NULL,
    explanation TEXT NULL,
    explanation_entities JSON NULL,
    explanation_media JSON NULL,
    description TEXT NULL,
    description_entities JSON NULL,
    open_period INT NULL,
    close_date INT NULL,
    country_codes JSON NULL,
    is_closed TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_polls_message (message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS poll_votes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    poll_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT NULL,
    voter_chat_id BIGINT NULL,
    option_ids JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_poll_vote (poll_id, user_id, voter_chat_id),
    KEY idx_pv_poll (poll_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Updates, webhooks, bot accounts
-- =====================================================
CREATE TABLE IF NOT EXISTS updates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    update_type VARCHAR(64) NOT NULL,
    payload JSON NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('pending', 'delivered', 'confirmed', 'dropped') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    available_at DATETIME NULL,
    delivered_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_updates_user_status (user_id, status, id),
    INDEX idx_updates_user_read (user_id, is_read),
    INDEX idx_updates_created (created_at),
    CONSTRAINT fk_updates_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhooks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    url VARCHAR(1024) NOT NULL,
    secret_token VARCHAR(128) NULL,
    allowed_updates JSON NULL,
    ip_address VARCHAR(64) NULL,
    max_connections INT UNSIGNED NOT NULL DEFAULT 40,
    has_custom_certificate TINYINT(1) NOT NULL DEFAULT 0,
    certificate TEXT NULL,
    last_error TEXT NULL,
    last_error_date INT NULL,
    last_synchronization_error_date INT NULL,
    pending_update_count INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_webhooks_user (user_id),
    CONSTRAINT fk_webhooks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    token VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    name VARCHAR(255) NOT NULL DEFAULT '',
    username VARCHAR(64) NULL,
    description TEXT NULL,
    short_description VARCHAR(120) NULL,
    about TEXT NULL,
    localized JSON NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    is_logged_out TINYINT(1) NOT NULL DEFAULT 0,
    is_closed TINYINT(1) NOT NULL DEFAULT 0,
    can_join_groups TINYINT(1) NOT NULL DEFAULT 1,
    can_read_all_group_messages TINYINT(1) NOT NULL DEFAULT 0,
    supports_inline_queries TINYINT(1) NOT NULL DEFAULT 0,
    has_main_web_app TINYINT(1) NOT NULL DEFAULT 0,
    can_connect_to_business TINYINT(1) NOT NULL DEFAULT 0,
    supports_guest_queries TINYINT(1) NOT NULL DEFAULT 0,
    needs_inline_query_location TINYINT(1) NOT NULL DEFAULT 0,
    has_topics_enabled TINYINT(1) NOT NULL DEFAULT 0,
    allows_users_to_create_topics TINYINT(1) NOT NULL DEFAULT 1,
    has_topic_sidebar TINYINT(1) NOT NULL DEFAULT 1,
    can_manage_bots TINYINT(1) NOT NULL DEFAULT 1,
    supports_join_request_queries TINYINT(1) NOT NULL DEFAULT 0,
    inline_query_placeholder VARCHAR(255) NULL,
    inline_feedback_share_denominator INT NULL,
    can_communicate_with_bots TINYINT(1) NOT NULL DEFAULT 1,
    callback_query_mode VARCHAR(32) NOT NULL DEFAULT 'default',
    star_balance BIGINT NOT NULL DEFAULT 0,
    default_admin_rights JSON NULL,
    default_admin_rights_channels JSON NULL,
    settings JSON NULL,
    menu_button JSON NULL,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_bot_token (token),
    UNIQUE KEY uq_bot_user (user_id),
    UNIQUE KEY uq_bot_username (username),
    CONSTRAINT fk_bot_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_commands (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_id BIGINT NOT NULL,
    command VARCHAR(64) NOT NULL,
    description VARCHAR(256) NOT NULL DEFAULT '',
    scope_type VARCHAR(32) NOT NULL DEFAULT 'default',
    scope_chat_id BIGINT NULL,
    scope_user_id BIGINT NULL,
    language_code VARCHAR(16) NOT NULL DEFAULT '',
    is_ephemeral TINYINT(1) NOT NULL DEFAULT 0,
    sort INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_bc_bot (bot_id),
    KEY idx_bc_scope (bot_id, scope_type, language_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_menu_buttons (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_id BIGINT NOT NULL,
    chat_id BIGINT NOT NULL DEFAULT 0,
    menu_button JSON NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_bmb (bot_id, chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Forum, stickers
-- =====================================================
CREATE TABLE IF NOT EXISTS forum_topics (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    message_thread_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL DEFAULT 'General',
    icon_color INT NOT NULL DEFAULT 7322096,
    icon_custom_emoji_id VARCHAR(64) NULL,
    is_hidden TINYINT(1) NOT NULL DEFAULT 0,
    is_closed TINYINT(1) NOT NULL DEFAULT 0,
    is_general TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ft_thread (chat_id, message_thread_id),
    KEY idx_ft_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sticker_sets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(128) NOT NULL,
    title VARCHAR(255) NOT NULL,
    sticker_type ENUM('regular', 'mask', 'custom_emoji') NOT NULL DEFAULT 'regular',
    is_animated TINYINT(1) NOT NULL DEFAULT 0,
    is_video TINYINT(1) NOT NULL DEFAULT 0,
    thumbnail_file_id VARCHAR(128) NULL,
    thumbnail JSON NULL,
    owner_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ss_name (name),
    KEY idx_ss_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stickers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    set_id BIGINT UNSIGNED NOT NULL,
    file_id VARCHAR(128) NOT NULL,
    file_unique_id VARCHAR(64) NOT NULL,
    media_id BIGINT UNSIGNED NULL,
    type ENUM('regular', 'mask', 'custom_emoji') NOT NULL DEFAULT 'regular',
    format VARCHAR(16) NOT NULL DEFAULT 'static',
    width INT UNSIGNED NOT NULL DEFAULT 512,
    height INT UNSIGNED NOT NULL DEFAULT 512,
    is_animated TINYINT(1) NOT NULL DEFAULT 0,
    is_video TINYINT(1) NOT NULL DEFAULT 0,
    emoji VARCHAR(255) NULL,
    emoji_list JSON NULL,
    keywords JSON NULL,
    mask_position JSON NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    needs_repainting TINYINT(1) NOT NULL DEFAULT 0,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_stickers_set (set_id, position),
    CONSTRAINT fk_stickers_set FOREIGN KEY (set_id) REFERENCES sticker_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Inline / callback / queries
-- =====================================================
CREATE TABLE IF NOT EXISTS inline_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NULL,
    user_id BIGINT NULL,
    bot_id BIGINT NULL,
    query TEXT NULL,
    offset_val VARCHAR(64) NULL,
    chat_type VARCHAR(32) NULL,
    location JSON NULL,
    results JSON NULL,
    cache_time INT NULL,
    is_personal TINYINT(1) NULL,
    next_offset VARCHAR(64) NULL,
    button JSON NULL,
    answered_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_iq_query (query_id),
    KEY idx_iq_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS callback_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    callback_query_id VARCHAR(128) NULL,
    user_id BIGINT NULL,
    bot_id BIGINT NULL,
    message JSON NULL,
    chat_instance VARCHAR(128) NULL,
    data TEXT NULL,
    game_short_name VARCHAR(64) NULL,
    inline_message_id VARCHAR(255) NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    UNIQUE KEY uq_cq_query (callback_query_id),
    KEY idx_cq_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS web_app_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    result JSON NULL,
    inline_message_id VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wq_query (query_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS widget_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    widget_type VARCHAR(64) NULL,
    payload JSON NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    UNIQUE KEY uq_widget_query (query_id),
    KEY idx_wq_bot (bot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS widgets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    widget_id VARCHAR(128) NULL,
    bot_id BIGINT NULL,
    chat_id BIGINT NULL,
    message_id BIGINT UNSIGNED NULL,
    is_shared TINYINT(1) NOT NULL DEFAULT 0,
    html MEDIUMTEXT NULL,
    width INT NULL,
    height INT NULL,
    public_data TEXT NULL,
    chat_data TEXT NULL,
    caption TEXT NULL,
    caption_entities JSON NULL,
    show_caption_above_media TINYINT(1) NOT NULL DEFAULT 0,
    allow_queries TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_widgets_bot (bot_id),
    KEY idx_widgets_widget (widget_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shared_widgets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    widget_id VARCHAR(128) NOT NULL,
    bot_id BIGINT NULL,
    html MEDIUMTEXT NULL,
    width INT NULL,
    height INT NULL,
    public_data TEXT NULL,
    allow_queries TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_shared_widget (widget_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_join_request_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    chat_join_request JSON NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    UNIQUE KEY uq_cjrq_query (query_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guest_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    guest_query_id VARCHAR(128) NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    chat_id BIGINT NULL,
    payload JSON NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    UNIQUE KEY uq_guest_query (guest_query_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Payments, stars, gifts, business
-- =====================================================
CREATE TABLE IF NOT EXISTS invoices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NULL,
    bot_id BIGINT NULL,
    chat_id BIGINT NULL,
    message_id BIGINT UNSIGNED NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    payload VARCHAR(128) NOT NULL,
    currency VARCHAR(10) NOT NULL DEFAULT 'XTR',
    total_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
    prices JSON NULL,
    max_tip_amount BIGINT UNSIGNED NULL,
    suggested_tip_amounts JSON NULL,
    provider_token VARCHAR(255) NULL,
    start_parameter VARCHAR(64) NULL,
    subscription_period INT NULL,
    is_paid TINYINT(1) NOT NULL DEFAULT 0,
    paid_by_user_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_inv_user (user_id),
    KEY idx_inv_bot (bot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shipping_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NOT NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    invoice_payload VARCHAR(128) NULL,
    shipping_address JSON NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ship_query (query_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pre_checkout_queries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    query_id VARCHAR(128) NOT NULL,
    bot_id BIGINT NULL,
    user_id BIGINT NULL,
    currency VARCHAR(10) NULL,
    total_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
    invoice_payload VARCHAR(128) NULL,
    shipping_option_id VARCHAR(64) NULL,
    order_info JSON NULL,
    answered TINYINT(1) NOT NULL DEFAULT 0,
    answer JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pcq_query (query_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS game_scores (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    game_short_name VARCHAR(64) NOT NULL,
    user_id BIGINT NOT NULL,
    chat_id BIGINT NOT NULL DEFAULT 0,
    message_id BIGINT NULL,
    score BIGINT UNSIGNED NOT NULL DEFAULT 0,
    forced TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_game_score (game_short_name, user_id, chat_id),
    KEY idx_gs_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invite_links (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    creator_id BIGINT NOT NULL,
    invite_link VARCHAR(512) NOT NULL,
    name VARCHAR(255) NULL,
    expire_date INT NULL,
    member_limit INT NULL,
    creates_join_request TINYINT(1) NOT NULL DEFAULT 0,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    is_revoked TINYINT(1) NOT NULL DEFAULT 0,
    pending_join_request_count INT UNSIGNED NOT NULL DEFAULT 0,
    subscription_period INT NULL,
    subscription_price INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_invite_link (invite_link),
    KEY idx_il_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS star_transactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    amount BIGINT NOT NULL DEFAULT 0,
    type VARCHAR(32) NOT NULL DEFAULT 'charge',
    source VARCHAR(64) NULL,
    receiver_id BIGINT NULL,
    description TEXT NULL,
    invoice_id BIGINT UNSIGNED NULL,
    payload JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_st_user (user_id),
    KEY idx_st_receiver (receiver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NULL,
    bot_id BIGINT NULL,
    business_connection_id VARCHAR(128) NOT NULL,
    name VARCHAR(255) NULL,
    first_name VARCHAR(255) NULL,
    last_name VARCHAR(255) NULL,
    username VARCHAR(64) NULL,
    bio TEXT NULL,
    profile_photo_file_id VARCHAR(128) NULL,
    intro TEXT NULL,
    location JSON NULL,
    opening_hours JSON NULL,
    gift_settings JSON NULL,
    rights JSON NULL,
    can_reply TINYINT(1) NOT NULL DEFAULT 1,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    star_balance BIGINT NOT NULL DEFAULT 0,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_business_connection (business_connection_id),
    KEY idx_ba_bot (bot_id),
    KEY idx_ba_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gift_id VARCHAR(64) NOT NULL,
    sticker JSON NULL,
    star_count INT UNSIGNED NOT NULL DEFAULT 0,
    upgrade_star_count INT UNSIGNED NULL,
    is_premium TINYINT(1) NOT NULL DEFAULT 0,
    has_colors TINYINT(1) NOT NULL DEFAULT 0,
    total_count INT UNSIGNED NULL,
    remaining_count INT UNSIGNED NULL,
    personal_total_count INT UNSIGNED NULL,
    personal_remaining_count INT UNSIGNED NULL,
    background JSON NULL,
    unique_gift_variant_count INT UNSIGNED NULL,
    publisher_chat_id BIGINT NULL,
    published_date INT NULL,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_gift_id (gift_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS unique_gifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gift_id VARCHAR(64) NOT NULL,
    base_name VARCHAR(128) NOT NULL,
    name VARCHAR(191) NOT NULL,
    number INT UNSIGNED NOT NULL DEFAULT 1,
    model JSON NULL,
    symbol JSON NULL,
    backdrop JSON NULL,
    is_premium TINYINT(1) NOT NULL DEFAULT 0,
    is_burned TINYINT(1) NOT NULL DEFAULT 0,
    is_from_blockchain TINYINT(1) NOT NULL DEFAULT 0,
    colors JSON NULL,
    publisher_chat_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_unique_gift_name (name),
    KEY idx_ug_gift (gift_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_gifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owned_gift_id VARCHAR(128) NULL,
    gift_id VARCHAR(64) NULL,
    owner_user_id BIGINT NULL,
    owner_chat_id BIGINT NULL,
    sender_user_id BIGINT NULL,
    sender_bot_id BIGINT NULL,
    business_connection_id VARCHAR(128) NULL,
    star_count INT UNSIGNED NOT NULL DEFAULT 0,
    gift_type VARCHAR(32) NOT NULL DEFAULT 'regular',
    sticker JSON NULL,
    text TEXT NULL,
    text_entities JSON NULL,
    is_private TINYINT(1) NOT NULL DEFAULT 0,
    is_saved TINYINT(1) NOT NULL DEFAULT 0,
    is_upgradeable TINYINT(1) NOT NULL DEFAULT 1,
    is_transferred TINYINT(1) NOT NULL DEFAULT 0,
    is_converted TINYINT(1) NOT NULL DEFAULT 0,
    unique_gift_number INT NULL,
    unique_gift JSON NULL,
    can_transfer_at INT NULL,
    can_upgrade_at INT NULL,
    can_export_at INT NULL,
    can_delete_at INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_owned_gift (owned_gift_id),
    KEY idx_ug_owner_user (owner_user_id),
    KEY idx_ug_owner_chat (owner_chat_id),
    KEY idx_ug_sender (sender_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Stories, boosts, suggested posts, managed bots
-- =====================================================
CREATE TABLE IF NOT EXISTS stories (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    story_id BIGINT UNSIGNED NULL,
    chat_id BIGINT NULL,
    business_connection_id VARCHAR(128) NULL,
    content JSON NULL,
    active_period INT NULL,
    areas JSON NULL,
    from_chat_id BIGINT NULL,
    from_story_id BIGINT NULL,
    caption TEXT NULL,
    parse_mode VARCHAR(32) NULL,
    caption_entities JSON NULL,
    date INT NULL,
    expire_date INT NULL,
    posted_at INT NULL,
    edited_at INT NULL,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    stats JSON NULL,
    extra JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_story (chat_id, story_id),
    KEY idx_stories_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_boosts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    boost_id VARCHAR(128) NULL,
    user_id BIGINT NULL,
    add_date INT NULL,
    expiration_date INT NULL,
    source JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cb_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suggested_posts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT NOT NULL,
    message_db_id BIGINT UNSIGNED NULL,
    suggested_by BIGINT NULL,
    state ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
    comment TEXT NULL,
    send_date INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_sp_chat (chat_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS managed_bots (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    access_settings JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_managed_bot (bot_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Passport, profiles, settings, misc
-- =====================================================
CREATE TABLE IF NOT EXISTS passport_errors (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    bot_id BIGINT NULL,
    type VARCHAR(64) NOT NULL DEFAULT 'unknown',
    source VARCHAR(64) NULL,
    field_name VARCHAR(128) NULL,
    data_hash VARCHAR(128) NULL,
    message JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pe_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS passport_data (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    data JSON NULL,
    credentials JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_passport_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profile_photos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    file_id VARCHAR(128) NOT NULL,
    file_unique_id VARCHAR(64) NOT NULL,
    width INT UNSIGNED NOT NULL DEFAULT 0,
    height INT UNSIGNED NOT NULL DEFAULT 0,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pp_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profile_audios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    file_id VARCHAR(128) NOT NULL,
    file_unique_id VARCHAR(64) NOT NULL,
    duration INT UNSIGNED NOT NULL DEFAULT 0,
    performer VARCHAR(255) NULL,
    title VARCHAR(255) NULL,
    file_name VARCHAR(255) NULL,
    mime_type VARCHAR(128) NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pa_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket VARCHAR(191) NOT NULL PRIMARY KEY,
    hits INT UNSIGNED NOT NULL DEFAULT 1,
    window_start INT UNSIGNED NOT NULL DEFAULT 0,
    next_at_ms BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_share_theme_backdrops (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(128) NOT NULL,
    backdrop JSON NOT NULL,
    sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
