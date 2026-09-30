<?php declare(strict_types=1);

namespace App\Core;

/**
 * Pagination, search and sorting, applied uniformly to every list endpoint.
 */
final class ListQuery
{
    public int $page;
    public int $perPage;
    public string $search;
    public ?string $sort;
    public string $order;

    /**
     * @param array<string> $sortable  Allow-list of sortable columns.
     */
    public function __construct(
        Request $request,
        private array $sortable,
        private string $defaultSort,
        private string $defaultOrder = 'asc',
    ) {
        $this->page = max(1, (int) $request->query('page', 1));

        // Capped at 100. `?perPage=1000000` is a denial-of-service request
        // wearing a pagination costume.
        $this->perPage = min(100, max(1, (int) $request->query('perPage', 100)));

        $this->search = trim((string) $request->query('search', ''));

        $sort = $request->query('sort');
        $this->sort = is_string($sort) && in_array($sort, $this->sortable, true) ? $sort : $defaultSort;

        $order = strtolower((string) $request->query('order', ''));

        /*
         * The direction is decided per list, not globally. A schema-level
         * default of 'asc' in the Node original meant every module's declared
         * preference was dead code and the orders screen opened on the oldest
         * order in the book.
         */
        $this->order = in_array($order, ['asc', 'desc'], true) ? $order : $this->defaultOrder;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * ORDER BY fragment.
     *
     * The column has already been resolved against the allow-list, which is
     * the boundary that stops `?sort=password_hash` ordering by a secret and
     * leaking it a row at a time.
     *
     * $tiebreakColumn is opt-in and omitted by every caller that predates
     * it, so their generated SQL is unchanged. A caller whose primary sort
     * column can tie (e.g. several rows created in the same millisecond)
     * passes one to keep pagination deterministic — without it, MySQL's
     * ordering among tied rows is not guaranteed stable across two separate
     * paginated queries, which can surface as a row skipped or repeated
     * across pages.
     */
    public function orderBy(string $alias = '', string $tiebreakColumn = ''): string
    {
        $column = $this->sort ?? $this->defaultSort;
        $prefix = $alias !== '' && !str_contains($column, '.') ? $alias . '.' : '';
        $direction = strtoupper($this->order);

        $sql = sprintf('ORDER BY %s`%s` %s', $prefix, $column, $direction);

        if ($tiebreakColumn !== '' && $tiebreakColumn !== $column) {
            $sql .= sprintf(', %s`%s` DESC', $prefix, $tiebreakColumn);
        }

        return $sql;
    }
}
