-- Images uploaded through the API (docs/API.md), and for whose articles. A token may show
-- only these: never something from the admin's own library, which it can't look into either.
-- The same file is stored once, so one image can belong to several authors.

CREATE TABLE api_image (
    media_id   bigint NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    author_id  bigint REFERENCES author (id) ON DELETE CASCADE, -- NULL for the admin's own articles
    created_at timestamptz NOT NULL
);
CREATE UNIQUE INDEX api_image_idx ON api_image (media_id, coalesce(author_id, 0));
