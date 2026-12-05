"use client";

import { useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { RoleGate } from "@/components/capability-gate";
import {
  useGdprDirect,
  useGdprOverview,
  useGdprRequests,
  useGdprSettings,
  useGdprUpdateSettings,
} from "@/hooks/use-gdpr-requests";
import { toast } from "@/hooks/use-toast";

type Tab = "queue" | "direct" | "settings";

function QueueTab() {
  const { data: overview, isLoading: overviewLoading, isError: overviewError, error: overviewErrorDetail } = useGdprOverview();
  const { data: queue, isLoading, isError } = useGdprRequests();

  return (
    <div className="space-y-6">
      {overviewError ? (
        <p role="alert" className="text-sm text-destructive">{(overviewErrorDetail as { status?: number } | null)?.status === 404
          ? "The GDPR requests extension is not installed or enabled. Install it from Extensions to manage data requests."
          : "Failed to load GDPR overview."}</p>
      ) : overviewLoading ? (
        <p className="text-sm text-muted-foreground">Loading overview…</p>
      ) : (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
          {(overview?.stats ?? []).map((stat) => (
            <Card key={stat.label}>
              <CardHeader className="pb-1">
                <CardTitle className="text-sm font-medium text-muted-foreground">{stat.label}</CardTitle>
              </CardHeader>
              <CardContent>
                <p className="text-2xl font-bold">{String(stat.value)}</p>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
      {isError ? (
        <p role="alert" className="text-sm text-destructive">Failed to load the request queue.</p>
      ) : isLoading ? (
        <p className="text-sm text-muted-foreground">Loading requests…</p>
      ) : (queue?.table.rows ?? []).length === 0 ? (
        <p className="text-sm text-muted-foreground">No GDPR requests yet.</p>
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Requester</TableHead>
              <TableHead>Type</TableHead>
              <TableHead>State</TableHead>
              <TableHead>Submitted</TableHead>
              <TableHead>SLA due</TableHead>
              <TableHead>Admin actor</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {(queue?.table.rows ?? []).map((row) => (
              <TableRow key={row.id}>
                <TableCell>
                  <Link href={`/gdpr-requests/${row.id}`} className="font-medium underline-offset-4 hover:underline">
                    {row.requester}
                  </Link>
                </TableCell>
                <TableCell>{row.type}</TableCell>
                <TableCell><Badge variant={row.state === "blocked" ? "destructive" : "secondary"}>{row.state}</Badge></TableCell>
                <TableCell>{row.created_at.slice(0, 10)}</TableCell>
                <TableCell>{row.sla_due_at.slice(0, 10)}</TableCell>
                <TableCell>{row.admin_actor || "—"}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      <p className="text-xs text-muted-foreground">
        Queue shows the 50 most urgent requests (overdue first, then earliest SLA due). Guest requesters show as their
        email domain only — full guest emails never appear in the queue.
      </p>
    </div>
  );
}

function DirectTab() {
  const { data, isLoading, isError } = useGdprDirect();
  return (
    <div className="space-y-4">
      <p className="text-sm text-muted-foreground">
        Direct privacy executions from the core (instant export / anonymise) — read-only, shown here so the admin has
        one view of all privacy executions.
      </p>
      {isError ? (
        <p role="alert" className="text-sm text-destructive">Failed to load direct executions.</p>
      ) : isLoading ? (
        <p className="text-sm text-muted-foreground">Loading…</p>
      ) : (data?.table.rows ?? []).length === 0 ? (
        <p className="text-sm text-muted-foreground">No direct executions yet.</p>
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              {(data?.table.columns ?? []).map((column) => (
                <TableHead key={column.key}>{column.label}</TableHead>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {(data?.table.rows ?? []).map((row, index) => (
              <TableRow key={row.id ?? index}>
                {(data?.table.columns ?? []).map((column) => (
                  <TableCell key={column.key}>{String(row[column.key] ?? "—")}</TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
    </div>
  );
}

function SettingsTab() {
  const { data: settings, isLoading, isError } = useGdprSettings();
  const updateMutation = useGdprUpdateSettings();
  const [slaDays, setSlaDays] = useState("");
  const [verifyDays, setVerifyDays] = useState("");
  const [downloadDays, setDownloadDays] = useState("");
  const [retentionMonths, setRetentionMonths] = useState("");

  if (isLoading) return <p className="text-sm text-muted-foreground">Loading settings…</p>;
  if (isError || !settings) return <p role="alert" className="text-sm text-destructive">Failed to load settings.</p>;

  const value = (state: string, fallback: number) => (state === "" ? fallback : Number(state));

  return (
    <div className="max-w-lg space-y-4">
      <p className="text-sm text-muted-foreground">
        SLA and retention for GDPR requests. Changing these does not change any legal posture — RV-06 legal sign-off
        is still pending and must come from legal, not from this page.
      </p>
      <div className="space-y-1">
        <label htmlFor="gdpr-sla" className="text-sm font-medium">SLA (days to fulfil)</label>
        <Input id="gdpr-sla" type="number" min={1} value={slaDays === "" ? settings.sla_days : slaDays} onChange={(event) => setSlaDays(event.target.value)} />
      </div>
      <div className="space-y-1">
        <label htmlFor="gdpr-verify" className="text-sm font-medium">Verification link expiry (days)</label>
        <Input id="gdpr-verify" type="number" min={1} value={verifyDays === "" ? settings.verify_expiry_days : verifyDays} onChange={(event) => setVerifyDays(event.target.value)} />
      </div>
      <div className="space-y-1">
        <label htmlFor="gdpr-download" className="text-sm font-medium">Export download availability (days)</label>
        <Input id="gdpr-download" type="number" min={1} value={downloadDays === "" ? settings.export_download_days : downloadDays} onChange={(event) => setDownloadDays(event.target.value)} />
      </div>
      <div className="space-y-1">
        <label htmlFor="gdpr-retention" className="text-sm font-medium">Request retention (months)</label>
        <Input id="gdpr-retention" type="number" min={1} value={retentionMonths === "" ? settings.request_retention_months : retentionMonths} onChange={(event) => setRetentionMonths(event.target.value)} />
      </div>
      <Button
        disabled={updateMutation.isPending}
        onClick={() => {
          const input = {
            sla_days: value(slaDays, settings.sla_days),
            verify_expiry_days: value(verifyDays, settings.verify_expiry_days),
            export_download_days: value(downloadDays, settings.export_download_days),
            request_retention_months: value(retentionMonths, settings.request_retention_months),
          };
          if (Object.values(input).some((number) => !Number.isFinite(number) || number < 1)) {
            toast({ title: "Invalid values", description: "All settings must be positive numbers.", variant: "destructive" });
            return;
          }
          updateMutation.mutate(input);
        }}
      >
        Save settings
      </Button>
    </div>
  );
}

export default function GdprRequestsPage() {
  const [tab, setTab] = useState<Tab>("queue");

  return (
    <RoleGate roles={["owner", "admin"]}>
      <div className="space-y-6">
        <PageHeader
          title="GDPR requests"
          description="Data access, rectification and erasure requests — approve, fulfil or block them before their SLA"
        />
        <div role="tablist" aria-label="GDPR request sections" className="flex max-w-full gap-2 overflow-x-auto border-b pb-2">
          {(["queue", "direct", "settings"] as const).map((item) => (
            <button
              key={item}
              type="button"
              role="tab"
              aria-selected={tab === item}
              onClick={() => setTab(item)}
              className={`rounded-md px-3 py-2 text-sm font-medium ${tab === item ? "bg-primary text-primary-foreground" : "hover:bg-muted"}`}
            >
              {item === "queue" ? "Request queue" : item === "direct" ? "Direct (core)" : "Settings"}
            </button>
          ))}
        </div>
        {tab === "queue" ? <QueueTab /> : tab === "direct" ? <DirectTab /> : <SettingsTab />}
      </div>
    </RoleGate>
  );
}
