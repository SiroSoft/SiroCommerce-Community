"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Bell } from "lucide-react";
import { Button } from "@/components/ui/button";
import { parityService } from "@/services/parity.service";
import { merchantService } from "@/services/merchant.service";
import { cn } from "@/lib/utils";

const MAX_ITEMS = 5;

type NotificationEvent = {
  id?: string | number;
  event_name?: string;
  event?: string;
  customer_id?: string | number | null;
  order_id?: string | number | null;
  state?: string;
  status?: string;
  created_at?: string | null;
  is_read?: boolean;
  read_at?: string | null;
};

type ActionCenterItem = {
  title?: string;
  action?: string;
  evidence?: string;
};

type ActionCenterPayload = {
  urgent?: ActionCenterItem[];
  important?: ActionCenterItem[];
  growth?: ActionCenterItem[];
  actions?: ActionCenterItem[];
};

function eventTitle(event: NotificationEvent): string {
  return String(event.event_name ?? event.event ?? "Event");
}

function eventOrderId(event: NotificationEvent): string | null {
  const raw = event.order_id;
  if (raw === null || raw === undefined || raw === "") return null;
  return String(raw);
}

function formatWhen(value: string | null | undefined): string {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return String(value);
  return date.toLocaleString();
}

function flattenActionCenter(payload: unknown): Array<ActionCenterItem & { severity: string }> {
  if (!payload || typeof payload !== "object") return [];
  const record = payload as ActionCenterPayload;
  // The backend returns { urgent, important, growth } buckets of {title,
  // action, evidence}. Older shapes used a flat `actions` list; accept both.
  const buckets: Array<[string, ActionCenterItem[] | undefined]> = [
    ["Urgent", record.urgent],
    ["Important", record.important],
    ["Growth", record.growth],
  ];
  const out: Array<ActionCenterItem & { severity: string }> = [];
  for (const [severity, items] of buckets) {
    if (Array.isArray(items)) {
      for (const item of items) out.push({ ...item, severity });
    }
  }
  if (out.length === 0 && Array.isArray(record.actions)) {
    for (const item of record.actions) out.push({ ...item, severity: "Action" });
  }
  return out.slice(0, MAX_ITEMS);
}

/**
 * Notifications bell (benchmark E1, part i): lists the latest UNREAD
 * notification events (GET /api/v2/admin/notification-events?unread_only=1,
 * up to 5) and the smart action-center items. Clicking an event with an
 * order_id opens that order.
 *
 * N12: read-state is persisted server-side (read_at/read_by on the event).
 * Dismissing an event (or Mark all as read) marks it read, so it stays
 * dismissed across reloads; the badge counts unread events only.
 */
export function AdminNotificationsBell() {
  const [open, setOpen] = useState(false);
  const [events, setEvents] = useState<NotificationEvent[]>([]);
  const [actions, setActions] = useState<Array<ActionCenterItem & { severity: string }>>([]);
  const [loadingEvents, setLoadingEvents] = useState(true);
  const [loadingActions, setLoadingActions] = useState(false);
  const [eventsError, setEventsError] = useState(false);
  const [actionsError, setActionsError] = useState(false);
  const [actionsLoaded, setActionsLoaded] = useState(false);
  const [dismissing, setDismissing] = useState<string | null>(null);
  const [markingAll, setMarkingAll] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  const router = useRouter();

  const loadEvents = useCallback(() => {
    setLoadingEvents(true);
    setEventsError(false);
    parityService
      .notificationEvents({ limit: MAX_ITEMS, unread_only: 1 })
      .then((value) => {
        const rows = Array.isArray(value) ? value : (value as { data?: unknown })?.data;
        setEvents(Array.isArray(rows) ? (rows as NotificationEvent[]).slice(0, MAX_ITEMS) : []);
      })
      .catch(() => setEventsError(true))
      .finally(() => setLoadingEvents(false));
  }, []);

  useEffect(loadEvents, [loadEvents]);

  // The action center is fetched lazily on first open: it is a merchant
  // action list, not part of the badge count.
  useEffect(() => {
    if (!open || actionsLoaded) return;
    setActionsLoaded(true);
    setLoadingActions(true);
    setActionsError(false);
    merchantService
      .actionCenter()
      .then((value) => setActions(flattenActionCenter(value)))
      .catch(() => setActionsError(true))
      .finally(() => setLoadingActions(false));
  }, [open, actionsLoaded]);

  // Close on outside click / Escape, mirroring AdminGlobalSearch.
  useEffect(() => {
    if (!open) return;
    const onDown = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", onDown);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onDown);
      document.removeEventListener("keydown", onKey);
    };
  }, [open]);

  const openEvent = (event: NotificationEvent) => {
    const orderId = eventOrderId(event);
    setOpen(false);
    if (orderId) router.push(`/orders/${encodeURIComponent(orderId)}`);
  };

  const dismissEvent = (event: NotificationEvent) => {
    const id = event.id === undefined || event.id === null ? null : String(event.id);
    if (id === null) return;
    setDismissing(id);
    parityService
      .markNotificationRead(id)
      .then(() => setEvents((current) => current.filter((item) => String(item.id ?? "") !== id)))
      .catch(() => loadEvents())
      .finally(() => setDismissing(null));
  };

  const markAllRead = () => {
    setMarkingAll(true);
    parityService
      .markAllNotificationsRead()
      .then(() => setEvents([]))
      .catch(() => loadEvents())
      .finally(() => setMarkingAll(false));
  };

  return (
    <div ref={containerRef} className="relative shrink-0">
      <Button
        variant="ghost"
        size="icon"
        onClick={() => setOpen((current) => !current)}
        aria-label={open ? "Close notifications" : "Open notifications"}
        aria-expanded={open}
        aria-haspopup="true"
        className="relative"
      >
        <Bell className="h-5 w-5" aria-hidden="true" />
        {events.length > 0 && (
          <span
            className="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[10px] font-semibold text-destructive-foreground"
            aria-label={`${events.length} unread notifications`}
          >
            {events.length}
          </span>
        )}
      </Button>

      {open && (
        <div
          className="absolute right-0 top-11 z-50 w-[22rem] max-w-[calc(100vw-2rem)] rounded-md border bg-popover p-2 shadow-lg"
          role="dialog"
          aria-label="Notifications"
        >
          <div className="flex items-center justify-between px-2 pb-1 pt-1">
            <p className="text-sm font-semibold">Notifications</p>
            <div className="flex items-center gap-1">
              {events.length > 0 && (
                <Button variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={markAllRead} disabled={markingAll || loadingEvents}>
                  Mark all as read
                </Button>
              )}
              <Button variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={loadEvents} disabled={loadingEvents}>
                Refresh
              </Button>
            </div>
          </div>

          {loadingEvents ? (
            <p role="status" className="p-2 text-sm text-muted-foreground">Loading notifications…</p>
          ) : eventsError ? (
            <p role="alert" className="p-2 text-sm text-muted-foreground">
              Couldn&apos;t load notifications. <button type="button" className="underline" onClick={loadEvents}>Retry</button>
            </p>
          ) : events.length === 0 ? (
            <p className="p-2 text-sm text-muted-foreground">No notification events yet.</p>
          ) : (
            <ul className="space-y-1">
              {events.map((event, index) => {
                const orderId = eventOrderId(event);
                const title = eventTitle(event);
                const meta = [event.state ?? event.status ?? "", formatWhen(event.created_at)].filter(Boolean).join(" · ");
                const eventId = event.id === undefined || event.id === null ? null : String(event.id);
                const dismiss = eventId !== null && (
                  <button
                    type="button"
                    onClick={(e) => { e.stopPropagation(); dismissEvent(event); }}
                    disabled={dismissing === eventId}
                    className="shrink-0 rounded px-1.5 py-0.5 text-xs text-muted-foreground hover:bg-muted hover:text-foreground"
                    aria-label={`Dismiss notification: ${title}`}
                  >
                    ×
                  </button>
                );
                return (
                  <li key={String(event.id ?? index)} className="flex items-start gap-1">
                    {orderId ? (
                      <button
                        type="button"
                        onClick={() => openEvent(event)}
                        className="min-w-0 flex-1 rounded p-2 text-left text-sm hover:bg-muted"
                        aria-label={`Open order ${orderId}: ${title}`}
                      >
                        <span className="block truncate font-medium">{title}</span>
                        <span className="block truncate text-xs text-muted-foreground">{meta}{orderId ? ` · Order ${orderId}` : ""}</span>
                      </button>
                    ) : (
                      <div className="min-w-0 flex-1 rounded p-2 text-sm">
                        <span className="block truncate font-medium">{title}</span>
                        <span className="block truncate text-xs text-muted-foreground">{meta}</span>
                      </div>
                    )}
                    {dismiss}
                  </li>
                );
              })}
            </ul>
          )}

          <p className="px-2 pb-1 pt-3 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">Action center</p>
          {loadingActions ? (
            <p role="status" className="p-2 text-sm text-muted-foreground">Loading actions…</p>
          ) : actionsError ? (
            <p role="alert" className="p-2 text-sm text-muted-foreground">Couldn&apos;t load the action center.</p>
          ) : actions.length === 0 ? (
            <p className="p-2 text-sm text-muted-foreground">Nothing needs attention.</p>
          ) : (
            <ul className="space-y-1">
              {actions.map((item, index) => (
                <li key={`${item.title ?? "action"}-${index}`} className="flex items-start gap-2 rounded p-2 text-sm">
                  <span
                    className={cn(
                      "mt-0.5 shrink-0 rounded px-1.5 py-0.5 text-[10px] font-semibold",
                      item.severity === "Urgent" && "bg-destructive/10 text-destructive",
                      item.severity === "Important" && "bg-amber-500/10 text-amber-700 dark:text-amber-400",
                      item.severity !== "Urgent" && item.severity !== "Important" && "bg-muted text-muted-foreground",
                    )}
                  >
                    {item.severity}
                  </span>
                  <span className="min-w-0">{item.title ?? "Action"}</span>
                </li>
              ))}
            </ul>
          )}

          <div className="mt-2 border-t pt-2">
            <Link
              href="/parity"
              onClick={() => setOpen(false)}
              className="block rounded px-2 py-1.5 text-center text-sm font-medium text-primary hover:bg-muted"
            >
              View all notification events
            </Link>
            <p className="px-2 pb-1 pt-1 text-center text-[11px] leading-snug text-muted-foreground">
              Dismissed notifications stay dismissed.
            </p>
          </div>
        </div>
      )}
    </div>
  );
}
