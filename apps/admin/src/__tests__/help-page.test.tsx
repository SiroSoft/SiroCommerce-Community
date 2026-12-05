import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

const push = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push }),
  usePathname: () => "/help",
}));

import HelpPage from "@/app/(dashboard)/help/page";

afterEach(() => {
  cleanup();
  push.mockClear();
  sessionStorage.clear();
});

describe("HelpPage", () => {
  it("renders getting started, module guides, FAQ and shortcuts", () => {
    render(<HelpPage />);
    expect(screen.getByRole("heading", { name: "Help center" })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Getting started" })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Module guides" })).toBeInTheDocument();
    expect(screen.getAllByText("Orders").length).toBeGreaterThan(0);
    expect(screen.getByText("Theme builder")).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Frequently asked questions" })).toBeInTheDocument();
    expect(screen.getByText("Keyboard shortcuts")).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: /API reference/ }).length).toBeGreaterThan(0);
  }, 30_000);

  it("filters guides by search and shows an empty state", () => {
    render(<HelpPage />);
    const input = screen.getByLabelText("Search help guides");
    fireEvent.change(input, { target: { value: "refund" } });
    expect(screen.getByText("How do I refund an order?")).toBeInTheDocument();
    fireEvent.change(input, { target: { value: "zzz-no-match" } });
    expect(screen.getByText(/No guides match/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Clear search" }));
    expect(screen.getAllByText("Orders").length).toBeGreaterThan(0);
  });

  it("starts a module tour on arrival via the pending-tour flag", () => {
    render(<HelpPage />);
    const buttons = screen.getAllByRole("button", { name: /Start tour/ });
    expect(buttons.length).toBeGreaterThan(20);
    fireEvent.click(buttons[0]);
    expect(sessionStorage.getItem("siro-tour-pending")).toBeTruthy();
    expect(push).toHaveBeenCalledTimes(1);
  });
});
