CREATE TABLE revoked_access_tokens (
    jti CHAR(32) NOT NULL PRIMARY KEY,
    expires_at TIMESTAMP(0) NOT NULL
);
CREATE INDEX revoked_access_tokens_expires_at_index ON revoked_access_tokens (expires_at);
