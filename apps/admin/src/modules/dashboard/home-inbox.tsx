"use client";

import Link from "next/link";
import { AlertTriangle, ArrowRight, CheckCircle2 } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { useActionCenter } from "@/hooks/use-merchant";

type InboxItem = { key: string; title: string; description: string };

function normalizeActions(data: unknown): InboxItem[] {
  const raw = Array.isArray(data) ? data : (data as { actions?: unknown[] } | undefined)?.actions ?? [];
  return raw
    .map((action, index) => {
      const item = typeof action === "object" && action !== null ? (action as Record<string, unknown>) : {};
      return {
        key: String(item.id ?? index),
        title: String(item.title ?? item.name ?? item.type ?? "Action"),
        description: String(item.description ?? item.message ?? "Review this operational action."),
      };
    })
    .slice(0, 5);
}

/**
 * Home inbox: the Action Center's items surfaced on the dashboard so a
 * merchant sees what needs attention without opening a second page.
 * Read-only summary — rescue/execute stay on the Action Center page, and
 * per-user dismiss has no backend endpoint so nothing is hidden here.
 * Renders nothing at all when the feed errors, so a failing inbox can
 * never break the dashboard.
 */
export function HomeInbox() {
  const { data, isLoading, isError } = useActionCenter();
  if (isError) return null;
  const actions = isLoading ? [] : normalizeActions(data);

  return (
    <Card data-testid="home-inbox">
      <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
        <CardTitle className="flex items-center gap-2 text-sm font-medium">
          <AlertTriangle className="h-4 w-4 text-amber-500" />
          Needs attention
        </CardTitle>
        <Link href="/action-center" className="text-xs font-medium text-primary hover:underline">
          Open Action Center
        </Link>
      </CardHeader>
      <CardContent>
        {isLoading ? (
          <div className="space-y-3">
            <Skeleton className="h-4 w-full" />
            <Skeleton className="h-4 w-2/3" />
          </div>
        ) : actions.length === 0 ? (
          <p className="flex items-center gap-2 text-sm text-muted-foreground">
            <CheckCircle2 className="h-4 w-4 text-emerald-500" />
            All clear — no actions need attention.
          </p>
        ) : (
          <ul className="divide-y">
            {actions.map((action) => (
              <li key={action.key}>
                <Link href="/action-center" className="group flex items-start justify-between gap-3 py-3 first:pt-0 last:pb-0">
                  <span className="min-w-0">
                    <span className="block truncate text-sm font-medium group-hover:underline">{action.title}</span>
                    <span className="block truncate text-xs text-muted-foreground">{action.description}</span>
                  </span>
                  <ArrowRight className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" />
                </Link>
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}
