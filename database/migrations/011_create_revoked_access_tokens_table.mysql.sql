CREATE TABLE revoked_access_tokens (
    jti CHAR(32) NOT NULL PRIMARY KEY,
    expires_at DATETIME NOT NULL,
    KEY revoked_access_tokens_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
