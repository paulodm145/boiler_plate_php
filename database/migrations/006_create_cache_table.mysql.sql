CREATE TABLE cache (
    cache_key VARCHAR(191) NOT NULL PRIMARY KEY,
    value MEDIUMTEXT NOT NULL,
    expires_at DATETIME NULL,
    INDEX cache_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
