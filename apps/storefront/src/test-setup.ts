import "@testing-library/jest-dom/vitest";
import { cleanup } from "@testing-library/react";
import { afterEach, vi } from "vitest";

// T2: next/font/google loaders run at module scope and cannot execute in
// jsdom (they need the Next build-time loader). Any test importing the
// root layout (e.g. structured-data) fails collection with
// "Bodoni_Moda is not a function" without this stub. The stub mirrors the
// real loader shape: each loader returns the variable class name the
// layout applies to <html>.
vi.mock("next/font/google", () => {
  const loader =
    (family: string) =>
    () => ({
      className: `mock-font-${family}`,
      variable: `--font-${family}`,
      style: { fontFamily: `'${family}'` },
    });
  return {
    Bodoni_Moda: loader("bodoni-moda"),
    Source_Sans_3: loader("source-sans-3"),
    Nunito: loader("nunito"),
    Inter: loader("inter"),
    Playfair_Display: loader("playfair-display"),
    Cormorant_Garamond: loader("cormorant-garamond"),
    Source_Serif_4: loader("source-serif-4"),
    Barlow: loader("barlow"),
    Quicksand: loader("quicksand"),
    IBM_Plex_Sans: loader("ibm-plex-sans"),
  };
});

// Every test renders real components; without unmounting them between tests,
// timers (flash countdowns, wishlist polling) keep firing after the jsdom
// environment is torn down and surface as "window is not defined" in CI.
afterEach(() => {
  cleanup();
});
