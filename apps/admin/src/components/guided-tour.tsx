"use client";

import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";
import { usePathname, useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { PAGE_TOURS, tourForPath, type TourStep } from "@/components/page-tours";

export type { TourStep } from "@/components/page-tours";
export {
  PAGE_TOURS,
  PAGE_TOUR_CATALOG,
  WELCOME_TOUR_ID,
  WELCOME_TOUR_STEPS,
  tourForPath,
} from "@/components/page-tours";
export type { PageTour } from "@/components/page-tours";

interface TourState {
  tourId: string | null;
  stepIndex: number;
  start: (tourId: string, steps: TourStep[]) => void;
  stop: (completed: boolean) => void;
  next: () => void;
  back: () => void;
}

const TourContext = createContext<TourState | null>(null);

const seenKey = (tourId: string) => `siro-tour-seen-${tourId}`;

export function hasSeenTour(tourId: string): boolean {
  try {
    return localStorage.getItem(seenKey(tourId)) === "1";
  } catch {
    return true;
  }
}

function markTourSeen(tourId: string) {
  try {
    localStorage.setItem(seenKey(tourId), "1");
  } catch {
    // private mode — tour simply won't auto-start
  }
}

const noopTour: TourState = {
  tourId: null,
  stepIndex: 0,
  start: () => undefined,
  stop: () => undefined,
  next: () => undefined,
  back: () => undefined,
};

export function useTour(): TourState {
  // No-op outside the provider so isolated component renders never crash.
  return useContext(TourContext) ?? noopTour;
}

function rectOf(selector: string): DOMRect | null {
  const element = document.querySelector(selector);
  if (!element) return null;
  const rect = element.getBoundingClientRect();
  if (rect.width === 0 && rect.height === 0) return null;
  return rect;
}

export function TourProvider({ children }: { children: React.ReactNode }) {
  const [tourId, setTourId] = useState<string | null>(null);
  const [steps, setSteps] = useState<TourStep[]>([]);
  const [stepIndex, setStepIndex] = useState(0);
  const [rect, setRect] = useState<DOMRect | null>(null);
  const router = useRouter();
  const pathname = usePathname();
  const waitTimer = useRef(0);
  // Index of the step currently being resolved. While a step polls for its
  // target, stepIndex still shows the previous step — Next must advance
  // past the resolving step, not re-resolve it forever.
  const resolvingIndex = useRef(0);

  const stop = useCallback(
    (completed: boolean) => {
      if (tourId && completed) markTourSeen(tourId);
      if (tourId && !completed) markTourSeen(tourId);
      window.clearTimeout(waitTimer.current);
      setTourId(null);
      setSteps([]);
      setStepIndex(0);
      setRect(null);
    },
    [tourId],
  );

  const resolve = useCallback(
    (index: number, list: TourStep[]) => {
      resolvingIndex.current = index;
      const step = list[index];
      if (!step) {
        stop(true);
        return;
      }
      const found = rectOf(step.target);
      if (found) {
        setStepIndex(index);
        setRect(found);
        const element = document.querySelector(step.target);
        if (element && typeof (element as HTMLElement).scrollIntoView === "function") {
          (element as HTMLElement).scrollIntoView({ block: "nearest", behavior: "smooth" });
        }
        return;
      }
      // Target not in the DOM yet: it may live on another route (navigate
      // once) or simply render after async data lands (page headers do).
      // Poll briefly before giving up on the step; only a target that never
      // appears is skipped, rather than stranding the user.
      const currentPath = window.location.pathname.replace(/^\/admin(?=\/|$)/, "") || "/";
      if (step.href && currentPath !== step.href) {
        router.push(step.href);
      }
      window.clearTimeout(waitTimer.current);
      let attempts = 0;
      const poll = () => {
        attempts += 1;
        const next = rectOf(step.target);
        if (next) {
          setStepIndex(index);
          setRect(next);
          return;
        }
        if (attempts < 24) waitTimer.current = window.setTimeout(poll, 250);
        else resolve(index + 1, list);
      };
      waitTimer.current = window.setTimeout(poll, 250);
    },
    [router, stop],
  );

  const start = useCallback(
    (id: string, list: TourStep[]) => {
      setTourId(id);
      setSteps(list);
      setStepIndex(0);
      setRect(null);
      window.setTimeout(() => resolve(0, list), 50);
    },
    [resolve],
  );

  const next = useCallback(() => {
    const from = Math.max(stepIndex, resolvingIndex.current);
    if (from + 1 >= steps.length) stop(true);
    else resolve(from + 1, steps);
  }, [stepIndex, steps, resolve, stop]);

  const back = useCallback(() => {
    const from = Math.max(stepIndex, resolvingIndex.current);
    if (from > 0) resolve(from - 1, steps);
  }, [stepIndex, steps, resolve]);

  // Re-anchor on route change while a tour is active — but never while a
  // different step is resolving: that step caused the navigation, and
  // re-resolving the previous step would navigate straight back.
  useEffect(() => {
    if (!tourId || steps.length === 0) return;
    if (resolvingIndex.current !== stepIndex) return;
    resolve(stepIndex, steps);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pathname]);

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape" && tourId) stop(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [tourId, stop]);

  const step = steps[stepIndex] ?? null;
  const last = stepIndex === steps.length - 1;
  const viewportWidth = typeof window === "undefined" ? 1280 : window.innerWidth;
  const viewportHeight = typeof window === "undefined" ? 800 : window.innerHeight;
  const popoverWidth = Math.min(320, viewportWidth - 32);
  const popoverHeight = 280;
  const tallTarget = rect !== null && rect.height > viewportHeight * 0.6;
  const popoverTop = rect === null ? 16 : Math.max(16, Math.min(
    tallTarget ? 16 : (rect.bottom + 16 + popoverHeight <= viewportHeight ? rect.bottom + 16 : (rect.top - popoverHeight - 16 >= 0 ? rect.top - popoverHeight - 16 : 16)),
    viewportHeight - popoverHeight - 16,
  ));
  const popoverLeft = rect === null ? 16 : Math.max(16, Math.min(
    tallTarget && rect.right + 16 + popoverWidth <= viewportWidth ? rect.right + 16 : rect.left,
    viewportWidth - popoverWidth - 16,
  ));

  return (
    <TourContext.Provider value={{ tourId, stepIndex, start, stop, next, back }}>
      {children}
      {tourId && step && rect && (
        <div className="fixed inset-0 z-[90]" role="dialog" aria-modal="true" aria-label={step.title}>
          <div className="absolute inset-0 bg-black/55" onClick={() => stop(false)} />
          <div
            className="absolute rounded-lg ring-4 ring-primary transition-all duration-200"
            style={{ top: rect.top - 6, left: rect.left - 6, width: rect.width + 12, height: rect.height + 12, pointerEvents: "none" }}
          />
          <div
            className="absolute max-h-[calc(100vh-2rem)] w-80 max-w-[calc(100vw-2rem)] overflow-y-auto rounded-lg border bg-popover p-4 shadow-xl"
            style={{ top: popoverTop, left: popoverLeft }}
          >
            <p className="text-xs font-medium text-muted-foreground">
              Step {stepIndex + 1} of {steps.length}
            </p>
            <h2 className="mt-1 font-semibold">{step.title}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{step.body}</p>
            <div className="mt-3 flex items-center justify-between gap-2">
              <Button variant="ghost" size="sm" onClick={() => stop(false)}>
                Skip tour
              </Button>
              <div className="flex gap-2">
                {stepIndex > 0 && (
                  <Button variant="outline" size="sm" onClick={back}>
                    Back
                  </Button>
                )}
                <Button size="sm" onClick={next} autoFocus>
                  {last ? "Finish" : "Next"}
                </Button>
              </div>
            </div>
          </div>
        </div>
      )}
    </TourContext.Provider>
  );
}

const PENDING_TOUR_KEY = "siro-tour-pending";

/**
 * Ask for a page tour to start on arrival (Help page "Start tour" buttons).
 * The flag survives the navigation; PageTourAutoStart consumes it and
 * starts the tour even if it was already seen.
 */
export function requestTour(tourId: string): void {
  try {
    sessionStorage.setItem(PENDING_TOUR_KEY, tourId);
  } catch {
    // private mode — the page tour simply won't auto-start
  }
}

function consumePendingTour(): string | null {
  try {
    const pending = sessionStorage.getItem(PENDING_TOUR_KEY);
    if (pending) sessionStorage.removeItem(PENDING_TOUR_KEY);
    return pending;
  } catch {
    return null;
  }
}

export function PageTourAutoStart(): null {
  const pathname = usePathname() || "/";
  const tour = useTour();
  const tourRef = useRef(tour);
  tourRef.current = tour;
  const started = useRef("");
  // Depend on pathname only: the tour context value changes identity on
  // every provider render, and dashboard pages re-render while data loads.
  // With `tour` in the deps, the cleanup kept clearing the 800ms timer
  // after `started` was already marked, so the tour never opened.
  useEffect(() => {
    // Auto-start only curated page tours. The generic fallback tour stays
    // available from global search; auto-starting it gave every page (and
    // every order detail, whose id is in the path) its own popover.
    const clean = pathname.replace(/^\/admin(?=\/|$)/, "") || "/";
    if (!(clean in PAGE_TOURS)) return;
    const pageTour = tourForPath(pathname);
    const pending = consumePendingTour();
    const forced = pending === pageTour.id;
    if (!forced && (started.current === pageTour.id || hasSeenTour(pageTour.id))) return;
    if (tourRef.current.tourId !== null) return;
    const timer = window.setTimeout(() => {
      if (tourRef.current.tourId !== null) return;
      started.current = pageTour.id;
      tourRef.current.start(pageTour.id, pageTour.steps);
    }, 800);
    return () => window.clearTimeout(timer);
  }, [pathname]);
  return null;
}
