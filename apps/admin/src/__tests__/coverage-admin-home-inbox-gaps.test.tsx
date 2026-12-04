import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { HomeInbox } from "@/modules/dashboard/home-inbox";

const actionCenterMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-merchant", () => ({ useActionCenter: actionCenterMock }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

beforeEach(() => {
  vi.clearAllMocks();
});

afterEach(() => {
  cleanup();
});

describe("home inbox gaps", () => {
  it("normalizes non-object actions into default items", () => {
    actionCenterMock.mockReturnValue({ data: ["raw-string", 42], isLoading: false, isError: false });
    render(<HomeInbox />);
    expect(screen.getAllByText("Action")).toHaveLength(2);
    expect(screen.getAllByText("Review this operational action.")).toHaveLength(2);
    expect(screen.getByRole("link", { name: /Open Action Center/ })).toHaveAttribute("href", "/action-center");
  });
});
