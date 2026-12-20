-- The same article or page in the other language. Both rows point at each other, so each
-- has at most one translation; Edict\Content\Translations keeps the two in step.

ALTER TABLE article ADD COLUMN translation_id bigint UNIQUE REFERENCES article (id) ON DELETE SET NULL
    CHECK (translation_id <> id);
