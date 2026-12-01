"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { ArrowLeft } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { PageHeader } from "@/components/page-header";
import { Skeleton } from "@/components/ui/skeleton";
import { ErrorState } from "@/components/error-state";
import { RoleGate } from "@/components/capability-gate";
import { ConfirmDialog } from "@/components/confirm-dialog";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import {
  useGdprApprove,
  useGdprBlock,
  useGdprClose,
  useGdprDryRun,
  useGdprFulfil,
  useGdprReject,
  useGdprRequest,
} from "@/hooks/use-gdpr-requests";
import { toast } from "@/hooks/use-toast";

const CAN_APPROVE = ["received", "under_review"];
const CAN_REJECT = ["received", "under_review", "approved"];
const CAN_BLOCK = ["received", "under_review", "approved"];
const CAN_FULFIL = ["approved", "blocked"];
const CAN_CLOSE = ["fulfilled"];

/**
 * F2 GDPR request detail: state machine actions (approve / reject / block /
 * fulfil / close) + erasure dry-run preview. Erasure fulfilment requires a
 * reviewed dry-run — the fulfil button stays disabled until the admin loads
 * the preview and ticks the confirmation. RV-06 legal sign-off stays
 * PENDING; nothing here signs for legal.
 */
function GdprRequestDetail({ id }: { id: string }) {
  const { data: request, isLoading, isError, refetch } = useGdprRequest(id);
  const [reason, setReason] = useState("");
  const [note, setNote] = useState("");
  const [showDryRun, setShowDryRun] = useState(false);
  const [dryRunConfirmed, setDryRunConfirmed] = useState(false);
  const [showFulfilConfirm, setShowFulfilConfirm] = useState(false);
  const { data: dryRun, isLoading: dryRunLoading } = useGdprDryRun(id, showDryRun);
  const approveMutation = useGdprApprove();
  const rejectMutation = useGdprReject();
  const blockMutation = useGdprBlock();
  const fulfilMutation = useGdprFulfil();
  const closeMutation = useGdprClose();

  if (isLoading) {
    return (
      <div className="space-y-4" role="status" aria-label="Loading GDPR request">
        <Skeleton className="h-10 w-64" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }

  if (isError || !request) {
    return <ErrorState message="GDPR request not found." onRetry={() => refetch()} />;
  }

  const state = request.state;
  const isErasure = request.type === "erasure";
  const fulfilDisabled =
    fulfilMutation.isPending || (isErasure && (!dryRun || !dryRunConfirmed));

  return (
    <div className="space-y-6">
      <div>
        <Link href="/gdpr-requests" className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to GDPR requests
        </Link>
        <PageHeader title={`GDPR request ${request.id.slice(0, 8)}…`} description={`${request.type} request — ${request.state}`} />
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Request</CardTitle>
          <CardDescription>Submitted {request.submitted_at.slice(0, 10)} · SLA due {request.sla_due_at.slice(0, 10)}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-2 text-sm">
          <p><span className="font-medium">Type:</span> {request.type}</p>
          <p><span className="font-medium">State:</span> <Badge variant={state === "blocked" ? "destructive" : "secondary"}>{state}</Badge></p>
          <p><span className="font-medium">Requester:</span> {request.is_guest ? `guest (${request.guest_email_domain ?? "unknown domain"})` : (request.customer_id ?? "—")}</p>
          {request.blocked_reason ? <p><span className="font-medium">Blocked reason:</span> {request.blocked_reason}</p> : null}
          {request.rejection_reason ? <p><span className="font-medium">Rejection reason:</span> {request.rejection_reason}</p> : null}
          {request.fulfilled_at ? <p><span className="font-medium">Fulfilled at:</span> {request.fulfilled_at}</p> : null}
          {request.closed_at ? <p><span className="font-medium">Closed at:</span> {request.closed_at}</p> : null}
          {request.details && Object.keys(request.details).length > 0 ? (
            <div className="pt-2">
              <p className="font-medium">Details</p>
              <pre className="mt-1 max-h-64 overflow-auto rounded-md bg-muted p-3 text-xs">{JSON.stringify(request.details, null, 2)}</pre>
            </div>
          ) : null}
        </CardContent>
      </Card>

      {isErasure && CAN_FULFIL.includes(state) ? (
        <Card>
          <CardHeader>
            <CardTitle>Erasure dry-run</CardTitle>
            <CardDescription>Preview exactly what fulfilment will anonymise, retain or delete — no writes happen in a dry-run.</CardDescription>
          </CardHeader>
          <CardContent className="space-y-3">
            {!showDryRun ? (
              <Button variant="outline" onClick={() => setShowDryRun(true)}>Preview erasure</Button>
            ) : dryRunLoading ? (
              <p className="text-sm text-muted-foreground">Loading preview…</p>
            ) : (dryRun?.preview ?? []).length === 0 ? (
              <p className="text-sm text-muted-foreground">No preview available.</p>
            ) : (
              <>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Entity</TableHead>
                      <TableHead>Action</TableHead>
                      <TableHead>Count</TableHead>
                      <TableHead>Detail</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {(dryRun?.preview ?? []).map((row, index) => (
                      <TableRow key={`${row.entity}-${index}`}>
                        <TableCell className="font-mono text-xs">{row.entity}</TableCell>
                        <TableCell>{row.action}</TableCell>
                        <TableCell>{row.count}</TableCell>
                        <TableCell className="text-xs">{row.detail}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
                <label className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={dryRunConfirmed}
                    onChange={(event) => setDryRunConfirmed(event.target.checked)}
                  />
                  I reviewed the dry-run preview
                </label>
              </>
            )}
          </CardContent>
        </Card>
      ) : null}

      <Card>
        <CardHeader>
          <CardTitle>Actions</CardTitle>
          <CardDescription>Only the actions valid in state &ldquo;{state}&rdquo; are shown.</CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap gap-2">
            {CAN_APPROVE.includes(state) ? (
              <Button disabled={approveMutation.isPending} onClick={() => approveMutation.mutate({ id, arg: "" })}>Approve</Button>
            ) : null}
            {CAN_FULFIL.includes(state) ? (
              <Button
                disabled={fulfilDisabled}
                onClick={() => setShowFulfilConfirm(true)}
              >
                Fulfil
              </Button>
            ) : null}
            {CAN_CLOSE.includes(state) ? (
              <Button disabled={closeMutation.isPending} onClick={() => closeMutation.mutate({ id, arg: "" })}>Close</Button>
            ) : null}
          </div>
          {isErasure && CAN_FULFIL.includes(state) && !dryRun ? (
            <p className="text-sm text-muted-foreground">Fulfil stays disabled until the erasure dry-run above is reviewed and confirmed.</p>
          ) : null}
          {CAN_REJECT.includes(state) ? (
            <div className="space-y-2">
              <label htmlFor="gdpr-reject-reason" className="text-sm font-medium">Rejection reason (required)</label>
              <Textarea id="gdpr-reject-reason" value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Why is this request rejected?" />
              <Button
                variant="outline"
                disabled={rejectMutation.isPending || !reason.trim()}
                onClick={() => {
                  if (!reason.trim()) {
                    toast({ title: "Reason required", description: "A rejection reason is required.", variant: "destructive" });
                    return;
                  }
                  rejectMutation.mutate({ id, arg: reason.trim() });
                }}
              >
                Reject
              </Button>
            </div>
          ) : null}
          {CAN_BLOCK.includes(state) ? (
            <div className="space-y-2">
              <label htmlFor="gdpr-block-note" className="text-sm font-medium">Block note (required)</label>
              <Textarea id="gdpr-block-note" value={note} onChange={(event) => setNote(event.target.value)} placeholder="Why is this request blocked? (e.g. legal hold)" />
              <Button
                variant="outline"
                disabled={blockMutation.isPending || !note.trim()}
                onClick={() => {
                  if (!note.trim()) {
                    toast({ title: "Note required", description: "A block note is required.", variant: "destructive" });
                    return;
                  }
                  blockMutation.mutate({ id, arg: note.trim() });
                }}
              >
                Block
              </Button>
            </div>
          ) : null}
        </CardContent>
      </Card>

      {(request.events ?? []).length > 0 ? (
        <Card>
          <CardHeader>
            <CardTitle>History</CardTitle>
          </CardHeader>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>When</TableHead>
                  <TableHead>Actor</TableHead>
                  <TableHead>Transition</TableHead>
                  <TableHead>Note</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {(request.events ?? []).map((event, index) => (
                  <TableRow key={event.id ?? index}>
                    <TableCell>{String(event.created_at ?? "").slice(0, 19).replace("T", " ")}</TableCell>
                    <TableCell>{event.actor ?? "—"}</TableCell>
                    <TableCell>{event.from_state ?? ""}{event.to_state ? ` → ${event.to_state}` : ""}</TableCell>
                    <TableCell className="text-xs">{event.note ?? ""}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      ) : null}

      <ConfirmDialog
        open={showFulfilConfirm}
        title="Fulfil this GDPR request?"
        description={
          isErasure
            ? "Erasure will anonymise the customer and delete their addresses, wishlists and other personal data as previewed. Financial records are retained. This cannot be undone."
            : "Fulfilment will assemble and deliver the requested data. This cannot be undone."
        }
        confirmLabel="Fulfil"
        destructive
        isPending={fulfilMutation.isPending}
        onConfirm={() => {
          fulfilMutation.mutate({ id, dryRunConfirmed: isErasure ? true : false }, {
            onSuccess: () => setShowFulfilConfirm(false),
          });
        }}
        onCancel={() => setShowFulfilConfirm(false)}
      />
    </div>
  );
}

export default function GdprRequestDetailPage() {
  const params = useParams();
  const id = Array.isArray(params.id) ? params.id[0] : (params.id as string);

  return (
    <RoleGate roles={["owner", "admin"]}>
      <GdprRequestDetail id={id} />
    </RoleGate>
  );
}
