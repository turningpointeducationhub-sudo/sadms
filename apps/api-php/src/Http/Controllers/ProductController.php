<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Money;
use App\Support\Uuid;
use App\Domain\Stock;

final class ProductController
{
    private const SORTABLE = ['name', 'sku', 'mrp', 'retailer_price', 'stock_qty', 'created_at'];

    private const RULES = [
        'sku' => 'required|string|max:50',
        'name' => 'required|string|max:200',
        'description' => 'nullable|string|max:2000',
        'imageUrl' => 'nullable|string|max:500',
        'barcode' => 'nullable|string|max:50',
        'hsnCode' => 'nullable|string|max:8',
        'categoryId' => 'nullable|uuid',
        'brandId' => 'nullable|uuid',
        'unitId' => 'required|uuid',
        'taxRateId' => 'required|uuid',
        'mrp' => 'required|number|min:0',
        'distributorPrice' => 'required|number|min:0',
        'retailerPrice' => 'required|number|min:0',
        'purchasePrice' => 'required|number|min:0',
        'isTaxInclusive' => 'nullable|bool',
        'weightKg' => 'nullable|number|min:0',
        'volumeLtr' => 'nullable|number|min:0',
        'packSize' => 'nullable|int|min:1',
        // Incentive Bag-equivalence config — independent of packSize ("units
        // per case"), which stays a logistics figure this never touches.
        // Neither is required: a product with neither set simply cannot be
        // converted to Bags yet, which BagCalculator treats as "not
        // applicable", never as zero.
        'bagSizeKg' => 'nullable|number|min:0',
        'bagSizePieces' => 'nullable|int|min:1',
        'minOrderQty' => 'nullable|number|min:0',
        'stockQty' => 'nullable|number|min:0',
        'reorderLevel' => 'nullable|number|min:0',
        'isActive' => 'nullable|bool',
    ];

    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'name');

        $where = ['p.tenant_id = :tenant', 'p.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $where[] = '(p.name LIKE :s0 OR p.sku LIKE :s1 OR p.barcode LIKE :s2)';
            // A named placeholder cannot be reused in one statement when
            // prepares are not emulated, so each column gets its own.
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }
        foreach (['categoryId' => 'category_id', 'brandId' => 'brand_id'] as $key => $column) {
            if (is_string($request->query($key))) {
                $where[] = "p.$column = :$column";
                $params[$column] = $request->query($key);
            }
        }
        if ($request->query('isActive') !== null) {
            $where[] = 'p.is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }
        if ($request->query('lowStock') === 'true') {
            $where[] = 'p.reorder_level > 0 AND (p.stock_qty - ' . Stock::committedSql('p')
                . ') <= p.reorder_level';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM products p WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT p.*, c.name AS category_name, b.name AS brand_name,
                        u.code AS unit_code, tr.rate AS tax_rate_value,
                        ' . Stock::selectColumns('p') . '
                   FROM products p
                   LEFT JOIN categories c ON c.id = p.category_id
                   LEFT JOIN brands b     ON b.id = p.brand_id
                   LEFT JOIN units u      ON u.id = p.unit_id
                   LEFT JOIN tax_rates tr ON tr.id = p.tax_rate_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql,
                $query->orderBy('p'),
                $query->perPage,
                $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    public function show(Request $request, array $params): never
    {
        Response::json($this->present($this->find($params['id'])));
    }

    public function store(Request $request): never
    {
        $this->assertBagSizePiecesIsWholeNumber($request->all());
        $data = Validator::validate($request->all(), self::RULES);

        $this->assertPricesAreCoherent($data);
        $this->assertReferencesBelongToTenant($data);
        $this->assertBagConfigCoherent($data);

        $id = Uuid::v4();
        $opening = $data['stockQty'] ?? '0';

        Database::transaction(function () use ($id, $data, $opening): void {
            Database::insert('products', ['id' => $id, 'tenant_id' => Auth::tenantId()] + $this->columns($data));

            // Opening stock is a movement, not just a number. Without the
            // ledger entry the running balance cannot be reconstructed or
            // audited.
            if (Money::compare((string) $opening, '0') > 0) {
                $this->recordMovement($id, 'ADJUSTMENT', (string) $opening, (string) $opening, 'Opening stock');
            }
        });

        Audit::record('created', 'product', $id, 'Product ' . $data['sku'] . ' created');

        Response::created($this->present($this->find($id)));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);
        $this->assertBagSizePiecesIsWholeNumber($request->all());
        $rules = array_intersect_key(self::RULES, $request->all());
        $data = Validator::validate($request->all(), $rules);

        // Prices are checked against the MERGED record, so changing only the
        // MRP still cannot leave it below the retailer price.
        $merged = [
            'purchasePrice' => $data['purchasePrice'] ?? $existing['purchase_price'],
            'distributorPrice' => $data['distributorPrice'] ?? $existing['distributor_price'],
            'retailerPrice' => $data['retailerPrice'] ?? $existing['retailer_price'],
            'mrp' => $data['mrp'] ?? $existing['mrp'],
        ];
        $this->assertPricesAreCoherent($merged);
        $this->assertReferencesBelongToTenant($data);
        $this->assertBagConfigCoherent($data);

        // stock_qty is deliberately not editable here: it moves through the
        // stock endpoint so every change leaves a ledger entry.
        unset($data['stockQty']);

        if ($data !== []) {
            Database::update('products', $this->columns($data), 'id = :id AND tenant_id = :tenant',
                ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
        }

        Audit::record('updated', 'product', $existing['id'], 'Product ' . $existing['sku'] . ' updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    public function destroy(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        Database::update('products', [
            'deleted_at' => Clock::utc(),
            'is_active' => 0,
            // Release the SKU so it can be used again.
            'sku' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['sku'],
        ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

        Audit::record('deleted', 'product', $existing['id'], 'Product ' . $existing['sku'] . ' deleted');

        Response::noContent();
    }

    /** Manual stock adjustment, always through the ledger. */
    public function adjustStock(Request $request, array $params): never
    {
        $product = $this->find($params['id']);

        $data = Validator::validate($request->all(), [
            'quantity' => 'required|number',
            'type' => 'required|in:PURCHASE,ADJUSTMENT,DAMAGE,RETURN',
            'remarks' => 'nullable|string|max:500',
        ]);

        /*
         * The quantity is signed — the form says "Positive to add stock, negative to remove it" — and the type
         * names a direction for three of the four choices. A type that disagrees with the sign is refused rather
         * than reinterpreted, so a "Damage / loss" can never raise stock (P26, finding S5). Adjustment is the
         * one type that may go either way. Zero changes nothing and is not a movement.
         */
        $sign = Money::compare((string) $data['quantity'], '0');
        $wrongWay = match ($data['type']) {
            'PURCHASE' => $sign < 0 ? 'A purchase adds stock: enter a positive quantity.' : null,
            'RETURN' => $sign < 0 ? 'A return adds stock: enter a positive quantity.' : null,
            'DAMAGE' => $sign > 0 ? 'Damage or loss removes stock: enter a negative quantity, for example -5.' : null,
            default => null,
        };
        if ($sign === 0) {
            $wrongWay = 'Enter a quantity other than zero.';
        }
        if ($wrongWay !== null) {
            throw HttpException::businessRule('quantity', $wrongWay);
        }

        $balance = Database::transaction(function () use ($product, $data) {
            // Locked so two adjustments cannot both read the same balance and
            // write conflicting results.
            $locked = Database::lockRow('products', $product['id'], Auth::tenantId());
            $after = Money::add((string) $locked['stock_qty'], (string) $data['quantity']);

            if (Money::compare($after, '0') < 0) {
                throw HttpException::businessRule('quantity',
                    'That adjustment would take stock below zero. Current stock is ' . $locked['stock_qty'] . '.');
            }

            Database::update('products', ['stock_qty' => $after], 'id = :id', ['id' => $product['id']]);

            $this->recordMovement($product['id'], $data['type'], (string) $data['quantity'], $after,
                $data['remarks'] ?? 'Manual adjustment');

            return $after;
        });

        /*
         * Recording stock below what is already promised is permitted — damage
         * is damage, and a system that refuses to hear it gets worked around.
         * It is written down instead, because the orders it strands will be
         * noticed later and the reason should not have to be reconstructed.
         */
        $committed = Money::sub((string) $balance, Stock::availableFor($product['id'], Auth::tenantId()));
        // Money::add carries bcmath's full scale, which reads as 4.0000000000
        // in an audit line meant for a person.
        $note = 'Stock adjusted by ' . Money::weight((string) $data['quantity'])
              . ' to ' . Money::weight((string) $balance);

        if (Money::compare((string) $balance, $committed) < 0) {
            $note .= ' — leaves ' . Money::weight(Money::sub($committed, (string) $balance))
                   . ' short of the ' . Money::weight($committed) . ' on open orders';
        }

        Audit::record('adjusted', 'product', $product['id'], $note);

        Response::json($this->present($this->find($product['id'])));
    }

    public function stockMovements(Request $request, array $params): never
    {
        $product = $this->find($params['id']);

        $rows = Database::select(
            'SELECT sm.*, u.name AS created_by_name
               FROM stock_movements sm
               LEFT JOIN users u ON u.id = sm.created_by_user_id
              WHERE sm.product_id = :id AND sm.tenant_id = :tenant
              ORDER BY sm.created_at DESC LIMIT 100',
            ['id' => $product['id'], 'tenant' => Auth::tenantId()]
        );

        // Presented plainly. The product presenter would graft category, brand
        // and tax-rate objects onto every movement row, which are not part of
        // a stock movement and only confuse whoever reads the response.
        Response::json(Presenter::rows($rows));
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT p.*, c.name AS category_name, b.name AS brand_name,
                    u.code AS unit_code, tr.rate AS tax_rate_value,
                    ' . Stock::selectColumns('p') . '
               FROM products p
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN brands b     ON b.id = p.brand_id
               LEFT JOIN units u      ON u.id = p.unit_id
               LEFT JOIN tax_rates tr ON tr.id = p.tax_rate_id
              WHERE p.id = :id AND p.tenant_id = :tenant AND p.deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Product');
        }

        return $row;
    }

    /**
     * A price ladder that must not invert.
     *
     * Selling below cost, or above MRP, is almost always a typo — and an
     * invoice above MRP is a regulatory problem, not just an accounting one.
     */
    private function assertPricesAreCoherent(array $p): void
    {
        $purchase = (string) ($p['purchasePrice'] ?? 0);
        $distributor = (string) ($p['distributorPrice'] ?? 0);
        $retailer = (string) ($p['retailerPrice'] ?? 0);
        $mrp = (string) ($p['mrp'] ?? 0);

        if (Money::compare($mrp, '0') > 0 && Money::compare($retailer, $mrp) > 0) {
            throw HttpException::businessRule('retailerPrice', 'The retailer price cannot be above the MRP.');
        }
        if (Money::compare($retailer, '0') > 0 && Money::compare($distributor, $retailer) > 0) {
            throw HttpException::businessRule('distributorPrice', 'The distributor price cannot be above the retailer price.');
        }
        if (Money::compare($distributor, '0') > 0 && Money::compare($purchase, $distributor) > 0) {
            throw HttpException::businessRule('purchasePrice', 'The purchase price cannot be above the distributor price.');
        }
    }

    /**
     * `bagSizeKg` must be strictly positive when supplied — zero is not a
     * valid Bag size, unlike weightKg/volumeLtr where zero legitimately
     * means "not measured". `bagSizePieces` is already pinned to a positive
     * integer by its own validator rule (`min:1`), so needs no extra check
     * here.
     */
    private function assertBagConfigCoherent(array $data): void
    {
        if (array_key_exists('bagSizeKg', $data)
            && $data['bagSizeKg'] !== null
            && Money::compare((string) $data['bagSizeKg'], '0') <= 0) {
            throw HttpException::businessRule('bagSizeKg', 'Bag size (KG) must be greater than zero.');
        }
    }

    /**
     * The shared `int` validator rule accepts anything `is_numeric()` and
     * then casts — "10.5" quietly becomes 10 rather than being refused. That
     * is too permissive for a Bag divisor: a rejected fraction is far safer
     * than a Bag count silently computed against the wrong whole number. So
     * this checks the RAW payload before Validator ever touches it.
     */
    private function assertBagSizePiecesIsWholeNumber(array $raw): void
    {
        if (!array_key_exists('bagSizePieces', $raw) || $raw['bagSizePieces'] === null || $raw['bagSizePieces'] === '') {
            return;
        }

        $value = $raw['bagSizePieces'];

        if (!is_numeric($value) || (float) $value !== (float) (int) $value) {
            throw HttpException::businessRule('bagSizePieces', 'Pieces per Bag must be a whole number.');
        }
    }

    /**
     * Every referenced row must belong to the caller's tenant.
     *
     * Tenant scoping applies to queries, not to the ids inside a payload. Left
     * unchecked, tenant A could create a product pointing at tenant B's GST
     * rate — the row would belong to A but its tax would change whenever B
     * edited theirs.
     */
    private function assertReferencesBelongToTenant(array $data): void
    {
        $checks = [
            'categoryId' => ['categories', 'category'],
            'brandId' => ['brands', 'brand'],
            'unitId' => ['units', 'unit'],
            'taxRateId' => ['tax_rates', 'GST rate'],
        ];

        foreach ($checks as $field => [$table, $label]) {
            if (empty($data[$field])) {
                continue;
            }

            $exists = Database::scalar(
                sprintf('SELECT 1 FROM `%s` WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL', $table),
                ['id' => $data[$field], 'tenant' => Auth::tenantId()]
            );

            if ($exists === null) {
                throw HttpException::businessRule($field, 'The selected ' . $label . ' does not exist.');
            }
        }
    }

    private function recordMovement(string $productId, string $type, string $quantity, string $balanceAfter, string $remarks): void
    {
        Database::insert('stock_movements', [
            'id' => Uuid::v4(),
            'tenant_id' => Auth::tenantId(),
            'product_id' => $productId,
            'type' => $type,
            'quantity' => $quantity,
            'balance_after' => $balanceAfter,
            'remarks' => $remarks,
            'created_by_user_id' => Auth::check() ? Auth::id() : null,
        ]);
    }

    private function columns(array $data): array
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
        $out = Presenter::row($row);

        // Shapes the React app already expects from the Node API.
        $out['category'] = ($row['category_name'] ?? null) === null ? null : ['name' => $row['category_name']];
        $out['brand'] = ($row['brand_name'] ?? null) === null ? null : ['name' => $row['brand_name']];

        // The table reads `row.taxRate?.rate`, so this must be an object and
        // not the bare percentage.
        $out['taxRate'] = ($row['tax_rate_value'] ?? null) === null
            ? null
            : ['id' => $row['tax_rate_id'], 'rate' => (float) $row['tax_rate_value']];

        // Sent as an object like the others. The flat `unitCode` alone left
        // anything reading `unit.code` — the stock screen, which states the
        // quantity's unit — silently falling back to the word "units".
        $out['unit'] = ($row['unit_code'] ?? null) === null
            ? null
            : ['id' => $row['unit_id'] ?? null, 'code' => $row['unit_code']];

        return $out;
    }
}
