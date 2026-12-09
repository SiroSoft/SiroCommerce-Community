"use client";

/**
 * Shopify Connector admin (siro/shopify-connector): connect Shopify
 * accounts (custom-app token, masked), test connection, register
 * webhooks, category mapping, queue sync jobs, process the queue,
 * simulate a sandbox order, push fulfillment tracking, and inspect
 * mappings / imported orders / jobs / sync log / health. The fake
 * provider is a sandbox and is labelled as such. All copy comes from
 * the admin locale dictionaries (en/vi/de/ja/zh parity).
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
  SHOPIFY_PROVIDERS,
  SHOPIFY_SYNC_TYPES,
  shopifyConnectorService,
  type ShopifyAccount,
  type ShopifyCategoryMapping,
  type ShopifyHealth,
  type ShopifyJob,
  type ShopifyLogEntry,
  type ShopifyMapping,
  type ShopifyOrderImport,
  type ShopifyProvider,
  type ShopifySyncType,
} from "@/services/shopify-connector.service";

const selectClass =
  "flex h-9 w-full min-w-32 sm:min-w-40 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const helpClass = "text-xs text-muted-foreground";
const tableWrapClass = "overflow-x-auto";

const PROVIDER_LABEL_KEYS: Record<ShopifyProvider, TranslationKey> = {
  fake: "shopifyConnector.providerFake",
  shopify: "shopifyConnector.providerShopify",
};

const SYNC_LABEL_KEYS: Record<ShopifySyncType, TranslationKey> = {
  product_push: "shopifyConnector.syncProductPush",
  inventory_push: "shopifyConnector.syncInventoryPush",
  price_push: "shopifyConnector.syncPricePush",
  orders_pull: "shopifyConnector.syncOrdersPull",
  reconcile: "shopifyConnector.syncReconcile",
};

type AccountForm = {
  name: string;
  provider: ShopifyProvider;
  shop_domain: string;
  access_token: string;
  webhook_secret: string;
  api_version: string;
  currency: string;
  locale: string;
  inventory_buffer: number;
  rate_budget_per_min: number;
  enabled: boolean;
  sync_products: boolean;
  sync_inventory: boolean;
  sync_orders: boolean;
  publish_products: boolean;
};

const emptyForm: AccountForm = {
  name: "",
  provider: "fake",
  shop_domain: "",
  access_token: "",
  webhook_secret: "",
  api_version: "2025-10",
  currency: "USD",
  locale: "en",
  inventory_buffer: 0,
  rate_budget_per_min: 60,
  enabled: true,
  sync_products: true,
  sync_inventory: true,
  sync_orders: true,
  publish_products: false,
};

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

function formFromAccount(account: ShopifyAccount): AccountForm {
  return {
    name: account.name,
    provider: account.provider,
    shop_domain: account.shop_domain,
    access_token: account.access_token,
    webhook_secret: account.webhook_secret,
    api_version: account.api_version,
    currency: account.currency,
    locale: account.locale,
    inventory_buffer: account.inventory_buffer,
    rate_budget_per_min: account.rate_budget_per_min,
    enabled: account.enabled,
    sync_products: account.sync_products,
    sync_inventory: account.sync_inventory,
    sync_orders: account.sync_orders,
    publish_products: account.publish_products,
  };
}

function ShopifyConnectorPage() {
  const { t } = useI18n();
  const [accounts, setAccounts] = useState<ShopifyAccount[]>([]);
  const [selectedId, setSelectedId] = useState<string>("");
  const [form, setForm] = useState<AccountForm>(emptyForm);
  const [health, setHealth] = useState<ShopifyHealth | null>(null);
  const [log, setLog] = useState<ShopifyLogEntry[]>([]);
  const [jobs, setJobs] = useState<ShopifyJob[]>([]);
  const [mappings, setMappings] = useState<ShopifyMapping[]>([]);
  const [categories, setCategories] = useState<ShopifyCategoryMapping[]>([]);
  const [orders, setOrders] = useState<ShopifyOrderImport[]>([]);
  const [loadError, setLoadError] = useState(false);
  const [saving, setSaving] = useState(false);
  const [syncType, setSyncType] = useState<ShopifySyncType>("reconcile");
  const [entityId, setEntityId] = useState("");
  const [callbackUrl, setCallbackUrl] = useState("");
  const [fulfillment, setFulfillment] = useState({
    localOrderId: "",
    trackingNumber: "",
    carrier: "",
    trackingUrl: "",
  });

  const selected = accounts.find((account) => account.id === selectedId) ?? null;

  const loadAccountDetail = useCallback(async (accountId: string) => {
    const [healthResult, logResult, jobsResult, mappingsResult, categoriesResult, ordersResult] =
      await Promise.all([
        shopifyConnectorService.health(accountId),
        shopifyConnectorService.syncLog(accountId),
        shopifyConnectorService.jobs(accountId),
        shopifyConnectorService.mappings(accountId),
        shopifyConnectorService.categoryMappings(accountId),
        shopifyConnectorService.orderImports(accountId),
      ]);
    setHealth(healthResult);
    setLog(logResult);
    setJobs(jobsResult);
    setMappings(mappingsResult);
    setCategories(categoriesResult);
    setOrders(ordersResult);
  }, []);

  const load = useCallback(async () => {
    try {
      const result = await shopifyConnectorService.accounts();
      setAccounts(result);
      setLoadError(false);
      const first = result[0];
      if (first && !result.some((account) => account.id === selectedId)) {
        setSelectedId(first.id);
        setForm(formFromAccount(first));
        await loadAccountDetail(first.id);
      } else if (selectedId) {
        await loadAccountDetail(selectedId);
      }
    } catch {
      setLoadError(true);
    }
  }, [loadAccountDetail, selectedId]);

  useEffect(() => {
    void load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function selectAccount(account: ShopifyAccount) {
    setSelectedId(account.id);
    setForm(formFromAccount(account));
    try {
      await loadAccountDetail(account.id);
    } catch {
      setLoadError(true);
    }
  }

  function patch(update: Partial<AccountForm>) {
    setForm((current) => ({ ...current, ...update }));
  }

  async function save() {
    setSaving(true);
    try {
      const saved = selected
        ? await shopifyConnectorService.updateAccount(selected.id, form)
        : await shopifyConnectorService.createAccount(form);
      toast({ title: t("shopifyConnector.saved") });
      setSelectedId(saved.id);
      setForm(formFromAccount(saved));
      const result = await shopifyConnectorService.accounts();
      setAccounts(result);
      await loadAccountDetail(saved.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  }

  async function disconnect() {
    if (!selected) return;
    try {
      await shopifyConnectorService.deleteAccount(selected.id);
      toast({ title: t("shopifyConnector.disconnected") });
      setSelectedId("");
      setForm(emptyForm);
      setHealth(null);
      const result = await shopifyConnectorService.accounts();
      setAccounts(result);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function testConnection() {
    if (!selected) return;
    try {
      const result = await shopifyConnectorService.testConnection(selected.id);
      toast({
        title: t("shopifyConnector.connectionOk", { shop: result.shop_name, currency: result.currency }),
      });
      await load();
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.connectionFailed")), variant: "destructive" });
    }
  }

  async function registerWebhooks() {
    if (!selected) return;
    try {
      const result = await shopifyConnectorService.registerWebhooks(selected.id, callbackUrl.trim());
      toast({ title: t("shopifyConnector.webhooksRegistered", { count: result.registered.length }) });
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function enqueue() {
    if (!selected) return;
    try {
      const result = await shopifyConnectorService.enqueueSync(selected.id, syncType, entityId.trim());
      toast({
        title: result.queued ? t("shopifyConnector.queued") : t("shopifyConnector.alreadyQueued"),
      });
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function processQueue() {
    try {
      const result = await shopifyConnectorService.processQueue();
      toast({
        title: t("shopifyConnector.queueProcessed", {
          processed: result.processed,
          done: result.done,
          retried: result.retried,
          dead: result.dead,
        }),
      });
      await load();
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function simulateOrder() {
    if (!selected) return;
    try {
      const result = await shopifyConnectorService.simulateOrder(selected.id);
      toast({ title: t("shopifyConnector.orderSimulated", { state: result.state }) });
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function pushFulfillment() {
    if (!selected) return;
    try {
      await shopifyConnectorService.pushFulfillment(
        selected.id,
        fulfillment.localOrderId.trim(),
        fulfillment.trackingNumber.trim(),
        fulfillment.carrier.trim(),
        fulfillment.trackingUrl.trim(),
      );
      toast({ title: t("shopifyConnector.fulfillmentPushed") });
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function retryJob(jobId: string) {
    if (!selected) return;
    try {
      await shopifyConnectorService.retryJob(selected.id, jobId);
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  async function saveCategory(category: ShopifyCategoryMapping, productType: string) {
    if (!selected) return;
    try {
      await shopifyConnectorService.saveCategoryMapping(selected.id, category.id, productType);
      toast({ title: t("shopifyConnector.saved") });
      await loadAccountDetail(selected.id);
    } catch (error) {
      toast({ title: errorMessage(error, t("shopifyConnector.saveError")), variant: "destructive" });
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t("shopifyConnector.title")} description={t("shopifyConnector.description")}>
        <Button variant="outline" onClick={() => void load()}>
          {t("shopifyConnector.refresh")}
        </Button>
        <Button variant="outline" onClick={() => void processQueue()}>
          {t("shopifyConnector.processQueue")}
        </Button>
      </PageHeader>

      {loadError ? (
        <p role="alert" className="text-sm text-destructive">
          {t("shopifyConnector.loadError")}
        </p>
      ) : null}

      {form.provider === "fake" ? (
        <p
          role="status"
          className="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
        >
          {t("shopifyConnector.sandboxWarning")}
        </p>
      ) : null}

      <Card>
        <CardHeader>
          <CardTitle>{t("shopifyConnector.accountsTitle")}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          {accounts.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("shopifyConnector.noAccounts")}</p>
          ) : (
            <div className={tableWrapClass}>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("shopifyConnector.shopDomain")}</TableHead>
                    <TableHead>{t("shopifyConnector.provider")}</TableHead>
                    <TableHead>{t("shopifyConnector.status")}</TableHead>
                    <TableHead>{t("shopifyConnector.lastSync")}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {accounts.map((account) => (
                    <TableRow
                      key={account.id}
                      className={account.id === selectedId ? "bg-muted/50" : undefined}
                      onClick={() => void selectAccount(account)}
                    >
                      <TableCell>{account.shop_domain}</TableCell>
                      <TableCell>{t(PROVIDER_LABEL_KEYS[account.provider])}</TableCell>
                      <TableCell>
                        <Badge variant={account.status === "connected" ? "default" : "secondary"}>
                          {account.status}
                        </Badge>
                        {account.circuit_open ? (
                          <span className="ml-2 text-xs text-destructive">
                            {t("shopifyConnector.circuitOpen")}
                          </span>
                        ) : null}
                      </TableCell>
                      <TableCell>{account.last_sync_at ?? "—"}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
          <Button
            variant="outline"
            onClick={() => {
              setSelectedId("");
              setForm(emptyForm);
              setHealth(null);
            }}
          >
            {t("shopifyConnector.addAccount")}
          </Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{selected ? selected.shop_domain : t("shopifyConnector.addAccount")}</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1">
            <label htmlFor="shopify-name" className={labelClass}>
              {t("shopifyConnector.name")}
            </label>
            <Input id="shopify-name" value={form.name} onChange={(e) => patch({ name: e.target.value })} />
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-provider" className={labelClass}>
              {t("shopifyConnector.provider")}
            </label>
            <select
              id="shopify-provider"
              className={selectClass}
              value={form.provider}
              onChange={(e) => patch({ provider: e.target.value as ShopifyProvider })}
            >
              {SHOPIFY_PROVIDERS.map((provider) => (
                <option key={provider} value={provider}>
                  {t(PROVIDER_LABEL_KEYS[provider])}
                </option>
              ))}
            </select>
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-domain" className={labelClass}>
              {t("shopifyConnector.shopDomain")}
            </label>
            <Input
              id="shopify-domain"
              value={form.shop_domain}
              placeholder="your-store.myshopify.com"
              onChange={(e) => patch({ shop_domain: e.target.value })}
            />
            <p className={helpClass}>{t("shopifyConnector.shopDomainHelp")}</p>
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-api-version" className={labelClass}>
              {t("shopifyConnector.apiVersion")}
            </label>
            <Input
              id="shopify-api-version"
              value={form.api_version}
              onChange={(e) => patch({ api_version: e.target.value })}
            />
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-token" className={labelClass}>
              {t("shopifyConnector.accessToken")}
            </label>
            <Input
              id="shopify-token"
              type="password"
              autoComplete="off"
              value={form.access_token}
              onChange={(e) => patch({ access_token: e.target.value })}
            />
            <p className={helpClass}>{t("shopifyConnector.credentialHelp")}</p>
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-webhook-secret" className={labelClass}>
              {t("shopifyConnector.webhookSecret")}
            </label>
            <Input
              id="shopify-webhook-secret"
              type="password"
              autoComplete="off"
              value={form.webhook_secret}
              onChange={(e) => patch({ webhook_secret: e.target.value })}
            />
            <p className={helpClass}>{t("shopifyConnector.credentialHelp")}</p>
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-buffer" className={labelClass}>
              {t("shopifyConnector.inventoryBuffer")}
            </label>
            <Input
              id="shopify-buffer"
              type="number"
              min={0}
              value={form.inventory_buffer}
              onChange={(e) => patch({ inventory_buffer: Number(e.target.value) || 0 })}
            />
            <p className={helpClass}>{t("shopifyConnector.inventoryBufferHelp")}</p>
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-budget" className={labelClass}>
              {t("shopifyConnector.rateBudget")}
            </label>
            <Input
              id="shopify-budget"
              type="number"
              min={1}
              max={600}
              value={form.rate_budget_per_min}
              onChange={(e) => patch({ rate_budget_per_min: Number(e.target.value) || 60 })}
            />
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-currency" className={labelClass}>
              {t("shopifyConnector.currency")}
            </label>
            <Input
              id="shopify-currency"
              value={form.currency}
              onChange={(e) => patch({ currency: e.target.value.toUpperCase() })}
            />
          </div>
          <div className="space-y-1">
            <label htmlFor="shopify-locale" className={labelClass}>
              {t("shopifyConnector.locale")}
            </label>
            <select
              id="shopify-locale"
              className={selectClass}
              value={form.locale}
              onChange={(e) => patch({ locale: e.target.value })}
            >
              {["en", "vi", "de", "ja", "zh"].map((locale) => (
                <option key={locale} value={locale}>
                  {locale}
                </option>
              ))}
            </select>
          </div>
          {(
            [
              ["enabled", "shopifyConnector.enabled"],
              ["sync_products", "shopifyConnector.syncProducts"],
              ["sync_inventory", "shopifyConnector.syncInventory"],
              ["sync_orders", "shopifyConnector.syncOrders"],
              ["publish_products", "shopifyConnector.publishProducts"],
            ] as const
          ).map(([key, labelKey]) => (
            <label key={key} className="flex items-center gap-2 text-sm font-medium">
              <input
                type="checkbox"
                checked={form[key]}
                onChange={(e) => patch({ [key]: e.target.checked })}
              />
              {t(labelKey)}
            </label>
          ))}
          {selected?.last_error ? (
            <p role="alert" className="text-sm text-destructive sm:col-span-2">
              {selected.last_error}
            </p>
          ) : null}
          <div className="flex flex-wrap gap-2 sm:col-span-2">
            <Button onClick={() => void save()} disabled={saving}>
              {saving ? t("shopifyConnector.saving") : t("shopifyConnector.save")}
            </Button>
            {selected ? (
              <>
                <Button variant="outline" onClick={() => void testConnection()}>
                  {t("shopifyConnector.testConnection")}
                </Button>
                {selected.sandbox ? (
                  <Button variant="outline" onClick={() => void simulateOrder()}>
                    {t("shopifyConnector.simulateOrder")}
                  </Button>
                ) : null}
                <Button variant="destructive" onClick={() => void disconnect()}>
                  {t("shopifyConnector.disconnect")}
                </Button>
              </>
            ) : null}
          </div>
        </CardContent>
      </Card>

      {selected ? (
        <>
          {health ? (
            <Card>
              <CardHeader>
                <CardTitle>{t("shopifyConnector.healthTitle")}</CardTitle>
              </CardHeader>
              <CardContent className="flex flex-wrap items-center gap-2 text-sm">
                <Badge variant={health.account.status === "connected" ? "default" : "secondary"}>
                  {health.account.status}
                </Badge>
                {Object.entries(health.jobs).map(([key, value]) => (
                  <span key={`job-${key}`}>
                    {t("shopifyConnector.jobsTitle")} {key}: {value}
                  </span>
                ))}
                {Object.entries(health.mappings).map(([key, value]) => (
                  <span key={`mapping-${key}`}>
                    {t("shopifyConnector.mappingsTitle")} {key}: {value}
                  </span>
                ))}
                {Object.entries(health.order_imports).map(([key, value]) => (
                  <span key={`order-${key}`}>
                    {t("shopifyConnector.ordersTitle")} {key}: {value}
                  </span>
                ))}
                {health.recent_errors.map((error, index) => (
                  <span key={index} className="text-destructive">
                    {error.action}: {error.message}
                  </span>
                ))}
              </CardContent>
            </Card>
          ) : null}

          <Card>
            <CardHeader>
              <CardTitle>{t("shopifyConnector.syncNowTitle")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-3">
              <div className="space-y-1">
                <label htmlFor="shopify-sync-type" className={labelClass}>
                  {t("shopifyConnector.syncType")}
                </label>
                <select
                  id="shopify-sync-type"
                  className={selectClass}
                  value={syncType}
                  onChange={(e) => setSyncType(e.target.value as ShopifySyncType)}
                >
                  {SHOPIFY_SYNC_TYPES.map((type) => (
                    <option key={type} value={type}>
                      {t(SYNC_LABEL_KEYS[type])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1">
                <label htmlFor="shopify-entity-id" className={labelClass}>
                  {t("shopifyConnector.entityId")}
                </label>
                <Input id="shopify-entity-id" value={entityId} onChange={(e) => setEntityId(e.target.value)} />
              </div>
              <div className="flex items-end gap-2">
                <Button onClick={() => void enqueue()}>{t("shopifyConnector.enqueue")}</Button>
                <Button variant="outline" onClick={() => void processQueue()}>
                  {t("shopifyConnector.processQueue")}
                </Button>
              </div>
              <div className="space-y-1 sm:col-span-2">
                <label htmlFor="shopify-callback" className={labelClass}>
                  {t("shopifyConnector.callbackUrl")}
                </label>
                <Input
                  id="shopify-callback"
                  value={callbackUrl}
                  placeholder="https://your-domain.example/api/ext/siro/shopify-connector/webhook"
                  onChange={(e) => setCallbackUrl(e.target.value)}
                />
              </div>
              <div className="flex items-end">
                <Button variant="outline" onClick={() => void registerWebhooks()}>
                  {t("shopifyConnector.registerWebhooks")}
                </Button>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("shopifyConnector.categoryMappingsTitle")}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
              <p className={helpClass}>{t("shopifyConnector.categoryMappingsHelp")}</p>
              {categories.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shopifyConnector.emptyCategories")}</p>
              ) : (
                categories.map((category) => (
                  <CategoryRow key={category.id} category={category} onSave={saveCategory} />
                ))
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("shopifyConnector.fulfillmentTitle")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1">
                <label htmlFor="shopify-local-order" className={labelClass}>
                  {t("shopifyConnector.localOrderId")}
                </label>
                <Input
                  id="shopify-local-order"
                  value={fulfillment.localOrderId}
                  onChange={(e) => setFulfillment({ ...fulfillment, localOrderId: e.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="shopify-tracking" className={labelClass}>
                  {t("shopifyConnector.trackingNumber")}
                </label>
                <Input
                  id="shopify-tracking"
                  value={fulfillment.trackingNumber}
                  onChange={(e) => setFulfillment({ ...fulfillment, trackingNumber: e.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="shopify-carrier" className={labelClass}>
                  {t("shopifyConnector.carrier")}
                </label>
                <Input
                  id="shopify-carrier"
                  value={fulfillment.carrier}
                  onChange={(e) => setFulfillment({ ...fulfillment, carrier: e.target.value })}
                />
              </div>
              <div className="space-y-1">
                <label htmlFor="shopify-tracking-url" className={labelClass}>
                  {t("shopifyConnector.trackingUrl")}
                </label>
                <Input
                  id="shopify-tracking-url"
                  value={fulfillment.trackingUrl}
                  onChange={(e) => setFulfillment({ ...fulfillment, trackingUrl: e.target.value })}
                />
              </div>
              <div>
                <Button onClick={() => void pushFulfillment()}>{t("shopifyConnector.pushFulfillment")}</Button>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("shopifyConnector.ordersTitle")}</CardTitle>
            </CardHeader>
            <CardContent>
              {orders.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shopifyConnector.emptyOrders")}</p>
              ) : (
                <div className={tableWrapClass}>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("shopifyConnector.colOrder")}</TableHead>
                        <TableHead>{t("shopifyConnector.localOrderId")}</TableHead>
                        <TableHead>{t("shopifyConnector.colState")}</TableHead>
                        <TableHead>{t("shopifyConnector.colTotal")}</TableHead>
                        <TableHead>{t("shopifyConnector.colCreated")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {orders.map((order) => (
                        <TableRow key={order.id}>
                          <TableCell>{order.remote_order_number || order.remote_order_id}</TableCell>
                          <TableCell>{order.local_order_id ?? "—"}</TableCell>
                          <TableCell>
                            <Badge variant={order.state === "oversell_hold" ? "destructive" : "secondary"}>
                              {order.state}
                            </Badge>
                          </TableCell>
                          <TableCell>
                            {order.grand_total_minor} {order.currency}
                          </TableCell>
                          <TableCell>{order.created_at ?? "—"}</TableCell>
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
              <CardTitle>{t("shopifyConnector.mappingsTitle")}</CardTitle>
            </CardHeader>
            <CardContent>
              {mappings.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shopifyConnector.emptyMappings")}</p>
              ) : (
                <div className={tableWrapClass}>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("shopifyConnector.colType")}</TableHead>
                        <TableHead>{t("shopifyConnector.colEntity")}</TableHead>
                        <TableHead>{t("shopifyConnector.colSku")}</TableHead>
                        <TableHead>{t("shopifyConnector.colRemote")}</TableHead>
                        <TableHead>{t("shopifyConnector.colState")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {mappings.map((mapping) => (
                        <TableRow key={mapping.id}>
                          <TableCell>{mapping.entity_type}</TableCell>
                          <TableCell>{mapping.local_id}</TableCell>
                          <TableCell>{mapping.sku || "—"}</TableCell>
                          <TableCell>{mapping.remote_id ?? "—"}</TableCell>
                          <TableCell>
                            <Badge variant={mapping.state === "linked" ? "default" : "secondary"}>
                              {mapping.state}
                            </Badge>
                            {mapping.last_error ? (
                              <span className="ml-2 text-xs text-destructive">{mapping.last_error}</span>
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
              <CardTitle>{t("shopifyConnector.jobsTitle")}</CardTitle>
            </CardHeader>
            <CardContent>
              {jobs.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shopifyConnector.emptyJobs")}</p>
              ) : (
                <div className={tableWrapClass}>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("shopifyConnector.colType")}</TableHead>
                        <TableHead>{t("shopifyConnector.colEntity")}</TableHead>
                        <TableHead>{t("shopifyConnector.colState")}</TableHead>
                        <TableHead>{t("shopifyConnector.colAttempts")}</TableHead>
                        <TableHead>{t("shopifyConnector.colMessage")}</TableHead>
                        <TableHead>{t("shopifyConnector.colAction")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {jobs.map((job) => (
                        <TableRow key={job.id}>
                          <TableCell>{job.type}</TableCell>
                          <TableCell>{job.entity_id || "—"}</TableCell>
                          <TableCell>
                            <Badge variant={job.status === "dead" ? "destructive" : "secondary"}>
                              {job.status}
                            </Badge>
                          </TableCell>
                          <TableCell>{job.attempts}</TableCell>
                          <TableCell>{job.last_error || "—"}</TableCell>
                          <TableCell>
                            {job.status === "dead" ? (
                              <Button size="sm" variant="outline" onClick={() => void retryJob(job.id)}>
                                {t("shopifyConnector.retry")}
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
              <CardTitle>{t("shopifyConnector.logTitle")}</CardTitle>
            </CardHeader>
            <CardContent>
              {log.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shopifyConnector.emptyLog")}</p>
              ) : (
                <div className={tableWrapClass}>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("shopifyConnector.colCreated")}</TableHead>
                        <TableHead>{t("shopifyConnector.colAction")}</TableHead>
                        <TableHead>{t("shopifyConnector.colEntity")}</TableHead>
                        <TableHead>{t("shopifyConnector.colState")}</TableHead>
                        <TableHead>{t("shopifyConnector.colMessage")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {log.map((entry) => (
                        <TableRow key={entry.id}>
                          <TableCell>{entry.created_at ?? "—"}</TableCell>
                          <TableCell>{entry.action}</TableCell>
                          <TableCell>
                            {entry.entity_type} {entry.entity_id}
                          </TableCell>
                          <TableCell>
                            <Badge variant={entry.status === "error" ? "destructive" : "secondary"}>
                              {entry.status}
                            </Badge>
                          </TableCell>
                          <TableCell>{entry.message}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </CardContent>
          </Card>
        </>
      ) : (
        <p className="text-sm text-muted-foreground">{t("shopifyConnector.selectAccount")}</p>
      )}
    </div>
  );
}

function CategoryRow({
  category,
  onSave,
}: {
  category: ShopifyCategoryMapping;
  onSave: (category: ShopifyCategoryMapping, productType: string) => Promise<void>;
}) {
  const { t } = useI18n();
  const [value, setValue] = useState(category.shopify_product_type);
  useEffect(() => {
    setValue(category.shopify_product_type);
  }, [category.shopify_product_type]);
  return (
    <div className="grid items-end gap-3 sm:grid-cols-3">
      <div className="space-y-1">
        <span className={labelClass}>{t("shopifyConnector.colCategory")}</span>
        <p className="text-sm">
          {category.name} <span className="text-muted-foreground">({category.slug})</span>
        </p>
      </div>
      <div className="space-y-1">
        <label htmlFor={`shopify-category-${category.id}`} className={labelClass}>
          {t("shopifyConnector.colProductType")}
        </label>
        <Input
          id={`shopify-category-${category.id}`}
          value={value}
          onChange={(e) => setValue(e.target.value)}
        />
      </div>
      <div>
        <Button variant="outline" onClick={() => void onSave(category, value.trim())}>
          {t("shopifyConnector.saveMapping")}
        </Button>
      </div>
    </div>
  );
}

export default function Page() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <ShopifyConnectorPage />
    </RoleGate>
  );
}
