-- Themes the admin uploaded, each with its files. In the database, so that ordinary
-- backups hold them and no web server rule is needed (see src/Site/Package).

CREATE TABLE theme_package (
    id          text PRIMARY KEY CHECK (id ~ '^[a-z][a-z0-9-]{1,30}$'),
    revision    text NOT NULL CHECK (revision ~ '^[0-9a-f]{16}$'),
    manifest    jsonb NOT NULL,
    uploaded_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE theme_package_file (
    theme_id text NOT NULL REFERENCES theme_package (id) ON DELETE CASCADE,
    path     text NOT NULL,
    content  bytea NOT NULL,
    PRIMARY KEY (theme_id, path)
);
