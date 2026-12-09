import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/sms-notifications";

export const SMS_PROVIDERS = ["fake", "twilio", "vonage"] as const;
export type SmsProvider = (typeof SMS_PROVIDERS)[number];

export const SMS_EVENTS = [
  "placed",
  "paid",
  "shipped",
  "delivered",
  "cancelled",
  "refunded",
] as const;
export type SmsEvent = (typeof SMS_EVENTS)[number];

export const SMS_TEMPLATE_KEYS = [...SMS_EVENTS, "otp", "test"] as const;
export type SmsTemplateKey = (typeof SMS_TEMPLATE_KEYS)[number];

export const SMS_LOCALES = ["en", "vi", "ja", "de", "zh"] as const;
export type SmsLocale = (typeof SMS_LOCALES)[number];

export type SmsTemplates = Record<SmsTemplateKey, Record<SmsLocale, string>>;

export type SmsSettings = {
  enabled: boolean;
  provider: SmsProvider;
  sandbox: boolean;
  sender_id: string;
  store_name: string;
  default_country_code: string;
  twilio_account_sid: string;
  twilio_auth_token: string;
  has_twilio_auth_token: boolean;
  vonage_api_key: string;
  has_vonage_api_key: boolean;
  vonage_api_secret: string;
  has_vonage_api_secret: boolean;
  webhook_secret: string;
  has_webhook_secret: boolean;
  events: Record<SmsEvent, boolean>;
  templates: SmsTemplates;
  otp_enabled: boolean;
  rate_limit_per_hour: number;
  daily_cap: number;
  configured: boolean;
};

export type SmsSettingsUpdate = Partial<
  Omit<
    SmsSettings,
    | "sandbox"
    | "configured"
    | "has_twilio_auth_token"
    | "has_vonage_api_key"
    | "has_vonage_api_secret"
    | "has_webhook_secret"
  >
>;

export type SmsStatus = {
  enabled: boolean;
  provider: SmsProvider;
  configured: boolean;
  sandbox: boolean;
  otp_enabled: boolean;
  events: Record<SmsEvent, boolean>;
  messages: Record<string, number>;
  consents: Record<string, number>;
};

export type SmsMessage = {
  id: string;
  order_id: string | null;
  phone: string;
  event_type: string;
  locale: string;
  provider: string;
  status: string;
  body: string;
  provider_message_id: string;
  attempts: number;
  next_retry_at: string | null;
  last_error: string;
  sent_at: string | null;
  created_at: string | null;
};

export type SmsConsent = {
  id: string;
  phone: string;
  customer_id: string | null;
  locale: string;
  status: string;
  source: string;
  consent_at: string | null;
  opt_out_at: string | null;
  updated_at: string | null;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for the siro/sms-notifications extension. Mutations
 * REQUIRE an Idempotency-Key (ExtensionIdempotencyMiddleware).
 * Credentials are only ever received masked from the backend; sending
 * the masked placeholder back keeps the stored value.
 */
export const smsNotificationsService = {
  async settings(): Promise<SmsSettings> {
    return data(await api.get<{ data: SmsSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(update: SmsSettingsUpdate): Promise<SmsSettings> {
    return data(
      await api.put<{ data: SmsSettings }>(`${BASE}/admin/settings`, update, withKey()),
    );
  },

  async status(): Promise<SmsStatus> {
    return data(await api.get<{ data: SmsStatus }>(`${BASE}/admin/status`));
  },

  async messages(
    limit = 50,
    offset = 0,
    status = "",
    eventType = "",
  ): Promise<{ messages: SmsMessage[]; total: number; limit: number; offset: number }> {
    return data(
      await api.get(`${BASE}/admin/messages`, {
        params: {
          limit: String(limit),
          offset: String(offset),
          ...(status ? { status } : {}),
          ...(eventType ? { event_type: eventType } : {}),
        },
      }),
    );
  },

  async consents(
    limit = 50,
    offset = 0,
    status = "",
  ): Promise<{ consents: SmsConsent[]; total: number; limit: number; offset: number }> {
    return data(
      await api.get(`${BASE}/admin/consents`, {
        params: {
          limit: String(limit),
          offset: String(offset),
          ...(status ? { status } : {}),
        },
      }),
    );
  },

  async testSend(phone: string, locale: SmsLocale): Promise<SmsMessage> {
    return data(
      await api.post<{ data: SmsMessage }>(
        `${BASE}/admin/test-send`,
        { phone, locale },
        withKey(),
      ),
    );
  },

  async retryMessage(id: string): Promise<SmsMessage> {
    return data(
      await api.post<{ data: SmsMessage }>(
        `${BASE}/admin/messages/${encodeURIComponent(id)}/retry`,
        {},
        withKey(),
      ),
    );
  },

  async processRetries(limit = 50): Promise<{ processed: number; sent: number; failed: number }> {
    return data(
      await api.post(`${BASE}/admin/process-retries`, { limit }, withKey()),
    );
  },

  async optOut(phone: string): Promise<SmsConsent> {
    return data(
      await api.post<{ data: SmsConsent }>(`${BASE}/admin/opt-out`, { phone }, withKey()),
    );
  },
};
