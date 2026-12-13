-- Against link spam from new accounts, now that NETWORK XXIII accounts can be made
-- without review.

-- A reader reports someone else's comment: once per reader and comment. The rows go
-- when the admin keeps or removes the comment, and with either account.
CREATE TABLE comment_report (
    comment_id bigint NOT NULL REFERENCES comment (id) ON DELETE CASCADE,
    user_id    bigint NOT NULL REFERENCES app_user (id) ON DELETE CASCADE,
    created_at timestamptz NOT NULL,
    PRIMARY KEY (comment_id, user_id)
);
CREATE INDEX comment_report_by ON comment_report (user_id, created_at);

-- What the filters, reports and the admin noticed about an account: a count for the
-- network's automatic sign-up to pause on. Only the kind and the time; rows go after
-- 90 days, and with the account. 'reported' counts only a reader's first open report
-- against this author, so one reader alone can't pile up the count; who reported
-- isn't kept with it.
CREATE TABLE moderation_event (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id    bigint NOT NULL REFERENCES app_user (id) ON DELETE CASCADE,
    kind       text NOT NULL CHECK (kind IN ('link-held', 'word-held', 'word-rejected', 'reported', 'removed', 'banned')),
    created_at timestamptz NOT NULL
);
CREATE INDEX moderation_event_user ON moderation_event (user_id, created_at);
CREATE INDEX moderation_event_age ON moderation_event (created_at);
