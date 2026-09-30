<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crud;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\IncentiveEngine;
use App\Support\Uuid;

/**
 * incentive_rules gained a child collection (Bag slabs) that the generic
 * Crud factory has no concept of, so — per the project's own convention that
 * domain-heavy resources are "written by hand" — store()/update() no longer
 * delegate to Crud for this resource. index()/show()/destroy()/options()
 * still do; nothing about reading or deleting a rule changed.
 */
final class IncentiveController
{
    /** Kept identical to before, plus BAG/BAG_SLAB — every existing value still validates exactly as it did. */
    private const RULE_RULES = [
        'name' => 'required|string|max:160',
        'period' => 'nullable|in:DAILY,WEEKLY,MONTHLY,QUARTERLY,YEARLY',
        'metric' => 'nullable|in:WEIGHT_KG,REVENUE,ORDER_COUNT,RETAILER_COUNT,BAG',
        'basis' => 'nullable|in:TARGET_SLAB,PER_KG,PER_UNIT,PER_REVENUE,THRESHOLD,BAG_SLAB',
        'scope' => 'nullable|in:ALL,PRODUCT,CATEGORY,BRAND',
        'productId' => 'nullable|uuid',
        'categoryId' => 'nullable|uuid',
        'brandId' => 'nullable|uuid',
        'fromPercent' => 'nullable|number|min:0|max:1000',
        'toPercent' => 'nullable|number|min:0|max:1000',
        'incentiveAmount' => 'nullable|number|min:0',
        'ratePerUnit' => 'nullable|number|min:0',
        'minQuantity' => 'nullable|number|min:0',
        'maxPayout' => 'nullable|number|min:0',
        'priority' => 'nullable|int|min:0|max:999',
        'isActive' => 'nullable|bool',
        'validFrom' => 'nullable|date',
        'validUntil' => 'nullable|date',
    ];

    public function rules(): Crud
    {
        return new Crud(
            table: 'incentive_rules', label: 'Incentive rule',
            rules: self::RULE_RULES,
            searchable: ['name'],
            sortable: ['name', 'priority', 'basis', 'created_at'],
            defaultSort: 'priority',
            defaultOrder: 'desc',
            optionSublabel: null,
            uniqueFields: [],
        );
    }

    /** Cross-field rules the schema alone cannot express, plus the Bag slab table. */
    public function store(Request $request): never
    {
        $this->assertCoherent($request->all());

        $data = Validator::validate($request->all(), self::RULE_RULES);
        $this->assertSlabsPresentWhenRequired($data['basis'] ?? 'TARGET_SLAB', $request, null);

        $id = Uuid::v4();

        Database::transaction(function () use ($id, $data, $request): void {
            Database::insert('incentive_rules', ['id' => $id, 'tenant_id' => Auth::tenantId()] + $this->toColumns($data));
            $this->syncSlabs($id, $request);
        });

        Audit::record('created', 'incentive_rules', $id, 'Incentive rule ' . $data['name'] . ' created');

        Response::created($this->present($this->find($id)));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);
        $this->assertCoherent($request->all(), true);

        $rules = array_intersect_key(self::RULE_RULES, $request->all());
        $data = Validator::validate($request->all(), $rules);

        $effectiveBasis = $data['basis'] ?? $existing['basis'];
        $this->assertSlabsPresentWhenRequired($effectiveBasis, $request, $existing['id']);

        Database::transaction(function () use ($existing, $data, $request): void {
            if ($data !== []) {
                Database::update('incentive_rules', $this->toColumns($data), 'id = :id AND tenant_id = :tenant',
                    ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
            }
            $this->syncSlabs($existing['id'], $request);
        });

        Audit::record('updated', 'incentive_rules', $existing['id'], 'Incentive rule updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    /** A rule's Bag slabs — fetched separately so index()/show() stay the plain, unmodified Crud response. */
    public function slabs(Request $request, array $params): never
    {
        $this->find($params['id']);

        $rows = Database::select(
            'SELECT * FROM incentive_rule_slabs WHERE incentive_rule_id = :r ORDER BY min_quantity ASC',
            ['r' => $params['id']]
        );

        Response::json(Presenter::rows($rows));
    }

    public function calculate(Request $request): never
    {
        Response::json(IncentiveEngine::calculate($this->filters($request)));
    }

    /**
     * The Sales Executive's own read-only "Today" and "Monthly" Bag
     * incentive cards. Unlike calculate(), this always returns the unearned
     * case too (progress with no reward yet is exactly what the card is
     * for) and resolves which single scheme is "the" active one itself,
     * rather than asking the caller to pick from a filtered list.
     */
    public function bagSummary(Request $request): never
    {
        $executiveId = Auth::role() === 'SALES_EXECUTIVE'
            ? Auth::salesExecutiveId()
            : $request->query('salesExecutiveId');

        if (!is_string($executiveId) || $executiveId === '') {
            throw HttpException::businessRule('salesExecutiveId', 'Choose a sales executive.');
        }

        $businessDate = Clock::businessDate('Y-m-d');
        $monthStart = Clock::monthStart();

        $dailyRule = $this->activeBagRule('DAILY');
        $monthlyRule = $this->activeBagRule('MONTHLY');

        Response::json([
            'businessDate' => $businessDate,
            'daily' => $dailyRule === null ? null : [
                'ruleId' => $dailyRule['id'],
                'ruleName' => $dailyRule['name'],
            ] + IncentiveEngine::bagSlabSnapshot($dailyRule, $executiveId, $businessDate, $businessDate),
            'monthly' => $monthlyRule === null ? null : [
                'ruleId' => $monthlyRule['id'],
                'ruleName' => $monthlyRule['name'],
            ] + IncentiveEngine::bagSlabSnapshot($monthlyRule, $executiveId, $monthStart, $businessDate),
        ]);
    }

    // -----------------------------------------------------------------

    /** The highest-priority active BAG_SLAB rule for a period, covering today — or null if the admin has not configured one yet. */
    private function activeBagRule(string $period): ?array
    {
        $today = Clock::businessDate('Y-m-d');

        return Database::selectOne(
            "SELECT * FROM incentive_rules
              WHERE tenant_id = :tenant AND deleted_at IS NULL AND is_active = 1
                AND basis = 'BAG_SLAB' AND period = :period
                AND (valid_from IS NULL OR valid_from <= :to)
                AND (valid_until IS NULL OR valid_until >= :from)
              ORDER BY priority DESC, name ASC LIMIT 1",
            [
                'tenant' => Auth::tenantId(),
                'period' => $period,
                'to' => $today . ' 23:59:59',
                'from' => $today . ' 00:00:00',
            ]
        );
    }

    /**
     * Replace-not-merge, exactly like syncBeatSchedule()/syncCoverage()
     * elsewhere in this app: the `slabs` key being absent from the payload
     * means "not being edited" — an existing rule's slabs are left alone.
     * An explicit array, even empty, replaces the whole set.
     */
    private function syncSlabs(string $ruleId, Request $request): void
    {
        $slabs = $request->input('slabs');

        if (!is_array($slabs)) {
            return;
        }

        $seen = [];
        $normalized = [];

        foreach ($slabs as $slab) {
            if (!is_array($slab)) {
                continue;
            }

            $minQuantity = $slab['minQuantity'] ?? null;
            $rewardAmount = $slab['rewardAmount'] ?? null;

            if (!is_numeric($minQuantity) || (float) $minQuantity <= 0) {
                throw HttpException::businessRule('slabs', 'Each slab needs a minimum Full Bag count greater than zero.');
            }
            if (!is_numeric($rewardAmount) || (float) $rewardAmount < 0) {
                throw HttpException::businessRule('slabs', 'Each slab needs a reward amount of zero or more.');
            }

            $minQuantityInt = (int) $minQuantity;

            if (isset($seen[$minQuantityInt])) {
                throw HttpException::businessRule('slabs',
                    'Two slabs cannot share the same minimum Full Bag count (' . $minQuantityInt . ').');
            }

            $seen[$minQuantityInt] = true;
            $normalized[] = ['minQuantity' => $minQuantityInt, 'rewardAmount' => (string) $rewardAmount];
        }

        Database::run('DELETE FROM incentive_rule_slabs WHERE incentive_rule_id = :r', ['r' => $ruleId]);

        foreach ($normalized as $slab) {
            Database::insert('incentive_rule_slabs', [
                'id' => Uuid::v4(),
                'incentive_rule_id' => $ruleId,
                'min_quantity' => $slab['minQuantity'],
                'reward_amount' => $slab['rewardAmount'],
            ]);
        }
    }

    /**
     * A Bag slab scheme with no slabs pays nothing and would silently do
     * so — the same reasoning assertCoherent() already applies to every
     * other basis. Only enforced for BAG_SLAB; every other basis is
     * unaffected.
     */
    private function assertSlabsPresentWhenRequired(string $basis, Request $request, ?string $existingRuleId): void
    {
        if ($basis !== 'BAG_SLAB') {
            return;
        }

        $slabs = $request->input('slabs');

        // Not being touched on an update to a rule that already has slabs —
        // nothing to enforce; syncSlabs() will leave them exactly as they are.
        if ($slabs === null && $existingRuleId !== null) {
            $hasExisting = Database::scalar(
                'SELECT 1 FROM incentive_rule_slabs WHERE incentive_rule_id = :r LIMIT 1',
                ['r' => $existingRuleId]
            );

            if ($hasExisting !== null) {
                return;
            }
        }

        if (!is_array($slabs) || $slabs === []) {
            throw HttpException::businessRule('slabs', 'A Bag slab scheme needs at least one slab.');
        }
    }

    private function filters(Request $request): array
    {
        return [
            'from' => (string) $request->query('from', Clock::monthStart()),
            'to' => (string) $request->query('to', Clock::businessDate()),
            // An executive may only ever see their own incentive.
            'salesExecutiveId' => Auth::role() === 'SALES_EXECUTIVE'
                ? (Auth::salesExecutiveId() ?? '__none__')
                : $request->query('salesExecutiveId'),
            'areaId' => $request->query('areaId'),
            'productId' => $request->query('productId'),
            'categoryId' => $request->query('categoryId'),
            'brandId' => $request->query('brandId'),
            'basis' => $request->query('basis'),
            'includeUnearned' => $request->query('includeUnearned') === 'true',
        ];
    }

    /**
     * A scheme that silently pays nothing is worse than one that refuses to
     * save, so each of these is a hard rejection rather than a warning.
     */
    private function assertCoherent(array $data, bool $partial = false): void
    {
        $basis = $data['basis'] ?? 'TARGET_SLAB';
        $scope = $data['scope'] ?? 'ALL';

        foreach (['PRODUCT' => 'productId', 'CATEGORY' => 'categoryId', 'BRAND' => 'brandId'] as $scopeName => $field) {
            if ($scope === $scopeName && empty($data[$field])) {
                throw HttpException::businessRule($field, 'Choose what this scheme applies to.');
            }
        }

        $amount = (float) ($data['incentiveAmount'] ?? 0);
        $rate = (float) ($data['ratePerUnit'] ?? 0);

        if ($basis === 'THRESHOLD') {
            // Without a bar the rule pays in every period that had any sale at
            // all, which is an expensive way to express "no scheme".
            if ((float) ($data['minQuantity'] ?? 0) <= 0) {
                throw HttpException::businessRule('minQuantity',
                    'Set the quantity that must be reached in each period — e.g. 500 for a 500 KG daily scheme.');
            }
            if ($amount <= 0 && $rate <= 0) {
                throw HttpException::businessRule('incentiveAmount',
                    'Set the amount paid for each period that clears the threshold.');
            }
        } elseif ($basis === 'TARGET_SLAB') {
            if ($amount <= 0 && $rate <= 0 && !$partial) {
                throw HttpException::businessRule('incentiveAmount',
                    'A target slab must pay either a flat amount or a rate per unit.');
            }
            // A slab measures achievement against a target, which exists only
            // for the whole book — scoping it would compare unlike things.
            if ($scope !== 'ALL') {
                throw HttpException::businessRule('scope',
                    'A target slab is measured against the overall target, so it cannot be scoped.');
            }
        } elseif ($basis === 'BAG_SLAB') {
            // Bag slabs are measured against total Bag-equivalent DELIVERED
            // sales, the same reasoning TARGET_SLAB already applies —
            // scoping it to one product/category/brand would compare unlike
            // things (a Bag total that only ever counted part of it).
            if ($scope !== 'ALL') {
                throw HttpException::businessRule('scope',
                    'A Bag slab scheme is measured against total Bag-equivalent sales, so it cannot be scoped.');
            }
        } elseif ($rate <= 0 && $amount <= 0 && !$partial) {
            throw HttpException::businessRule('ratePerUnit', 'Set a rate — this scheme would pay nothing.');
        }

        if ($basis === 'PER_REVENUE' && $rate > 100) {
            throw HttpException::businessRule('ratePerUnit', 'A revenue share is a percentage and cannot exceed 100.');
        }
    }

    /** Mirrors Crud's own — kept local now that store()/update() no longer delegate to it for this resource. */
    private function toColumns(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $column = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key) ?? $key);
            $out[$column] = is_bool($value) ? (int) $value : $value;
        }

        return $out;
    }

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT * FROM incentive_rules WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Incentive rule');
        }

        return $row;
    }

    private function present(array $row): array
    {
        return Presenter::row($row);
    }
}
