import { defineConfig } from "vitest/config";
import react from "@vitejs/plugin-react";
import fs from "node:fs";
import path from "node:path";

// B1: the Community mirror excludes `src/plugins/gift-cards-pro/`, so
// `@/plugins/gift-cards-pro/*` must resolve to the Community-safe
// fallback there (`gift-cards-pro-fallback/`, same exports, no Pro
// behaviour). In trees that ship the Pro dir this alias points at it,
// exactly as the plain `@` alias would. (tsconfig `paths` carries the
// same fallback for `tsc` + the Next build; vitest does not read it.)
const proDir = path.resolve(import.meta.dirname, "./src/plugins/gift-cards-pro");
const proTarget = fs.existsSync(proDir)
  ? proDir
  : path.resolve(import.meta.dirname, "./src/plugins/gift-cards-pro-fallback");

export default defineConfig({
  plugins: [react()],
  test: {
    environment: "jsdom",
    include: ["src/__tests__/**/*.test.{ts,tsx}"],
    setupFiles: ["./src/test-setup.ts"],
    restoreMocks: true,
    coverage: {
      provider: "v8",
      reporter: ["text", "html", "json-summary"],
      reportsDirectory: "./coverage",
      include: ["src/**/*.{ts,tsx}"],
      exclude: ["src/**/*.test.{ts,tsx}", "src/**/__tests__/**", "src/**/*.d.ts"],
      thresholds: {
        statements: 75,
        branches: 66,
        functions: 74,
        lines: 80,
      },
    },
  },
  resolve: {
    alias: [
      { find: "@/plugins/gift-cards-pro", replacement: proTarget },
      { find: "@", replacement: path.resolve(import.meta.dirname, "./src") },
    ],
  },
});
