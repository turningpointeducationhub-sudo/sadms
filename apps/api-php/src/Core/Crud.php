<?php declare(strict_types=1);

namespace App\Core;

use App\Support\Clock;
use App\Support\Uuid;

/**
 * Generic CRUD for the lookup tables.
 *
 * Nine master resources are the same queries with different column names.
 * Written out longhand, a pagination fix has to be applied nine times and will
 * eventually be applied to eight. Modules with real domain logic — orders,
 * products, incentives — are written by hand.
 */
final class Crud
{
    public function __construct(
        private string $table,
        private string $label,
        /** @var array<string,string> field => validation rule */
        private array $rules,
        /** @var array<string> */
        private array $searchable = ['name'],
        /** @var array<string> */
        private array $sortable = ['name', 'created_at'],
        private string $defaultSort = 'name',
        private string $defaultOrder = 'asc',
        /** Column shown as the label by /options. */
        private string $optionLabel = 'name',
        private ?string $optionSublabel = 'code',
        /** Columns that must stay unique per tenant, released on delete. */
        private array $uniqueFields = ['code'],
        /**
         * Related counts, surfaced as `_count`.
         *
         * `['products' => ['products', 'category_id']]` means: count rows in
         * `products` whose `category_id` is this row's id, and expose it as
         * `_count.products`. The screens read these — a Beats column that
         * always shows nought is not a missing feature, it is a wrong number.
         *
         * @var array<string,array{0:string,1:string}>
         */
        private array $counts = [],
        /**
         * Parent objects to nest, e.g. a route's area.
         *
         * `['area' => ['areas', 'area_id']]` produces `area: {id, name, code}`,
         * which is the shape the table reads.
         *
         * @var array<string,array{0:string,1:string}>
         */
        private array $belongsTo = [],
    ) {}

    public function index(Request $request): never
    {
        $query = new ListQuery($request, $this->sortable, $this->defaultSort, $this->defaultOrder);

        $where = ['t.tenant_id = :tenant', 't.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $clauses = [];
            foreach ($this->searchable as $i => $column) {
                $clauses[] = "t.`$column` LIKE :search$i";
                $params["search$i"] = '%' . $query->search . '%';
            }
            $where[] = '(' . implode(' OR ', $clauses) . ')';
        }

        if ($request->query('isActive') !== null) {
            $where[] = 't.is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM `{$this->table}` t WHERE $whereSql",
            $params
        );

        $rows = Database::select(
            sprintf(
                'SELECT t.* FROM `%s` t WHERE %s %s LIMIT %d OFFSET %d',
                $this->table,
                $whereSql,
                $query->orderBy('t'),
                $query->perPage,
                $query->offset()
            ),
            $params
        );

        Response::paginated(
            array_map([$this, 'present'], $this->decorate($rows)),
            $total,
            $query->page,
            $query->perPage
        );
    }

    /**
     * Attach related counts and parent objects.
     *
     * One query per relation for the whole page, not one per row: at 25 rows
     * that is the difference between a handful of queries and a hundred.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function decorate(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_column($rows, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // ---- counts ----------------------------------------------------
        $countsById = [];

        foreach ($this->counts as $alias => [$table, $foreignKey]) {
            // Table and column come from this class's own configuration, never
            // from a request, so they are safe to interpolate.
            $rowsFound = Database::select(
                sprintf(
                    'SELECT `%s` AS owner, COUNT(*) AS n FROM `%s`
                      WHERE `%s` IN (%s) AND deleted_at IS NULL GROUP BY `%s`',
                    $foreignKey, $table, $foreignKey, $placeholders, $foreignKey
                ),
                $ids
            );

            foreach ($rowsFound as $found) {
                $countsById[$found['owner']][$alias] = (int) $found['n'];
            }
        }

        // ---- parent objects --------------------------------------------
        $parents = [];

        foreach ($this->belongsTo as $alias => [$table, $column]) {
            $parentIds = array_values(array_unique(array_filter(array_column($rows, $column))));

            if ($parentIds === []) {
                continue;
            }

            $marks = implode(',', array_fill(0, count($parentIds), '?'));

            foreach (Database::select(
                sprintf('SELECT id, name, code FROM `%s` WHERE id IN (%s)', $table, $marks),
                $parentIds
            ) as $parent) {
                $parents[$alias][$parent['id']] = $parent;
            }
        }

        foreach ($rows as &$row) {
            // Always present, so `row._count.retailers` never reads through
            // undefined and takes the page down.
            $row['_count'] = array_fill_keys(array_keys($this->counts), 0);

            foreach ($countsById[$row['id']] ?? [] as $alias => $n) {
                $row['_count'][$alias] = $n;
            }

            foreach ($this->belongsTo as $alias => [, $column]) {
                $row[$alias] = $parents[$alias][$row[$column]] ?? null;
            }
        }

        return $rows;
    }

    /**
     * Lightweight list for dropdowns.
     *
     * Exists because paging a full list into a picker hits the perPage cap and
     * returns 422 — which is exactly how a retailer dropdown once came back
     * empty with no error anyone could see.
     */
    public function options(Request $request): never
    {
        $rows = Database::select(
            sprintf(
                'SELECT id, `%s` AS label%s FROM `%s`
                  WHERE tenant_id = :tenant AND deleted_at IS NULL AND is_active = 1
                  ORDER BY `%s` ASC LIMIT 500',
                $this->optionLabel,
                $this->optionSublabel !== null ? ", `{$this->optionSublabel}` AS sublabel" : '',
                $this->table,
                $this->optionLabel
            ),
            ['tenant' => Auth::tenantId()]
        );

        Response::json($rows);
    }

    public function show(Request $request, array $params): never
    {
        Response::json($this->present($this->find($params['id'])));
    }

    public function store(Request $request): never
    {
        $data = Validator::validate($request->all(), $this->rules);

        $row = ['id' => Uuid::v4(), 'tenant_id' => Auth::tenantId()] + $this->toColumns($data);

        Database::insert($this->table, $row);
        Audit::record('created', $this->table, $row['id'], $this->label . ' created');

        Response::created($this->present($this->find($row['id'])));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        // Only the fields actually sent are validated, so a PATCH does not
        // have to resend the whole record.
        $rules = array_intersect_key($this->rules, $request->all());
        $data = Validator::validate($request->all(), $rules);

        if ($data !== []) {
            Database::update(
                $this->table,
                $this->toColumns($data),
                'id = :id AND tenant_id = :tenant',
                ['id' => $existing['id'], 'tenant' => Auth::tenantId()]
            );
        }

        Audit::record('updated', $this->table, $existing['id'], $this->label . ' updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    public function destroy(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        /*
         * Soft delete, with unique codes released.
         *
         * Without the tombstone the row is hidden but its `code` stays
         * occupied for ever, so re-creating it fails with a 409 that cannot be
         * cleared from the UI. The prefix keeps the old value legible in the
         * database while freeing the original.
         */
        $updates = ['deleted_at' => Clock::utc(), 'is_active' => 0];

        foreach ($this->uniqueFields as $field) {
            if (array_key_exists($field, $existing) && $existing[$field] !== null) {
                $updates[$field] = 'del:' . substr($existing['id'], 0, 8) . ':' . $existing[$field];
            }
        }

        Database::update(
            $this->table,
            $updates,
            'id = :id AND tenant_id = :tenant',
            ['id' => $existing['id'], 'tenant' => Auth::tenantId()]
        );

        Audit::record('deleted', $this->table, $existing['id'], $this->label . ' deleted');

        Response::noContent();
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        $row = Database::selectOne(
            sprintf('SELECT * FROM `%s` WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL', $this->table),
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        // 404 rather than 403 for another tenant's row: confirming it exists
        // is itself a leak.
        if ($row === null) {
            throw HttpException::notFound($this->label);
        }

        return $row;
    }

    /** camelCase from the client -> snake_case columns. */
    private function toColumns(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $column = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key) ?? $key);
            $out[$column] = is_bool($value) ? (int) $value : $value;
        }

        return $out;
    }

    private function present(array $row): array
    {
        $extras = [];
        foreach (array_merge(['_count'], array_keys($this->belongsTo)) as $key) {
            if (array_key_exists($key, $row)) {
                $extras[$key] = $row[$key];
                unset($row[$key]);
            }
        }

        // `_count` keeps its underscore; camel-casing it would give `count`,
        // which is not what the screens read.
        return Presenter::row($row) + $extras;
    }
}
