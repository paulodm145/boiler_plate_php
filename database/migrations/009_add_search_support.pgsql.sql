-- Busca textual (App\Search, docs/busca.md). Extensoes "trusted" desde o
-- Postgres 13: o dono do banco instala sem superusuario.
CREATE EXTENSION IF NOT EXISTS unaccent SCHEMA public;
CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA public;

-- unaccent() nao e IMMUTABLE (depende do search_path) e nao pode ser usada em
-- coluna gerada; esta versao fixa o dicionario e pode.
CREATE OR REPLACE FUNCTION f_unaccent(text) RETURNS text
    LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT
    AS $$ SELECT public.unaccent('public.unaccent'::regdictionary, $1) $$;
