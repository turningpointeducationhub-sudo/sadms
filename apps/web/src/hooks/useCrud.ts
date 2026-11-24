import { useMutation, useQueryClient, type UseMutationResult } from '@tanstack/react-query';
import * as React from 'react';
import { toast } from 'sonner';
import { translate } from '@/i18n';
import { apiDelete, apiPatch, apiPost, parseApiError, submitErrorMessage } from '@/lib/api';

/**
 * Create / update / delete for a REST resource.
 *
 * Every mutation in the app goes through here so three things are guaranteed
 * rather than remembered:
 *   1. the affected list queries are invalidated, so the table cannot show
 *      stale rows after a save
 *   2. success and failure both produce a toast — a silent failure is the
 *      worst possible outcome for a user who just typed a long form
 *   3. field-level errors from the API are surfaced separately from the
 *      banner message, so the form can highlight the offending input
 */

export interface FieldErrors {
  [field: string]: string[];
}

interface CrudOptions {
  /** Base path, e.g. '/products' or '/masters/brands'. */
  endpoint: string;
  /** React Query key prefix to invalidate after a write. */
  queryKey: unknown[];
  /** Singular label used in toasts, e.g. 'Product'. */
  label: string;
  onSuccess?: () => void;
  /** P29b — set only by forms that send a submission key (a repeat cannot save twice): a lost or failed answer then
      says the save is uncertain and that tapping this button again is safe. */
  safeRetryLabel?: string;
  /** P30 — the list's name for messages ("check the Retailers list"); default: label + "s". */
  listLabel?: string;
  /** P30 — own wording for "created" / "already saved" where the generic "{label} created." reads badly in हिंदी / मराठी. */
  createdMessage?: string;
  alreadySavedMessage?: string;
}

export interface CrudApi<T> {
  create: UseMutationResult<T, unknown, Record<string, unknown>>;
  update: UseMutationResult<T, unknown, { id: string; data: Record<string, unknown> }>;
  remove: UseMutationResult<void, unknown, { id: string; body?: unknown }>;
  /** Field errors from the most recent failed write. */
  fieldErrors: FieldErrors;
  clearFieldErrors: () => void;
  isSaving: boolean;
}

export function useCrud<T>({
  endpoint, queryKey, label, onSuccess, safeRetryLabel, listLabel, createdMessage, alreadySavedMessage,
}: CrudOptions): CrudApi<T> {
  const queryClient = useQueryClient();
  const [fieldErrors, setFieldErrors] = React.useState<FieldErrors>({});

  const invalidate = React.useCallback(async () => {
    // Prefix match: invalidates every page/filter combination of this list,
    // not just the one currently on screen.
    await queryClient.invalidateQueries({ queryKey });
    // Dashboard tiles count these records, so they go stale too.
    await queryClient.invalidateQueries({ queryKey: ['dashboard'] });
  }, [queryClient, queryKey]);

  const handleError = React.useCallback((error: unknown) => {
    const parsed = parseApiError(error);
    setFieldErrors(parsed.details ?? {});

    // When the failure is field-specific the form shows it inline, so the
    // toast would be a duplicate. Only surface the banner otherwise.
    if (!parsed.details || Object.keys(parsed.details).length === 0) {
      toast.error(safeRetryLabel ? submitErrorMessage(error, safeRetryLabel, listLabel ?? `${label}s`) : parsed.message);
    } else {
      toast.error(translate('crud.correctFields'));
    }
  }, [safeRetryLabel, listLabel, label]);

  const create = useMutation({
    mutationFn: (data: Record<string, unknown>) => apiPost<T>(endpoint, data),
    onSuccess: async (created) => {
      setFieldErrors({});
      // P29b — a repeat of a submission the server had already saved comes back marked `replayed`.
      toast.success((created as { replayed?: boolean } | null)?.replayed
        ? (alreadySavedMessage ?? translate('crud.alreadySaved', { label }))
        : (createdMessage ?? translate('crud.created', { label })));
      await invalidate();
      onSuccess?.();
    },
    onError: handleError,
  });

  const update = useMutation({
    mutationFn: ({ id, data }: { id: string; data: Record<string, unknown> }) =>
      apiPatch<T>(`${endpoint}/${id}`, data),
    onSuccess: async () => {
      setFieldErrors({});
      toast.success(translate('crud.updated', { label }));
      await invalidate();
      onSuccess?.();
    },
    onError: handleError,
  });

  const remove = useMutation({
    mutationFn: ({ id, body }: { id: string; body?: unknown }) =>
      apiDelete(`${endpoint}/${id}`, body),
    onSuccess: async () => {
      toast.success(translate('crud.deleted', { label }));
      await invalidate();
      onSuccess?.();
    },
    onError: handleError,
  });

  return {
    create,
    update,
    remove,
    fieldErrors,
    clearFieldErrors: React.useCallback(() => setFieldErrors({}), []),
    isSaving: create.isPending || update.isPending || remove.isPending,
  };
}
