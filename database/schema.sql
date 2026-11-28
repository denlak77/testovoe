CREATE TABLE IF NOT EXISTS leads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(100) NOT NULL,
    phone VARCHAR(16) NOT NULL,
    email VARCHAR(254) NOT NULL,
    comment VARCHAR(2000) NOT NULL,
    status ENUM('saved', 'retry', 'sent') NOT NULL DEFAULT 'saved',
    priority ENUM('low', 'normal', 'high') NOT NULL DEFAULT 'normal',
    priority_source ENUM('pending', 'ai', 'fallback') NOT NULL DEFAULT 'pending',
    ai_error VARCHAR(64) NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_attempt_at DATETIME NULL,
    create_started_at DATETIME NULL,
    crm_id BIGINT UNSIGNED NULL,
    last_error VARCHAR(96) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lead_submission (submission_id),
    KEY ix_lead_status_id (status, id),
    CONSTRAINT chk_lead_delivery CHECK (
        (status = 'sent' AND crm_id IS NOT NULL AND sent_at IS NOT NULL)
        OR (status <> 'sent' AND crm_id IS NULL AND sent_at IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
