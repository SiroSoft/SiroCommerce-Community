// Pure helpers for the API reference page. The explorer renders the
// backend's own openapi.json (637 paths / 749 operations at time of
// writing) — nothing here hardcodes endpoints, so the page can never
// drift from the deployed contract.

export interface OpenApiParameter {
  name: string;
  in: "path" | "query" | "header" | "cookie";
  required?: boolean;
  description?: string;
  schema?: JsonSchema;
}

export interface JsonSchema {
  $ref?: string;
  type?: string;
  format?: string;
  description?: string;
  default?: unknown;
  enum?: unknown[];
  example?: unknown;
  properties?: Record<string, JsonSchema>;
  required?: string[];
  items?: JsonSchema;
  additionalProperties?: boolean | JsonSchema;
  allOf?: JsonSchema[];
  oneOf?: JsonSchema[];
  anyOf?: JsonSchema[];
  nullable?: boolean;
}

export interface OpenApiOperation {
  /** Stable key: "GET /api/orders/{id}". */
  key: string;
  method: string;
  path: string;
  summary: string;
  group: string;
  parameters: OpenApiParameter[];
  requestBodySchema: JsonSchema | null;
  requestBodyRequired: boolean;
  responses: { status: string; description: string }[];
  /** Security scheme names, e.g. ["bearerAuth", "feSharedSecret"]. */
  security: string[];
}

export interface OpenApiDoc {
  openapi?: string;
  info?: { title?: string; version?: string; description?: string };
  paths?: Record<string, Record<string, Record<string, unknown>>>;
  components?: {
    schemas?: Record<string, JsonSchema>;
    responses?: Record<string, { description?: string }>;
    securitySchemes?: Record<string, { type?: string; scheme?: string; name?: string; in?: string }>;
  };
}

const METHODS = ["get", "post", "put", "patch", "delete"] as const;

/**
 * Group label for an operation. Extension and admin surfaces group two
 * levels deep (Admin · orders, Extension · gift-cards); storefront and
 * account surfaces group by their first segment.
 */
export function groupForPath(path: string): string {
  const segments = path.split("/").filter((segment) => segment && !segment.startsWith("{"));
  if (segments[0] === "api") segments.shift();
  if (segments[0] === "v1" || segments[0] === "v2") segments.shift();
  if (segments[0] === "ext" && segments.length >= 3) return `Extension · ${segments[2]}`;
  if (segments[0] === "admin" && segments.length >= 2) return `Admin · ${segments[1]}`;
  return segments[0] ?? "root";
}

export function listOperations(doc: OpenApiDoc): OpenApiOperation[] {
  const operations: OpenApiOperation[] = [];
  for (const [path, byMethod] of Object.entries(doc.paths ?? {})) {
    for (const method of METHODS) {
      const raw = byMethod[method];
      if (!raw) continue;
      const parameters = Array.isArray(raw.parameters)
        ? (raw.parameters as OpenApiParameter[]).filter((param) => param && param.name && param.in)
        : [];
      const requestBody = raw.requestBody as
        | { required?: boolean; content?: Record<string, { schema?: JsonSchema }> }
        | undefined;
      const bodySchema =
        requestBody?.content?.["application/json"]?.schema ??
        Object.values(requestBody?.content ?? {})[0]?.schema ??
        null;
      const responses = Object.entries((raw.responses as Record<string, { description?: string; $ref?: string }>) ?? {}).map(
        ([status, response]) => ({
          status,
          description:
            response?.description ??
            (response?.$ref ? (resolveRef(doc, response.$ref) as { description?: string })?.description : undefined) ??
            "",
        }),
      );
      const security = Array.isArray(raw.security)
        ? (raw.security as Record<string, unknown>[]).flatMap((entry) => Object.keys(entry))
        : [];
      operations.push({
        key: `${method.toUpperCase()} ${path}`,
        method: method.toUpperCase(),
        path,
        summary: typeof raw.summary === "string" ? raw.summary : `${method.toUpperCase()} ${path}`,
        group: groupForPath(path),
        parameters,
        requestBodySchema: bodySchema,
        requestBodyRequired: Boolean(requestBody?.required),
        responses,
        security: [...new Set(security)],
      });
    }
  }
  return operations.sort((a, b) => a.path.localeCompare(b.path) || a.method.localeCompare(b.method));
}

export function groupOperations(
  operations: readonly OpenApiOperation[],
): { group: string; operations: OpenApiOperation[] }[] {
  const groups = new Map<string, OpenApiOperation[]>();
  for (const operation of operations) {
    const list = groups.get(operation.group) ?? [];
    list.push(operation);
    groups.set(operation.group, list);
  }
  return [...groups.entries()]
    .map(([group, ops]) => ({ group, operations: ops }))
    .sort((a, b) => a.group.localeCompare(b.group));
}

export function searchOperations(
  operations: readonly OpenApiOperation[],
  query: string,
  method: string,
): OpenApiOperation[] {
  const words = query.toLowerCase().split(/\s+/).filter(Boolean);
  return operations.filter((operation) => {
    if (method !== "ALL" && operation.method !== method) return false;
    if (words.length === 0) return true;
    const haystack = `${operation.method} ${operation.path} ${operation.group} ${operation.summary}`.toLowerCase();
    return words.every((word) => haystack.includes(word));
  });
}

export function resolveRef(doc: OpenApiDoc, ref: string): unknown {
  if (!ref.startsWith("#/")) return null;
  let node: unknown = doc;
  for (const part of ref.slice(2).split("/")) {
    if (node === null || typeof node !== "object") return null;
    node = (node as Record<string, unknown>)[part.replace(/~1/g, "/").replace(/~0/g, "~")];
  }
  return node ?? null;
}

function deref(doc: OpenApiDoc, schema: JsonSchema | undefined): JsonSchema {
  if (!schema) return {};
  if (schema.$ref) return (resolveRef(doc, schema.$ref) as JsonSchema) ?? {};
  return schema;
}

/**
 * Generate an editable example payload from a schema: defaults and enums
 * win, required object fields are always present, optional fields are
 * included so operators can see what the endpoint accepts.
 */
export function schemaExample(doc: OpenApiDoc, schema: JsonSchema | null, depth = 0): unknown {
  if (!schema || depth > 6) return null;
  const resolved = deref(doc, schema);
  if (resolved.example !== undefined) return resolved.example;
  if (resolved.default !== undefined) return resolved.default;
  if (resolved.enum && resolved.enum.length > 0) return resolved.enum[0];
  const composite = resolved.allOf ?? resolved.oneOf ?? resolved.anyOf;
  if (composite && composite.length > 0) {
    if (resolved.allOf) {
      const merged: Record<string, unknown> = {};
      for (const part of composite) {
        const value = schemaExample(doc, part, depth + 1);
        if (value && typeof value === "object" && !Array.isArray(value)) Object.assign(merged, value);
      }
      return merged;
    }
    return schemaExample(doc, composite[0], depth + 1);
  }
  switch (resolved.type) {
    case "object": {
      const out: Record<string, unknown> = {};
      for (const [name, property] of Object.entries(resolved.properties ?? {})) {
        out[name] = schemaExample(doc, property, depth + 1);
      }
      return out;
    }
    case "array":
      return [schemaExample(doc, resolved.items ?? {}, depth + 1)];
    case "integer":
    case "number":
      return 0;
    case "boolean":
      return false;
    case "string":
      if (resolved.format === "email") return "user@example.com";
      if (resolved.format === "date-time") return new Date(0).toISOString();
      if (resolved.format === "date") return "2026-01-01";
      if (resolved.format === "uuid") return "00000000-0000-4000-8000-000000000000";
      return "";
    default:
      return resolved.properties ? schemaExample(doc, { ...resolved, type: "object" }, depth + 1) : null;
  }
}

/** Human-readable one-line type for parameter/schema tables. */
export function schemaTypeLabel(doc: OpenApiDoc, schema: JsonSchema | undefined): string {
  if (!schema) return "—";
  if (schema.$ref) return schema.$ref.split("/").pop() ?? "object";
  const resolved = deref(doc, schema);
  if (resolved.enum) return `enum (${resolved.enum.map(String).join(" | ")})`;
  if (resolved.type === "array") return `${schemaTypeLabel(doc, resolved.items)}[]`;
  return resolved.format ? `${resolved.type ?? "value"} (${resolved.format})` : (resolved.type ?? "value");
}

export function buildRequestPath(
  path: string,
  values: Record<string, string>,
  parameters: readonly OpenApiParameter[],
): string {
  let result = path;
  for (const param of parameters) {
    if (param.in === "path") {
      result = result.replace(`{${param.name}}`, encodeURIComponent(values[param.name] ?? `{${param.name}}`));
    }
  }
  const query = new URLSearchParams();
  for (const param of parameters) {
    if (param.in === "query" && values[param.name]) query.set(param.name, values[param.name]);
  }
  const suffix = query.toString();
  return suffix ? `${result}?${suffix}` : result;
}

export function curlCommand(input: {
  baseUrl: string;
  method: string;
  path: string;
  headers: Record<string, string>;
  body?: string;
}): string {
  const lines = [`curl -X ${input.method} '${input.baseUrl.replace(/\/$/, "")}${input.path}'`];
  for (const [name, value] of Object.entries(input.headers)) {
    lines.push(`  -H '${name}: ${value}'`);
  }
  if (input.body) lines.push(`  -d '${input.body.replace(/'/g, "'\\''")}'`);
  return lines.join(" \\\n");
}
