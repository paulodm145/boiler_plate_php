-- UNLOGGED: sem WAL, mais rapido; esvaziada depois de um crash do Postgres (ok para cache).
CREATE UNLOGGED TABLE cache (
    cache_key VARCHAR(191) PRIMARY KEY,
    value TEXT NOT NULL,
    expires_at TIMESTAMP(0) NULL
);

CREATE INDEX cache_expires_at_index ON cache (expires_at);
