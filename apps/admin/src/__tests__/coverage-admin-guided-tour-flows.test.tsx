import "@testing-library/jest-dom/vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TourProvider, hasSeenTour, useTour, type TourStep } from "@/components/guided-tour";

const pushMock = vi.hoisted(() => vi.fn());
const pathnameValue = vi.hoisted(() => ({ value: "/" }));
vi.mock("next/navigation", () => ({
  usePathname: () => pathnameValue.value,
  useRouter: () => ({ push: pushMock }),
}));

const twoSteps: TourStep[] = [
  { target: '[data-tour="sidebar"]', title: "Step one", body: "first" },
  { target: '[data-tour="global-search"]', title: "Step two", body: "second" },
];

function Starter({ steps }: { steps: TourStep[] }) {
  const tour = useTour();
  return <button onClick={() => tour.start("test-tour", steps)}>Start</button>;
}

function NoopProbe() {
  const tour = useTour();
  return (
    <button
      onClick={() => {
        tour.start("x", []);
        tour.stop(true);
        tour.next();
        tour.back();
      }}
    >
      noop
    </button>
  );
}

beforeEach(() => {
  localStorage.clear();
  pathnameValue.value = "/";
  pushMock.mockClear();
  // jsdom reports 0x0 rects, which the tour treats as a missing target —
  // give every element a real rect like the existing tour tests.
  Element.prototype.getBoundingClientRect = () =>
    ({ top: 100, left: 100, width: 200, height: 40, bottom: 140, right: 300, x: 100, y: 100, toJSON: () => ({}) }) as DOMRect;
  HTMLElement.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
  cleanup();
  document.querySelector('[data-tour="ghost"]')?.remove();
  vi.unstubAllGlobals();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

async function startTour(steps: TourStep[] = twoSteps) {
  render(
    <TourProvider>
      <div data-tour="sidebar">nav</div>
      <div data-tour="global-search">search</div>
      <Starter steps={steps} />
    </TourProvider>,
  );
  await act(async () => {
    screen.getByText("Start").click();
    await new Promise((resolve) => setTimeout(resolve, 120));
  });
}

describe("guided tour no-op context", () => {
  it("runs the no-op tour methods outside a provider without crashing", () => {
    render(<NoopProbe />);
    fireEvent.click(screen.getByText("noop"));
    expect(screen.getByText("noop")).toBeInTheDocument();
  });
});

describe("hasSeenTour", () => {
  it("reports seen when localStorage throws", () => {
    vi.stubGlobal("localStorage", {
      getItem: () => {
        throw new Error("denied");
      },
      setItem: vi.fn(),
      removeItem: vi.fn(),
      clear: vi.fn(),
    });
    expect(hasSeenTour("any-tour")).toBe(true);
  });
});

describe("guided tour step navigation", () => {
  it("goes back to the previous step", async () => {
    await startTour();
    expect(await screen.findByText("Step one")).toBeVisible();
    await act(async () => {
      screen.getByText("Next").click();
      await new Promise((resolve) => setTimeout(resolve, 60));
    });
    expect(await screen.findByText("Step two")).toBeVisible();
    await act(async () => {
      screen.getByText("Back").click();
      await new Promise((resolve) => setTimeout(resolve, 60));
    });
    expect(await screen.findByText("Step one")).toBeVisible();
  });

  it("scrolls the resolved target into view", async () => {
    await startTour();
    expect(await screen.findByText("Step one")).toBeVisible();
    expect(HTMLElement.prototype.scrollIntoView).toHaveBeenCalled();
  });

  it("closes on Escape", async () => {
    await startTour();
    expect(await screen.findByText("Step one")).toBeVisible();
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("closes when the backdrop is clicked", async () => {
    await startTour();
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(dialog.children[0]);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("closes when Skip tour is clicked", async () => {
    await startTour();
    expect(await screen.findByText("Step one")).toBeVisible();
    fireEvent.click(screen.getByText("Skip tour"));
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("re-anchors the current step when the pathname changes", async () => {
    const renderTree = () => (
      <TourProvider>
        <div data-tour="sidebar">nav</div>
        <div data-tour="global-search">search</div>
        <Starter steps={twoSteps} />
      </TourProvider>
    );
    const { rerender } = render(renderTree());
    await act(async () => {
      screen.getByText("Start").click();
      await new Promise((resolve) => setTimeout(resolve, 120));
    });
    expect(await screen.findByText("Step one")).toBeVisible();
    const callsBefore = (HTMLElement.prototype.scrollIntoView as unknown as { mock: { calls: unknown[] } }).mock.calls.length;
    expect(callsBefore).toBeGreaterThan(0);
    pathnameValue.value = "/orders";
    rerender(renderTree());
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 60));
    });
    expect(screen.getByText("Step one")).toBeVisible();
    // The route-change effect re-resolved the current step, scrolling again.
    expect((HTMLElement.prototype.scrollIntoView as unknown as { mock: { calls: unknown[] } }).mock.calls.length).toBeGreaterThan(callsBefore);
  });
});

describe("guided tour cross-route polling", () => {
  const ghostSteps: TourStep[] = [
    { target: '[data-tour="ghost"]', title: "Ghost step", body: "appears later", href: "/orders" },
    { target: '[data-tour="sidebar"]', title: "Sidebar step", body: "after ghost" },
  ];

  it("navigates and resolves the step once its target appears", async () => {
    vi.useFakeTimers();
    render(
      <TourProvider>
        <div data-tour="sidebar">nav</div>
        <Starter steps={ghostSteps} />
      </TourProvider>,
    );
    fireEvent.click(screen.getByText("Start"));
    await act(async () => {
      vi.advanceTimersByTime(60);
    });
    expect(pushMock).toHaveBeenCalledWith("/orders");
    await act(async () => {
      vi.advanceTimersByTime(300);
    });
    const ghost = document.createElement("div");
    ghost.setAttribute("data-tour", "ghost");
    ghost.textContent = "ghost";
    document.body.appendChild(ghost);
    await act(async () => {
      vi.advanceTimersByTime(200);
    });
    expect(screen.getByText("Ghost step")).toBeVisible();
  });

  it("skips to the next step after the poll is exhausted", async () => {
    vi.useFakeTimers();
    render(
      <TourProvider>
        <div data-tour="sidebar">nav</div>
        <Starter steps={ghostSteps} />
      </TourProvider>,
    );
    fireEvent.click(screen.getByText("Start"));
    await act(async () => {
      vi.advanceTimersByTime(60);
    });
    expect(pushMock).toHaveBeenCalledWith("/orders");
    await act(async () => {
      vi.advanceTimersByTime(6100);
    });
    expect(screen.getByText("Sidebar step")).toBeVisible();
    expect(screen.queryByText("Ghost step")).toBeNull();
  });
});
