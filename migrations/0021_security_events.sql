-- Google's Cross-Account Protection (RISC): Google tells Edict when a Google account
-- that signs in here was hijacked or disabled, or signed out everywhere.

-- The ID of each event already handled, so one that Google delivers twice is acted
-- on once. Nothing else about the event is kept. Rows go after 30 days.
CREATE TABLE security_event (
    jti         text PRIMARY KEY,
    received_at timestamptz NOT NULL
);
CREATE INDEX security_event_received_idx ON security_event (received_at);

-- Google's public signing keys for these events, fetched again when an event
-- names a key that isn't here or the copy is a day old.
CREATE TABLE signing_key_cache (
    name       text PRIMARY KEY,
    value      jsonb NOT NULL,
    fetched_at timestamptz NOT NULL
);
