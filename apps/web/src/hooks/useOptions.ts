import { useQuery } from '@tanstack/react-query';
import { apiGet } from '@/lib/api';

/**
 * Dropdown options for a resource.
 *
 * Hits the dedicated `/options` endpoint rather than the paginated list.
 *
 * This exists because of a live bug: the order screen loaded retailers with
 * `perPage: 200`, the API caps perPage at 100 as a denial-of-service guard, so
 * the request 422'd and the dropdown silently rendered empty — a salesperson
 * simply could not pick a shop. Even at the legal 100 the list would quietly
 * lose the 101st retailer, which is the same bug wearing a disguise.
 *
 * The options endpoint returns id + label only, so the payload stays small
 * enough to send the complete set.
 */
export interface ResourceOption {
  id: string;
  label: string;
  sublabel?: string;
  [key: string]: unknown;
}

export function useOptions(
  endpoint: string,
  options: { enabled?: boolean } = {},
) {
  const query = useQuery({
    queryKey: ['options', endpoint],
    queryFn: () => apiGet<ResourceOption[]>(`${endpoint}/options`),
    enabled: options.enabled ?? true,
    // Master data changes rarely; re-fetching it on every dialog open is waste.
    staleTime: 5 * 60_000,
  });

  return {
    ...query,
    /** Ready to hand straight to a <select>. */
    asSelect: (withSublabel = false) =>
      (query.data ?? []).map((option) => ({
        value: option.id,
        label: withSublabel && option.sublabel
          ? `${option.label} (${option.sublabel})`
          : option.label,
      })),
  };
}
