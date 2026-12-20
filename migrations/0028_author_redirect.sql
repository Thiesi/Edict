-- An author's address follows the name. As with articles (slug_redirect), old addresses that
-- readers may have linked to forward to the author, not to each other.

CREATE TABLE author_redirect (
    old_slug  text PRIMARY KEY,
    author_id bigint NOT NULL REFERENCES author (id) ON DELETE CASCADE
);
CREATE INDEX author_redirect_author_idx ON author_redirect (author_id);
