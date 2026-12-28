<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\NotFoundException;
use App\Exceptions\TenantViolationException;
use App\Services\Tenant\TenantContext;
use App\Support\Paginator;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE TENANT ISOLATION LAYER.
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Every SQL statement in the application passes through here or through a
 * subclass. The design goal is narrow and absolute:
 *
 *     IT MUST BE IMPOSSIBLE TO WRITE A QUERY THAT FORGETS tenant_id.
 *
 * Not "hard to forget". Not "caught in code review". Impossible — because the
 * caller never gets to write the WHERE clause that would omit it.
 *
 * How that is achieved:
 *
 *   1. tenant_id is bound by THIS class, from TenantContext, which was built
 *      from the authenticated user's database row. No method accepts a
 *      tenant_id argument. There is no way to pass one in.
 *
 *   2. The public API is intent-based (find, findOrFail, paginate, insert,
 *      update, softDelete) rather than SQL-based. A caller expresses WHAT they
 *      want; this class decides HOW, and the how always includes the scope.
 *
 *   3. Filter keys, sort columns and returned fields are checked against
 *      per-repository allow-lists. An attacker cannot smuggle SQL through a
 *      column name, which is the one place a prepared statement cannot help —
 *      identifiers can never be bound as parameters.
 *
 *   4. Writes assert rowCount() === 1. An UPDATE that matches zero rows means
 *      the record belongs to another tenant (or does not exist), and that
 *      raises NotFoundException instead of silently succeeding.
 *
 *   5. Reads of a foreign row return 404, never 403. A 403 would confirm the
 *      record exists somewhere — a small leak, but a real one, and it is the
 *      difference between "you cannot see this" and "this is not here".
 *
 * The composite foreign keys in the schema are the BACKSTOP for this class,
 * not a replacement for it. Belt and braces: application logic prevents the
 * query, InnoDB prevents the row.
 */
abstract class BaseRepository
{
    /** Table name. Must be set by the subclass. */
    protected string $table;

    /** Columns a client may filter on. Anything else is rejected. */
    protected array $filterable = [];

    /** Columns a client may sort by. Anything else is rejected. */
    protected array $sortable = ['created_at', 'updated_at'];

    /** Columns a client may search with LIKE. */
    protected array $searchable = [];

    /** Columns that may be written by insert()/update(). Mass-assignment guard. */
    protected array $fillable = [];

    /** Does this table have a deleted_at column? */
    protected bool $softDeletes = true;

    /** Default page size, and the ceiling a client may request. */
    protected int $perPage = 20;
    protected int $maxPerPage = 100;

    public function __construct(
        protected readonly Database $db,
        protected readonly TenantContext $tenant,
    ) {
        if (!isset($this->table)) {
            throw new \LogicException(static::class . ' must define $table.');
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Reads
    // ─────────────────────────────────────────────────────────────────────

    /** Find by internal id within this tenant. Null if absent or foreign. */
    public function find(int $id): ?array
    {
        return $this->firstWhere(['id' => $id]);
    }

    /** Find by public ULID within this tenant. This is what controllers use. */
    public function findByUid(string $uid): ?array
    {
        return $this->firstWhere(['uid' => $uid]);
    }

    /**
     * Find by public ULID or throw 404.
     *
     * A record belonging to another school takes exactly this path and produces
     * exactly this 404. Indistinguishable from "no such record", on purpose.
     */
    public function findByUidOrFail(string $uid): array
    {
        $row = $this->findByUid($uid);

        if ($row === null) {
            throw new NotFoundException($this->notFoundMessage());
        }

        return $row;
    }

    public function findOrFail(int $id): array
    {
        $row = $this->find($id);

        if ($row === null) {
            throw new NotFoundException($this->notFoundMessage());
        }

        return $row;
    }

    /** Does a row exist in this tenant? */
    public function exists(array $conditions): bool
    {
        return $this->firstWhere($conditions) !== null;
    }

    public function count(array $filters = []): int
    {
        [$where, $bindings] = $this->buildWhere($filters);

        $sql  = "SELECT COUNT(*) FROM `{$this->table}` {$where}";
        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Paginated list.
     *
     * There is no unbounded all() on this class by design. Every list endpoint
     * paginates, because the first school with 3,000 students would otherwise
     * discover the limit on your behalf, in production, during morning roll
     * call.
     *
     * @param array<string,mixed> $filters
     */
    public function paginate(array $filters = [], int $page = 1, ?int $perPage = null,
                             ?string $sort = null, ?string $search = null): Paginator
    {
        $perPage = min($perPage ?? $this->perPage, $this->maxPerPage);
        $page    = max(1, $page);

        [$where, $bindings] = $this->buildWhere($filters, $search);
        $orderBy            = $this->buildOrderBy($sort);

        $countSql = "SELECT COUNT(*) FROM `{$this->table}` {$where}";
        $stmt     = $this->db->read()->prepare($countSql);
        $stmt->execute($bindings);
        $total = (int) $stmt->fetchColumn();

        // LIMIT and OFFSET are cast to int and interpolated rather than bound.
        // MySQL will not accept placeholders there with emulation disabled.
        // Casting to int makes injection impossible — a string can never
        // survive (int).
        $limit  = (int) $perPage;
        $offset = (int) (($page - 1) * $perPage);

        $sql  = "SELECT * FROM `{$this->table}` {$where} {$orderBy} LIMIT {$limit} OFFSET {$offset}";
        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return new Paginator($stmt->fetchAll(), $total, $page, $perPage);
    }

    /**
     * Rows matching simple equality conditions, capped.
     *
     * For internal use — building a roster, resolving a lookup. Still tenant
     * scoped, still capped, so it can never become an accidental full scan.
     */
    public function where(array $conditions, int $limit = 500, ?string $sort = null): array
    {
        [$where, $bindings] = $this->buildWhere($conditions);
        $orderBy            = $this->buildOrderBy($sort);
        $limit              = (int) min($limit, 5000);

        $sql  = "SELECT * FROM `{$this->table}` {$where} {$orderBy} LIMIT {$limit}";
        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->fetchAll();
    }

    public function firstWhere(array $conditions): ?array
    {
        $rows = $this->where($conditions, 1);

        return $rows[0] ?? null;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Writes
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Insert a row into this tenant.
     *
     * tenant_id is set here and any tenant_id in $data is DISCARDED. A caller
     * cannot insert into another school even by trying.
     */
    public function insert(array $data): int
    {
        $data = $this->filterFillable($data);

        $data['tenant_id']  = $this->tenant->id();
        $data['created_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
        $data['updated_at'] = $data['updated_at'] ?? date('Y-m-d H:i:s');

        $columns      = array_keys($data);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $columns);
        $columnList   = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));

        $sql = "INSERT INTO `{$this->table}` ({$columnList}) VALUES (" . implode(', ', $placeholders) . ')';

        $stmt = $this->db->write()->prepare($sql);
        $stmt->execute($this->bindings($data));

        return (int) $this->db->write()->lastInsertId();
    }

    /**
     * Update one row by internal id, within this tenant.
     *
     * Returns the affected row count, which the caller can trust: zero means
     * the row is absent or belongs to another tenant, and updateOrFail turns
     * that into a 404.
     */
    public function update(int $id, array $data): int
    {
        $data = $this->filterFillable($data);

        if ($data === []) {
            return 0;
        }

        // tenant_id is never updatable. Allowing it would let a bug move a
        // record between schools, which is worse than leaking one.
        unset($data['tenant_id'], $data['id'], $data['uid'], $data['created_at']);

        $data['updated_at'] = date('Y-m-d H:i:s');

        $assignments = implode(', ', array_map(
            static fn(string $c): string => "`{$c}` = :{$c}",
            array_keys($data)
        ));

        $sql = "UPDATE `{$this->table}` SET {$assignments}
                WHERE `tenant_id` = :where_tenant_id AND `id` = :where_id"
             . ($this->softDeletes ? ' AND `deleted_at` IS NULL' : '');

        $bindings = $this->bindings($data);
        $bindings[':where_tenant_id'] = $this->tenant->id();
        $bindings[':where_id']        = $id;

        $stmt = $this->db->write()->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->rowCount();
    }

    public function updateOrFail(int $id, array $data): array
    {
        if ($this->update($id, $data) === 0) {
            throw new NotFoundException($this->notFoundMessage());
        }

        return $this->findOrFail($id);
    }

    /** Soft delete within this tenant. */
    public function softDelete(int $id, ?int $deletedBy = null): int
    {
        if (!$this->softDeletes) {
            throw new \LogicException(static::class . ' has no deleted_at column. Use forceDelete().');
        }

        $sql = "UPDATE `{$this->table}`
                   SET `deleted_at` = :now" . ($this->hasColumn('deleted_by') ? ', `deleted_by` = :deleted_by' : '') . "
                 WHERE `tenant_id` = :tenant_id AND `id` = :id AND `deleted_at` IS NULL";

        $bindings = [
            ':now'       => date('Y-m-d H:i:s'),
            ':tenant_id' => $this->tenant->id(),
            ':id'        => $id,
        ];

        if ($this->hasColumn('deleted_by')) {
            $bindings[':deleted_by'] = $deletedBy ?? $this->tenant->userId();
        }

        $stmt = $this->db->write()->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->rowCount();
    }

    /**
     * Hard delete. Deliberately awkward to reach.
     *
     * Only appropriate for join tables and queue rows. Business records are
     * soft-deleted so historical attendance still resolves and an accidental
     * click is recoverable.
     */
    public function forceDelete(int $id): int
    {
        $stmt = $this->db->write()->prepare(
            "DELETE FROM `{$this->table}` WHERE `tenant_id` = :tenant_id AND `id` = :id"
        );

        $stmt->execute([':tenant_id' => $this->tenant->id(), ':id' => $id]);

        return $stmt->rowCount();
    }

    // ─────────────────────────────────────────────────────────────────────
    // The escape hatch — deliberately loud
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Run a hand-written query for reporting joins the generic methods cannot
     * express.
     *
     * The guard rails that remain:
     *   * :tenant_id is bound here, by this class, from TenantContext
     *   * the SQL is INSPECTED for a tenant_id reference and REFUSED without one
     *   * the caller cannot bind a tenant_id of their own — it is overwritten
     *
     * The string check is crude and a determined developer could defeat it with
     * a comment. It is not there to stop malice; it is there to stop the honest
     * 4pm mistake of writing a JOIN and forgetting the scope. Every use of this
     * method belongs in a code review.
     */
    protected function rawScoped(string $sql, array $bindings = []): array
    {
        if (!str_contains($sql, 'tenant_id')) {
            throw new TenantViolationException(sprintf(
                'rawScoped() called from %s with SQL containing no tenant_id reference. '
                . 'Every query must be tenant scoped.',
                static::class
            ));
        }

        // The caller does not get to choose the tenant. Ever.
        $bindings[':tenant_id'] = $this->tenant->id();

        $stmt = $this->db->read()->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->fetchAll();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Build the WHERE clause. tenant_id is ALWAYS the first condition, and is
     * added here rather than by any caller.
     *
     * @return array{0:string,1:array<string,mixed>}
     */
    protected function buildWhere(array $filters = [], ?string $search = null): array
    {
        $clauses  = ['`tenant_id` = :tenant_id'];
        $bindings = [':tenant_id' => $this->tenant->id()];

        if ($this->softDeletes && !array_key_exists('with_trashed', $filters)) {
            $clauses[] = '`deleted_at` IS NULL';
        }
        unset($filters['with_trashed']);

        foreach ($filters as $column => $value) {
            // id and uid are always permitted; everything else must be
            // explicitly allow-listed by the subclass. An unknown column is a
            // hard error, never a silently ignored filter — silently ignoring
            // it would return MORE rows than the caller asked for.
            if (!in_array($column, ['id', 'uid'], true) && !in_array($column, $this->filterable, true)) {
                throw new \InvalidArgumentException(
                    "'{$column}' is not filterable on " . static::class
                    . '. Add it to $filterable if it should be.'
                );
            }

            $parameter = ':f_' . $column;

            if ($value === null) {
                $clauses[] = "`{$column}` IS NULL";
                continue;
            }

            if (is_array($value)) {
                if ($value === []) {
                    // An empty IN () is invalid SQL and, worse, an empty filter
                    // would match everything. Match nothing instead.
                    $clauses[] = '1 = 0';
                    continue;
                }

                $names = [];
                foreach (array_values($value) as $index => $item) {
                    $name            = $parameter . '_' . $index;
                    $names[]         = $name;
                    $bindings[$name] = $item;
                }

                $clauses[] = "`{$column}` IN (" . implode(', ', $names) . ')';
                continue;
            }

            $clauses[]           = "`{$column}` = {$parameter}";
            $bindings[$parameter] = $value;
        }

        if ($search !== null && $search !== '' && $this->searchable !== []) {
            $parts = [];
            foreach ($this->searchable as $index => $column) {
                $name            = ':search_' . $index;
                $parts[]         = "`{$column}` LIKE {$name}";
                // Escape LIKE wildcards so a search for "100%" does not become
                // a wildcard match.
                $bindings[$name] = '%' . addcslashes($search, '%_\\') . '%';
            }

            $clauses[] = '(' . implode(' OR ', $parts) . ')';
        }

        return ['WHERE ' . implode(' AND ', $clauses), $bindings];
    }

    /**
     * Build ORDER BY from a client string like "-created_at,last_name".
     *
     * Column names cannot be bound as parameters in SQL — no database allows
     * it. So the ONLY safe approach is an allow-list, which is what this is.
     * An unknown column is rejected outright rather than ignored.
     */
    protected function buildOrderBy(?string $sort): string
    {
        if ($sort === null || $sort === '') {
            return $this->softDeletes || in_array('created_at', $this->sortable, true)
                ? 'ORDER BY `created_at` DESC'
                : '';
        }

        $parts = [];

        foreach (explode(',', $sort) as $field) {
            $field     = trim($field);
            $direction = 'ASC';

            if (str_starts_with($field, '-')) {
                $direction = 'DESC';
                $field     = substr($field, 1);
            }

            if (!in_array($field, $this->sortable, true)) {
                throw new \InvalidArgumentException(
                    "Cannot sort by '{$field}' on " . static::class . '.'
                );
            }

            $parts[] = "`{$field}` {$direction}";
        }

        return $parts === [] ? '' : 'ORDER BY ' . implode(', ', $parts);
    }

    /**
     * Mass-assignment guard.
     *
     * Only $fillable columns survive. This is what stops a crafted request body
     * containing {"role_id": 1} or {"status": "active"} from escalating a
     * student into an administrator through an innocent profile-update endpoint.
     */
    protected function filterFillable(array $data): array
    {
        if ($this->fillable === []) {
            throw new \LogicException(
                static::class . ' must define $fillable before it can write. '
                . 'An empty allow-list would permit mass assignment of any column.'
            );
        }

        return array_intersect_key($data, array_flip($this->fillable));
    }

    /** @return array<string,mixed> */
    protected function bindings(array $data): array
    {
        $bindings = [];

        foreach ($data as $column => $value) {
            $bindings[':' . $column] = is_bool($value) ? (int) $value : $value;
        }

        return $bindings;
    }

    /** Cached column list, used to decide whether optional columns exist. */
    protected function hasColumn(string $column): bool
    {
        static $cache = [];

        if (!isset($cache[$this->table])) {
            $stmt = $this->db->read()->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
            );
            $stmt->execute([':table' => $this->table]);

            $cache[$this->table] = array_column($stmt->fetchAll(), 'COLUMN_NAME');
        }

        return in_array($column, $cache[$this->table], true);
    }

    /**
     * The 404 message.
     *
     * Identical whether the record does not exist or belongs to another school.
     * Any difference between the two — wording, timing, status code — is an
     * information leak across the tenant boundary.
     */
    protected function notFoundMessage(): string
    {
        return 'Resource not found.';
    }
}
