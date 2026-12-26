-- Client API expansion: contacts, blocks, user settings, chat folders,
-- per-member chat settings, story views/reactions and installed sticker sets.

ALTER TABLE chat_members
    ADD COLUMN is_pinned TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN mute_until INT NULL,
    ADD COLUMN folder_id BIGINT UNSIGNED NULL,
    ADD COLUMN cleared_before_message_id BIGINT UNSIGNED NULL,
    ADD COLUMN draft_text MEDIUMTEXT NULL,
    ADD COLUMN draft_date INT NULL;

CREATE TABLE IF NOT EXISTS contacts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    contact_user_id BIGINT NOT NULL,
    first_name VARCHAR(128) NOT NULL DEFAULT '',
    last_name VARCHAR(128) NULL,
    note VARCHAR(255) NULL,
    is_close_friend TINYINT(1) NOT NULL DEFAULT 0,
    share_phone TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_contact (user_id, contact_user_id),
    KEY idx_contact_peer (contact_user_id),
    CONSTRAINT fk_contacts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_contacts_peer FOREIGN KEY (contact_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_blocks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    blocked_user_id BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_block (user_id, blocked_user_id),
    KEY idx_block_target (blocked_user_id),
    CONSTRAINT fk_blocks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_blocks_target FOREIGN KEY (blocked_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_settings (
    user_id BIGINT NOT NULL PRIMARY KEY,
    privacy JSON NULL,
    notifications JSON NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_folders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    name VARCHAR(64) NOT NULL,
    emoticon VARCHAR(16) NULL,
    is_chat_list TINYINT(1) NOT NULL DEFAULT 1,
    include_contacts TINYINT(1) NOT NULL DEFAULT 0,
    exclude_muted TINYINT(1) NOT NULL DEFAULT 0,
    exclude_read TINYINT(1) NOT NULL DEFAULT 0,
    exclude_archived TINYINT(1) NOT NULL DEFAULT 0,
    sort INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cf_user (user_id),
    CONSTRAINT fk_cf_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_folder_chats (
    folder_id BIGINT UNSIGNED NOT NULL,
    chat_id BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (folder_id, chat_id),
    CONSTRAINT fk_cfc_folder FOREIGN KEY (folder_id) REFERENCES chat_folders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS story_views (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    story_db_id BIGINT UNSIGNED NOT NULL,
    viewer_user_id BIGINT NOT NULL,
    viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_story_view (story_db_id, viewer_user_id),
    KEY idx_sv_story (story_db_id),
    CONSTRAINT fk_sv_story FOREIGN KEY (story_db_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS story_reactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    story_db_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT NOT NULL,
    reaction JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_story_reaction (story_db_id, user_id),
    KEY idx_sr_story (story_db_id),
    CONSTRAINT fk_sr_story FOREIGN KEY (story_db_id) REFERENCES stories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_sticker_sets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    set_id BIGINT UNSIGNED NOT NULL,
    installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_set (user_id, set_id),
    KEY idx_uss_set (set_id),
    CONSTRAINT fk_uss_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_uss_set FOREIGN KEY (set_id) REFERENCES sticker_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
