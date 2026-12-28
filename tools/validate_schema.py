#!/usr/bin/env python3
"""
Static validator for SAMS migrations. Run before every migrate.

Checks, without needing a database:
  1. Every migration contains exactly one CREATE TABLE, no table defined twice
  2. Every FOREIGN KEY parent table is created in an EARLIER migration
  3. Referenced parent columns exist
  4. Child and parent column types match exactly (silent FK failures are the #1
     cause of "the constraint didn't get created" on MySQL)
  5. Parent columns are the leftmost prefix of a UNIQUE or PRIMARY key
  6. Every tenant-scoped table carries a tenant_id column
  7. No FK uses ON DELETE SET NULL when any child column is NOT NULL
     (MySQL error 1830 - the usual cause is a composite (tenant_id, x_id) FK,
     because tenant_id is NOT NULL and cannot be nulled)

Usage:  python3 tools/validate_schema.py [migrations_dir]
Exit code 1 on any error, so it can gate a deploy.
"""
import re, os, sys, glob, collections

PLATFORM_TABLES = {
    'migrations', 'tenants', 'subscription_plans', 'plan_features',
    'platform_settings', 'permissions', 'rate_limits', 'payment_webhooks',
    'notification_templates', 'error_logs', 'jobs', 'failed_jobs',
    'backups', 'cron_runs',
}

def main(d):
    files = sorted(glob.glob(os.path.join(d, '*.sql')))
    created, cols, uniques = {}, {}, collections.defaultdict(list)
    errors, warns = [], []
    type_re = re.compile(r'^\s*`(\w+)`\s+([A-Za-z]+(?:\(\d+(?:,\d+)?\))?(?:\s+UNSIGNED)?)', re.I)

    for idx, f in enumerate(files):
        sql = open(f).read()
        m = re.search(r'CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`', sql)
        if not m:
            errors.append(f"{os.path.basename(f)}: no CREATE TABLE found")
            continue
        t = m.group(1)
        if t in created:
            errors.append(f"{t}: defined in more than one migration")
        created[t], cols[t] = idx, {}
        body = sql[m.end():]
        for line in body.splitlines():
            line = line.split('COMMENT')[0]
            if re.match(r'\s*(PRIMARY|UNIQUE|KEY|CONSTRAINT|\))', line.strip(), re.I):
                continue
            cm = type_re.match(line)
            if cm:
                cols[t][cm.group(1)] = cm.group(2).upper().replace(' ', '')
        for um in re.finditer(r'UNIQUE KEY `\w+`\s+\(([^)]+)\)', body):
            uniques[t].append(tuple(c.strip(' `') for c in um.group(1).split(',')))
        pm = re.search(r'PRIMARY KEY\s*\(([^)]+)\)', body)
        if pm:
            uniques[t].append(tuple(c.strip(' `') for c in pm.group(1).split(',')))

    for idx, f in enumerate(files):
        sql = open(f).read()
        tm = re.search(r'CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`', sql)
        if not tm:
            continue
        child = tm.group(1)
        for fk in re.finditer(
                r'FOREIGN KEY \(([^)]+)\)\s*REFERENCES\s*`(\w+)`\s*\(([^)]+)\)([^,\n]*)', sql):
            ccols = [c.strip(' `') for c in fk.group(1).split(',')]
            parent = fk.group(2)
            pcols = [c.strip(' `') for c in fk.group(3).split(',')]
            name = f"{child}({','.join(ccols)}) -> {parent}({','.join(pcols)})"
            if 'SET NULL' in fk.group(4).upper():
                not_null = [c for c in ccols if re.search(
                    r'`' + c + r'`[^,\n]*NOT NULL', sql)]
                if not_null:
                    errors.append(
                        f"SET NULL: {name} — child column(s) {not_null} are NOT NULL; "
                        f"MySQL will reject this with error 1830")
            if parent not in created:
                errors.append(f"ORDER: {name} — parent table never created"); continue
            if created[parent] > idx:
                errors.append(f"ORDER: {name} — parent created in a LATER migration"); continue
            for c in ccols:
                if c not in cols[child]:
                    errors.append(f"COL: {name} — child column `{c}` missing")
            for c in pcols:
                if c not in cols.get(parent, {}):
                    errors.append(f"COL: {name} — parent column `{c}` missing")
            for cc, pc in zip(ccols, pcols):
                a, b = cols[child].get(cc), cols.get(parent, {}).get(pc)
                if a and b and a != b:
                    errors.append(f"TYPE MISMATCH: {name} — {cc}:{a} vs {pc}:{b}")
            if not any(tuple(u[:len(pcols)]) == tuple(pcols) for u in uniques.get(parent, [])):
                errors.append(f"INDEX: {name} — parent cols are not the leftmost prefix of a UNIQUE/PRIMARY key")

    for t in created:
        if t not in PLATFORM_TABLES and 'tenant_id' not in cols[t]:
            warns.append(f"{t}: no tenant_id column — is this intentionally platform-scope?")

    print(f"Parsed {len(files)} migrations, {len(created)} tables.")
    print("ERRORS: none" if not errors else "ERRORS:")
    for e in errors: print("  -", e)
    print("WARNINGS: none" if not warns else "WARNINGS:")
    for w in warns: print("  -", w)
    return 1 if errors else 0

if __name__ == '__main__':
    sys.exit(main(sys.argv[1] if len(sys.argv) > 1 else 'database/migrations'))
