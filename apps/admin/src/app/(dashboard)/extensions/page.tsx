"use client";

import Link from "next/link";
import { useEffect, useMemo, useState } from "react";
import { PageHeader } from "@/components/page-header";
import { RoleGate } from "@/components/capability-gate";
import { ApiState } from "@/modules/merchant/api-state";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { ConfirmDialog } from "@/components/confirm-dialog";
import { PluginCard, UpdatePluginCard } from "@/components/extensions/plugin-card";
import { PluginDetailDialog } from "@/components/extensions/plugin-detail-dialog";
import { licenseAllowsItem, licenseLabel, LICENSE_VARIANT, pluginInitial } from "@/components/extensions/catalog-utils";
import { toAdminApiError } from "@/services/api-errors";
import { extensionsService, type AffiliateLedgerRow, type AffiliateReferrer, type CatalogItem, type ExtensionItem, type ExtensionLicenseSource, type ExtensionLicenseStatus, type ExtensionPackageReport, type ExtensionQualityReport, type ProFeed, type ProFeedItem } from "@/services/extensions.service";

function messageOf(error: unknown): string {
  return error instanceof Error ? error.message : "The request was not accepted.";
}

function actionErrorMessage(error: unknown): string {
  const normalized = toAdminApiError(error);
  if (normalized.status === undefined) return normalized.message || "The action could not be completed.";
  if (normalized.status === 403) return "You do not have permission to perform this action.";
  if (normalized.status === 404) return "The extension could not be found.";
  if (normalized.status === 409) return "The extension changed. Refresh the list and try again.";
  if (normalized.status === 422) return "The request was not accepted. Check the license or package details.";
  if (normalized.status === 429) return "Too many requests. Please wait a moment and try again.";
  if (normalized.status >= 500) return "The service could not complete the request. Try again later.";
  return "The action could not be completed.";
}

function saveBlob(blob: Blob, filename: string): void {
  if (typeof URL === "undefined" || typeof URL.createObjectURL !== "function") return;
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  link.rel = "noopener";
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

function proArtifactFilename(item: ProFeedItem): string {
  const candidate = item.artifact?.filename;
  if (candidate && /^[A-Za-z0-9._-]+\.zip$/.test(candidate)) return candidate;
  const key = (item.id.split("/").pop() ?? "theme").replace(/[^A-Za-z0-9._-]+/g, "-");
  return `siro-${key}-${item.latest_version ?? "latest"}.zip`;
}

function licenseImportError(error: unknown): string {
  const normalized = toAdminApiError(error);
  if (normalized.kind === "validation") {
    const details = normalized.errors
      ? Object.values(normalized.errors).flat().map((item) => item.trim()).filter(Boolean)
      : [];
    return `The license was not accepted. Check that the file is a valid signed license document.${details.length > 0 ? ` ${details.join(" ")}` : ""}`;
  }
  return normalized.message || "The license was not accepted.";
}

const LICENSE_SOURCE_LABEL: Record<ExtensionLicenseSource, string> = {
  env: "environment",
  storage: "stored file",
  none: "none",
};

const STATE_VARIANT: Record<string, "default" | "outline" | "destructive"> = {
  enabled: "default",
  failed: "destructive",
};

type ExtensionTab = "installed" | "catalog" | "updates" | "licenses";
const TABS: { id: ExtensionTab; label: string }[] = [
  { id: "installed", label: "Installed" },
  { id: "catalog", label: "Catalog" },
  { id: "updates", label: "Updates" },
  { id: "licenses", label: "Licenses" },
];

function ProFeedRow({ item, busy, onInstall, onUpdate, onDownload }: { item: ProFeedItem; busy: boolean; onInstall: (id: string, version?: string) => void; onUpdate: (id: string, version?: string) => void; onDownload: (id: string, token: string, filename: string) => void }) {
  const artifact = item.artifact;
  const canInstall = item.installable === true;
  const canUpdate = item.can_update === true;
  const isTheme = item.type === "theme";
  const downloadToken = typeof artifact?.download_token === "string" && artifact.download_token !== "" ? artifact.download_token : null;
  const canDownload = isTheme && artifact?.available === true && downloadToken !== null;
  const reason = item.action_reason ?? (artifact?.available === false ? artifact.reason ?? "Signed Pro artifact is not available" : null);
  return <div className="space-y-2 rounded-md border p-3 text-sm">
    <div className="flex flex-wrap items-start justify-between gap-2">
      <div>
        <p className="font-medium">{item.name ?? item.id}</p>
        <p className="text-xs text-muted-foreground">{item.id} · v{item.latest_version ?? "—"} · {item.entitlement === "grace" ? "licence in grace" : item.entitlement === "valid" ? "entitled" : "not entitled"}</p>
      </div>
      <Badge variant={artifact?.available ? "success" : "outline"}>{artifact?.available ? "Artifact ready" : "No artifact"}</Badge>
    </div>
    {artifact?.available ? <p className="text-xs text-muted-foreground">{artifact.filename} · {artifact.signed ? "signed" : "unsigned"} · {artifact.size != null ? `${artifact.size} bytes` : "size unknown"}</p> : null}
    {reason && <p role="alert" className="rounded-md border border-amber-500/30 bg-amber-500/5 p-2 text-xs text-amber-900 dark:text-amber-200">{reason}</p>}
    {isTheme
      ? canDownload && downloadToken !== null && <div className="flex flex-wrap gap-2">
        <Button size="sm" disabled={busy} onClick={() => onDownload(item.id, downloadToken, proArtifactFilename(item))}>Download theme</Button>
      </div>
      : (canInstall || canUpdate) && <div className="flex flex-wrap gap-2">
        {canInstall && <Button size="sm" disabled={busy} onClick={() => onInstall(item.id, item.latest_version)}>Install Pro artifact</Button>}
        {canUpdate && <Button size="sm" variant="outline" disabled={busy} onClick={() => onUpdate(item.id, item.latest_version)}>Update Pro artifact</Button>}
      </div>}
  </div>;
}

type CatalogStatusFilter = "all" | "installed" | "available" | "updates" | "active" | "inactive";

const STATUS_LABEL: Record<CatalogStatusFilter, string> = {
  all: "All statuses",
  installed: "Installed",
  available: "Not installed",
  updates: "Has update",
  active: "Enabled",
  inactive: "Not enabled",
};

function matchesStatus(item: CatalogItem, status: CatalogStatusFilter): boolean {
  switch (status) {
    case "installed":
      return Boolean(item.installed_version) || ["installed", "enabled", "disabled", "failed"].includes(item.installed_state);
    case "available":
      return !item.installed_version;
    case "updates":
      return item.update_available;
    case "active":
      return item.installed_state === "enabled";
    case "inactive":
      return item.installed_state !== "enabled";
    default:
      return true;
  }
}

function CatalogTab({ refreshKey, installed, onMutated, onError }: { refreshKey: number; installed: ExtensionItem[]; onMutated: (message: string) => void; onError: (error: unknown) => void }) {
  const [type, setType] = useState<"all" | "plugin" | "theme">("all");
  const [edition, setEdition] = useState<"all" | "free" | "pro">("all");
  const [status, setStatus] = useState<"all" | "installed" | "available" | "updates" | "active" | "inactive">("all");
  const [search, setSearch] = useState("");
  const [appliedSearch, setAppliedSearch] = useState("");
  const [items, setItems] = useState<CatalogItem[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState<unknown>();
  const [reloadKey, setReloadKey] = useState(0);
  const [busy, setBusy] = useState("");
  const [selected, setSelected] = useState<CatalogItem | null>(null);
  const installedById = useMemo(() => new Map(installed.map((item) => [item.id, item])), [installed]);

  useEffect(() => {
    let active = true;
    setState("loading"); setError(undefined);
    void extensionsService.catalog({ type, edition, q: appliedSearch }).then((result) => {
      if (!active) return;
      setItems(result.items ?? []);
      setState("ready");
    }).catch((cause) => {
      if (!active) return;
      setError(cause); setState("error");
    });
    return () => { active = false; };
  }, [type, edition, appliedSearch, reloadKey, refreshKey]);

  const act = async (action: "install" | "update", id: string) => {
    if (busy) return;
    setBusy(`${action}:${id}`); onError(undefined);
    try {
      if (action === "install") {
        await extensionsService.installFromCatalog(id);
        onMutated(`${id} installed from catalog. Enable it when ready.`);
      } else {
        await extensionsService.updateFromCatalog(id);
        onMutated(`${id} updated to the latest version.`);
      }
    } catch (cause) { onError(cause); } finally { setBusy(""); }
  };

  const filtered = useMemo(() => items.filter((item) => matchesStatus(item, status)), [items, status]);
  const activeFilters = [
    type !== "all" ? `Type: ${type === "plugin" ? "Plugin" : "Theme"}` : null,
    edition !== "all" ? `Edition: ${edition === "pro" ? "Pro" : "Free"}` : null,
    status !== "all" ? `Status: ${STATUS_LABEL[status]}` : null,
    appliedSearch ? `Search: “${appliedSearch}”` : null,
  ].filter((value): value is string => Boolean(value));

  const resetFilters = () => {
    setType("all"); setEdition("all"); setStatus("all");
    setSearch(""); setAppliedSearch("");
  };

  return <div className="space-y-3">
    <form className="flex flex-wrap items-end gap-2" role="search" onSubmit={(event) => { event.preventDefault(); setAppliedSearch(search); }}>
      <label className="flex flex-col gap-1 text-xs font-medium">Type
        <select aria-label="Catalog type" className="h-9 rounded-md border bg-background px-2 text-sm" value={type} onChange={(event) => setType(event.target.value as typeof type)}>
          <option value="all">All types</option>
          <option value="plugin">Plugins</option>
          <option value="theme">Themes</option>
        </select>
      </label>
      <label className="flex flex-col gap-1 text-xs font-medium">Edition
        <select aria-label="Catalog edition" className="h-9 rounded-md border bg-background px-2 text-sm" value={edition} onChange={(event) => setEdition(event.target.value as typeof edition)}>
          <option value="all">All editions</option>
          <option value="free">Free edition</option>
          <option value="pro">Pro edition</option>
        </select>
      </label>
      <label className="flex flex-col gap-1 text-xs font-medium">Status
        <select aria-label="Catalog status" className="h-9 rounded-md border bg-background px-2 text-sm" value={status} onChange={(event) => setStatus(event.target.value as typeof status)}>
          <option value="all">All statuses</option>
          <option value="installed">Installed</option>
          <option value="available">Not installed</option>
          <option value="updates">Has update</option>
          <option value="active">Enabled</option>
          <option value="inactive">Not enabled</option>
        </select>
      </label>
      <label className="flex flex-col gap-1 text-xs font-medium">Search
        <input aria-label="Catalog search" className="h-9 w-56 rounded-md border bg-background px-2 text-sm" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Name, vendor, tag" />
      </label>
      <Button type="submit" size="sm" variant="outline">Search</Button>
    </form>
    {activeFilters.length > 0 && <div role="status" className="flex flex-wrap items-center gap-2 rounded-md border bg-muted/30 p-2 text-xs">
      <span className="font-medium">Active filters:</span>
      <span>{activeFilters.join(" · ")}</span>
      <Button type="button" size="sm" variant="ghost" onClick={resetFilters}>Reset filters</Button>
    </div>}
    {state === "loading" ? <p role="status">Loading catalog...</p>
      : state === "error" ? <ApiState error={error ?? new Error(messageOf(error))} onRetry={() => setReloadKey((value) => value + 1)} />
      : filtered.length === 0 ? <p className="text-sm text-muted-foreground">No catalog items match these filters.</p>
      : <div className="grid gap-3 xl:grid-cols-2">{filtered.map((item) => <PluginCard key={`${item.type}:${item.id}`} item={item} busy={!!busy} onOpen={setSelected} onInstall={(id) => void act("install", id)} onUpdate={(id) => void act("update", id)} />)}</div>}
    <PluginDetailDialog
      open={selected !== null}
      item={selected}
      installed={selected ? installedById.get(selected.id) : undefined}
      busy={!!busy}
      onClose={() => setSelected(null)}
      onInstall={(id) => { setSelected(null); void act("install", id); }}
      onUpdate={(id) => { setSelected(null); void act("update", id); }}
    />
  </div>;
}

function UpdatesTab({ refreshKey, installed, onMutated, onError }: { refreshKey: number; installed: ExtensionItem[]; onMutated: (message: string) => void; onError: (error: unknown) => void }) {
  const [items, setItems] = useState<CatalogItem[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState<unknown>();
  const [reloadKey, setReloadKey] = useState(0);
  const [busy, setBusy] = useState("");
  const [selected, setSelected] = useState<CatalogItem | null>(null);
  const [bulk, setBulk] = useState<{ done: number; total: number } | null>(null);
  const [bulkError, setBulkError] = useState("");
  const installedById = useMemo(() => new Map(installed.map((item) => [item.id, item])), [installed]);

  useEffect(() => {
    let active = true;
    setState("loading"); setError(undefined);
    void extensionsService.updates().then((result) => {
      if (!active) return;
      setItems((result.items ?? []).filter((item) => item.update_available));
      setState("ready");
    }).catch((cause) => {
      if (!active) return;
      setError(cause); setState("error");
    });
    return () => { active = false; };
  }, [reloadKey, refreshKey]);

  const act = async (id: string) => {
    if (busy) return;
    setBusy(`update:${id}`); onError(undefined);
    try {
      await extensionsService.updateFromCatalog(id);
      onMutated(`${id} updated to the latest version.`);
    } catch (cause) { onError(cause); } finally { setBusy(""); }
  };

  const eligible = items.filter((item) => item.can_update && licenseAllowsItem(item));

  const updateAll = async () => {
    if (busy || eligible.length === 0) return;
    setBulkError(""); onError(undefined);
    const total = eligible.length;
    let done = 0;
    const failed: string[] = [];
    for (const item of eligible) {
      setBulk({ done, total });
      setBusy(`bulk:${item.id}`);
      try {
        await extensionsService.updateFromCatalog(item.id);
        done += 1;
      } catch {
        failed.push(item.id);
      }
    }
    setBusy("");
    setBulk(null);
    if (failed.length > 0) {
      onMutated(`Updated ${done} of ${total} extension${total === 1 ? "" : "s"}.`);
      setBulkError(`Could not update: ${failed.join(", ")}. Try again from the list below.`);
    } else {
      onMutated(`Updated ${done} extension${done === 1 ? "" : "s"} to the latest version.`);
    }
  };

  return state === "loading" ? <p role="status">Loading updates...</p>
    : state === "error" ? <ApiState error={error ?? new Error(messageOf(error))} onRetry={() => setReloadKey((value) => value + 1)} />
    : <div className="space-y-3">
      <Card>
        <CardHeader><CardTitle>Update center</CardTitle></CardHeader>
        <CardContent className="space-y-2 text-sm">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="font-medium">{items.length === 0 ? "Everything is up to date." : `${items.length} update${items.length === 1 ? "" : "s"} available.`}</p>
              <p className="text-xs text-muted-foreground">
                {eligible.length} can be updated now
                {items.length - eligible.length > 0 ? ` · ${items.length - eligible.length} need attention (license or compatibility)` : ""}
                {bulk ? ` · updating ${Math.min(bulk.done + 1, bulk.total)} of ${bulk.total}…` : ""}
              </p>
            </div>
            <Button size="sm" disabled={!!busy || eligible.length === 0} onClick={() => void updateAll()}>
              {bulk ? `Updating ${Math.min(bulk.done + 1, bulk.total)} of ${bulk.total}…` : "Update all available"}
            </Button>
          </div>
          {bulkError && <p role="alert" className="rounded-md border border-destructive/40 p-2 text-xs text-destructive">{bulkError}</p>}
        </CardContent>
      </Card>
      {items.length === 0 ? <p className="text-sm text-muted-foreground">All installed extensions and themes are up to date.</p>
        : <div className="grid gap-3 xl:grid-cols-2">{items.map((item) => <UpdatePluginCard key={item.id} item={item} busy={!!busy} onOpen={setSelected} onUpdate={(id) => void act(id)} />)}</div>}
      <PluginDetailDialog
        open={selected !== null}
        item={selected}
        installed={selected ? installedById.get(selected.id) : undefined}
        busy={!!busy}
        onClose={() => setSelected(null)}
        onInstall={(id) => { setSelected(null); void act(id); }}
        onUpdate={(id) => { setSelected(null); void act(id); }}
      />
    </div>;
}

function LicensesTab({ license, refreshKey, onMutated, onError }: { license: ExtensionLicenseStatus | null; refreshKey: number; onMutated: (message: string) => void; onError: (error: unknown) => void }) {
  const [items, setItems] = useState<CatalogItem[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState<unknown>();
  const [reloadKey, setReloadKey] = useState(0);
  const [licenseText, setLicenseText] = useState("");
  const [fileName, setFileName] = useState("");
  const [importError, setImportError] = useState("");
  const [busy, setBusy] = useState("");
  const [removeOpen, setRemoveOpen] = useState(false);
  const [feed, setFeed] = useState<ProFeed | null>(null);
  const [feedState, setFeedState] = useState<"loading" | "ready" | "forbidden" | "error">("loading");
  const [proBusy, setProBusy] = useState("");

  useEffect(() => {
    let active = true;
    setState("loading"); setError(undefined);
    void extensionsService.catalog({ type: "all", edition: "all" }).then((result) => {
      if (!active) return;
      setItems((result.items ?? []).filter((item) => item.license_sku || item.license_required || item.edition === "pro"));
      setState("ready");
    }).catch((cause) => {
      if (!active) return;
      setError(cause); setState("error");
    });
    return () => { active = false; };
  }, [reloadKey, refreshKey]);

  useEffect(() => {
    let active = true;
    setFeedState("loading");
    void extensionsService.proFeed().then((result) => {
      if (!active) return;
      setFeed(result ?? null); setFeedState("ready");
    }).catch((cause) => {
      if (!active) return;
      setFeed(null);
      setFeedState(toAdminApiError(cause).status === 403 ? "forbidden" : "error");
    });
    return () => { active = false; };
  }, [refreshKey]);

  const source = license?.source ?? "none";
  const stored = license?.stored ?? false;
  const envManaged = source === "env";

  const chooseFile = async (file: File | undefined) => {
    if (!file) return;
    setImportError(""); setFileName(file.name);
    try {
      setLicenseText(await file.text());
    } catch {
      setImportError("The selected license file could not be read.");
    }
  };

  const importLicense = async () => {
    if (busy) return;
    setImportError(""); onError(undefined);
    try {
      JSON.parse(licenseText);
    } catch {
      setImportError("License must be valid JSON. Paste the license document or choose a .json file.");
      return;
    }
    setBusy("license:import");
    try {
      await extensionsService.importLicense(licenseText);
      setLicenseText(""); setFileName("");
      onMutated("License imported. Review the edition, status and expiry below.");
    } catch (cause) {
      setImportError(licenseImportError(cause));
    } finally { setBusy(""); }
  };

  const removeLicense = async () => {
    if (busy) return;
    setBusy("license:remove"); onError(undefined);
    try {
      await extensionsService.removeLicense();
      setLicenseText(""); setFileName("");
      onMutated("License removed.");
    } catch (cause) { onError(cause); } finally { setBusy(""); }
  };

  const feedCount = feed?.count ?? feed?.items?.length ?? 0;

  const runProAction = async (action: "install" | "update", id: string, version?: string) => {
    if (proBusy) return;
    setProBusy(`${action}:${id}`); onError(undefined);
    try {
      if (action === "install") {
        await extensionsService.proInstall(id, version);
        onMutated(`${id} installed from the Pro feed. Enable it when ready.`);
      } else {
        await extensionsService.proUpdate(id, version);
        onMutated(`${id} updated from the Pro feed.`);
      }
    } catch (cause) { onError(cause); } finally { setProBusy(""); }
  };

  const downloadTheme = async (id: string, token: string, filename: string) => {
    if (proBusy) return;
    setProBusy(`download:${id}`); onError(undefined);
    try {
      const blob = await extensionsService.proArtifactDownload(token);
      saveBlob(blob, filename);
      onMutated(`${id} theme package downloaded.`);
    } catch (cause) { onError(cause); } finally { setProBusy(""); }
  };

  return <div className="space-y-4">
    <Card><CardHeader><CardTitle>License</CardTitle></CardHeader><CardContent className="space-y-2 text-sm">
      {license ? <>
        <div className="flex flex-wrap items-center gap-2">
          <Badge variant={license.ok ? "success" : "destructive"}>{license.ok ? "Valid" : "Not valid"}</Badge>
          <Badge variant="outline">{license.edition}</Badge>
          {envManaged && <Badge variant="warning">Managed by environment</Badge>}
          <Badge variant={stored ? "success" : "outline"}>{stored ? "Stored" : "Not stored"}</Badge>
        </div>
        <p>Edition: <strong>{license.edition}</strong> — status: <strong>{license.reason}</strong></p>
        <p className="text-muted-foreground">Expires: {license.expires_at ?? "—"} · Grace until: {license.grace_until ?? "—"}</p>
        <p className="text-muted-foreground">Source: {source} ({LICENSE_SOURCE_LABEL[source] ?? source}) · Stored: {stored ? "yes" : "no"}</p>
        {Array.isArray(license.features) && license.features.length > 0 && <p className="text-muted-foreground">Features: {license.features.join(", ")}</p>}
        {Array.isArray(license.extensions) && license.extensions.length > 0 && <p className="text-muted-foreground">Extensions: {license.extensions.join(", ")}</p>}
      </> : <p className="text-muted-foreground">License information is unavailable for this store.</p>}
      {envManaged && <p className="text-xs text-muted-foreground">The active license is supplied by EXTENSION_LICENSE_FILE, so it cannot be removed here.</p>}
    </CardContent></Card>
    <Card><CardHeader><CardTitle>Import license</CardTitle></CardHeader><CardContent className="space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <input aria-label="License file" type="file" accept=".json,application/json" disabled={!!busy} onChange={(event) => { void chooseFile(event.target.files?.[0]); event.target.value = ""; }} />
        <span className="text-xs text-muted-foreground">{fileName || "No file selected"}</span>
      </div>
      <label className="flex flex-col gap-1 text-xs font-medium">License JSON
        <textarea aria-label="License JSON" className="min-h-24 rounded-md border bg-background p-2 font-mono text-xs" value={licenseText} disabled={!!busy} onChange={(event) => setLicenseText(event.target.value)} placeholder="Paste the signed license document here" />
      </label>
      {importError && <p role="alert" className="rounded-md border border-destructive/40 p-2 text-xs text-destructive">{importError}</p>}
      <div className="flex flex-wrap gap-2">
        <Button size="sm" disabled={!licenseText.trim() || !!busy} onClick={() => void importLicense()}>{busy === "license:import" ? "Importing..." : "Import license"}</Button>
        <Button size="sm" variant="outline" disabled={!stored || envManaged || !!busy} onClick={() => setRemoveOpen(true)}>Remove license</Button>
      </div>
      <p className="text-xs text-muted-foreground">The raw license document is only used for import and is not displayed after it is accepted.</p>
    </CardContent></Card>
    <Card><CardHeader><CardTitle>Pro feed</CardTitle></CardHeader><CardContent className="space-y-2 text-sm">
      {feedState === "loading" ? <p role="status">Loading Pro feed...</p>
        : feedState === "forbidden" ? <><p role="alert" className="text-muted-foreground">Pro feed requires a valid license.</p><p className="text-xs text-muted-foreground">Pro artifacts and install/update actions are blocked until the licence is valid or in grace.</p></>
        : feedState === "error" ? <p role="alert" className="text-destructive">The Pro feed could not be loaded.</p>
        : <>
          <p>Pro feed: {feedCount} item{feedCount === 1 ? "" : "s"}{feed?.generated_at ? ` · generated ${feed.generated_at}` : ""}</p>
          {feed?.schema && <p className="text-xs text-muted-foreground">Schema: {feed.schema}</p>}
          {(feed?.items ?? []).length === 0 ? <p className="text-muted-foreground">No Pro items are listed in the feed.</p>
            : <div className="space-y-2">{(feed?.items ?? []).map((item) => <ProFeedRow key={item.id} item={item} busy={!!proBusy} onInstall={(id, version) => void runProAction("install", id, version)} onUpdate={(id, version) => void runProAction("update", id, version)} onDownload={(id, token, filename) => void downloadTheme(id, token, filename)} />)}</div>}
        </>}
    </CardContent></Card>
    <Card><CardHeader><CardTitle>SKU status</CardTitle></CardHeader><CardContent>
      {state === "loading" ? <p role="status">Loading license SKUs...</p>
        : state === "error" ? <ApiState error={error ?? new Error(messageOf(error))} onRetry={() => setReloadKey((value) => value + 1)} />
        : items.length === 0 ? <p className="text-sm text-muted-foreground">No licensed SKUs in the catalog.</p>
        : <div className="space-y-1">{items.map((item) => <div key={item.id} className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-2 text-sm">
          <div>
            <p className="font-medium">{item.name}</p>
            <p className="text-xs text-muted-foreground">{item.license_sku ?? item.id} · {item.edition === "pro" ? "Pro" : "Free"}</p>
          </div>
          <Badge variant={LICENSE_VARIANT[item.license_status] ?? "outline"}>{licenseLabel(item.license_status)}</Badge>
        </div>)}</div>}
    </CardContent></Card>
    <ConfirmDialog
      open={removeOpen}
      title="Remove license"
      description="Remove the stored license? Pro features and licensed extensions stay enabled until the next entitlement check."
      destructive
      isPending={busy === "license:remove"}
      onCancel={() => setRemoveOpen(false)}
      onConfirm={() => { setRemoveOpen(false); void removeLicense(); }}
    />
  </div>;
}

export default function ExtensionsPage() {
  return <RoleGate roles={["owner", "admin"]}><ExtensionsContent /></RoleGate>;
}

function ExtensionsContent() {
  const [tab, setTab] = useState<ExtensionTab>("installed");
  const [items, setItems] = useState<ExtensionItem[]>([]);
  const [referrers, setReferrers] = useState<AffiliateReferrer[]>([]);
  const [ledger, setLedger] = useState<AffiliateLedgerRow[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState("");
  const [autoUpdateBusy, setAutoUpdateBusy] = useState("");
  const [autoUpdateError, setAutoUpdateError] = useState("");
  const [notice, setNotice] = useState("");
  const [actionError, setActionError] = useState<unknown>();
  const [refreshKey, setRefreshKey] = useState(0);
  const [updateCount, setUpdateCount] = useState<number | null>(null);
  const [packageFile, setPackageFile] = useState<File | null>(null);
  const [packageReport, setPackageReport] = useState<ExtensionPackageReport | null>(null);
  const [qitReport, setQitReport] = useState<ExtensionQualityReport | null>(null);
  const [license, setLicense] = useState<ExtensionLicenseStatus | null>(null);
  const [forcePackage, setForcePackage] = useState(false);
  const [installedQuery, setInstalledQuery] = useState("");
  const [installedState, setInstalledState] = useState<"all" | "enabled" | "disabled" | "failed">("all");

  const load = () => {
    setState("loading"); setError(undefined);
    void extensionsService.list().then((value) => {
      setItems(value);
      const affiliate = value.find((item) => item.id === "siro/affiliate" && item.state === "enabled");
      if (affiliate) {
        void extensionsService.affiliateReferrers().then(setReferrers).catch(() => setReferrers([]));
        void extensionsService.affiliateLedger().then(setLedger).catch(() => setLedger([]));
      } else {
        setReferrers([]); setLedger([]);
      }
      setState("ready");
    }).catch((cause) => { setError(cause); setState("error"); });
  };
  useEffect(load, [refreshKey]);
  useEffect(() => { void extensionsService.license().then((value) => setLicense(value ?? null)).catch(() => setLicense(null)); }, [refreshKey]);
  useEffect(() => {
    let active = true;
    void extensionsService.updates().then((result) => {
      if (!active) return;
      setUpdateCount((result.items ?? []).filter((item) => item.update_available).length);
    }).catch(() => { if (active) setUpdateCount(null); });
    return () => { active = false; };
  }, [refreshKey]);

  const refreshAfterMutation = (message: string) => {
    setNotice(message);
    setActionError(undefined);
    setRefreshKey((value) => value + 1);
  };
  const reportActionError = (cause: unknown) => {
    setActionError(cause);
    setNotice("");
  };

  const [removeData, setRemoveData] = useState(false);
  const [confirmation, setConfirmation] = useState<{ title: string; description: string; destructive?: boolean; run: () => void } | null>(null);
  const run = async (id: string, action: "install" | "enable" | "disable" | "upgrade" | "health" | "uninstall", withData = false) => {
    if (busy) return;
    if (action === "disable" || action === "uninstall") {
      setConfirmation({
        title: action === "uninstall" ? "Uninstall extension" : "Disable extension",
        description: `${action} extension ${id}? ${action === "uninstall" && withData ? "Extension data will be deleted." : "Data is kept and routes unmount."}`,
        destructive: action === "uninstall" && withData,
        run: () => void executeRun(id, action, withData),
      });
      return;
    }
    await executeRun(id, action, withData);
  };

  const executeRun = async (id: string, action: "install" | "enable" | "disable" | "upgrade" | "health" | "uninstall", withData = false) => {
    setBusy(`${action}:${id}`); setError(undefined); setNotice("");
    try {
      if (action === "health") {
        const result = await extensionsService.health(id);
        setNotice(`${id}: ${JSON.stringify(result)}`);
      } else if (action === "uninstall") {
        await extensionsService.uninstall(id, withData);
        setNotice(`${id} uninstalled${withData ? " with data removed" : " (data kept)"}.`);
        load();
      } else {
        await extensionsService[action](id);
        setNotice(`${id} ${action === "install" ? "installed" : action === "enable" ? "enabled" : action === "disable" ? "disabled" : "upgraded"}.`);
        load();
      }
    } catch (cause) { setError(cause); } finally { setBusy(""); }
  };

  const toggleAutoUpdate = async (id: string, enabled: boolean) => {
    if (busy || autoUpdateBusy) return;
    setAutoUpdateBusy(id);
    setAutoUpdateError("");
    setActionError(undefined);
    try {
      const result = await extensionsService.setAutoUpdate(id, enabled);
      const next = typeof result?.auto_update === "boolean" ? result.auto_update : enabled;
      setItems((current) => current.map((item) => (item.id === id ? { ...item, auto_update: next } : item)));
      setNotice(`${id} auto-update ${next ? "enabled" : "disabled"}.`);
    } catch (cause) {
      setAutoUpdateError(`Auto-update for ${id} could not be updated. ${actionErrorMessage(cause)}`);
    } finally {
      setAutoUpdateBusy("");
    }
  };

  const affiliateEnabled = items.some((item) => item.id === "siro/affiliate" && item.state === "enabled");
  const visibleExtensions = useMemo(() => {
    const query = installedQuery.trim().toLowerCase();
    return items.filter((item) => {
      const matchesQuery = query === "" || item.id.toLowerCase().includes(query);
      const matchesState = installedState === "all" || item.state === installedState;
      return matchesQuery && matchesState;
    });
  }, [items, installedQuery, installedState]);

  const verifyPackage = async () => {
    if (!packageFile || busy) return;
    setBusy("package:verify"); setError(undefined); setNotice(""); setPackageReport(null);
    try {
      const report = await extensionsService.verifyPackage(packageFile);
      setPackageReport(report);
      setNotice(report.ok ? `Package ${report.id} ${report.version} verified.` : "Package has errors; fix them before installing.");
    } catch (cause) { setError(cause); } finally { setBusy(""); }
  };

  const runQit = async () => {
    if (!packageFile || busy) return;
    setBusy("package:qit"); setError(undefined); setNotice(""); setQitReport(null);
    try {
      const report = await extensionsService.qitPackage(packageFile);
      setQitReport(report);
      setNotice(report.ok ? "QIT passed; the package is safe to install." : "QIT failed; fix the failing checks before installing.");
    } catch (cause) { setError(cause); } finally { setBusy(""); }
  };

  const installPackage = async () => {
    if (!packageFile || busy) return;
    setBusy("package:install"); setError(undefined);
    try {
      const result = await extensionsService.installPackage(packageFile, forcePackage);
      setNotice(`Package ${result.id ?? ""} ${result.version ?? ""} installed. Enable it below when ready.`);
      setPackageFile(null); setPackageReport(null); setQitReport(null); setForcePackage(false);
      load();
    } catch (cause) { setError(cause); } finally { setBusy(""); }
  };

  const payout = async (ledgerId: string, to: "approved" | "paid" | "rejected") => {
    if (busy) return;
    setConfirmation({
      title: "Update payout",
      description: `Move payout ${ledgerId} to ${to}? This changes the commission ledger state.`,
      run: () => void executePayout(ledgerId, to),
    });
  };

  const executePayout = async (ledgerId: string, to: "approved" | "paid" | "rejected") => {
    setBusy(`payout:${ledgerId}`); setError(undefined); setNotice("");
    try {
      await extensionsService.affiliatePayout(ledgerId, to);
      setNotice(`Payout ${ledgerId} → ${to}.`);
      const rows = await extensionsService.affiliateLedger();
      setLedger(rows);
    } catch (cause) { setError(cause); } finally { setBusy(""); }
  };

  return <div className="space-y-4">
    <PageHeader title="Extensions" description="Drop-in modules: install, enable, disable, uninstall. Disable unmounts routes and listeners; data stays unless removed.">
      <Button size="sm" variant="outline" onClick={() => {
        setTab("installed");
        requestAnimationFrame(() => {
          const target = document.getElementById("extension-install-package");
          if (target && typeof target.scrollIntoView === "function") target.scrollIntoView({ behavior: "smooth", block: "center" });
        });
      }}>
        Upload package
      </Button>
    </PageHeader>
    <div role="tablist" aria-label="Extension sections" className="flex max-w-full gap-2 overflow-x-auto border-b pb-2">
      {TABS.map((item) => <button key={item.id} type="button" role="tab" aria-selected={tab === item.id} aria-controls={tab === item.id ? `extensions-panel-${item.id}` : undefined} onClick={() => setTab(item.id)} className={`rounded-md px-3 py-2 text-sm font-medium ${tab === item.id ? "bg-primary text-primary-foreground" : "hover:bg-muted"}`}>{item.label}</button>)}
    </div>
    {updateCount !== null && updateCount > 0 && <div role="status" className="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm">
      <span>{updateCount} update{updateCount === 1 ? "" : "s"} available.</span>
      <Button size="sm" variant="outline" onClick={() => setTab("updates")}>View updates</Button>
    </div>}
    {notice && <p role="status" className="rounded-md border p-3 text-sm">{notice}</p>}
    {actionError != null && <p role="alert" className="rounded-md border border-destructive/40 p-3 text-sm text-destructive">{actionErrorMessage(actionError)}</p>}
    {autoUpdateError && <p role="alert" className="rounded-md border border-destructive/40 p-3 text-sm text-destructive">{autoUpdateError}</p>}
    <div role="tabpanel" id={`extensions-panel-${tab}`} aria-label={TABS.find((item) => item.id === tab)?.label}>
      {tab === "catalog" ? <CatalogTab refreshKey={refreshKey} installed={items} onMutated={refreshAfterMutation} onError={reportActionError} />
        : tab === "updates" ? <UpdatesTab refreshKey={refreshKey} installed={items} onMutated={refreshAfterMutation} onError={reportActionError} />
        : tab === "licenses" ? <LicensesTab license={license} refreshKey={refreshKey} onMutated={refreshAfterMutation} onError={reportActionError} />
        : <>
          {license && <Card><CardHeader><CardTitle>License</CardTitle></CardHeader><CardContent className="text-sm"><p>Edition: <strong>{license.edition}</strong> — status: <strong>{license.reason}</strong>{license.expires_at ? ` — expires: ${license.expires_at}` : ""}</p>{Array.isArray(license.extensions) && license.extensions.length > 0 && <p className="text-muted-foreground">Extensions: {license.extensions.join(", ")}</p>}</CardContent></Card>}
          <Card id="extension-install-package"><CardHeader><CardTitle>Install package</CardTitle></CardHeader><CardContent className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              <input aria-label="Extension package zip" type="file" accept=".zip,application/zip" disabled={!!busy} onChange={(event) => { setPackageFile(event.target.files?.[0] ?? null); setPackageReport(null); setQitReport(null); event.target.value = ""; }} />
              <Button size="sm" variant="outline" disabled={!packageFile || !!busy} onClick={() => void verifyPackage()}>Verify</Button>
              <Button size="sm" variant="outline" disabled={!packageFile || !!busy} onClick={() => void runQit()}>Run QIT</Button>
              <Button size="sm" disabled={!packageFile || !!busy || packageReport?.ok === false || qitReport?.ok === false} onClick={() => void installPackage()}>Install package</Button>
              <label className="flex items-center gap-1 text-xs"><input type="checkbox" checked={forcePackage} onChange={(event) => setForcePackage(event.target.checked)} /> replace existing</label>
            </div>
            {packageReport && <div className="rounded-md border p-3 text-xs" role="status"><p className="font-medium">{packageReport.id} {packageReport.version} · signed: {packageReport.signed ? "yes" : "no"} · files: {packageReport.files ?? 0}</p>{(packageReport.errors ?? []).length > 0 && <ul className="list-disc pl-4 text-destructive">{(packageReport.errors ?? []).map((item) => <li key={item}>{item}</li>)}</ul>}{(packageReport.warnings ?? []).length > 0 && <ul className="list-disc pl-4 text-muted-foreground">{(packageReport.warnings ?? []).map((item) => <li key={item}>{item}</li>)}</ul>}</div>}
            {qitReport && <div className="rounded-md border p-3 text-xs" role="status" aria-label="QIT results">
              <p className="font-medium">QIT {qitReport.ok ? "passed" : "failed"}</p>
              <ul className="mt-1 space-y-1">{(qitReport.checks ?? []).map((check) => <li key={check.name}>
                <span className={check.ok ? "font-medium text-emerald-600" : "font-medium text-destructive"}>{check.ok ? "PASS" : "FAIL"} {check.name}</span>
                {(check.details ?? []).length > 0 && <ul className="list-disc pl-4 text-muted-foreground">{(check.details ?? []).map((detail, index) => <li key={`${check.name}-${index}`}>{detail}</li>)}</ul>}
              </li>)}</ul>
            </div>}
          </CardContent></Card>
          <div role="search" className="flex flex-wrap items-end gap-3 rounded-md border p-3">
            <label className="flex flex-col gap-1 text-xs font-medium">Search installed
              <input aria-label="Search installed extensions" className="h-9 w-60 rounded-md border bg-background px-2 text-sm" value={installedQuery} onChange={(event) => setInstalledQuery(event.target.value)} placeholder="Name or vendor/id" />
            </label>
            <label className="flex flex-col gap-1 text-xs font-medium">State
              <select aria-label="Installed extension state" className="h-9 rounded-md border bg-background px-2 text-sm" value={installedState} onChange={(event) => setInstalledState(event.target.value as typeof installedState)}>
                <option value="all">All states</option>
                <option value="enabled">Enabled</option>
                <option value="disabled">Disabled</option>
                <option value="failed">Failed</option>
              </select>
            </label>
            <p className="pb-2 text-xs text-muted-foreground">{visibleExtensions.length} of {items.length} shown</p>
          </div>
          {state === "loading" ? <p role="status">Loading extensions...</p>
            : state === "error" ? <ApiState error={error ?? new Error(messageOf(error))} onRetry={load} />
            : items.length === 0 ? <p className="text-sm text-muted-foreground">No extensions discovered. Add a module under app/Extensions/&lt;vendor&gt;/&lt;name&gt;/.</p>
            : visibleExtensions.length === 0 ? <p className="text-sm text-muted-foreground">No installed extensions match these filters.</p>
            : <div className="space-y-2">{visibleExtensions.map((item) => <Card key={item.id}><CardContent className="flex flex-wrap items-center gap-3 p-4">
              <div aria-hidden="true" className="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary/10 text-sm font-semibold text-primary">{pluginInitial({ name: item.id.split("/").pop()?.replace(/[-_]/g, " "), id: item.id })}</div>
              <div className="min-w-52 flex-1"><p className="font-medium">{item.id}</p><p className="text-xs text-muted-foreground">manifest v{item.manifest_version} · installed v{item.version} · {(item.routes ?? []).length} routes · {(item.migrations ?? []).length} migrations{item.admin_ui ? ` · ${(item.admin_ui.panels ?? []).length} panels` : ""}</p>{item.last_error && <p role="alert" className="text-xs text-destructive">Extension failed to load. Check server logs for details.</p>}{item.state === "enabled" && item.admin_ui && <p><Link className="text-xs underline" href={`/extensions/${encodeURIComponent(item.id)}`}>Open {item.admin_ui.label}</Link></p>}</div>
              <Badge variant={STATE_VARIANT[item.state] ?? "outline"}>{item.state}</Badge>
              <div className="flex flex-wrap items-center gap-1">
                {(item.state === "enabled" || item.state === "disabled") && (
                  <label className="flex items-center gap-1 text-xs">
                    <input
                      type="checkbox"
                      aria-label={`Auto-update ${item.id}`}
                      checked={item.auto_update === true}
                      disabled={!!busy || autoUpdateBusy !== ""}
                      onChange={(event) => void toggleAutoUpdate(item.id, event.target.checked)}
                    />
                    {autoUpdateBusy === item.id ? "Saving…" : "Auto-update"}
                  </label>
                )}
                <Button size="sm" variant="outline" disabled={!!busy} onClick={() => void run(item.id, "install")}>Install</Button>
                <Button size="sm" variant={item.state === "enabled" ? "outline" : "default"} disabled={!!busy} onClick={() => void run(item.id, "enable")}>Enable</Button>
                <Button size="sm" variant={item.state === "enabled" ? "default" : "outline"} disabled={!!busy} onClick={() => void run(item.id, "disable")}>Disable</Button>
                <Button size="sm" variant="outline" disabled={!!busy} onClick={() => void run(item.id, "health")}>Health</Button>
                <Button size="sm" variant="outline" disabled={!!busy} onClick={() => void run(item.id, "upgrade")}>Upgrade</Button>
                <Button size="sm" variant="outline" disabled={!!busy} onClick={() => void run(item.id, "uninstall", removeData)}>Uninstall</Button>
                <label className="flex items-center gap-1 text-xs"><input type="checkbox" checked={removeData} onChange={(e) => setRemoveData(e.target.checked)} /> remove data</label>
              </div>
            </CardContent></Card>)}
            </div>}
          {affiliateEnabled && <div className="grid gap-4 lg:grid-cols-2">
            <Card><CardHeader><CardTitle>Affiliate referrers ({referrers.length})</CardTitle></CardHeader><CardContent>{referrers.length ? <div className="space-y-1">{referrers.map((r) => <div key={r.id} className="flex items-center justify-between rounded-md border p-2 text-sm"><span className="font-medium">{r.code}</span><span className="text-muted-foreground">{r.rate != null ? `${Math.round(r.rate * 100)}%` : "5%"} · {r.state}</span></div>)}</div> : <p className="text-sm text-muted-foreground">No referrers yet.</p>}</CardContent></Card>
            <Card><CardHeader><CardTitle>Commission ledger ({ledger.length})</CardTitle></CardHeader><CardContent>{ledger.length ? <div className="space-y-1">{ledger.map((row) => <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-2 text-sm"><span>{row.order_id} · {row.code}</span><span className="font-medium">{row.amount_minor} {row.currency} · {row.state}</span><span className="flex gap-1">{row.state === "pending" && <><Button size="sm" variant="outline" disabled={!!busy} onClick={() => void payout(row.id, "approved")}>Approve</Button><Button size="sm" variant="outline" disabled={!!busy} onClick={() => void payout(row.id, "rejected")}>Reject</Button></>}{row.state === "approved" && <Button size="sm" variant="outline" disabled={!!busy} onClick={() => void payout(row.id, "paid")}>Mark paid</Button>}</span></div>)}</div> : <p className="text-sm text-muted-foreground">No commissions yet.</p>}</CardContent></Card>
          </div>}
        </>}
    </div>
    <ConfirmDialog
      open={confirmation !== null}
      title={confirmation?.title ?? ""}
      description={confirmation?.description}
      destructive={confirmation?.destructive}
      isPending={!!busy}
      onCancel={() => setConfirmation(null)}
      onConfirm={() => {
        const action = confirmation;
        setConfirmation(null);
        action?.run();
      }}
    />
  </div>;
}
