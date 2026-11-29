import "@testing-library/jest-dom/vitest";
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AccountReviews } from "@/components/account/AccountReviews";
import { type CustomerAdapter } from "@/services/customer";

function adapter(overrides: Partial<CustomerAdapter> = {}): CustomerAdapter {
  return {
    getLoyalty: vi.fn(async () => ({ balance_points: 0, state: "active" })),
    earnLoyalty: vi.fn(async () => ({})),
    redeemLoyalty: vi.fn(async () => ({})),
    submitReview: vi.fn(async () => ({ product_id: "prod-1", rating: 5, body: "Excellent quality.", status: "pending" })),
    ...overrides,
  } as CustomerAdapter;
}

function setSearch(search: string): void {
  window.history.pushState({}, "", search === "" ? "/account" : `/account${search}`);
}

describe("account reviews prefill from review-request links", () => {
  beforeEach(() => {
    setSearch("");
  });

  afterEach(() => {
    cleanup();
    setSearch("");
  });

  it("prefills product, order and line ids from the query and focuses the heading", () => {
    setSearch("?review_product=prod-1&review_order=order-1&review_line=line-1");
    render(<AccountReviews sessionToken="customer-token" adapter={adapter()} />);
    expect(screen.getByLabelText("Product ID")).toHaveValue("prod-1");
    expect(screen.getByLabelText("Order ID")).toHaveValue("order-1");
    expect(screen.getByLabelText("Order line ID")).toHaveValue("line-1");
    expect(screen.getByRole("heading", { name: "Reviews" })).toHaveFocus();
  });

  it("prefills only the params present and leaves the rest blank", () => {
    setSearch("?review_product=prod-9");
    render(<AccountReviews sessionToken="customer-token" adapter={adapter()} />);
    expect(screen.getByLabelText("Product ID")).toHaveValue("prod-9");
    expect(screen.getByLabelText("Order ID")).toHaveValue("");
    expect(screen.getByLabelText("Order line ID")).toHaveValue("");
    expect(screen.getByRole("heading", { name: "Reviews" })).toHaveFocus();
  });

  it("leaves the form blank and does not move focus without prefill params", () => {
    setSearch("");
    render(<AccountReviews sessionToken="customer-token" adapter={adapter()} />);
    expect(screen.getByLabelText("Product ID")).toHaveValue("");
    expect(screen.getByLabelText("Order ID")).toHaveValue("");
    expect(screen.getByLabelText("Order line ID")).toHaveValue("");
    expect(screen.getByRole("heading", { name: "Reviews" })).not.toHaveFocus();
  });

  it("never auto-submits from prefilled params", () => {
    const submitReview = vi.fn(async () => ({ product_id: "prod-1", rating: 5, body: "Excellent quality.", status: "pending" }));
    setSearch("?review_product=prod-1&review_order=order-1&review_line=line-1");
    render(<AccountReviews sessionToken="customer-token" adapter={adapter({ submitReview })} />);
    expect(screen.getByLabelText("Product ID")).toHaveValue("prod-1");
    expect(submitReview).not.toHaveBeenCalled();
  });

  it("ignores unrelated query params", () => {
    setSearch("?tab=orders&review_order=order-7");
    render(<AccountReviews sessionToken="customer-token" adapter={adapter()} />);
    expect(screen.getByLabelText("Product ID")).toHaveValue("");
    expect(screen.getByLabelText("Order ID")).toHaveValue("order-7");
    expect(screen.getByLabelText("Order line ID")).toHaveValue("");
  });

  it("shows the sign-in state without a form for signed-out visitors", () => {
    const submitReview = vi.fn(async () => ({ product_id: "prod-1", rating: 5, body: "Excellent quality.", status: "pending" }));
    setSearch("?review_product=prod-1&review_order=order-1&review_line=line-1");
    render(<AccountReviews sessionToken="" adapter={adapter({ submitReview })} />);
    expect(screen.getByText("Sign in to write a review.")).toBeInTheDocument();
    expect(screen.queryByLabelText("Product ID")).not.toBeInTheDocument();
    expect(submitReview).not.toHaveBeenCalled();
  });
});
