import type { CSSProperties } from "react";
import type { StorefrontTheme } from "./types";
import { resolveWebfontStack } from "./webfont-stacks";

export type ThemeStyle = CSSProperties & Record<`--theme-${string}`, string>;
/* "round" lg was 999px: harmless only while the theme cascade was broken
   (it never applied). --radius-lg is consumed ONLY by large surfaces —
   hero, story media, trust band, detail image, empty state, banner cards,
   USP list — and 999px turns every one of them into an ellipse that clips
   its content (proven live on fnb's hero). "Round" means generously
   rounded corners here; pill controls hardcode 999px where they want it. */
const radiusValues = { sharp: ["2px", "4px", "8px"], soft: ["3px", "8px", "16px"], round: ["6px", "14px", "28px"] } as const;
/* CTA radius follows the shape token: a sharp theme (Atelier Noir) must not
   render pill CTAs, a round theme keeps the pill. */
const buttonRadiusValues = { sharp: "4px", soft: "999px", round: "999px" } as const;

export function themeCss(theme: StorefrontTheme): ThemeStyle {
  const colors = theme.tokens.colors;
  const radius = radiusValues[theme.tokens.shape.radius];
  const color = (name: string) => colors[name] ?? "#000000";
  const type = theme.tokens.typography;
  const style: ThemeStyle = { "--theme-ink": color("ink"), "--theme-muted": color("muted"), "--theme-paper": color("paper"), "--theme-surface": color("surface"), "--theme-accent": color("accent"), "--theme-accent-dark": color("accent_dark"), "--theme-success": color("success"), "--theme-danger": color("danger"), "--theme-content-width": "1380px", "--theme-reading-width": "760px", "--theme-radius-sm": radius[0], "--theme-radius-md": radius[1], "--theme-radius-lg": radius[2], "--theme-radius-button": buttonRadiusValues[theme.tokens.shape.radius] };
  // T2: stacks naming a self-hosted webfont resolve to the next/font
  // variable first (loaded in ./fonts.ts); unknown families pass through.
  if (type.display_stack) style["--theme-font-display"] = resolveWebfontStack(type.display_stack);
  if (type.body_stack) style["--theme-font-body"] = resolveWebfontStack(type.body_stack);
  if (typeof type.base_size === "number") style["--theme-font-size"] = `${type.base_size}px`;
  return style;
}
