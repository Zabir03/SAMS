# SAMS Database Design — Group 3 of 4

**Migrations 042–050 · Attendance, leave, holidays, working days**
Validator: **50 tables, 0 errors, 0 warnings**
Status: written and statically validated, **not yet run against MySQL 8**

---

## What's in this group

| # | Table | Why it exists |
|---|---|---|
| 042 | `holidays` | Consulted before any session opens; supports per-class holidays |
| 043 | `working_day_rules` | The weekly pattern — **the attendance denominator** |
| 044 | `leave_requests` | Student, faculty, and parent-submitted leave |
| 045 | `leave_history` | Append-only status trail |
| 046 | `attendance_sessions` | One row per marking event |
| 047 | `attendance_records` | One row per student per session — **the largest table** |
| 048 | `attendance_corrections` | Append-only; original values never overwritten |
| 049 | `attendance_summaries` | Rebuildable nightly cache |
| 050 | `timetable_periods` | The bell schedule, shared with Group 4's timetable |

Running total: **50 of 78 tables.**

---

## The design decisions that carry the most weight

### 1. The session/record split makes duplicate attendance impossible

Two teachers hitting Submit at the same instant is not hypothetical — it happens every morning in a school with substitute teachers. A flat "one row per student per day" table can only prevent it with an application-level check, and application-level checks race.

Here, the constraint lives in InnoDB:

```sql
UNIQUE KEY `uq_session_unique`
  (`tenant_id`, `class_id`, `section_id`, `subject_key`,
   `attendance_date`, `period_key`)
```

The second insert fails with error 1062 and is *handled*, not duplicated. Marking a class becomes one session insert plus one bulk record insert in a single transaction — either all 45 students are marked or none are.

### 2. Generated columns again, for the same reason

`subject_id` is NULL for daily attendance; `period_no` is NULL when a school doesn't use periods. MySQL treats every NULL as distinct, so a unique key containing them would permit unlimited duplicates — precisely the bug being designed out. `IFNULL(x, 0)` turns "not applicable" into a real, comparable value.

### 3. Two columns are deliberately denormalised

`attendance_records.attendance_date` and `.subject_id` are copies from the session. This is a conscious exception: without them, every "student X in April" query needs a join to `attendance_sessions` *before* it can filter by date, which destroys index usage on a table holding roughly **1.4 million rows per school per year** (1,200 students × 200 days × 6 periods). They're written once by the transaction that creates the session and never change.

### 4. The denominator gets its own table

Attendance percentage = present ÷ working days. Get the denominator wrong and every number a parent sees is wrong — and that destroys trust faster than any crash.

`working_day_rules` stores the weekly pattern as **data**, including a `week_pattern` column that expresses "2nd and 4th Saturday off" without needing a row per date. Two columns on `attendance_records` control the arithmetic:

- `weight` — credit toward the numerator (present 1.00, half day 0.50, late configurable)
- `counts_in_total` — whether the row counts toward the denominator at all

Schools genuinely disagree about whether approved medical leave should depress a percentage. Making it configurable per school is the only honest answer.

### 5. Summaries are a cache, never a source of truth

`attendance_summaries` is built nightly from `attendance_records`. The rule:

> Dashboards and list screens read the summary.
> Reports, certificates, and anything a parent sees are computed **live**.

If the summary is ever wrong, truncate and rebuild. `source_row_count` exists specifically so drift can be detected rather than discovered by a complaint.

### 6. Corrections are append-only

A parent may dispute a mark months later. `attendance_corrections` stores old and new status, a **mandatory** reason, who did it, and `days_after_event` — which quietly surfaces the pattern where one teacher routinely "corrects" absences three weeks after the fact.

---

## A real bug caught before it reached MySQL

Three foreign keys in the schema used `ON DELETE SET NULL` on a **composite** `(tenant_id, x_id)` reference:

- `sections` → `faculty` (class teacher)
- `sections` → `rooms`
- `attendance_records` → `leave_requests`

MySQL rejects all three at `CREATE TABLE` time with **error 1830**: to null the reference it would have to null `tenant_id` as well, and `tenant_id` is `NOT NULL`. The syntax looks perfectly reasonable, which is what makes it dangerous — it would have failed on the very first migration run, mid-sequence, on whichever machine ran it first.

All three are now `ON DELETE RESTRICT`, which is the correct semantic anyway: faculty, rooms and leave requests are soft-deleted, never hard-deleted.

**`tools/validate_schema.py` now has a rule for it** (check #7), and I verified the rule actually fires by feeding it a deliberately broken constraint. A validator rule that has never been seen to fail is not evidence of anything.

This is the second time static validation has caught something that would have surfaced during deployment. It's worth the two seconds it takes to run.

---

## The one relationship without a foreign key

`leave_requests.applicant_id` points at either `students.id` or `faculty.id`, selected by `applicant_type`. MySQL cannot express a conditional foreign key, so this single relationship is enforced in `LeaveService` rather than by InnoDB.

Flagging it rather than hiding it: it is **the only unguarded reference in 50 tables**. It stays within a tenant because `tenant_id` is still on the row and every query is scoped, but it deserves a targeted test — a leave request pointing at a nonexistent applicant should be impossible to create through any code path.

The alternative (separate `student_leave_requests` and `faculty_leave_requests` tables) would duplicate roughly twenty columns and every query against them. Not worth it for one supervised reference.

---

## Verification still outstanding

- [ ] Run 001–050 in order against a real MySQL 8.0 instance on an empty database
- [ ] Confirm STORED generated columns compute and are usable inside the unique keys
- [ ] **The concurrency proof:** two parallel connections inserting the same session must produce one row and one 1062 error — not two rows
- [ ] **The isolation proof:** an `attendance_records` row in Tenant A pointing at a session in Tenant B must be rejected by InnoDB
- [ ] Confirm `chk_weekday_range`, `chk_holidays_dates`, `chk_leave_dates` and `chk_period_times` all reject invalid input
- [ ] Load-test `idx_records_student_date` against ~1.4M seeded rows and confirm `EXPLAIN` shows index usage, not a full scan

---

## Next: Group 4 — content, communication, files and logs

Migrations 051–078: timetables and slots, assignments, study materials, announcements, notifications, the email and job queues, `file_storage` (plus the deferred `student_documents`), audit/activity/API/error logs, backups, cron runs, imports, report jobs and support tickets.

That completes the 78-table schema, after which the sequence moves to seeders and then the PHP foundation.
