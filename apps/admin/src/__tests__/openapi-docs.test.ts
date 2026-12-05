import { describe, expect, it } from "vitest";
import {
  buildRequestPath,
  curlCommand,
  groupForPath,
  groupOperations,
  listOperations,
  schemaExample,
  searchOperations,
  type OpenApiDoc,
} from "@/lib/openapi";

const DOC: OpenApiDoc = {
  openapi: "3.0.0",
  info: { title: "SiroCommerce API", version: "0.3.10.16" },
  paths: {
    "/api/v2/admin/orders/{id}": {
      get: {
        summary: "Get order",
        parameters: [{ name: "id", in: "path", required: true, schema: { type: "string" } }],
        responses: { "200": { $ref: "#/components/responses/Success" } },
        security: [{ bearerAuth: [], feSharedSecret: [] }],
      },
      post: {
        summary: "Refund order",
        parameters: [{ name: "id", in: "path", required: true, schema: { type: "string" } }],
        requestBody: {
          required: true,
          content: { "application/json": { schema: { $ref: "#/components/schemas/RefundRequest" } } },
        },
        responses: { "200": { description: "OK" } },
        security: [{ bearerAuth: [] }],
      },
    },
    "/api/products": {
      get: {
        summary: "List products",
        parameters: [{ name: "q", in: "query", schema: { type: "string" } }],
        responses: { "200": { description: "OK" } },
      },
    },
    "/api/ext/siro/gift-cards/balance": {
      get: { summary: "Gift card balance", responses: { "200": { description: "OK" } } },
    },
  },
  components: {
    responses: { Success: { description: "Successful response" } },
    schemas: {
      RefundRequest: {
        type: "object",
        required: ["amount_minor"],
        properties: {
          amount_minor: { type: "integer" },
          reason: { type: "string", enum: ["customer", "fraud"] },
          notify: { type: "boolean", default: true },
          lines: { type: "array", items: { type: "object", properties: { sku: { type: "string" } } } },
        },
      },
    },
  },
};

describe("groupForPath", () => {
  it("groups admin, extension and storefront surfaces", () => {
    expect(groupForPath("/api/v2/admin/orders/{id}")).toBe("Admin · orders");
    expect(groupForPath("/api/ext/siro/gift-cards/balance")).toBe("Extension · gift-cards");
    expect(groupForPath("/api/products")).toBe("products");
    expect(groupForPath("/api/account/addresses")).toBe("account");
  });
});

describe("listOperations", () => {
  it("flattens paths into operations with resolved response descriptions", () => {
    const operations = listOperations(DOC);
    expect(operations).toHaveLength(4);
    const getOrder = operations.find((op) => op.key === "GET /api/v2/admin/orders/{id}");
    expect(getOrder?.group).toBe("Admin · orders");
    expect(getOrder?.responses).toEqual([{ status: "200", description: "Successful response" }]);
    expect(getOrder?.security).toEqual(["bearerAuth", "feSharedSecret"]);
    const refund = operations.find((op) => op.method === "POST");
    expect(refund?.requestBodyRequired).toBe(true);
    expect(refund?.requestBodySchema?.$ref).toBe("#/components/schemas/RefundRequest");
  });

  it("groups and searches operations", () => {
    const operations = listOperations(DOC);
    expect(groupOperations(operations).map((entry) => entry.group)).toEqual([
      "Admin · orders",
      "Extension · gift-cards",
      "products",
    ]);
    expect(searchOperations(operations, "gift", "ALL")).toHaveLength(1);
    expect(searchOperations(operations, "orders", "POST")).toHaveLength(1);
    expect(searchOperations(operations, "orders", "DELETE")).toHaveLength(0);
  });
});

describe("schemaExample", () => {
  it("prefills defaults, enums and nested structures", () => {
    expect(schemaExample(DOC, { $ref: "#/components/schemas/RefundRequest" })).toEqual({
      amount_minor: 0,
      reason: "customer",
      notify: true,
      lines: [{ sku: "" }],
    });
  });
});

describe("buildRequestPath and curlCommand", () => {
  it("substitutes path params and appends query params", () => {
    const operations = listOperations(DOC);
    const getOrder = operations.find((op) => op.key.startsWith("GET /api/v2"))!;
    expect(buildRequestPath(getOrder.path, { id: "SC 1" }, getOrder.parameters)).toBe(
      "/api/v2/admin/orders/SC%201",
    );
    const list = operations.find((op) => op.path === "/api/products")!;
    expect(buildRequestPath(list.path, { q: "tea pot" }, list.parameters)).toBe("/api/products?q=tea+pot");
  });

  it("renders a copyable curl command", () => {
    const curl = curlCommand({
      baseUrl: "http://127.0.0.1:8096/",
      method: "POST",
      path: "/api/v2/admin/orders/SC-1",
      headers: { Authorization: "Bearer token", "Content-Type": "application/json" },
      body: '{"amount_minor":100}',
    });
    expect(curl).toContain("curl -X POST 'http://127.0.0.1:8096/api/v2/admin/orders/SC-1'");
    expect(curl).toContain("-H 'Authorization: Bearer token'");
    expect(curl).toContain("-d '{\"amount_minor\":100}'");
  });
});
