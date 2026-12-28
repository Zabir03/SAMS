# SAMS Database Design — Group 4 of 4 (Schema Complete)

**Migrations 051–078 · Files, content, communication, logs, operations**
Validator: **78 tables, 0 errors, 0 warnings**
Status: written and statically validated, **not yet run against MySQL 8**

---

## Schema at completion

| Metric | Count |
|---|---|
| Tables | **78** |
| Foreign keys | **141** |
| …of which composite `(tenant_id, x_id)` | **98** |
| CHECK constraints | 8 |
| Stored generated columns | 7 |
| Tables without a primary key | 0 |

**98 of 141 foreign keys are tenant-composite.** That is the isolation guarantee expressed as a number: on those relationships, a cross-tenant reference is rejected by InnoDB regardless of what the application code does.

---

## What's in this group

| # | Table | Note |
|---|---|---|
| 051 | `file_storage` | The single registry for every upload |
| 052 | `student_documents` | Deferred from Group 2 — needed `file_storage` |
| 053–054 | `timetables`, `timetable_slots` | Conflict detection lives in the indexes |
| 055–057 | `assignments`, `assignment_attachments`, `assignment_submissions` | |
| 058–059 | `study_materials`, `study_material_files` | |
| 060–061 | `announcements`, `announcement_reads` | Dual-scope: platform and school |
| 062–066 | `notification_templates`, `notifications`, `notification_preferences`, `email_queue`, `sms_queue` | |
| 067–070 | `audit_logs`, `activity_logs`, `api_logs`, `error_logs` | Four logs, four different retention needs |
| 071–074 | `jobs`, `failed_jobs`, `backups`, `cron_runs` | |
| 075–078 | `imports`, `report_jobs`, `support_tickets`, `support_ticket_messages` | |

---

## Decisions worth understanding

### 1. One file registry, not paths scattered across six tables

Assignments, materials, student documents, leave attachments and branding all point at `file_storage`. That gives exactly one place to enforce storage quotas, one place to authorise downloads, and one place to clean up orphans.

The security model is in the table itself: `stored_name` is a ULID plus canonical extension, and the user's original filename lives **only in the database, never on disk**. That single choice defeats path traversal, double extensions and MIME spoofing at the filesystem layer — there is no attacker-controlled string anywhere in the path.

### 2. Four log tables, deliberately not one

They have genuinely different requirements, and merging them makes the important one expensive to keep:

| Table | Volume | Retention | Why separate |
|---|---|---|---|
| `audit_logs` | Low | 24 months | Security evidence. **Append-only by database privilege** — the app user has INSERT and SELECT, no UPDATE or DELETE |
| `activity_logs` | High | 1 month | Dashboard feed. Safe to prune aggressively |
| `api_logs` | Very high | 7–14 days | **Sampled** in production. Bodies never stored — they contain student PII |
| `error_logs` | Bursty | Until resolved | **Fingerprinted**: one broken endpoint hit 40,000 times is one row with `occurrences = 40000`, not 40,000 rows |

`audit_logs` has **no foreign key to `users`**, and stores `actor_email` denormalised. A deleted user must not take their audit trail with them — that would make deletion an attack.

### 3. `cron_runs` exists because silent cron failure is the classic invisible bug

On shared hosting nothing errors when cron stops; email simply stops going out and nobody notices for a week. Every command writes a row here, and a daily check alerts if any command hasn't completed within twice its expected interval.

### 4. Queues store addresses, not user IDs

`email_queue.to_email` is a string, not a foreign key. A queued mail must remain deliverable if the user row changes between queueing and sending, and a delivery failure must never cascade into the identity tables. Same reasoning for `sms_queue`.

### 5. Imports are dry-run first

Real school spreadsheets are messy — merged cells, four date formats, duplicate admission numbers, blank rows. `imports.is_dry_run` means validation happens first, the admin reviews a preview, and errors are collected **per row** rather than aborting the file. One bad row out of 800 must not cost the user the other 799.

### 6. Two places where the composite-FK pattern is deliberately broken

Both involve a **nullable parent `tenant_id`**, which a composite foreign key cannot match:

- `announcements.tenant_id` is NULL for platform-wide announcements from the Super Admin. So `announcement_reads` uses a single-column FK to `announcements(id)`.
- `notifications` and the queues allow a NULL tenant for platform-level messages.

These are the only content-schema relationships scoped by repository code rather than by InnoDB. Worth a targeted test, and worth knowing about rather than discovering later.

---

## Honest status of the schema

**What is verified:** structure, ordering, foreign key targets, column type matching, index prefixes, the `SET NULL`/`NOT NULL` rule, and that every tenant table carries `tenant_id`. All by static analysis, repeatable in two seconds.

**What is not verified:** anything requiring a running database. Static analysis found three real bugs across four groups (duplicate migrations, an inconsistent unique key, three invalid `SET NULL` constraints), which is a decent yield — but it cannot tell you whether MySQL will actually create all 141 foreign keys, whether the generated columns compute correctly, or whether the concurrency guarantee holds.

Until it runs, this is a well-checked design, not a working database. I'd rather say that plainly than let "0 errors" imply more than it does.

---

## The verification run (do this before seeders)

```bash
# 1. Static check
python3 tools/validate_schema.py database/migrations     # expect: 78 tables, 0 errors

# 2. Fresh database
mysql -u root -p -e "DROP DATABASE IF EXISTS sams_test;
  CREATE DATABASE sams_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"

# 3. Apply in order, stopping at the first failure
for f in database/migrations/*.sql; do
  echo "-> $(basename $f)"
  mysql -u root -p sams_test < "$f" || { echo "FAILED at $f"; break; }
done

# 4. Confirm all 141 foreign keys actually exist.
#    MySQL will accept FK syntax and silently skip creation on a collation
#    mismatch — this query is the only way to know.
mysql -u root -p sams_test -e "
  SELECT COUNT(*) AS foreign_keys FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA='sams_test' AND CONSTRAINT_TYPE='FOREIGN KEY';
  SELECT COUNT(*) AS tables_created FROM information_schema.TABLES
   WHERE TABLE_SCHEMA='sams_test';"
```

Expected: **78 tables, 141 foreign keys.** Any shortfall is a silently-skipped constraint, and each one is a hole in the isolation guarantee.

### The three proofs that actually matter

**Isolation** — this must fail:
```sql
-- Given a class id belonging to tenant 2, inserted under tenant 1
INSERT INTO sections (uid, tenant_id, class_id, name)
VALUES ('01TEST...', 1, <class_id_from_tenant_2>, 'A');
-- Expect: ERROR 1452 — foreign key constraint fails
```

**Concurrency** — two connections, same session, simultaneously:
```sql
INSERT INTO attendance_sessions
  (uid, tenant_id, academic_year_id, class_id, section_id, type,
   attendance_date, marked_by)
VALUES (..., 1, 1, 1, 1, 'daily', '2026-08-21', 1);
-- Expect: one success, one ERROR 1062. NOT two rows.
```

**Append-only audit** — after granting the app user its restricted privileges:
```sql
DELETE FROM audit_logs WHERE id = 1;
-- Expect: ERROR 1142 — command denied
```

All three belong in `tests/Security/`, not in a one-off manual session. A guarantee that isn't tested is a hope.

---

## Next

The schema is complete. The sequence from your brief continues:

**Seeders** — roles, the permission catalogue, the six default role→permission maps, subscription plans, and a two-tenant demo dataset. Two tenants specifically, so tenant isolation is testable from the first day rather than after launch.

Then the PHP foundation: container, router, request/response, PDO layer, `BaseRepository` with its enforced tenant scoping, validator, error handler, logger, and the migration runner that replaces the shell loop above.

---

## Final integrity survey (run after the group was assembled)

```
78 migrations, 78 tables, 0 errors, 0 warnings
0  duplicate table definitions
141 foreign keys total
98  of them composite (tenant_id, x_id) — 70% of all relationships
     are structurally incapable of crossing a tenant boundary
```

Two consistency fixes were applied during this final pass, both of the kind that
only surface when the whole schema is read at once rather than group by group:

**1. `ON DELETE SET NULL` on composite foreign keys.** Caught in Group 3 and
re-checked across all 78 tables here. MySQL rejects these at `CREATE TABLE` with
error 1830, because nulling the reference would require nulling `tenant_id`,
which is `NOT NULL`. Only two single-column FKs still use `SET NULL`
(`login_history.user_id`, `subscription_events.subscription_id`) and both are
correct — those columns are nullable by design.

**2. The two deliberate exceptions to the composite pattern are now documented
in the files themselves**, not just in these notes:

- `announcements` — `tenant_id` is nullable so one table can hold both platform
  and school announcements, which means `announcement_reads` must use a
  single-column FK. Scoping falls to the repository.
- `leave_requests.applicant_id` — polymorphic across `students` and `faculty`;
  MySQL cannot express a conditional FK.

Three of 78 tables rely on application-enforced scoping (`announcements`,
`announcement_reads`, `leave_requests`). Every one of the other 75 is guarded by
InnoDB. That ratio is the honest measure of how strong the isolation actually
is — and each of the three needs a named test in `tests/Security/` rather than
trust.
