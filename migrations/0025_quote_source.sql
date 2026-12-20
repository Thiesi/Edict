-- A quote can say who said it or where it is from. Search finds that too, and it counts as
-- text like a caption. Otherwise as in 0014. No quote has a source yet, so nothing stored
-- needs to change. Asked for with exists(), because most quotes have no such field.

CREATE OR REPLACE FUNCTION edict_body_text(body jsonb) RETURNS text
LANGUAGE sql IMMUTABLE PARALLEL SAFE
RETURN coalesce((
    SELECT string_agg(part #>> '{}', ' ')
    FROM (
        SELECT jsonb_path_query(body, 'strict $.** ? (@.type == "text").text') AS part
        UNION ALL
        SELECT jsonb_path_query(body, 'strict $.** ? (@.type == "image" || @.type == "player" || @.type == "file").attrs.caption')
        UNION ALL
        SELECT jsonb_path_query(body, 'strict $.** ? (@.type == "image").attrs.alt')
        UNION ALL
        SELECT jsonb_path_query(body, 'strict $.** ? (@.type == "gallery").attrs.items[*].alt')
        UNION ALL
        SELECT jsonb_path_query(body, 'strict $.** ? (@.type == "blockquote" && exists (@.attrs.source)).attrs.source')
    ) parts
), '');
