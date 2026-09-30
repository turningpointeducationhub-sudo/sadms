import * as React from 'react';
import { useSearchParams } from 'react-router-dom';

/**
 * List-screen state (page, search, sort, filters) kept in the URL.
 *
 * The URL is the source of truth rather than component state, so a filtered
 * view can be bookmarked, shared with a colleague, and survives the back
 * button. Holding it in useState instead means "send me the link to that
 * filtered list" simply does not work.
 */
export interface ListParams {
  page: number;
  perPage: number;
  search: string;
  sort?: string;
  order: 'asc' | 'desc';
  filters: Record<string, string>;
}

export function useListParams(defaults?: { sort?: string; perPage?: number; order?: 'asc' | 'desc' }) {
  const [searchParams, setSearchParams] = useSearchParams();

  const page = Number(searchParams.get('page') ?? 1);
  const perPage = Number(searchParams.get('perPage') ?? defaults?.perPage ?? 25);
  const search = searchParams.get('search') ?? '';
  const sort = searchParams.get('sort') ?? defaults?.sort;
  /*
   * The caller's default applies until the user clicks a column header.
   * Hardcoding 'asc' here made every screen open on its oldest row — the
   * orders list greeted you with the first order ever placed.
   */
  const order = (searchParams.get('order') as 'asc' | 'desc' | null) ?? defaults?.order ?? 'asc';

  // Anything that is not a reserved key is treated as a resource filter and
  // passed straight through to the API.
  const filters = React.useMemo(() => {
    const reserved = new Set(['page', 'perPage', 'search', 'sort', 'order']);
    const result: Record<string, string> = {};

    searchParams.forEach((value, key) => {
      if (!reserved.has(key) && value) result[key] = value;
    });

    return result;
  }, [searchParams]);

  const update = React.useCallback(
    (changes: Record<string, string | number | undefined | null>, resetPage = true) => {
      setSearchParams(
        (previous) => {
          const next = new URLSearchParams(previous);

          for (const [key, value] of Object.entries(changes)) {
            if (value === undefined || value === null || value === '') {
              next.delete(key);
            } else {
              next.set(key, String(value));
            }
          }

          // Changing a filter while on page 7 would otherwise show an empty
          // result set that looks like "no matches".
          if (resetPage && !('page' in changes)) next.delete('page');

          return next;
        },
        { replace: true },
      );
    },
    [setSearchParams],
  );

  const setSort = React.useCallback(
    (key: string) => {
      const isSame = sort === key;
      update({ sort: key, order: isSame && order === 'asc' ? 'desc' : 'asc' });
    },
    [sort, order, update],
  );

  const setPage = React.useCallback((next: number) => update({ page: next }, false), [update]);

  const setSearch = React.useCallback((value: string) => update({ search: value }), [update]);

  const reset = React.useCallback(() => setSearchParams({}, { replace: true }), [setSearchParams]);

  /** Ready to spread straight into the API request. */
  const queryParams = React.useMemo(
    () => ({ page, perPage, ...(search ? { search } : {}), ...(sort ? { sort, order } : {}), ...filters }),
    [page, perPage, search, sort, order, filters],
  );

  return { page, perPage, search, sort, order, filters, queryParams, update, setSort, setPage, setSearch, reset };
}

/** Debounced value — keeps a search box from firing a request per keystroke. */
export function useDebounced<T>(value: T, delay = 350): T {
  const [debounced, setDebounced] = React.useState(value);

  React.useEffect(() => {
    const timer = setTimeout(() => setDebounced(value), delay);

    return () => clearTimeout(timer);
  }, [value, delay]);

  return debounced;
}
