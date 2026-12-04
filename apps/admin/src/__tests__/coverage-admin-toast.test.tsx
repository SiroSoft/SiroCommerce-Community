import "@testing-library/jest-dom/vitest";
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useToast, toast } from "@/hooks/use-toast";

beforeEach(() => {
  vi.clearAllMocks();
});

afterEach(() => {
  vi.useRealTimers();
});

describe("useToast plumbing", () => {
  it("collects toasts, dismisses them and auto-dismisses default variants", async () => {
    vi.useFakeTimers();
    const { result, unmount } = renderHook(() => useToast());
    act(() => { toast({ title: "Hello", description: "World" }); });
    expect(result.current.toasts).toHaveLength(1);
    expect(result.current.toasts[0]?.title).toBe("Hello");
    const id = result.current.toasts[0]?.id ?? "";
    act(() => { result.current.dismiss(id); });
    expect(result.current.toasts).toHaveLength(0);

    act(() => { toast({ title: "Auto", variant: "success" }); });
    expect(result.current.toasts).toHaveLength(1);
    act(() => { vi.advanceTimersByTime(5000); });
    expect(result.current.toasts).toHaveLength(0);

    act(() => { toast({ title: "Sticky", variant: "destructive" }); });
    expect(result.current.toasts).toHaveLength(1);
    act(() => { vi.advanceTimersByTime(5000); });
    expect(result.current.toasts).toHaveLength(1);

    act(() => { window.dispatchEvent(new CustomEvent("app:toast", { detail: { title: "Event toast" } })); });
    expect(result.current.toasts).toHaveLength(2);
    unmount();
  });

  it("removes its listener on unmount", () => {
    const { result, unmount } = renderHook(() => useToast());
    unmount();
    act(() => { toast({ title: "After unmount" }); });
    expect(result.current.toasts).toHaveLength(0);
  });
});
