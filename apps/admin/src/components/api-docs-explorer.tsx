"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertTriangle,
  Check,
  ChevronDown,
  Copy,
  Download,
  KeyRound,
  Loader2,
  Play,
  Search,
  SearchX,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { API_URL } from "@/lib/constants";
import { fetchWithAuth } from "@/services/api";
import {
  buildRequestPath,
  curlCommand,
  groupOperations,
  listOperations,
  schemaExample,
  schemaTypeLabel,
  searchOperations,
  type OpenApiDoc,
  type OpenApiOperation,
} from "@/lib/openapi";
import { cn } from "@/lib/utils";

const METHOD_STYLES: Record<string, string> = {
  GET: "bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 ring-emerald-500/30",
  POST: "bg-blue-500/10 text-blue-700 dark:text-blue-400 ring-blue-500/30",
  PUT: "bg-amber-500/10 text-amber-700 dark:text-amber-400 ring-amber-500/30",
  PATCH: "bg-violet-500/10 text-violet-700 dark:text-violet-400 ring-violet-500/30",
  DELETE: "bg-red-500/10 text-red-700 dark:text-red-400 ring-red-500/30",
};

const METHOD_FILTERS = ["ALL", "GET", "POST", "PUT", "PATCH", "DELETE"] as const;

interface ExecuteResult {
  status: number;
  statusText: string;
  ms: number;
  body: string;
}

function MethodBadge({ method }: { method: string }) {
  return (
    <span
      className={cn(
        "inline-flex w-16 shrink-0 items-center justify-center rounded-md px-1.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset",
        METHOD_STYLES[method] ?? "bg-muted text-muted-foreground ring-border",
      )}
    >
      {method}
    </span>
  );
}

function OperationPanel({
  doc,
  operation,
  tokenOverride,
  feSecret,
}: {
  doc: OpenApiDoc;
  operation: OpenApiOperation;
  tokenOverride: string;
  feSecret: string;
}) {
  const [values, setValues] = useState<Record<string, string>>(() => {
    const initial: Record<string, string> = {};
    for (const param of operation.parameters) {
      if (param.name === "Idempotency-Key") {
        initial[param.name] =
          typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `docs-${Date.now()}`;
      } else if (param.schema?.default !== undefined) {
        initial[param.name] = String(param.schema.default);
      }
    }
    return initial;
  });
  const [body, setBody] = useState<string>(() =>
    operation.requestBodySchema
      ? JSON.stringify(schemaExample(doc, operation.requestBodySchema), null, 2)
      : "",
  );
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [result, setResult] = useState<ExecuteResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);

  const requestPath = buildRequestPath(operation.path, values, operation.parameters);
  const mutating = operation.method !== "GET";

  const headersForCurl = useCallback((): Record<string, string> => {
    const headers: Record<string, string> = {};
    if (body) headers["Content-Type"] = "application/json";
    headers.Authorization = tokenOverride ? `Bearer ${tokenOverride}` : "Bearer <your-admin-token>";
    if (feSecret) headers["X-Siro-FE"] = feSecret;
    for (const param of operation.parameters) {
      if (param.in === "header" && values[param.name]) headers[param.name] = values[param.name];
    }
    return headers;
  }, [body, feSecret, operation.parameters, tokenOverride, values]);

  const execute = async () => {
    if (mutating && !confirming) {
      setConfirming(true);
      return;
    }
    setConfirming(false);
    setBusy(true);
    setError(null);
    setResult(null);
    const started = performance.now();
    try {
      const headers: Record<string, string> = {};
      if (body) headers["Content-Type"] = "application/json";
      for (const param of operation.parameters) {
        if (param.in === "header" && values[param.name]) headers[param.name] = values[param.name];
      }
      let response: Response;
      if (tokenOverride || feSecret) {
        if (tokenOverride) headers.Authorization = `Bearer ${tokenOverride}`;
        if (feSecret) headers["X-Siro-FE"] = feSecret;
        response = await fetch(`${API_URL.replace(/\/$/, "")}${requestPath}`, {
          method: operation.method,
          headers,
          body: body || undefined,
        });
      } else {
        // Default path: current admin session (bearer + scope + FE token,
        // with one refresh-and-retry on 401, exactly like the admin itself).
        response = await fetchWithAuth(requestPath, {
          method: operation.method,
          headers,
          body: body || undefined,
        });
      }
      const text = await response.text();
      let pretty = text;
      try {
        pretty = JSON.stringify(JSON.parse(text), null, 2);
      } catch {
        // non-JSON response stays as-is
      }
      setResult({
        status: response.status,
        statusText: response.statusText,
        ms: Math.round(performance.now() - started),
        body: pretty.slice(0, 20000),
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Request failed");
    } finally {
      setBusy(false);
    }
  };

  const copyCurl = async () => {
    await navigator.clipboard.writeText(
      curlCommand({ baseUrl: API_URL, method: operation.method, path: requestPath, headers: headersForCurl(), body: body || undefined }),
    );
    setCopied(true);
    window.setTimeout(() => setCopied(false), 2000);
  };

  return (
    <div className="space-y-4 border-t bg-muted/30 px-4 py-4">
      <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        <span className="font-mono">
          {operation.method} {requestPath}
        </span>
        {operation.security.length > 0 && (
          <span className="inline-flex items-center gap-1">
            <KeyRound className="h-3.5 w-3.5" aria-hidden="true" />
            {operation.security.join(" + ")}
          </span>
        )}
      </div>

      {operation.parameters.length > 0 && (
        <div className="grid gap-3 sm:grid-cols-2">
          {operation.parameters.map((param) => (
            <div key={`${param.in}-${param.name}`} className="space-y-1">
              <Label htmlFor={`${operation.key}-${param.name}`} className="font-mono text-xs">
                {param.name}
                <span className="ml-2 font-sans text-muted-foreground">
                  {param.in} · {schemaTypeLabel(doc, param.schema)}
                  {param.required ? " · required" : ""}
                </span>
              </Label>
              <Input
                id={`${operation.key}-${param.name}`}
                value={values[param.name] ?? ""}
                onChange={(event) => setValues((prev) => ({ ...prev, [param.name]: event.target.value }))}
                placeholder={param.description ?? param.name}
              />
            </div>
          ))}
        </div>
      )}

      {operation.requestBodySchema && (
        <div className="space-y-1">
          <Label htmlFor={`${operation.key}-body`} className="text-xs">
            Request body (JSON{operation.requestBodyRequired ? ", required" : ""}) — prefilled from the schema
          </Label>
          <Textarea
            id={`${operation.key}-body`}
            value={body}
            onChange={(event) => setBody(event.target.value)}
            rows={Math.min(14, Math.max(4, body.split("\n").length))}
            className="font-mono text-xs"
            spellCheck={false}
          />
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        <Button size="sm" onClick={execute} disabled={busy} variant={confirming ? "destructive" : "default"}>
          {busy ? (
            <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" aria-hidden="true" />
          ) : (
            <Play className="mr-1.5 h-3.5 w-3.5" aria-hidden="true" />
          )}
          {confirming ? `Confirm ${operation.method} on live backend` : "Execute"}
        </Button>
        <Button size="sm" variant="outline" onClick={copyCurl}>
          {copied ? <Check className="mr-1.5 h-3.5 w-3.5" aria-hidden="true" /> : <Copy className="mr-1.5 h-3.5 w-3.5" aria-hidden="true" />}
          {copied ? "Copied" : "Copy curl"}
        </Button>
        {mutating && (
          <span className="inline-flex items-center gap-1 text-xs text-amber-700 dark:text-amber-400">
            <AlertTriangle className="h-3.5 w-3.5" aria-hidden="true" />
            Mutating request — executes against the real backend.
          </span>
        )}
      </div>

      {error && (
        <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
          {error}
        </p>
      )}
      {result && (
        <div className="space-y-1">
          <p className="text-xs font-medium">
            <span className={result.status < 400 ? "text-emerald-600 dark:text-emerald-400" : "text-destructive"}>
              {result.status} {result.statusText}
            </span>
            <span className="ml-2 text-muted-foreground">{result.ms} ms</span>
          </p>
          <pre className="max-h-96 overflow-auto rounded-md border bg-background p-3 font-mono text-xs leading-relaxed">
            {result.body || "(empty response)"}
          </pre>
        </div>
      )}

      <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
        {operation.responses.map((response) => (
          <span key={response.status}>
            <span className="font-mono font-medium text-foreground">{response.status}</span>{" "}
            {response.description}
          </span>
        ))}
      </div>
    </div>
  );
}

export function ApiDocsExplorer() {
  const [doc, setDoc] = useState<OpenApiDoc | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [query, setQuery] = useState("");
  const [method, setMethod] = useState<string>("ALL");
  const [openGroups, setOpenGroups] = useState<Set<string>>(new Set());
  const [openOperation, setOpenOperation] = useState<string | null>(null);
  const [tokenOverride, setTokenOverride] = useState("");
  const [feSecret, setFeSecret] = useState("");

  const load = useCallback(async () => {
    setLoadError(null);
    // The contract is served over the API surface (/api/openapi.json):
    // production nginx routes only /api/* to the backend, so the static
    // /openapi.json lands on the storefront and 404s. Fall back to the
    // static path for older backends/rigs that only serve it there.
    const base = API_URL.replace(/\/$/, "");
    let lastError: Error | null = null;
    for (const path of ["/api/openapi.json", "/openapi.json"]) {
      try {
        const response = await fetch(`${base}${path}`);
        if (!response.ok) throw new Error(`openapi.json returned ${response.status}`);
        setDoc((await response.json()) as OpenApiDoc);
        return;
      } catch (err) {
        lastError = err instanceof Error ? err : new Error("Could not load the OpenAPI contract");
      }
    }
    setLoadError(lastError?.message ?? "Could not load the OpenAPI contract");
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const operations = useMemo(() => (doc ? listOperations(doc) : []), [doc]);
  const visible = useMemo(() => searchOperations(operations, query, method), [operations, query, method]);
  const groups = useMemo(() => groupOperations(visible), [visible]);
  const totalGroups = useMemo(() => groupOperations(operations).length, [operations]);
  const filtering = query.trim() !== "" || method !== "ALL";

  const toggleGroup = (group: string) =>
    setOpenGroups((prev) => {
      const next = new Set(prev);
      if (next.has(group)) next.delete(group);
      else next.add(group);
      return next;
    });

  if (loadError) {
    return (
      <Card>
        <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
          <AlertTriangle className="h-8 w-8 text-destructive" aria-hidden="true" />
          <p className="font-medium">Could not load the API contract</p>
          <p className="max-w-md text-sm text-muted-foreground">
            {loadError}. The reference renders <span className="font-mono">{API_URL}/api/openapi.json</span> directly
            from the backend — check that the API is reachable, then retry.
          </p>
          <Button variant="outline" size="sm" onClick={() => void load()}>
            Retry
          </Button>
        </CardContent>
      </Card>
    );
  }

  if (!doc) {
    return (
      <Card>
        <CardContent className="flex items-center justify-center gap-2 py-16 text-sm text-muted-foreground">
          <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
          Loading the live OpenAPI contract…
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
        <span>
          <span className="font-semibold text-foreground">{Object.keys(doc.paths ?? {}).length}</span> paths
        </span>
        <span>
          <span className="font-semibold text-foreground">{operations.length}</span> operations
        </span>
        <span>
          <span className="font-semibold text-foreground">{totalGroups}</span> groups
        </span>
        {doc.info?.version && <span>API version {doc.info.version}</span>}
        <a
          href={`${API_URL.replace(/\/$/, "")}/api/openapi.json`}
          target="_blank"
          rel="noopener noreferrer"
          className="ml-auto inline-flex items-center gap-1 font-medium text-primary hover:underline"
        >
          <Download className="h-3.5 w-3.5" aria-hidden="true" />
          Raw openapi.json
        </a>
      </div>

      <Card>
        <CardHeader className="pb-3">
          <CardTitle className="flex items-center gap-2 text-base">
            <KeyRound className="h-4 w-4" aria-hidden="true" />
            Authorization
          </CardTitle>
          <CardDescription>
            Try-it-out uses your current admin session by default (bearer token, store/channel scope and the FE
            shared secret, refreshed on 401). Override only to test as a different identity.
          </CardDescription>
        </CardHeader>
        <CardContent className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1">
            <Label htmlFor="api-docs-token" className="text-xs">
              Bearer token override (optional)
            </Label>
            <Input
              id="api-docs-token"
              type="password"
              value={tokenOverride}
              onChange={(event) => setTokenOverride(event.target.value)}
              placeholder="Leave empty to use your admin session"
              autoComplete="off"
            />
          </div>
          <div className="space-y-1">
            <Label htmlFor="api-docs-fe" className="text-xs">
              X-Siro-FE shared secret (optional)
            </Label>
            <Input
              id="api-docs-fe"
              type="password"
              value={feSecret}
              onChange={(event) => setFeSecret(event.target.value)}
              placeholder="Only needed with a token override"
              autoComplete="off"
            />
          </div>
        </CardContent>
      </Card>

      <div data-tour="api-docs-search" className="flex flex-col gap-3 sm:flex-row sm:items-center">
        <div className="relative flex-1">
          <Search
            className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden="true"
          />
          <Input
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder="Search endpoints — try “refund”, “/orders” or “gift-cards”"
            aria-label="Search API endpoints"
            className="pl-9"
          />
        </div>
        <div className="flex flex-wrap gap-1" role="group" aria-label="Filter by method">
          {METHOD_FILTERS.map((candidate) => (
            <Button
              key={candidate}
              size="sm"
              variant={method === candidate ? "default" : "outline"}
              onClick={() => setMethod(candidate)}
              aria-pressed={method === candidate}
            >
              {candidate}
            </Button>
          ))}
        </div>
      </div>

      {filtering && (
        <p className="text-sm text-muted-foreground" role="status">
          {visible.length} of {operations.length} operations match.
        </p>
      )}

      {groups.length === 0 ? (
        <Card>
          <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
            <SearchX className="h-8 w-8 text-muted-foreground" aria-hidden="true" />
            <p className="font-medium">No endpoints match “{query}”</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setQuery("");
                setMethod("ALL");
              }}
            >
              Clear filters
            </Button>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {groups.map(({ group, operations: groupOps }) => {
            const open = filtering || openGroups.has(group);
            return (
              <Card key={group} className="overflow-hidden">
                <button
                  type="button"
                  aria-expanded={open}
                  onClick={() => toggleGroup(group)}
                  className="flex w-full items-center justify-between gap-4 px-4 py-3 text-left transition-colors hover:bg-muted/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <span className="font-medium">{group}</span>
                  <span className="flex items-center gap-2 text-sm text-muted-foreground">
                    {groupOps.length} {groupOps.length === 1 ? "operation" : "operations"}
                    <ChevronDown className={cn("h-4 w-4 transition-transform", open && "rotate-180")} aria-hidden="true" />
                  </span>
                </button>
                {open && (
                  <div className="divide-y border-t">
                    {groupOps.map((operation) => {
                      const expanded = openOperation === operation.key;
                      return (
                        <div key={operation.key}>
                          <button
                            type="button"
                            aria-expanded={expanded}
                            onClick={() => setOpenOperation(expanded ? null : operation.key)}
                            className="flex w-full items-center gap-3 px-4 py-2.5 text-left transition-colors hover:bg-muted/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                          >
                            <MethodBadge method={operation.method} />
                            <span className="min-w-0 flex-1 truncate font-mono text-sm">{operation.path}</span>
                            <ChevronDown
                              className={cn("h-4 w-4 shrink-0 text-muted-foreground transition-transform", expanded && "rotate-180")}
                              aria-hidden="true"
                            />
                          </button>
                          {expanded && (
                            <OperationPanel
                              doc={doc}
                              operation={operation}
                              tokenOverride={tokenOverride}
                              feSecret={feSecret}
                            />
                          )}
                        </div>
                      );
                    })}
                  </div>
                )}
              </Card>
            );
          })}
        </div>
      )}
    </div>
  );
}
