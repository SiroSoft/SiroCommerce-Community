export const API_URL = (process.env.NEXT_PUBLIC_API_URL || "http://localhost:8090").trim();
export const APP_NAME = process.env.NEXT_PUBLIC_APP_NAME || "Siro Admin";
// Must match `basePath` in next.config.ts. Plain <img> / <link> asset URLs
// do NOT get the prefix automatically — and next/image doesn't either for
// SVGs, which it serves unoptimized with the src as-is — so every public
// asset referenced by URL must carry it, or it 404s (e.g. /logo.svg).
export const BASE_PATH = "/admin";
export const LOGO_SRC = `${BASE_PATH}/logo.svg`;
export const FAVICON_SRC = `${BASE_PATH}/favicon.svg`;
export const APP_VERSION = "1.0.1";
export const CORE_VERSION = "1.0.6";
export const DEMO_EMAIL =
  (process.env.NEXT_PUBLIC_DEMO_EMAIL || "demo@skeleton.sirophp.com").toLowerCase();

export const STORAGE_KEYS = {
  ACCESS_TOKEN: "siro_access_token",
  REFRESH_TOKEN: "siro_refresh_token",
  USER: "siro_user",
} as const;

export const ROLES = {
  ADMIN: "admin",
  EDITOR: "editor",
  VIEWER: "viewer",
} as const;

export const STATUS = {
  ACTIVE: "active",
  INACTIVE: "inactive",
  SUSPENDED: "suspended",
} as const;
