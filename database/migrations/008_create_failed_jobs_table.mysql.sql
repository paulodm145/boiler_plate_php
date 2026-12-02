CREATE TABLE failed_jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid VARCHAR(36) NOT NULL UNIQUE,
    queue VARCHAR(64) NOT NULL,
    payload MEDIUMTEXT NOT NULL,
    exception MEDIUMTEXT NOT NULL,
    failed_at DATETIME NOT NULL,
    INDEX failed_jobs_failed_at_index (failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
