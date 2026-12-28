# SAMS Database Design — Group 1 of 4

**Migrations 001–025 · Platform, tenancy, billing, identity & access**
Status: written, statically validated, **not yet run against MySQL 8**

---

## What's in this group

| Range | Module | Tables |
|---|---|---|
| 001 | Migration ledger | `migrations` |
| 002–008 | Tenancy | `tenants`, `subscription_plans`, `plan_features`, `tenant_settings`, `tenant_branding`, `tenant_limits`, `platform_settings` |
| 009–019 | Identity & access | `roles`, `permissions`, `role_permissions`, `users`, `user_permissions`, `refresh_tokens`, `revoked_tokens`, `password_resets`, `login_history`, `rate_limits`, `user_sessions` |
| 020–025 | Billing | `subscriptions`, `invoices`, `invoice_items`, `payments`, `payment_webhooks`, `subscription_events` |

Remaining groups: **2** — academic structure + people (tables 26–42); **3** — attendance, leave, holidays (43–50); **4** — content, communication, files, logs (51–78).

---

## Design decisions worth understanding

### 1. The composite-FK pattern (this is the tenant isolation guarantee)

Every tenant-owned parent table carries what looks like a redundant key:

```sql
UNIQUE KEY `uq_invoices_tenant_id` (`tenant_id`, `id`)
```

It exists so children can declare:

```sql
CONSTRAINT `fk_invoice_items_invoice`
    FOREIGN KEY (`tenant_id`, `invoice_id`)
    REFERENCES `invoices` (`tenant_id`, `id`) ON DELETE CASCADE
```

An `invoice_items` row in School A **physically cannot** reference an invoice in School B. InnoDB rejects the insert. This holds even if a repository method one day forgets its `tenant_id` clause — which is exactly the failure mode a shared-schema design is vulnerable to.

Cost: one extra index per parent table. Worth it.

### 2. Circular foreign key deliberately avoided

`tenants.created_by` points at a Super Admin user, but has **no FK constraint** — because `users` references `tenants`, and a mutual FK makes migration ordering impossible. Integrity there is enforced in `TenantProvisioningService`. This is documented in the file so nobody "fixes" it later.

### 3. `users.tenant_id` is nullable — with a CHECK

Super Admin belongs to no school, so `tenant_id` must allow NULL. That nullable column is a potential escape hatch, so a CHECK constraint pins it: a NULL tenant is only legal for `role_id = 1` (seeded as `super_admin`). MySQL 8.0.16+ enforces CHECK constraints properly, which is one more reason not to develop against XAMPP's MariaDB.

### 4. Prices are snapshotted onto subscriptions

`subscriptions.price` copies the plan price at purchase time rather than joining to `subscription_plans`. When you raise the yearly price next year, existing invoices and renewals must not silently change. Financial history has to be immutable.

### 5. Three independent duplicate-payment guards

- `payment_webhooks`: `UNIQUE (gateway, event_id)` — a replayed webhook cannot be processed twice
- `payments`: `UNIQUE (gateway, gateway_payment_id)`
- `payments`: `UNIQUE (idempotency_key)` — protects the order-creation endpoint

`payments.verified_at` is only ever set after **server-side** verification, and `verified_source` records which path confirmed it (callback, webhook, reconciliation, or manual approval).

### 6. Subscriptions are periods, not a single mutable row

Renewals and plan changes **insert** a new row and chain it via `previous_subscription_id`. The current subscription is the live-status row with the latest `ends_at`. MySQL has no partial unique indexes, so "at most one live subscription per tenant" is enforced in `SubscriptionService` rather than by the schema — a known and documented gap.

### 7. Passwords, tokens and secrets

- `password_hash` — Argon2id, 255 chars to allow for future parameter growth
- `refresh_tokens.token_hash`, `password_resets.token_hash` — SHA-256 only; raw tokens are never stored
- `login_history` records the identifier as typed but **never the attempted password**, hashed or otherwise
- `users.token_version` — bumping it invalidates every JWT ever issued to that user, which is how logout-everywhere and post-password-change revocation work without a lookup on every request
- IP addresses use `VARBINARY(16)` with `INET6_ATON`, so IPv6 works from day one

---

## How to run it

```bash
# 1. Validate before touching the database (catches FK type mismatches,
#    ordering problems and missing tenant_id columns without a server)
python3 tools/validate_schema.py database/migrations

# 2. Create the schema
mysql -u root -p -e "CREATE DATABASE sams CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"

# 3. Apply (until the PHP migration runner exists in Phase 1)
for f in database/migrations/*.sql; do
  echo "-> $f"
  mysql -u root -p sams < "$f" || break
done
```

Current validator result: **25 tables, 0 errors, 0 warnings.**

---

## Verification still outstanding

Static validation is not the same as execution. Before this group is considered done:

- [ ] Run every migration against a real MySQL 8.0 instance
- [ ] `SELECT * FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_TYPE='FOREIGN KEY'` — confirm all 20 FKs actually exist (MySQL sometimes accepts the syntax and silently skips the constraint on type or collation mismatch)
- [ ] Confirm the `chk_users_platform_scope` CHECK constraint rejects a NULL `tenant_id` on a non-super-admin row
- [ ] Insert a cross-tenant `invoice_items` row and confirm InnoDB rejects it — this is the isolation proof, and it should be an automated test, not a one-off manual check
- [ ] Verify all TIMESTAMP columns behave correctly around the 2038 boundary for `expires_at` fields (`ends_at` on a 10-year plan is fine; note it if you ever add lifetime plans)

I'd rather flag these than mark the group complete on syntax alone.

---

## Next

**Group 2 — academic structure and people** (tables 26–42): academic years, classes, sections, streams, subjects, class/subject mappings, rooms, students, faculty, guardians, parent links, enrollment history, and `faculty_assignments` — the table that answers "may this teacher mark this class", and therefore the one every attendance authorization check depends on.
