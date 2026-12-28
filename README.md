# SAMS — School Attendance Management System

Multi-tenant SaaS attendance platform for schools (classes 8–12).
PHP 8.3 · MySQL 8 · **zero runtime Composer dependencies**

---

## Quick start (local)

```bash
cp .env.example .env          # then fill in DB credentials + JWT_SECRET
php tools/preflight.php       # verifies the host can run SAMS
php database/migrate.php up   # 78 tables
php database/seed.php --all   # roles, permissions, plans, 2 demo schools
php -S localhost:8000 -t public
```

```
Demo login (local only) — password for every account: Demo@Pass123
  admin@demoschool.test     school admin
  faculty1@demoschool.test  teacher
  student1@demoschool.test  student
  parent1@demoschool.test   parent
```

Two demo schools are seeded deliberately: tenant isolation cannot be tested with one.

## Deploying

**[DEPLOYMENT.md](DEPLOYMENT.md)** — Hostinger (works) and InfinityFree (does not, and why).

Run `php tools/preflight.php` on any host before committing to it. It checks PHP,
extensions, writability and the MySQL 8 features the schema actually depends on.

## Tests

```bash
php tests/run.php                    # 144 assertions, no PHPUnit required
php tools/check_placeholders.php     # reused PDO placeholders (HY093)
php tools/validate_config.php        # permission/role consistency
python3 tools/validate_schema.py database/migrations
```

## Commands

```bash
php database/migrate.php up|status|verify|fresh
php database/seed.php --production|--superadmin|--demo|--all
php app/Console/run.php queue:work|queue:email|queue:stats|queue:release-stale
```

## What exists

| Area | State |
|---|---|
| Multi-tenancy | 78 tables, 98 composite FKs — cross-tenant rows are impossible in InnoDB |
| Auth | JWT + rotating refresh tokens with reuse detection, Argon2id |
| RBAC | 114 permissions, 6 roles, two-stage authorization (permission + record scope) |
| Attendance | Atomic bulk marking, DB-guaranteed duplicate prevention, corrections with audit trail |
| Leave | Approval rewrites attendance through the same audit trail |
| Reports | Monthly register — CSV, XLSX, print HTML; async for large jobs |
| Queue | `SKIP LOCKED` claiming, backoff, dead-letter, cron heartbeats |
| Notifications | Absence alerts, leave decisions, report-ready — deduped per event |

## Known gaps

- Digest email preferences are stored but no daily batch job exists
- `counts_in_total` is always 1 — approved leave reduces attendance %, which schools disagree about
- Never load-tested beyond 40 students
- Real SMTP has never been exercised
- Phase docs `PHASE1_*.md` … `PHASE8_*.md` record what was built, what broke, and what remains

## Architecture

`SAMS_Technical_Architecture_Plan.md` — the full design.
`app/Repositories/BaseRepository.php` — the tenant isolation layer; read this first.
