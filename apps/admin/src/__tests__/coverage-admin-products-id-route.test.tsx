import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

const detailMock = vi.hoisted(() => vi.fn());
vi.mock("@/modules/products/product-detail", () => ({ ProductDetail: detailMock }));

import ProductDetailRoute, { dynamicParams } from "@/app/(dashboard)/products/[id]/page";

describe("product detail route", () => {
  it("awaits the route params and renders the detail with a numeric id", async () => {
    expect(dynamicParams).toBe(true);
    detailMock.mockImplementation(({ id }: { id: number }) => <div>Product {id}</div>);
    const element = await ProductDetailRoute({ params: Promise.resolve({ id: "42" }) });
    render(element);
    expect(screen.getByText("Product 42")).toBeVisible();
    expect(detailMock).toHaveBeenCalledWith({ id: "42" }, undefined);
  });
});
