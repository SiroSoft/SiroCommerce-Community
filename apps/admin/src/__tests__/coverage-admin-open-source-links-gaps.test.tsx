import "@testing-library/jest-dom/vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { OpenSourceLinks } from "@/components/open-source-links";

beforeEach(() => {
  vi.clearAllMocks();
  Object.assign(navigator, { clipboard: { writeText: vi.fn().mockResolvedValue(undefined) } });
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("open source links gaps", () => {
  it("copies the composer command and resets the copied state after 2s", async () => {
    vi.useFakeTimers();
    render(<I18nProvider><OpenSourceLinks /></I18nProvider>);
    const copyButton = screen.getByRole("button", { name: "Copy composer command" });
    fireEvent.click(copyButton);
    expect(navigator.clipboard.writeText).toHaveBeenCalledWith("composer create-project sirosoft/api my-app");
    expect(screen.getByText("composer create-project sirosoft/api my-app")).toBeVisible();
    act(() => {
      vi.advanceTimersByTime(2000);
    });
    expect(copyButton.querySelector("svg")).not.toBeNull();
  });

  it("stays quiet when the clipboard write fails", async () => {
    (navigator.clipboard.writeText as unknown as ReturnType<typeof vi.fn>).mockRejectedValueOnce(new Error("denied"));
    render(<I18nProvider><OpenSourceLinks /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Copy composer command" }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.getByRole("button", { name: "Copy composer command" })).toBeVisible();
  });
});
