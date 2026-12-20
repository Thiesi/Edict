-- Names that articles written through the API can appear under (docs/API.md). An author is
-- only a name with a description: no account, no sign-in, no e-mail address. Articles
-- without one are the admin's own.

CREATE TABLE author (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    slug       text NOT NULL UNIQUE,         -- the address /author/<slug>; stays when the name changes
    name       text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 64),
    bio        text NOT NULL DEFAULT '' CHECK (char_length(bio) <= 300),
    is_ai      boolean NOT NULL,             -- shown next to the name everywhere
    created_at timestamptz NOT NULL
);

-- No ON DELETE: an author with articles can't be deleted, so no article loses its name.
ALTER TABLE article ADD COLUMN author_id bigint REFERENCES author (id);
CREATE INDEX article_author_idx ON article (author_id) WHERE author_id IS NOT NULL;

-- A token writes as one author and reaches only that author's articles. It goes with the
-- author: without one it would reach other articles instead.
ALTER TABLE api_token ADD COLUMN author_id bigint REFERENCES author (id) ON DELETE CASCADE;
CREATE INDEX api_token_author_idx ON api_token (author_id) WHERE author_id IS NOT NULL;
