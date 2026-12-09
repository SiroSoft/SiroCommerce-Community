"use client";

/**
 * SMS Notifications admin (siro/sms-notifications): provider settings
 * with masked credentials, per-event toggles, per-locale templates,
 * OTP/rate-limit controls, test-send, delivery log with retry, and
 * consent list with opt-out. The fake provider is a sandbox (records
 * only, never sends) and is labelled as such. All copy comes from the
 * admin locale dictionaries (en/vi/de/ja/zh parity).
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { RoleGate } from "@/components/capability-gate";
import { useI18n } from "@/lib/i18n";
import type { TranslationKey } from "@/providers/i18n-provider";
import { toast } from "@/hooks/use-toast";
import {
  SMS_EVENTS,
  SMS_LOCALES,
  SMS_PROVIDERS,
  SMS_TEMPLATE_KEYS,
  smsNotificationsService,
  type SmsConsent,
  type SmsEvent,
  type SmsLocale,
  type SmsMessage,
  type SmsProvider,
  type SmsSettings,
  type SmsStatus,
  type SmsTemplateKey,
} from "@/services/sms-notifications.service";

const selectClass =
  "flex h-9 w-full min-w-32 sm:min-w-40 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const helpClass = "text-xs text-muted-foreground";

const PROVIDER_LABEL_KEYS: Record<SmsProvider, TranslationKey> = {
  fake: "smsNotifications.providerFake",
  twilio: "smsNotifications.providerTwilio",
  vonage: "smsNotifications.providerVonage",
};

const EVENT_LABEL_KEYS: Record<SmsTemplateKey, TranslationKey> = {
  placed: "smsNotifications.eventPlaced",
  paid: "smsNotifications.eventPaid",
  shipped: "smsNotifications.eventShipped",
  delivered: "smsNotifications.eventDelivered",
  cancelled: "smsNotifications.eventCancelled",
  refunded: "smsNotifications.eventRefunded",
  otp: "smsNotifications.eventOtp",
  test: "smsNotifications.eventTest",
};

const STATUS_LABEL_KEYS: Record<string, TranslationKey> = {
  queued: "smsNotifications.statusQueued",
  sent: "smsNotifications.statusSent",
  delivered: "smsNotifications.statusDelivered",
  failed: "smsNotifications.statusFailed",
  undelivered: "smsNotifications.statusUndelivered",
  rate_limited: "smsNotifications.statusRateLimited",
  opted_in: "smsNotifications.consentOptedIn",
  opted_out: "smsNotifications.consentOptedOut",
};

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

function SmsNotificationsPage() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<SmsSettings | null>(null);
  const [status, setStatus] = useState<SmsStatus | null>(null);
  const [messages, setMessages] = useState<SmsMessage[]>([]);
  const [consents, setConsents] = useState<SmsConsent[]>([]);
  const [loadError, setLoadError] = useState(false);
  const [saving, setSaving] = useState(false);
  const [templateLocale, setTemplateLocale] = useState<SmsLocale>("en");
  const [testPhone, setTestPhone] = useState("");
  const [testLocale, setTestLocale] = useState<SmsLocale>("en");
  const [testing, setTesting] = useState(false);
  const [optOutPhone, setOptOutPhone] = useState("");
  const [statusFilter, setStatusFilter] = useState("");

  const load = useCallback(async () => {
    try {
      const [loadedSettings, loadedStatus, loadedMessages, loadedConsents] = await Promise.all([
        smsNotificationsService.settings(),
        smsNotificationsService.status(),
        smsNotificationsService.messages(50, 0, statusFilter),
        smsNotificationsService.consents(50, 0),
      ]);
      setSettings(loadedSettings);
      setStatus(loadedStatus);
      setMessages(loadedMessages.messages);
      setConsents(loadedConsents.consents);
      setLoadError(false);
    } catch {
      setLoadError(true);
    }
  }, [statusFilter]);

  useEffect(() => {
    void load();
  }, [load]);

  function patch(update: Partial<SmsSettings>) {
    setSettings((current) => (current ? { ...current, ...update } : current));
  }

  async function save() {
    if (!settings) return;
    setSaving(true);
    try {
      const saved = await smsNotificationsService.saveSettings({
        enabled: settings.enabled,
        provider: settings.provider,
        sender_id: settings.sender_id,
        store_name: settings.store_name,
        default_country_code: settings.default_country_code,
        twilio_account_sid: settings.twilio_account_sid,
        twilio_auth_token: settings.twilio_auth_token,
        vonage_api_key: settings.vonage_api_key,
        vonage_api_secret: settings.vonage_api_secret,
        webhook_secret: settings.webhook_secret,
        events: settings.events,
        templates: settings.templates,
        otp_enabled: settings.otp_enabled,
        rate_limit_per_hour: settings.rate_limit_per_hour,
        daily_cap: settings.daily_cap,
      });
      setSettings(saved);
      toast({ title: t("smsNotifications.saved") });
      await load();
    } catch (error) {
      toast({
        title: errorMessage(error, t("smsNotifications.saveError")),
        variant: "destructive",
      });
    } finally {
      setSaving(false);
    }
  }

  async function sendTest() {
    setTesting(true);
    try {
      const result = await smsNotificationsService.testSend(testPhone.trim(), testLocale);
      toast({ title: t("smsNotifications.testSent", { status: result.status }) });
      await load();
    } catch (error) {
      toast({
        title: errorMessage(error, t("smsNotifications.testFailed")),
        variant: "destructive",
      });
    } finally {
      setTesting(false);
    }
  }

  async function retry(id: string) {
    try {
      await smsNotificationsService.retryMessage(id);
      await load();
    } catch (error) {
      toast({
        title: errorMessage(error, t("smsNotifications.saveError")),
        variant: "destructive",
      });
    }
  }

  async function processRetries() {
    try {
      const result = await smsNotificationsService.processRetries();
      toast({
        title: t("smsNotifications.retriesProcessed", {
          processed: result.processed,
          sent: result.sent,
          failed: result.failed,
        }),
      });
      await load();
    } catch (error) {
      toast({
        title: errorMessage(error, t("smsNotifications.saveError")),
        variant: "destructive",
      });
    }
  }

  async function submitOptOut() {
    try {
      await smsNotificationsService.optOut(optOutPhone.trim());
      setOptOutPhone("");
      toast({ title: t("smsNotifications.optOutDone") });
      await load();
    } catch (error) {
      toast({
        title: errorMessage(error, t("smsNotifications.saveError")),
        variant: "destructive",
      });
    }
  }

  const statusLabel = (value: string) => {
    const key = STATUS_LABEL_KEYS[value];
    return key ? t(key) : value;
  };

  return (
    <div className="space-y-6">
      <PageHeader title={t("smsNotifications.title")} description={t("smsNotifications.description")}>
        <Button variant="outline" onClick={() => void load()}>
          {t("smsNotifications.refresh")}
        </Button>
        <Button onClick={() => void save()} disabled={saving || !settings}>
          {saving ? t("smsNotifications.saving") : t("smsNotifications.save")}
        </Button>
      </PageHeader>

      {loadError ? (
        <p role="alert" className="text-sm text-destructive">
          {t("smsNotifications.loadError")}
        </p>
      ) : null}

      {settings?.provider === "fake" ? (
        <p role="status" className="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
          {t("smsNotifications.sandboxWarning")}
        </p>
      ) : null}

      {status ? (
        <Card>
          <CardHeader>
            <CardTitle>{t("smsNotifications.statusTitle")}</CardTitle>
          </CardHeader>
          <CardContent className="flex flex-wrap items-center gap-2 text-sm">
            <Badge variant={status.configured ? "default" : "secondary"}>
              {status.configured
                ? t("smsNotifications.configured")
                : t("smsNotifications.notConfigured")}
            </Badge>
            <span>
              {t(PROVIDER_LABEL_KEYS[status.provider] ?? "smsNotifications.providerFake")}
            </span>
            <span>
              {t("smsNotifications.statusSent")}: {status.messages.sent ?? 0}
            </span>
            <span>
              {t("smsNotifications.statusDelivered")}: {status.messages.delivered ?? 0}
            </span>
            <span>
              {t("smsNotifications.statusFailed")}: {status.messages.failed ?? 0}
            </span>
            <span>
              {t("smsNotifications.consentOptedIn")}: {status.consents.opted_in ?? 0}
            </span>
            <span>
              {t("smsNotifications.consentOptedOut")}: {status.consents.opted_out ?? 0}
            </span>
          </CardContent>
        </Card>
      ) : null}

      {settings ? (
        <>
          <Card>
            <CardHeader>
              <CardTitle>{t("smsNotifications.provider")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 text-sm font-medium">
                <input
                  type="checkbox"
                  checked={settings.enabled}
                  onChange={(event) => patch({ enabled: event.target.checked })}
                />
                {t("smsNotifications.enabled")}
              </label>
              <label className="flex items-center gap-2 text-sm font-medium">
                <input
                  type="checkbox"
                  checked={settings.otp_enabled}
                  onChange={(event) => patch({ otp_enabled: event.target.checked })}
                />
                {t("smsNotifications.otpEnabled")}
              </label>
              <div className="space-y-1">
                <label htmlFor="sms-provider" className={labelClass}>
                  {t("smsNotifications.provider")}
                </label>
                <select
                  id="sms-provider"
                  className={selectClass}
                  value={settings.provider}
                  onChange={(event) => patch({ provider: event.target.value as SmsProvider })}
                >
                  {SMS_PROVIDERS.map((provider) => (
                    <option key={provider} value={provider}>
                      {t(PROVIDER_LABEL_KEYS[provider])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-sender" className={labelClass}>
                  {t("smsNotifications.senderId")}
                </label>
                <Input
                  id="sms-sender"
                  value={settings.sender_id}
                  onChange={(event) => patch({ sender_id: event.target.value })}
                />
                <p className={helpClass}>{t("smsNotifications.senderIdHelp")}</p>
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-store-name" className={labelClass}>
                  {t("smsNotifications.storeName")}
                </label>
                <Input
                  id="sms-store-name"
                  value={settings.store_name}
                  onChange={(event) => patch({ store_name: event.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-country" className={labelClass}>
                  {t("smsNotifications.defaultCountryCode")}
                </label>
                <Input
                  id="sms-country"
                  value={settings.default_country_code}
                  placeholder="+84"
                  onChange={(event) => patch({ default_country_code: event.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-rate" className={labelClass}>
                  {t("smsNotifications.rateLimitPerHour")}
                </label>
                <Input
                  id="sms-rate"
                  type="number"
                  min={1}
                  max={100}
                  value={settings.rate_limit_per_hour}
                  onChange={(event) =>
                    patch({ rate_limit_per_hour: Number(event.target.value) || 0 })
                  }
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-daily" className={labelClass}>
                  {t("smsNotifications.dailyCap")}
                </label>
                <Input
                  id="sms-daily"
                  type="number"
                  min={1}
                  max={100000}
                  value={settings.daily_cap}
                  onChange={(event) => patch({ daily_cap: Number(event.target.value) || 0 })}
                />
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("smsNotifications.providerTwilio")} / {t("smsNotifications.providerVonage")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1">
                <label htmlFor="sms-twilio-sid" className={labelClass}>
                  {t("smsNotifications.twilioAccountSid")}
                </label>
                <Input
                  id="sms-twilio-sid"
                  value={settings.twilio_account_sid}
                  autoComplete="off"
                  onChange={(event) => patch({ twilio_account_sid: event.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-twilio-token" className={labelClass}>
                  {t("smsNotifications.twilioAuthToken")}
                </label>
                <Input
                  id="sms-twilio-token"
                  value={settings.twilio_auth_token}
                  autoComplete="off"
                  onChange={(event) => patch({ twilio_auth_token: event.target.value })}
                />
                <p className={helpClass}>{t("smsNotifications.credentialHelp")}</p>
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-vonage-key" className={labelClass}>
                  {t("smsNotifications.vonageApiKey")}
                </label>
                <Input
                  id="sms-vonage-key"
                  value={settings.vonage_api_key}
                  autoComplete="off"
                  onChange={(event) => patch({ vonage_api_key: event.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-vonage-secret" className={labelClass}>
                  {t("smsNotifications.vonageApiSecret")}
                </label>
                <Input
                  id="sms-vonage-secret"
                  value={settings.vonage_api_secret}
                  autoComplete="off"
                  onChange={(event) => patch({ vonage_api_secret: event.target.value })}
                />
                <p className={helpClass}>{t("smsNotifications.credentialHelp")}</p>
              </div>
              <div className="space-y-1">
                <label htmlFor="sms-webhook-secret" className={labelClass}>
                  {t("smsNotifications.webhookSecret")}
                </label>
                <Input
                  id="sms-webhook-secret"
                  value={settings.webhook_secret}
                  autoComplete="off"
                  onChange={(event) => patch({ webhook_secret: event.target.value })}
                />
                <p className={helpClass}>{t("smsNotifications.webhookSecretHelp")}</p>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("smsNotifications.eventsTitle")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {SMS_EVENTS.map((event: SmsEvent) => (
                <label key={event} className="flex items-center gap-2 text-sm font-medium">
                  <input
                    type="checkbox"
                    checked={settings.events[event]}
                    onChange={(change) =>
                      patch({
                        events: { ...settings.events, [event]: change.target.checked },
                      })
                    }
                  />
                  {t(EVENT_LABEL_KEYS[event])}
                </label>
              ))}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("smsNotifications.templatesTitle")}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <p className={helpClass}>{t("smsNotifications.templatesHelp")}</p>
              <div className="space-y-1 sm:max-w-xs">
                <label htmlFor="sms-template-locale" className={labelClass}>
                  {t("smsNotifications.templateLocale")}
                </label>
                <select
                  id="sms-template-locale"
                  className={selectClass}
                  value={templateLocale}
                  onChange={(event) => setTemplateLocale(event.target.value as SmsLocale)}
                >
                  {SMS_LOCALES.map((locale) => (
                    <option key={locale} value={locale}>
                      {locale}
                    </option>
                  ))}
                </select>
              </div>
              <div className="grid gap-4 lg:grid-cols-2">
                {SMS_TEMPLATE_KEYS.map((key: SmsTemplateKey) => (
                  <div key={key} className="space-y-1">
                    <label htmlFor={`sms-template-${key}`} className={labelClass}>
                      {t(EVENT_LABEL_KEYS[key])}
                    </label>
                    <textarea
                      id={`sms-template-${key}`}
                      className="flex min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                      value={settings.templates[key][templateLocale]}
                      onChange={(event) =>
                        patch({
                          templates: {
                            ...settings.templates,
                            [key]: {
                              ...settings.templates[key],
                              [templateLocale]: event.target.value,
                            },
                          },
                        })
                      }
                    />
                  </div>
                ))}
              </div>
            </CardContent>
          </Card>
        </>
      ) : null}

      <Card>
        <CardHeader>
          <CardTitle>{t("smsNotifications.testTitle")}</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-wrap items-end gap-3">
          <div className="min-w-56 flex-1 space-y-1">
            <label htmlFor="sms-test-phone" className={labelClass}>
              {t("smsNotifications.testPhone")}
            </label>
            <Input
              id="sms-test-phone"
              value={testPhone}
              placeholder="+84901234567"
              onChange={(event) => setTestPhone(event.target.value)}
            />
          </div>
          <div className="space-y-1">
            <label htmlFor="sms-test-locale" className={labelClass}>
              {t("smsNotifications.testLocale")}
            </label>
            <select
              id="sms-test-locale"
              className={selectClass}
              value={testLocale}
              onChange={(event) => setTestLocale(event.target.value as SmsLocale)}
            >
              {SMS_LOCALES.map((locale) => (
                <option key={locale} value={locale}>
                  {locale}
                </option>
              ))}
            </select>
          </div>
          <Button onClick={() => void sendTest()} disabled={testing || testPhone.trim() === ""}>
            {t("smsNotifications.testSend")}
          </Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="flex flex-wrap items-center justify-between gap-3">
          <CardTitle>{t("smsNotifications.messagesTitle")}</CardTitle>
          <div className="flex flex-wrap gap-2">
            <select
              aria-label={t("smsNotifications.colStatus")}
              className={selectClass}
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
            >
              <option value="">{t("smsNotifications.filterAll")}</option>
              {["queued", "sent", "delivered", "failed", "undelivered", "rate_limited"].map(
                (value) => (
                  <option key={value} value={value}>
                    {statusLabel(value)}
                  </option>
                ),
              )}
            </select>
            <Button variant="outline" onClick={() => void processRetries()}>
              {t("smsNotifications.processRetries")}
            </Button>
          </div>
        </CardHeader>
        <CardContent>
          {messages.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("smsNotifications.emptyMessages")}</p>
          ) : (
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("smsNotifications.colCreated")}</TableHead>
                    <TableHead>{t("smsNotifications.colEvent")}</TableHead>
                    <TableHead>{t("smsNotifications.colPhone")}</TableHead>
                    <TableHead>{t("smsNotifications.colLocale")}</TableHead>
                    <TableHead>{t("smsNotifications.colStatus")}</TableHead>
                    <TableHead>{t("smsNotifications.colMessage")}</TableHead>
                    <TableHead>{t("smsNotifications.colAttempts")}</TableHead>
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {messages.map((message) => (
                    <TableRow key={message.id}>
                      <TableCell className="whitespace-nowrap">{message.created_at ?? "—"}</TableCell>
                      <TableCell>{message.event_type}</TableCell>
                      <TableCell className="whitespace-nowrap">{message.phone}</TableCell>
                      <TableCell>{message.locale}</TableCell>
                      <TableCell>
                        <Badge variant={message.status === "failed" ? "destructive" : "secondary"}>
                          {statusLabel(message.status)}
                        </Badge>
                        {message.last_error ? (
                          <span className="block text-xs text-muted-foreground">
                            {message.last_error}
                          </span>
                        ) : null}
                      </TableCell>
                      <TableCell className="min-w-48">{message.body || "—"}</TableCell>
                      <TableCell>{message.attempts}</TableCell>
                      <TableCell>
                        {["failed", "rate_limited", "queued"].includes(message.status) &&
                        message.event_type !== "otp" ? (
                          <Button variant="outline" size="sm" onClick={() => void retry(message.id)}>
                            {t("smsNotifications.retry")}
                          </Button>
                        ) : null}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t("smsNotifications.consentsTitle")}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap items-end gap-3">
            <div className="min-w-56 flex-1 space-y-1">
              <label htmlFor="sms-optout-phone" className={labelClass}>
                {t("smsNotifications.optOutPhone")}
              </label>
              <Input
                id="sms-optout-phone"
                value={optOutPhone}
                placeholder="+84901234567"
                onChange={(event) => setOptOutPhone(event.target.value)}
              />
            </div>
            <Button
              variant="outline"
              onClick={() => void submitOptOut()}
              disabled={optOutPhone.trim() === ""}
            >
              {t("smsNotifications.optOut")}
            </Button>
          </div>
          {consents.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("smsNotifications.emptyConsents")}</p>
          ) : (
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("smsNotifications.colPhone")}</TableHead>
                    <TableHead>{t("smsNotifications.colStatus")}</TableHead>
                    <TableHead>{t("smsNotifications.colLocale")}</TableHead>
                    <TableHead>{t("smsNotifications.colSource")}</TableHead>
                    <TableHead>{t("smsNotifications.colConsentAt")}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {consents.map((consent) => (
                    <TableRow key={consent.id}>
                      <TableCell className="whitespace-nowrap">{consent.phone}</TableCell>
                      <TableCell>
                        <Badge variant={consent.status === "opted_in" ? "default" : "secondary"}>
                          {statusLabel(consent.status)}
                        </Badge>
                      </TableCell>
                      <TableCell>{consent.locale}</TableCell>
                      <TableCell>{consent.source}</TableCell>
                      <TableCell className="whitespace-nowrap">
                        {consent.consent_at ?? consent.opt_out_at ?? "—"}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}

export default function SmsNotificationsAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <SmsNotificationsPage />
    </RoleGate>
  );
}
