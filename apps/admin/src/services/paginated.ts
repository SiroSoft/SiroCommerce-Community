export type PageResult<T> = { data: T[]; meta: { last_page?: number; total?: number } };

/** Fetch every page for an export without trusting the current visible page. */
export async function collectAllPages<T>(load: (page: number) => Promise<PageResult<T>>, maxPages = 100): Promise<T[]> {
  const first = await load(1);
  const rows = [...first.data];
  const lastPage = Math.min(Math.max(1, first.meta.last_page ?? 1), maxPages);
  for (let page = 2; page <= lastPage; page += 1) {
    const next = await load(page);
    rows.push(...next.data);
  }
  return rows;
}
