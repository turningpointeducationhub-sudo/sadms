import { formatCurrency, formatNumber } from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ImageOff, Package, PackagePlus, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import * as React from 'react';
import { toast } from 'sonner';
import { ConfirmDialog, ResourceForm, type FormFieldConfig } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination, Select,
} from '@/components/ui';
import { useCrud, type FieldErrors } from '@/hooks/useCrud';
import { resolveImageUrl } from '@/lib/api';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiList, apiPost, parseApiError } from '@/lib/api';
import { useAuth } from '@/store/auth';

interface ProductRow {
  imageUrl: string | null;
  id: string;
  sku: string;
  name: string;
  description: string | null;
  hsnCode: string | null;
  barcode: string | null;
  mrp: number;
  retailerPrice: number;
  distributorPrice: number;
  purchasePrice: number;
  isTaxInclusive: boolean;
  weightKg: number;
  packSize: number;
  bagSizeKg: number | null;
  bagSizePieces: number | null;
  minOrderQty: number;
  stockQty: number;
  reorderLevel: number;
  isActive: boolean;
  // Foreign keys come back alongside the expanded relations, and the edit
  // form needs the raw ids to preselect its dropdowns.
  categoryId: string | null;
  brandId: string | null;
  unitId: string;
  taxRateId: string;
  category: { id: string; name: string } | null;
  brand: { id: string; name: string } | null;
  unit: { code: string } | null;
  taxRate: { rate: number } | null;
}

export function ProductsPage() {
  const params = useListParams({ sort: 'name' });
  const canManage = useAuth((state) => state.hasRole('SUPER_ADMIN'));

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<ProductRow | null>(null);
  const [deleting, setDeleting] = React.useState<ProductRow | null>(null);
  const [adjustingStock, setAdjustingStock] = React.useState<ProductRow | null>(null);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // Only react to the debounced term; including params would loop.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const products = useQuery({
    queryKey: ['products', params.queryParams],
    queryFn: () => apiList<ProductRow>('/products', params.queryParams),
    placeholderData: (previous) => previous,
  });

  const categories = useOptions('/masters/categories');

  const brands = useOptions('/masters/brands');

  // Units and GST rates are only needed by the form, so they are fetched
  // lazily rather than on every visit to the list.
  const units = useOptions('/masters/units', { enabled: formOpen });
  const taxRates = useOptions('/masters/tax-rates', { enabled: formOpen });

  // Units' /options sublabel is the unit's code (KG, PCS, BAG, …) — this maps
  // the selected unitId back to that code so the Bag-conversion fields below
  // can show themselves for the right unit rather than guessing from the name.
  const unitCodeById = React.useMemo(() => {
    const map: Record<string, string> = {};
    for (const option of units.data ?? []) {
      if (option.sublabel) map[option.id] = option.sublabel;
    }
    return map;
  }, [units.data]);

  const crud = useCrud<ProductRow>({
    endpoint: '/products',
    queryKey: ['products'],
    label: 'Product',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  const queryClient = useQueryClient();
  const [stockFieldErrors, setStockFieldErrors] = React.useState<FieldErrors>({});

  /**
   * Stock only ever moves through /products/:id/stock, never a plain field
   * edit — every change needs a reason and lands in the movement ledger the
   * API keeps for audit and reconciliation.
   */
  const adjustStock = useMutation({
    mutationFn: ({ id, data }: { id: string; data: Record<string, unknown> }) =>
      apiPost(`/products/${id}/stock`, data),
    onSuccess: async () => {
      setStockFieldErrors({});
      toast.success('Stock updated.');
      await queryClient.invalidateQueries({ queryKey: ['products'] });
      setAdjustingStock(null);
    },
    onError: (error) => {
      const parsed = parseApiError(error);
      setStockFieldErrors(parsed.details ?? {});
      toast.error(parsed.message);
    },
  });

  const stockFields: FormFieldConfig[] = [
    { name: 'type', label: 'Movement type', type: 'select', required: true,
      options: [
        { value: 'PURCHASE', label: 'Purchase (stock in)' },
        { value: 'ADJUSTMENT', label: 'Adjustment' },
        { value: 'DAMAGE', label: 'Damage / loss (stock out)' },
        { value: 'RETURN', label: 'Return (stock in)' },
      ] },
    // P26 (finding S5) — the API refuses a quantity whose sign contradicts the
    // type, and its message lands under this field; the hint states the rule.
    { name: 'quantity', label: 'Quantity', type: 'number', required: true, step: '1',
      hint: 'Positive adds stock, negative removes it. Purchase and Return must be positive, Damage / loss negative (e.g. -5); Adjustment either way.' },
    { name: 'remarks', label: 'Remarks', type: 'textarea', rows: 2, maxLength: 500, span: 'full' },
  ];

  /**
   * Field layout mirrors the order the data is actually gathered in: identity
   * first, then tax, then the price ladder, then logistics. The pricing
   * section carries the hint about the expected ordering because that is the
   * constraint the server will reject on.
   */
  const productFields: FormFieldConfig[] = [
    { name: 'sku', label: 'SKU', required: true, maxLength: 50, uppercase: true, section: 'Identity' },
    { name: 'name', label: 'Product name', required: true, maxLength: 200, span: 2, section: 'Identity',
      hint: 'Include the pack size, e.g. "Parle-G Gold 1kg".' },
    { name: 'categoryId', label: 'Category', type: 'select', section: 'Identity',
      options: categories.asSelect() },
    { name: 'brandId', label: 'Brand', type: 'select', section: 'Identity',
      options: brands.asSelect() },
    { name: 'unitId', label: 'Unit of measure', type: 'select', required: true, section: 'Identity',
      options: units.asSelect(true) },
    { name: 'description', label: 'Description', type: 'textarea', maxLength: 2000, rows: 2, span: 'full', section: 'Identity' },
    { name: 'imageUrl', label: 'Product image', type: 'image', span: 'full', section: 'Identity',
      hint: 'Shown on order screens and the retailer catalogue.' },

    { name: 'taxRateId', label: 'GST rate', type: 'select', required: true, section: 'Taxation',
      options: taxRates.asSelect(true) },
    { name: 'hsnCode', label: 'HSN code', maxLength: 8, section: 'Taxation',
      hint: 'Must be exactly 4, 6 or 8 digits.' },
    { name: 'isTaxInclusive', label: 'Prices include GST', type: 'checkbox', section: 'Taxation',
      hint: 'Standard for Indian FMCG, where MRP is tax-inclusive.' },

    { name: 'purchasePrice', label: 'Purchase price', type: 'number', required: true, min: 0, step: '0.01',
      section: 'Pricing', hint: 'Your landed cost.' },
    { name: 'distributorPrice', label: 'Distributor price (PTD)', type: 'number', required: true, min: 0, step: '0.01', section: 'Pricing' },
    { name: 'retailerPrice', label: 'Retailer price (PTR)', type: 'number', required: true, min: 0, step: '0.01',
      section: 'Pricing', hint: 'What you bill the shop.' },
    { name: 'mrp', label: 'MRP', type: 'number', required: true, min: 0, step: '0.01',
      section: 'Pricing', hint: 'Expected order: purchase ≤ PTD ≤ PTR ≤ MRP.' },

    { name: 'weightKg', label: 'Weight (KG)', type: 'number', min: 0, step: '0.001', section: 'Logistics',
      hint: 'Drives the KG-based target engine.' },
    { name: 'packSize', label: 'Units per case', type: 'number', min: 1, step: '1', section: 'Logistics' },
    { name: 'minOrderQty', label: 'Minimum order qty', type: 'number', min: 1, step: '1', section: 'Logistics' },
    { name: 'barcode', label: 'Barcode', maxLength: 50, section: 'Logistics' },
    { name: 'reorderLevel', label: 'Reorder level', type: 'number', min: 0, step: '1', section: 'Logistics' },
    { name: 'stockQty', label: 'Opening stock', type: 'number', min: 0, step: '1', section: 'Logistics',
      // Stock only moves through the ledger endpoint once the product exists,
      // so this is a create-time field only.
      visible: () => editing === null,
      hint: 'Recorded as an opening stock movement.' },
    { name: 'isActive', label: 'Active in catalogue', type: 'checkbox', section: 'Logistics' },

    // Independent of packSize ("units per case", a logistics figure) — this
    // is purely the Bag-equivalence conversion the incentive engine will use.
    // Shown only for the unit it applies to, matched by the unit's own code
    // rather than any assumption about which product is which.
    { name: 'bagSizeKg', label: 'Bag size (KG)', type: 'number', min: 0.001, step: '0.001', section: 'Bag conversion',
      hint: 'How many KG make one Bag, for incentive calculation.',
      visible: (values) => unitCodeById[String(values.unitId ?? '')] === 'KG' },
    { name: 'bagSizePieces', label: 'Pieces per Bag', type: 'number', min: 1, step: '1', section: 'Bag conversion',
      hint: 'How many pieces make one Bag, for incentive calculation.',
      visible: (values) => unitCodeById[String(values.unitId ?? '')] === 'PCS' },
  ];

  const columns: Column<ProductRow>[] = [
    {
      key: 'name',
      header: 'Product',
      sortKey: 'name',
      render: (row) => (
        <div className="flex min-w-0 items-center gap-2.5">
          {/* A thumbnail makes a catalogue scannable in a way a list of names
              never is — you recognise the pack before you read the SKU. */}
          <span className="grid size-9 shrink-0 place-items-center overflow-hidden rounded-md border border-border bg-muted/40">
            {row.imageUrl ? (
              <>
                <img
                  src={resolveImageUrl(row.imageUrl)}
                  alt=""
                  loading="lazy"
                  className="size-full object-contain"
                  onError={(event) => {
                    const target = event.currentTarget as HTMLImageElement;
                    target.style.display = 'none';
                    target.nextElementSibling?.classList.remove('hidden');
                  }}
                />
                <ImageOff className="hidden size-4 text-muted-foreground/40" aria-hidden />
              </>
            ) : (
              <ImageOff className="size-4 text-muted-foreground/40" aria-hidden />
            )}
          </span>
          <div className="min-w-0">
            <p className="truncate font-medium">{row.name}</p>
            <p className="truncate text-xs text-muted-foreground">{row.brand?.name ?? 'No brand'}</p>
          </div>
        </div>
      ),
    },
    {
      key: 'ptr',
      header: 'Rate',
      sortKey: 'retailerPrice',
      align: 'right',
      render: (row) => <span className="font-medium">{formatCurrency(row.retailerPrice)}</span>,
    },
    {
      key: 'sku',
      header: 'SKU',
      sortKey: 'sku',
      render: (row) => <span className="code text-xs">{row.sku}</span>,
    },
    {
      key: 'category',
      header: 'Category',
      sortKey: 'category.name',
      render: (row) => <span className="text-sm">{row.category?.name ?? '—'}</span>,
    },
    {
      key: 'hsn',
      header: 'HSN / GST',
      render: (row) => (
        <div className="text-xs">
          <span className="font-mono">{row.hsnCode ?? '—'}</span>
          <span className="ml-1.5 text-muted-foreground">{row.taxRate?.rate ?? 0}%</span>
        </div>
      ),
    },
    {
      key: 'weight',
      header: 'Weight',
      align: 'right',
      render: (row) => <span className="text-sm">{formatNumber(row.weightKg, 3)} KG</span>,
    },
    {
      key: 'mrp',
      header: 'MRP',
      sortKey: 'mrp',
      align: 'right',
      render: (row) => formatCurrency(row.mrp),
    },
    {
      key: 'margin',
      header: 'Margin',
      align: 'right',
      render: (row) => {
        // Above-MRP pricing is illegal to bill, so it is flagged rather than
        // rendered as a quietly negative percentage.
        if (row.mrp > 0 && row.retailerPrice > row.mrp) {
          return <Badge tone="danger">Above MRP</Badge>;
        }

        const margin = row.mrp > 0 ? ((row.mrp - row.retailerPrice) / row.mrp) * 100 : 0;

        return <span className="text-sm">{margin.toFixed(1)}%</span>;
      },
    },
    {
      key: 'stock',
      header: 'Stock',
      sortKey: 'stockQty',
      align: 'right',
      render: (row) => (
        <span className={row.reorderLevel > 0 && row.stockQty <= row.reorderLevel ? 'font-medium text-destructive' : ''}>
          {formatNumber(row.stockQty)}
        </span>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (row) => (
        <Badge tone={row.isActive ? 'success' : 'neutral'}>{row.isActive ? 'Active' : 'Inactive'}</Badge>
      ),
    },
    ...(canManage
      ? [{
          key: 'actions',
          header: '',
          align: 'right' as const,
          render: (row: ProductRow) => (
            <div className="flex justify-end gap-1">
              <Button
                variant="ghost"
                size="icon"
                aria-label={`Add stock for ${row.name}`}
                onClick={() => {
                  setStockFieldErrors({});
                  setAdjustingStock(row);
                }}
              >
                <PackagePlus className="size-4" />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                aria-label={`Edit ${row.name}`}
                onClick={() => {
                  crud.clearFieldErrors();
                  setEditing(row);
                  setFormOpen(true);
                }}
              >
                <Pencil className="size-4" />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                aria-label={`Delete ${row.name}`}
                className="text-destructive hover:bg-destructive/10"
                onClick={() => setDeleting(row)}
              >
                <Trash2 className="size-4" />
              </Button>
            </div>
          ),
        }]
      : []),
  ];

  return (
    <>
      <PageHeader
        title="Product master"
        description={`${formatNumber(products.data?.meta.total ?? 0)} products in the catalogue`}
        actions={
          canManage && (
            <Button
              onClick={() => {
                crud.clearFieldErrors();
                setEditing(null);
                setFormOpen(true);
              }}
            >
              <Plus /> New product
            </Button>
          )
        }
      />

      <Card>
        <div className="flex flex-wrap items-end gap-2.5 border-b border-border p-4">
          <div className="relative min-w-[220px] flex-1">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search name, SKU, barcode or HSN…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label="Search products"
            />
          </div>

          <Select
            className="w-auto min-w-[150px]"
            value={params.filters.categoryId ?? ''}
            onChange={(event) => params.update({ categoryId: event.target.value })}
            aria-label="Filter by category"
          >
            <option value="">All categories</option>
            {(categories.data ?? []).map((item) => (
              <option key={item.id} value={item.id}>
                {item.label}
              </option>
            ))}
          </Select>

          <Select
            className="w-auto min-w-[140px]"
            value={params.filters.brandId ?? ''}
            onChange={(event) => params.update({ brandId: event.target.value })}
            aria-label="Filter by brand"
          >
            <option value="">All brands</option>
            {(brands.data ?? []).map((item) => (
              <option key={item.id} value={item.id}>
                {item.label}
              </option>
            ))}
          </Select>

          <Select
            className="w-auto min-w-[130px]"
            value={params.filters.isActive ?? ''}
            onChange={(event) => params.update({ isActive: event.target.value })}
            aria-label="Filter by status"
          >
            <option value="">Any status</option>
            <option value="true">Active</option>
            <option value="false">Inactive</option>
          </Select>

          {canManage && (
            <Select
              className="w-auto min-w-[150px]"
              value={params.filters.priceIssue ?? ''}
              onChange={(event) => params.update({ priceIssue: event.target.value })}
              aria-label="Filter by pricing issues"
            >
              <option value="">All pricing</option>
              <option value="true">Pricing problems</option>
            </Select>
          )}
        </div>

        <DataTable
          columns={columns}
          rows={products.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={products.isLoading}
          error={products.isError ? parseApiError(products.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
          empty={
            <EmptyState
              icon={<Package className="size-8" />}
              title="No products found"
              description="Try clearing your filters, or add the first product to the catalogue."
            />
          }
        />

        {products.data && (
          <div className="border-t border-border">
            <Pagination
              page={products.data.meta.page}
              perPage={products.data.meta.perPage}
              total={products.data.meta.total}
              totalPages={products.data.meta.totalPages}
              onPageChange={params.setPage}
            />
          </div>
        )}
      </Card>

      <ResourceForm
        open={formOpen}
        onOpenChange={(open) => {
          setFormOpen(open);
          if (!open) setEditing(null);
        }}
        recordKey={editing?.id ?? null}
        title={editing ? `Edit ${editing.name}` : 'New product'}
        description="Pricing and GST fields print on every invoice raised for this item."
        size="xl"
        fields={productFields}
        initialValues={
          editing
            ? {
                sku: editing.sku,
                name: editing.name,
                categoryId: editing.categoryId ?? '',
                brandId: editing.brandId ?? '',
                unitId: editing.unitId,
                taxRateId: editing.taxRateId,
                description: editing.description ?? '',
                imageUrl: editing.imageUrl ?? '',
                hsnCode: editing.hsnCode ?? '',
                isTaxInclusive: editing.isTaxInclusive,
                purchasePrice: editing.purchasePrice,
                distributorPrice: editing.distributorPrice,
                retailerPrice: editing.retailerPrice,
                mrp: editing.mrp,
                weightKg: editing.weightKg,
                packSize: editing.packSize,
                minOrderQty: editing.minOrderQty,
                barcode: editing.barcode ?? '',
                reorderLevel: editing.reorderLevel,
                isActive: editing.isActive,
                bagSizeKg: editing.bagSizeKg ?? '',
                bagSizePieces: editing.bagSizePieces ?? '',
              }
            : {
                isActive: true,
                isTaxInclusive: true,
                packSize: 1,
                minOrderQty: 1,
                stockQty: 0,
                reorderLevel: 0,
                weightKg: 0,
              }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : 'Create product'}
        onSubmit={(values) =>
          editing ? crud.update.mutate({ id: editing.id, data: values }) : crud.create.mutate(values)
        }
        renderExtra={(values) =>
          unitCodeById[String(values.unitId ?? '')] === 'BAG' ? (
            <p className="mt-3 text-sm text-muted-foreground">
              Product quantity is already measured in Bags — no conversion needed.
            </p>
          ) : null
        }
      />

      <ResourceForm
        open={adjustingStock !== null}
        onOpenChange={(open) => !open && setAdjustingStock(null)}
        recordKey={adjustingStock?.id ?? null}
        title={adjustingStock ? `Add stock — ${adjustingStock.name}` : 'Add stock'}
        description={
          adjustingStock ? `Current stock: ${formatNumber(adjustingStock.stockQty)}. Every change is recorded in the movement ledger.` : undefined
        }
        size="sm"
        fields={stockFields}
        initialValues={{ type: 'PURCHASE', quantity: '' }}
        fieldErrors={stockFieldErrors}
        isSaving={adjustStock.isPending}
        submitLabel="Save"
        onSubmit={(values) => adjustingStock && adjustStock.mutate({ id: adjustingStock.id, data: values })}
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title="Delete product?"
        description={`"${deleting?.name}" will be removed from the catalogue. Historical orders keep their line items, and the SKU becomes free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}
