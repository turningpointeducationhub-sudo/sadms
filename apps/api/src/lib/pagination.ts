import type { PaginationMeta } from '@sfa/shared';
import { z } from 'zod';

/**
 * List-query parsing.
 *
 * perPage is capped at 100. Without a ceiling, `?perPage=1000000` is a
 * one-request denial of service against both the database and the API
 * process.
 */
export const listQuerySchema = z.object({
  page: z.coerce.number().int().min(1).default(1),
  perPage: z.coerce.number().int().min(1).max(100).default(25),
  search: z.string().trim().max(200).optional(),
  sort: z.string().trim().max(60).optional(),
  /*
   * Left optional on purpose: each list declares its own default direction via
   * buildOrderBy. A schema-level `.default('asc')` meant `query.order` was
   * never undefined, so every `defaultOrder` in the codebase was dead code and
   * every list came back ascending — the orders screen opened on the oldest
   * order in the book.
   */
  order: z.enum(['asc', 'desc']).optional(),
});

export type ListQuery = z.infer<typeof listQuerySchema>;

export function buildMeta(total: number, page: number, perPage: number): PaginationMeta {
  const totalPages = Math.max(1, Math.ceil(total / perPage));

  return {
    page,
    perPage,
    total,
    totalPages,
    hasNext: page < totalPages,
    hasPrevious: page > 1,
  };
}

export function skipTake(page: number, perPage: number): { skip: number; take: number } {
  return { skip: (page - 1) * perPage, take: perPage };
}

/**
 * Resolve a sort column against an allow-list.
 *
 * This is the boundary that stops `?sort=passwordHash` from ordering by a
 * column the caller should not be able to observe — ordering by a secret
 * leaks it a bit at a time. A sort field must never be passed straight to
 * Prisma from the query string.
 */
export function buildOrderBy(
  sort: string | undefined,
  order: 'asc' | 'desc' | undefined,
  allowed: readonly string[],
  fallback: string,
  /** Direction when the caller did not ask for one. Alphabetical lists want
   *  'asc'; anything dated wants 'desc', because recent means relevant. */
  defaultOrder: 'asc' | 'desc' = 'asc',
): Record<string, unknown> {
  const column = sort && allowed.includes(sort) ? sort : fallback;
  const direction = order ?? defaultOrder;

  // Supports one level of relation sorting, e.g. "category.name".
  if (column.includes('.')) {
    const [relation, field] = column.split('.');

    return { [relation!]: { [field!]: direction } };
  }

  return { [column]: direction };
}

/**
 * Case-insensitive OR search across several columns.
 * Prisma parameterises these, so the term is never concatenated into SQL.
 */
export function buildSearch(search: string | undefined, fields: readonly string[]): Record<string, unknown>[] {
  if (!search?.trim() || fields.length === 0) return [];

  const term = search.trim();

  return [
    {
      OR: fields.map((field) => {
        if (field.includes('.')) {
          const [relation, column] = field.split('.');

          return { [relation!]: { [column!]: { contains: term, mode: 'insensitive' } } };
        }

        return { [field]: { contains: term, mode: 'insensitive' } };
      }),
    },
  ];
}
