"use client";

import { use, useEffect, useState } from "react";
import { PageHeader } from "@/components/page-header";
import { ApiState } from "@/modules/merchant/api-state";
import { Badge } from "@/components/ui/badge";
import { ExtensionPanelCard } from "@/components/extension-panel";
import { StaffAssistantPanel } from "@/components/staff-assistant-panel";
import { CatalogPdfPanel } from "@/components/catalog-pdf-panel";
import { extensionsService, type ExtensionView } from "@/services/extensions.service";
import { useI18n } from "@/providers/i18n-provider";

export default function ExtensionDetailPage({ params }: { params: Promise<{ id: string }> }) {
  const { t } = useI18n();
  const { id } = use(params);
  const extensionId = decodeURIComponent(id);
  const [view, setView] = useState<ExtensionView | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "error" | "missing">("loading");
  const [error, setError] = useState<unknown>();

  const load = () => {
    setState("loading"); setError(undefined);
    void extensionsService.views()
      .then((views) => {
        const found = views.find((item) => item.id === extensionId) ?? null;
        setView(found);
        setState(found ? "ready" : "missing");
      })
      .catch((cause) => { setError(cause); setState("error"); });
  };
  useEffect(load, [extensionId]);

  if (state === "loading") return <p role="status">{t("common.loading")}</p>;
  if (state === "error") return <ApiState error={error} onRetry={load} />;
  if (state === "missing" || !view) return (
    <div className="space-y-4">
      <PageHeader title={extensionId} description="This extension has no admin views (disabled or no admin block)." />
      <p className="text-sm text-muted-foreground">Enable the extension and give its manifest an admin block to see panels here.</p>
    </div>
  );
  const isCatalogPdf = view.id === "siro/catalog-pdf";
  const panelTitles: Record<string, string> = {
    generate: t("catalogPdf.panelGenerate"),
    status: t("catalogPdf.panelStatus"),
    generations: t("catalogPdf.panelGenerations"),
    settings: t("catalogPdf.panelSettings"),
  };
  return (
    <div className="space-y-5">
      <PageHeader
        title={isCatalogPdf ? t("catalogPdf.title") : view.label}
        description={`${view.id} · ${isCatalogPdf ? t("catalogPdf.section") : view.section}`}
      />
      {/* Badge renders a <div>; a <p> wrapper is invalid HTML and React
          logs a hydration error ("<div> cannot be a descendant of <p>"). */}
      <div><Badge>{t("common.active")}</Badge></div>
      {view.panels.length === 0 && <p className="text-sm text-muted-foreground">{t("common.noData")}</p>}
      {view.panels.map((panel) => {
        const localized = isCatalogPdf && panelTitles[panel.key]
          ? { ...panel, title: panelTitles[panel.key] }
          : panel;
        return panel.type === "assistant"
          ? <StaffAssistantPanel key={panel.key} extensionId={view.id} panel={localized} />
          : panel.type === "catalog-pdf"
            ? <CatalogPdfPanel key={panel.key} extensionId={view.id} panel={localized} />
            : <ExtensionPanelCard key={panel.key} extensionId={view.id} panel={localized} />;
      })}
    </div>
  );
}
