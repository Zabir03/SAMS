# Security changes

This working copy is based on SAMS commit e7799e44dc5aec6d93842e493ae799344f4c674.
The original local review copy and GitHub repository have not been modified.

## Changes

- Attendance history and summaries use attendance-specific student scope.
- Defaulter lists require school-wide report access or are limited to assigned sections.
- Password changes verify the authenticated user's own password hash.
- Refresh rotation locks the token row through replacement issuance. Reuse revokes
  the family and invalidates the user's existing access tokens.
- MFA-enabled accounts are denied unchallenged login, refresh, and API access.
  A real MFA enrollment and challenge flow remains to be implemented.
- Suspended schools have restricted access. Other inactive schools are denied
  protected routes. Report generation is disabled for suspended schools.
- Report generation, exports, job status and background processing check access.
- Browser login and refresh use an HttpOnly cookie. Native clients can request
  body delivery at login using the `X-SAMS-Token-Delivery: body` header, then
  send the refresh token in the JSON request body.

## Verification

Use a disposable MySQL 8 database with two demo schools. The existing tests
modify database records and must never be run against production.

```sh
cp .env.example .env
# Configure the disposable database and JWT_SECRET in .env.
php tools/preflight.php
php database/migrate.php up
php database/seed.php --all
php tests/run.php
php tools/check_placeholders.php
php tools/validate_config.php
```

The new regression suite covers tenant policy, attendance history, assigned
reports, MFA denial and refresh replay. Test concurrent refreshes with separate
database connections before release. Verify browser cookie behavior and native
client migration in staging.

This copy has not been executed with PHP or MySQL in the review environment.
It is not approved for production deployment.
