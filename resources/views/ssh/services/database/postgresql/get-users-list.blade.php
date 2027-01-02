VITO_LEVELS=$(sudo -u postgres psql -qtA 2>/dev/null <<'EOSQL' | while IFS= read -r VITO_DB; do
SET search_path = pg_catalog;
SELECT 'dbname=''' || replace(replace(d.datname, '\', '\\'), '''', '\''') || ''''
FROM pg_database d
WHERE d.datallowconn AND d.datname NOT IN ('template0', 'template1', 'postgres') AND d.datname !~ '[[:cntrl:]|]'
    AND EXISTS (SELECT 1 FROM pg_roles r WHERE r.rolcanlogin AND r.rolname <> 'postgres'
        AND (d.datdba = r.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a WHERE a.grantee = r.oid)));
EOSQL
sudo -u postgres psql -qtA -v ON_ERROR_STOP=1 -d "$VITO_DB" 2>/dev/null <<'EOSQL'
SET statement_timeout = 0;
SET search_path = pg_catalog;
SELECT format(', (%s, %s, %s, %s)', r.oid, d.oid, l.level, (s.level > 0)::text)
FROM pg_roles r
JOIN pg_database d ON d.datname = current_database()
    AND (d.datdba = r.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a WHERE a.grantee = r.oid))
    AND has_database_privilege(r.oid, d.oid, 'CONNECT')
LEFT JOIN pg_namespace n ON n.nspname = 'public'
CROSS JOIN LATERAL (
    SELECT coalesce(array_agg(g.creator), '{}') AS creators,
           coalesce(max(g.level) FILTER (WHERE g.creator = session_user::regrole::oid || 'r'), 0) AS level
    FROM (
        SELECT f.defaclrole || f.defaclobjtype::text AS creator,
               CASE
                   WHEN array_agg(a.privilege_type) @> '{SELECT,INSERT,UPDATE,DELETE,REFERENCES,TRIGGER,TRUNCATE}' THEN 3
                   WHEN array_agg(a.privilege_type) @> '{SELECT,INSERT,UPDATE,DELETE,REFERENCES,TRIGGER}' THEN 2
                   WHEN array_agg(a.privilege_type) = '{SELECT}' THEN 1
                   ELSE 0
               END AS level
        FROM pg_default_acl f, aclexplode(f.defaclacl) a
        WHERE f.defaclnamespace = n.oid AND a.grantee = r.oid
        GROUP BY f.defaclrole, f.defaclobjtype
    ) g
) s
CROSS JOIN LATERAL (
    SELECT coalesce(bool_or(x.owner <> ALL (s.creators) AND ((s.level = 3 AND NOT x.admin) OR (s.level = 2 AND NOT x.write))), false) AS excused,
           (s.level >= 2 OR coalesce(bool_or(x.is_table), false)) AND coalesce(bool_and(x.write), true) AS write,
           coalesce(bool_or(x.is_table), false) AS has_tables,
           coalesce(bool_or(x.is_table), false) AND coalesce(bool_and(x.read), true) AS read,
           coalesce(bool_or(x.is_table AND x.admin), false) AS truncates,
           coalesce(bool_and(x.selects), true) AS selects,
           (s.level = 3 OR (s.level = 0 AND d.datdba = r.oid) OR coalesce(bool_or(x.is_table), false)) AND coalesce(bool_and(x.admin), true)
               AND has_database_privilege(r.oid, d.oid, 'CREATE') AND has_database_privilege(r.oid, d.oid, 'TEMP') AS admin
    FROM (
        SELECT c.relowner || CASE c.relkind WHEN 'S' THEN 'S' ELSE 'r' END AS owner, c.relkind <> 'S' AS is_table, p.write,
               p.write AND (c.relkind = 'S' OR has_table_privilege(r.oid, c.oid, 'TRUNCATE')) AS admin,
               CASE WHEN c.relkind = 'S' THEN
                   NOT has_sequence_privilege(r.oid, c.oid, 'USAGE, UPDATE')
               ELSE
                   has_table_privilege(r.oid, c.oid, 'SELECT') AND NOT has_table_privilege(r.oid, c.oid, 'DELETE, TRUNCATE, TRIGGER')
                   AND NOT has_any_column_privilege(r.oid, c.oid, 'INSERT, UPDATE, REFERENCES')
               END AS read,
               c.relkind = 'S' OR has_table_privilege(r.oid, c.oid, 'SELECT') AS selects
        FROM pg_class c
        CROSS JOIN LATERAL (
            SELECT CASE WHEN c.relkind = 'S' THEN
                has_sequence_privilege(r.oid, c.oid, 'USAGE') AND has_sequence_privilege(r.oid, c.oid, 'SELECT') AND has_sequence_privilege(r.oid, c.oid, 'UPDATE')
            ELSE
                has_table_privilege(r.oid, c.oid, 'SELECT') AND has_table_privilege(r.oid, c.oid, 'INSERT') AND has_table_privilege(r.oid, c.oid, 'UPDATE')
                AND has_table_privilege(r.oid, c.oid, 'DELETE') AND has_table_privilege(r.oid, c.oid, 'REFERENCES') AND has_table_privilege(r.oid, c.oid, 'TRIGGER')
            END AS write
        ) p
        WHERE c.relnamespace = n.oid AND c.relkind IN ('r', 'v', 'm', 'f', 'p', 'S')
            AND NOT EXISTS (SELECT 1 FROM pg_depend e WHERE e.classid = 'pg_class'::regclass AND e.objid = c.oid AND e.deptype = 'e')
        UNION ALL
        SELECT f.proowner || 'f', false, has_function_privilege(r.oid, f.oid, 'EXECUTE'), has_function_privilege(r.oid, f.oid, 'EXECUTE'), true, true
        FROM pg_proc f
        WHERE f.pronamespace = n.oid AND f.prokind <> 'p'
            AND NOT EXISTS (SELECT 1 FROM pg_depend e WHERE e.classid = 'pg_proc'::regclass AND e.objid = f.oid AND e.deptype = 'e')
    ) x
) o
CROSS JOIN LATERAL (
    SELECT CASE
        WHEN u.creates AND o.admin THEN 3
        WHEN s.level = 0 THEN CASE
            WHEN d.datdba = r.oid OR has_database_privilege(r.oid, d.oid, 'CREATE') THEN 0
            WHEN u.creates AND o.write AND NOT o.truncates THEN 2
            WHEN u.reads AND o.read THEN 1
            ELSE 0
        END
        WHEN u.creates AND o.excused THEN NULL
        WHEN u.creates AND o.write THEN 2
        WHEN (s.level = 1 AND o.selects) OR o.read THEN 1
    END AS level
    FROM (
        SELECT has_schema_privilege(r.oid, n.oid, 'USAGE')
            AND (has_schema_privilege(r.oid, n.oid, 'CREATE') OR current_setting('server_version_num')::int < 150000) AS creates,
               has_schema_privilege(r.oid, n.oid, 'USAGE')
            AND (NOT has_schema_privilege(r.oid, n.oid, 'CREATE') OR current_setting('server_version_num')::int < 150000) AS reads
    ) u
) l
WHERE r.rolcanlogin AND r.rolname <> 'postgres' AND l.level IS NOT NULL;
EOSQL
done) || true

if ! sudo -u postgres psql -v ON_ERROR_STOP=1 <<EOSQL
WITH l (role, database, level, managed) AS (VALUES (0, 0, 0, false) $VITO_LEVELS)
SELECT r.rolname                  AS username,
       ''                         as host,
       CASE WHEN count(d.oid) FILTER (WHERE d.datname NOT IN ('template0', 'template1', 'postgres')) = count(l.level)
           THEN (ARRAY['read', 'write', 'admin'])[min(l.level)] END AS permission,
       COALESCE(STRING_AGG(d.datname, '|'), '') AS databases
FROM pg_roles r
         LEFT JOIN LATERAL
     (SELECT coalesce(min(m.level) FILTER (WHERE m.managed), min(m.level) FILTER (WHERE m.level > 0)) AS level FROM l m WHERE m.role = r.oid) t ON true
         LEFT JOIN
     pg_database d ON (d.datdba = r.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a WHERE a.grantee = r.oid)) AND has_database_privilege(r.oid, d.oid, 'CONNECT') AND d.datname !~ '[[:cntrl:]|]'
         AND NOT EXISTS (SELECT 1 FROM l x WHERE x.role = r.oid AND x.database = d.oid AND NOT x.managed AND x.level IS DISTINCT FROM t.level)
         LEFT JOIN
     l ON l.role = r.oid AND l.database = d.oid
WHERE r.rolcanlogin AND r.rolname !~ '[[:cntrl:]|]'
GROUP BY r.rolname
ORDER BY r.rolname;
EOSQL
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
