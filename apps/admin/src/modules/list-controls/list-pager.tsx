"use client";

import { useEffect, useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";

export const PER_PAGE_OPTIONS = [10, 20, 30, 40, 50];

interface ListPagerProps {
  page: number;
  /** Total pages from the list meta; 0/undefined when unknown. */
  lastPage: number;
  perPage: number;
  /** Parent applies the new size and resets to page 1. */
  onPerPageChange: (perPage: number) => void;
  onPageChange: (page: number) => void;
}

/**
 * Per-page selector (10–50) + typed page jump, rendered under a list's
 * pagination. Kept separate from the shared Pagination component (which hides
 * itself on single-page lists) so the per-page control stays reachable even
 * when the list fits on one page.
 */
export function ListPager({ page, lastPage, perPage, onPerPageChange, onPageChange }: ListPagerProps) {
  const [draft, setDraft] = useState(String(page));

  useEffect(() => setDraft(String(page)), [page]);

  const jump = (event: FormEvent) => {
    event.preventDefault();
    const parsed = Number.parseInt(draft, 10);
    if (!Number.isInteger(parsed)) {
      setDraft(String(page));
      return;
    }
    const clamped = Math.min(Math.max(parsed, 1), Math.max(lastPage, 1));
    if (clamped !== page) onPageChange(clamped);
    else setDraft(String(page));
  };

  return (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-2 pt-4" aria-label="List paging controls">
      <label className="flex items-center gap-2 text-sm">
        Rows per page
        <select
          className="h-9 rounded-md border bg-background px-2"
          value={perPage}
          onChange={(event) => onPerPageChange(Number(event.target.value))}
          aria-label="Rows per page"
        >
          {PER_PAGE_OPTIONS.map((option) => (
            <option key={option} value={option}>
              {option}
            </option>
          ))}
        </select>
      </label>
      {lastPage >= 2 && (
        <form className="flex items-center gap-2 text-sm" onSubmit={jump}>
          <label htmlFor="list-pager-jump">Page</label>
          <input
            id="list-pager-jump"
            className="h-9 w-16 rounded-md border bg-background px-2"
            type="number"
            min={1}
            max={lastPage}
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
            aria-label="Go to page"
          />
          <span className="text-muted-foreground">of {lastPage}</span>
          <Button type="submit" variant="outline" size="sm">
            Go
          </Button>
        </form>
      )}
    </div>
  );
}
