-- Access tokens for the article API (docs/API.md). The admin creates and revokes them.
-- Only the SHA-256 of a token is stored, so the table and its backups contain no usable one.

CREATE TABLE api_token (
    id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id      bigint NOT NULL REFERENCES app_user (id) ON DELETE CASCADE,
    name         text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 64),
    token_hash   text NOT NULL UNIQUE,       -- hex SHA-256
    may_publish  boolean NOT NULL DEFAULT false,
    created_at   timestamptz NOT NULL,
    expires_at   timestamptz NOT NULL,
    last_used_at timestamptz
);
CREATE INDEX api_token_user_idx ON api_token (user_id);

-- The API sees only the articles it created: never the admin's own drafts, and no pages.
ALTER TABLE article ADD COLUMN via_api boolean NOT NULL DEFAULT false;
