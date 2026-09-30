import { formatNumber, GST_STATE_CODES } from '@sfa/shared';
import { useQuery } from '@tanstack/react-query';
import { Layers, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import * as React from 'react';
import { useParams } from 'react-router-dom';
import { ConfirmDialog, ResourceForm, type FormFieldConfig, type FormValues } from '@/components/forms/ResourceForm';
import {
  Badge, Button, Card, Column, DataTable, EmptyState, Input, PageHeader, Pagination,
} from '@/components/ui';
import { useCrud } from '@/hooks/useCrud';
import { useDebounced, useListParams } from '@/hooks/useListParams';
import { useOptions } from '@/hooks/useOptions';
import { apiList, parseApiError } from '@/lib/api';

/**
 * One page for all six simple master screens.
 *
 * Columns AND form fields are declared as configuration, so adding a master
 * means adding an entry here rather than a new page component — mirroring the
 * CRUD factory on the API side.
 */

interface MasterRow {
  id: string;
  code?: string;
  name?: string;
  isActive?: boolean;
  [key: string]: unknown;
}

interface MasterConfig {
  endpoint: string;
  title: string;
  singular: string;
  description: string;
  defaultSort: string;
  columns: Column<MasterRow>[];
  fields: (context: FormContext) => FormFieldConfig[];
  /** Extra option lists this master's form needs. */
  needs?: 'categories' | 'areas';
  toFormValues?: (row: MasterRow) => FormValues;
}

interface FormContext {
  categories: Array<{ value: string; label: string }>;
  areas: Array<{ value: string; label: string }>;
  editingId: string | null;
}

// ---------------------------------------------------------------------
// Shared column + field building blocks
// ---------------------------------------------------------------------

const codeColumn: Column<MasterRow> = {
  key: 'code',
  header: 'Code',
  sortKey: 'code',
  render: (row) => <span className="font-mono text-xs">{String(row.code ?? '—')}</span>,
};

const nameColumn: Column<MasterRow> = {
  key: 'name',
  header: 'Name',
  sortKey: 'name',
  render: (row) => <span className="font-medium">{String(row.name ?? '—')}</span>,
};

const statusColumn: Column<MasterRow> = {
  key: 'status',
  header: 'Status',
  render: (row) => (
    <Badge tone={row.isActive ? 'success' : 'neutral'}>{row.isActive ? 'Active' : 'Inactive'}</Badge>
  ),
};

function countColumn(key: string, header: string, path: string): Column<MasterRow> {
  return {
    key,
    header,
    align: 'right',
    render: (row) => {
      const counts = row._count as Record<string, number> | undefined;

      return <span className="text-sm">{formatNumber(counts?.[path] ?? 0)}</span>;
    },
  };
}

const codeField: FormFieldConfig = {
  name: 'code',
  label: 'Code',
  required: true,
  maxLength: 30,
  uppercase: true,
  hint: 'Letters, numbers, dashes and underscores.',
};

const nameField: FormFieldConfig = { name: 'name', label: 'Name', required: true, maxLength: 120 };
const activeField: FormFieldConfig = { name: 'isActive', label: 'Active', type: 'checkbox' };

const stateOptions = Object.entries(GST_STATE_CODES)
  .map(([value, label]) => ({ value, label }))
  .sort((a, b) => a.label.localeCompare(b.label));

// ---------------------------------------------------------------------
// Per-master configuration
// ---------------------------------------------------------------------

const CONFIGS: Record<string, MasterConfig> = {
  categories: {
    endpoint: '/masters/categories',
    title: 'Product categories',
    singular: 'Category',
    description: 'Groups the catalogue for ordering and reporting',
    defaultSort: 'sortOrder',
    needs: 'categories',
    columns: [
      nameColumn,
      codeColumn,
      {
        key: 'parent',
        header: 'Parent',
        render: (row) => <span className="text-sm">{(row.parent as { name: string } | null)?.name ?? '—'}</span>,
      },
      countColumn('products', 'Products', 'products'),
      statusColumn,
    ],
    fields: ({ categories, editingId }) => [
      codeField,
      nameField,
      {
        name: 'parentId',
        label: 'Parent category',
        type: 'select',
        emptyLabel: 'None — top level',
        // A category cannot parent itself; the server rejects it too.
        options: categories.filter((option) => option.value !== editingId),
      },
      { name: 'sortOrder', label: 'Sort order', type: 'number', min: 0, max: 9999, hint: 'Lower appears first.' },
      { name: 'description', label: 'Description', type: 'textarea', maxLength: 500, span: 'full', rows: 2 },
      activeField,
    ],
    toFormValues: (row) => ({
      code: String(row.code ?? ''),
      name: String(row.name ?? ''),
      parentId: (row.parentId as string) ?? '',
      sortOrder: Number(row.sortOrder ?? 0),
      description: (row.description as string) ?? '',
      isActive: Boolean(row.isActive),
    }),
  },

  brands: {
    endpoint: '/masters/brands',
    title: 'Brands',
    singular: 'Brand',
    description: 'Principals and manufacturers whose products you distribute',
    defaultSort: 'name',
    columns: [
      nameColumn,
      codeColumn,
      {
        key: 'company',
        header: 'Company',
        sortKey: 'company',
        render: (row) => <span className="text-sm text-muted-foreground">{String(row.company ?? '—')}</span>,
      },
      countColumn('products', 'Products', 'products'),
      statusColumn,
    ],
    fields: () => [
      codeField,
      nameField,
      { name: 'company', label: 'Company / principal', maxLength: 160, span: 2, hint: 'Legal name of the manufacturer.' },
      activeField,
    ],
    toFormValues: (row) => ({
      code: String(row.code ?? ''),
      name: String(row.name ?? ''),
      company: (row.company as string) ?? '',
      isActive: Boolean(row.isActive),
    }),
  },

  units: {
    endpoint: '/masters/units',
    title: 'Units of measure',
    singular: 'Unit',
    description: 'PCS, BOX, KG, LTR — the units products are sold in',
    defaultSort: 'code',
    columns: [
      codeColumn,
      nameColumn,
      {
        key: 'decimals',
        header: 'Decimal places',
        align: 'right',
        render: (row) => <span className="text-sm">{String(row.decimalPlaces ?? 0)}</span>,
      },
      countColumn('products', 'Products', 'products'),
      statusColumn,
    ],
    fields: () => [
      { ...codeField, maxLength: 10, hint: 'Letters and numbers only, e.g. PCS.' },
      { ...nameField, maxLength: 50 },
      {
        name: 'decimalPlaces',
        label: 'Decimal places',
        type: 'number',
        min: 0,
        max: 3,
        hint: 'KG and LTR allow fractions; PCS does not.',
      },
      activeField,
    ],
    toFormValues: (row) => ({
      code: String(row.code ?? ''),
      name: String(row.name ?? ''),
      decimalPlaces: Number(row.decimalPlaces ?? 0),
      isActive: Boolean(row.isActive),
    }),
  },

  'tax-rates': {
    endpoint: '/masters/tax-rates',
    title: 'GST rates',
    singular: 'GST rate',
    description: 'Tax slabs stored as data, so a Council change needs no deploy',
    defaultSort: 'rate',
    columns: [
      nameColumn,
      {
        key: 'rate',
        header: 'GST rate',
        sortKey: 'rate',
        align: 'right',
        render: (row) => <span className="font-medium">{Number(row.rate ?? 0).toFixed(2)}%</span>,
      },
      {
        key: 'cess',
        header: 'Cess',
        align: 'right',
        render: (row) => <span className="text-sm">{Number(row.cessRate ?? 0).toFixed(2)}%</span>,
      },
      {
        key: 'default',
        header: 'Default',
        render: (row) => (row.isDefault ? <Badge tone="info">Default</Badge> : null),
      },
      countColumn('products', 'Products', 'products'),
      statusColumn,
    ],
    fields: () => [
      { ...nameField, maxLength: 50, hint: 'e.g. GST 18%' },
      { name: 'rate', label: 'GST rate %', type: 'number', required: true, min: 0, max: 100, step: '0.01' },
      { name: 'cessRate', label: 'Compensation cess %', type: 'number', min: 0, max: 200, step: '0.01', hint: 'Tobacco, aerated drinks. 0 otherwise.' },
      { name: 'isDefault', label: 'Use as the default rate', type: 'checkbox', hint: 'Setting this clears the previous default.' },
      activeField,
    ],
    toFormValues: (row) => ({
      name: String(row.name ?? ''),
      rate: Number(row.rate ?? 0),
      cessRate: Number(row.cessRate ?? 0),
      isDefault: Boolean(row.isDefault),
      isActive: Boolean(row.isActive),
    }),
  },

  areas: {
    endpoint: '/masters/areas',
    title: 'Areas',
    singular: 'Area',
    description: 'The top level of your field structure — a district or city zone',
    defaultSort: 'name',
    columns: [
      nameColumn,
      codeColumn,
      {
        key: 'state',
        header: 'State',
        render: (row) => <span className="text-sm">{GST_STATE_CODES[String(row.stateCode)] ?? String(row.stateCode)}</span>,
      },
      {
        key: 'city',
        header: 'City',
        render: (row) => <span className="text-sm">{String(row.city ?? '—')}</span>,
      },
      countColumn('routes', 'Beats', 'routes'),
      statusColumn,
    ],
    fields: () => [
      codeField,
      nameField,
      { name: 'stateCode', label: 'State', type: 'select', required: true, options: stateOptions },
      { name: 'city', label: 'City', maxLength: 80 },
      activeField,
    ],
    toFormValues: (row) => ({
      code: String(row.code ?? ''),
      name: String(row.name ?? ''),
      stateCode: String(row.stateCode ?? '27'),
      city: (row.city as string) ?? '',
      isActive: Boolean(row.isActive),
    }),
  },

  routes: {
    endpoint: '/masters/routes',
    title: 'Routes / beats',
    singular: 'Route',
    description: 'The shops a salesperson covers on one journey',
    defaultSort: 'name',
    needs: 'areas',
    columns: [
      nameColumn,
      codeColumn,
      {
        key: 'area',
        header: 'Area',
        render: (row) => <span className="text-sm">{(row.area as { name: string } | null)?.name ?? '—'}</span>,
      },
      {
        key: 'visitDay',
        header: 'Visit day',
        sortKey: 'visitDay',
        render: (row) => {
          const days = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
          const day = Number(row.visitDay ?? 0);

          return day ? <Badge tone="info">{days[day]}</Badge> : <span className="text-xs text-muted-foreground">Not set</span>;
        },
      },
      {
        key: 'retailers',
        header: 'Retailers',
        align: 'right',
        render: (row) => {
          const count = (row._count as Record<string, number> | undefined)?.retailers ?? 0;

          // An empty beat means nobody is being visited — an operational
          // problem, not a neutral zero.
          return count === 0 ? <Badge tone="warning">Empty</Badge> : <span className="text-sm">{count}</span>;
        },
      },
      statusColumn,
    ],
    fields: ({ areas }) => [
      { name: 'areaId', label: 'Area', type: 'select', required: true, options: areas },
      codeField,
      nameField,
      {
        name: 'visitDay',
        label: 'Visit day',
        type: 'select',
        emptyLabel: 'Not scheduled',
        options: [
          { value: '1', label: 'Monday' }, { value: '2', label: 'Tuesday' },
          { value: '3', label: 'Wednesday' }, { value: '4', label: 'Thursday' },
          { value: '5', label: 'Friday' }, { value: '6', label: 'Saturday' },
          { value: '7', label: 'Sunday' },
        ],
      },
      activeField,
    ],
    toFormValues: (row) => ({
      areaId: (row.areaId as string) ?? '',
      code: String(row.code ?? ''),
      name: String(row.name ?? ''),
      visitDay: row.visitDay ? String(row.visitDay) : '',
      isActive: Boolean(row.isActive),
    }),
  },
};

// ---------------------------------------------------------------------

export function MastersPage() {
  const { resource = 'categories' } = useParams<{ resource: string }>();
  const config = CONFIGS[resource];

  const params = useListParams({ sort: config?.defaultSort });

  const [searchInput, setSearchInput] = React.useState(params.search);
  const debouncedSearch = useDebounced(searchInput);

  const [formOpen, setFormOpen] = React.useState(false);
  const [editing, setEditing] = React.useState<MasterRow | null>(null);
  const [deleting, setDeleting] = React.useState<MasterRow | null>(null);

  React.useEffect(() => {
    if (debouncedSearch !== params.search) params.setSearch(debouncedSearch);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  // A stale search term carried across master screens shows an empty list.
  React.useEffect(() => {
    setSearchInput('');
  }, [resource]);

  const query = useQuery({
    queryKey: ['masters', resource, params.queryParams],
    queryFn: () => apiList<MasterRow>(config!.endpoint, params.queryParams),
    enabled: Boolean(config),
    placeholderData: (previous) => previous,
  });

  // Option lists for the form's selects, fetched only where a master needs
  // them — and complete, not a page of them.
  const categoryOptions = useOptions('/masters/categories', {
    enabled: config?.needs === 'categories',
  });
  const areaOptions = useOptions('/masters/areas', { enabled: config?.needs === 'areas' });

  const crud = useCrud<MasterRow>({
    endpoint: config?.endpoint ?? '',
    queryKey: ['masters', resource],
    label: config?.singular ?? 'Record',
    onSuccess: () => {
      setFormOpen(false);
      setEditing(null);
      setDeleting(null);
    },
  });

  if (!config) {
    return (
      <EmptyState
        icon={<Layers className="size-8" />}
        title="Unknown master"
        description={`There is no master screen called "${resource}".`}
      />
    );
  }

  const formContext: FormContext = {
    categories: categoryOptions.asSelect(),
    areas: areaOptions.asSelect(),
    editingId: editing?.id ?? null,
  };

  const columnsWithActions: Column<MasterRow>[] = [
    ...config.columns,
    {
      key: 'actions',
      header: '',
      align: 'right',
      render: (row) => (
        <div className="flex justify-end gap-1">
          <Button
            variant="ghost"
            size="icon"
            aria-label={`Edit ${row.name ?? row.code}`}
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
            aria-label={`Delete ${row.name ?? row.code}`}
            className="text-destructive hover:bg-destructive/10"
            onClick={() => setDeleting(row)}
          >
            <Trash2 className="size-4" />
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title={config.title}
        description={`${config.description} · ${formatNumber(query.data?.meta.total ?? 0)} records`}
        actions={
          <Button
            onClick={() => {
              crud.clearFieldErrors();
              setEditing(null);
              setFormOpen(true);
            }}
          >
            <Plus /> New {config.singular.toLowerCase()}
          </Button>
        }
      />

      <Card>
        <div className="border-b border-border p-4">
          <div className="relative max-w-sm">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              className="pl-8"
              placeholder="Search…"
              value={searchInput}
              onChange={(event) => setSearchInput(event.target.value)}
              aria-label={`Search ${config.title}`}
            />
          </div>
        </div>

        <DataTable
          columns={columnsWithActions}
          rows={query.data?.data ?? []}
          rowKey={(row) => row.id}
          loading={query.isLoading}
          error={query.isError ? parseApiError(query.error).message : null}
          sort={params.sort}
          order={params.order}
          onSort={params.setSort}
        />

        {query.data && (
          <div className="border-t border-border">
            <Pagination
              page={query.data.meta.page}
              perPage={query.data.meta.perPage}
              total={query.data.meta.total}
              totalPages={query.data.meta.totalPages}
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
        title={editing ? `Edit ${config.singular.toLowerCase()}` : `New ${config.singular.toLowerCase()}`}
        description={config.description}
        size="md"
        fields={config.fields(formContext)}
        initialValues={
          editing
            ? config.toFormValues?.(editing)
            : { isActive: true, sortOrder: 0, decimalPlaces: 0, cessRate: 0, stateCode: '27' }
        }
        fieldErrors={crud.fieldErrors}
        isSaving={crud.isSaving}
        submitLabel={editing ? 'Save changes' : `Create ${config.singular.toLowerCase()}`}
        onSubmit={(values) =>
          editing
            ? crud.update.mutate({ id: editing.id, data: values })
            : crud.create.mutate(values)
        }
      />

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={`Delete ${config.singular.toLowerCase()}?`}
        description={`"${deleting?.name ?? deleting?.code}" will be removed. Records that reference it keep working, and its code becomes free to reuse.`}
        isPending={crud.remove.isPending}
        onConfirm={() => deleting && crud.remove.mutate({ id: deleting.id })}
      />
    </>
  );
}
