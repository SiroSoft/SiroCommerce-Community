import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/gdpr-requests";

export type GdprStat = { label: string; value: number | string };
export type GdprQueueRow = {
  id: string;
  requester: string;
  type: string;
  state: string;
  created_at: string;
  sla_due_at: string;
  admin_actor: string;
};
export type GdprEvent = {
  id?: string;
  request_id?: string;
  actor?: string;
  from_state?: string;
  to_state?: string;
  note?: string;
  created_at?: string;
};
export type GdprRequestDetail = {
  id: string;
  type: string;
  state: string;
  is_guest: boolean;
  customer_id?: string | null;
  submitted_at: string;
  sla_due_at: string;
  fulfilled_at?: string | null;
  closed_at?: string | null;
  blocked_reason?: string | null;
  rejection_reason?: string | null;
  download_available?: boolean;
  details?: Record<string, unknown>;
  guest_email?: string;
  guest_email_domain?: string;
  sla_paused_seconds?: number;
  verify_expires_at?: string | null;
  core_privacy_request_id?: string | null;
  events?: GdprEvent[];
};
export type GdprDryRunPreview = { entity: string; action: string; count: number; detail: string };
export type GdprSettings = {
  id?: string | null;
  store_id?: string;
  channel_id?: string;
  enabled: boolean;
  sla_days: number;
  verify_expiry_days: number;
  export_download_days: number;
  request_retention_months: number;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * F2 GDPR admin UI over the Siro GDPR Requests extension. The extension
 * backend already exists (admin/overview, admin/requests, actions, dry-run,
 * settings); this service is the first admin UI for it. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware, RULE-E4) — every mutating
 * call sends one. RV-06 legal sign-off stays PENDING; this UI changes no
 * legal posture, it only surfaces the existing workflow.
 */
export const gdprRequestsService = {
  async overview() {
    return data(await api.get<{ data: { stats: GdprStat[] } }>(`${BASE}/admin/overview`));
  },

  async list() {
    return data(
      await api.get<{ data: { table: { columns: { key: string; label: string }[]; rows: GdprQueueRow[] } } }>(
        `${BASE}/admin/requests`,
      ),
    );
  },

  async get(id: string) {
    return data(await api.get<{ data: GdprRequestDetail }>(`${BASE}/admin/requests/${encodeURIComponent(id)}`));
  },

  async direct() {
    return data(
      await api.get<{ data: { table: { columns: { key: string; label: string }[]; rows: Record<string, string>[] } } }>(
        `${BASE}/admin/direct`,
      ),
    );
  },

  async settings() {
    return data(await api.get<{ data: GdprSettings }>(`${BASE}/admin/settings`));
  },

  async updateSettings(input: Partial<GdprSettings>) {
    return data(await api.put<{ data: GdprSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },

  async dryRun(id: string) {
    return data(
      await api.get<{ data: { request: GdprRequestDetail; preview: GdprDryRunPreview[] } }>(
        `${BASE}/admin/requests/${encodeURIComponent(id)}/dry-run`,
      ),
    );
  },

  async approve(id: string) {
    return data(await api.post<{ data: GdprRequestDetail }>(`${BASE}/admin/requests/${encodeURIComponent(id)}/approve`, {}, withKey()));
  },

  async reject(id: string, reason: string) {
    return data(await api.post<{ data: GdprRequestDetail }>(`${BASE}/admin/requests/${encodeURIComponent(id)}/reject`, { reason }, withKey()));
  },

  async block(id: string, note: string) {
    return data(await api.post<{ data: GdprRequestDetail }>(`${BASE}/admin/requests/${encodeURIComponent(id)}/block`, { note }, withKey()));
  },

  async fulfil(id: string, dryRunConfirmed: boolean) {
    return data(
      await api.post<{ data: GdprRequestDetail }>(
        `${BASE}/admin/requests/${encodeURIComponent(id)}/fulfil`,
        { dry_run_confirmed: dryRunConfirmed },
        withKey(),
      ),
    );
  },

  async close(id: string) {
    return data(await api.post<{ data: GdprRequestDetail }>(`${BASE}/admin/requests/${encodeURIComponent(id)}/close`, {}, withKey()));
  },
};
