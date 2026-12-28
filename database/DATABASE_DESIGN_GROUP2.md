# SAMS Database Design — Group 2 of 4

**Migrations 026–041 · Academic structure and people**
Validator: **41 tables, 0 errors, 0 warnings**
Status: written and statically validated, **not yet run against MySQL 8**

---

## What's in this group

| # | Table | Why it exists |
|---|---|---|
| 026 | `academic_years` | 2026-27. `is_current` drives every default filter; `is_locked` freezes a finished year |
| 027 | `classes` | Class 8–12. **Year-independent** — see note 1 |
| 028 | `streams` | Science / Commerce / Arts |
| 029 | `class_streams` | Which streams a class offers |
| 030 | `rooms` | Needed by timetable clash detection |
| 031 | `subjects` | Defined once per school, mapped to classes separately |
| 032 | `faculty` | 1:1 extension of `users` — created *before* sections |
| 033 | `sections` | A/B/C within a class, with a class teacher |
| 034 | `students` | 1:1 extension of `users` |
| 035 | `guardians` | 1:1 extension of `users` for the Parent role |
| 036 | `parent_students` | **The parent authorization table** |
| 037 | `student_enrollments` | Per-year history: promotion, transfer, retention |
| 038 | `class_subjects` | Which subjects a class+stream studies in a year |
| 039 | `faculty_subjects` | What a teacher is *qualified* to teach (grants nothing) |
| 040 | `faculty_assignments` | **The authorization spine** — what a teacher may actually touch |
| 041 | `student_subjects` | Elective choices |

`student_documents` has been deferred to Group 4, because it references `file_storage`, which doesn't exist yet.

---

## Six decisions worth understanding

### 1. Classes are year-independent

"Class 9" is one row that persists across years. The year lives on `student_enrollments`, not on `classes`. The alternative — duplicating the entire class/section/subject structure every April — means a school with 5 classes × 3 sections has 15 rows in year one and 150 by year ten, with every historical query needing to know which generation of "Class 9" it means. This way the structure is stable and history lives in one place.

### 2. `faculty_assignments` is where faculty authorization actually happens

Permissions answer *"may this role mark attendance at all?"* They do **not** answer *"may this teacher mark **this** class?"* That second question is answered only by a row in this table. A teacher holding `attendance.mark` with no assignment row can mark nothing.

This is why the table is created before the entire attendance module, and why `idx_fa_lookup` matters — it is hit on every single faculty request, so it has to stay fast.

Note the deliberate separation from `faculty_subjects`: that table says a teacher *can* teach Physics; this one says they *do* teach Physics to 11-A this year. Capability and access are different things, and conflating them is how teachers end up able to edit classes that aren't theirs.

### 3. The NULL-in-unique-key trap, and the fix

MySQL treats `NULL` values as distinct in a unique index. So this constraint does **not** work:

```sql
UNIQUE KEY (tenant_id, class_id, section_id, subject_id)   -- subject_id NULL = class teacher
```

You could insert the same class-teacher assignment fifty times and MySQL would accept every one. The fix is a generated column:

```sql
`subject_key` INT UNSIGNED GENERATED ALWAYS AS (IFNULL(`subject_id`, 0)) STORED,
UNIQUE KEY (`tenant_id`, `academic_year_id`, `faculty_id`, `class_id`, `section_id`, `subject_key`)
```

Applied in three places so far: `faculty_assignments.subject_key`, `class_subjects.stream_key`, `sections.stream_key`. The same pattern is what will make duplicate attendance sessions impossible in Group 3 — so it's worth being comfortable with it now.

I initially wrote `sections` without this and caught it on review; it's fixed in the file you have.

### 4. `parent_students` is the only thing standing between a parent and someone else's child

No permission setting can substitute for a row here. Every parent-facing query joins through this table, and the check is record-level in the service layer, not a coarse permission gate. `can_apply_leave` and `receives_alerts` are per-link, so a father can be the alert contact while a grandparent has view-only access.

### 5. `students.class_id` is a cached copy, and that's a real trade-off

The current class/section/stream live on `students` *and* in `student_enrollments`. That's denormalisation, which I've otherwise avoided. The reason: the roster query — "give me every active student in 11-A" — runs dozens of times a day per school, and joining through enrollments for it is wasteful.

The cost is that promotion must update both tables inside one transaction, or they drift. `PromotionService` owns that invariant, and a consistency check belongs in the nightly maintenance cron. I'd rather name this explicitly than have you discover the coupling later.

### 6. Sensitive fields are marked, not just stored

- `guardians.id_proof_last4` — last four digits only. A full Aadhaar or PAN number is never stored, because a school attendance system has no legitimate need for it and every reason not to be holding it in a breach.
- `students.medical_notes` — allergies and conditions. Restricted by permission and excluded from exports by default.
- `students.category` — required by Indian boards, but it's caste data. Treat it as sensitive in reports.

These matter for the DPDP Act exposure I flagged in the architecture plan.

---

## A note on the validator

Running it against this group initially produced **30 errors** claiming that every composite foreign-key parent lacked a suitable index. They were false positives: my `UNIQUE KEY` regex assumed a single space before the parenthesis, and I'd aligned the columns in these files with multiple spaces.

I fixed the regex rather than the schema. Flagging it because a validator that lies to you is worse than no validator — if you see it report zero errors, that result now means something.

```bash
python3 tools/validate_schema.py database/migrations
# Parsed 41 migrations, 41 tables.
# ERRORS: none
# WARNINGS: none
```

---

## Still outstanding for Groups 1 + 2

Static validation is not execution. Before either group is "done":

- [ ] Run all 41 migrations against real MySQL 8.0
- [ ] Confirm all ~50 foreign keys actually exist in `information_schema.TABLE_CONSTRAINTS` — MySQL will sometimes accept the syntax and silently skip the constraint on a collation mismatch
- [ ] Confirm the three generated columns (`subject_key`, two `stream_key`) are created as STORED and are usable in unique indexes on your MySQL build
- [ ] Insert a cross-tenant `faculty_assignments` row (Tenant A faculty, Tenant B class) and confirm InnoDB rejects it — **this is the isolation proof, and it should become an automated test, not a one-off check**
- [ ] Confirm `chk_users_platform_scope` and `chk_years_dates` are enforced (CHECK constraints are parsed but ignored on MariaDB before 10.2 and on MySQL before 8.0.16)

---

## Next: Group 3 — attendance, leave, holidays

Tables 42–50, and the operational heart of the product:
`attendance_sessions`, `attendance_records`, `attendance_corrections`, `attendance_summaries`, `holidays`, `working_day_rules`, `leave_requests`, `leave_history`.

This is where the session/record split and the `subject_key`/`period_key` pattern combine to make duplicate attendance a database impossibility rather than a code check — the design decision you approved at the architecture stage.

---

## Amendments made during final review of this group

Two changes were applied after the tables were first written, both worth recording:

**1. Duplicate migration files removed.** Partway through assembling this group, the working directory ended up containing the same table defined under two different numbers — `faculty` as both `032` and `033`, `sections` as both `033` and `034`, and `class_subjects` as both `032` and `038`. The redundant three were deleted and the consistently-ordered set kept.

This is a failure mode worth taking seriously: two migrations creating the same table means the second one throws `Table already exists` on a fresh database, and you typically discover it during deployment rather than development. `tools/validate_schema.py` now reports it explicitly ("defined in more than one migration"), which is the main reason to run the validator before every `migrate` rather than only when something looks wrong.

**2. `faculty` gained a global unique key on `user_id`.**

```sql
UNIQUE KEY `uq_faculty_user` (`user_id`),          -- added
UNIQUE KEY `uq_faculty_tenant_user` (`tenant_id`, `user_id`),
```

`students` and `guardians` already had this; `faculty` only had the tenant-scoped version. The global constraint guarantees one login backs at most one profile of each type, and the inconsistency would have been an easy thing to trip over later when writing the user-provisioning service.

Post-amendment validator result: **41 migrations, 41 tables, 0 errors, 0 warnings.**
