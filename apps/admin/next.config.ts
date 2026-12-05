import type { NextConfig } from "next";

// Next's dev server and React refresh require eval. Production builds do not,
// so eval is scoped to development only. Inline scripts are still allowed in
// production until the app is migrated to nonce-based hydration scripts.
const isDevelopment = process.env.NODE_ENV !== "production";

const scriptSrc = [
  "'self'",
  "'unsafe-inline'",
  ...(isDevelopment ? ["'unsafe-eval'"] : []),
  "https://challenges.cloudflare.com",
  "https://static.cloudflareinsights.com",
];

// The operator-configured API origin must be connectable in production too:
// an http:// API (staging/LAN/self-hosted) is otherwise blocked by
// `connect-src 'self' https:` and login fails with an opaque "Failed to fetch".
const apiOrigin = (() => {
  try {
    return process.env.NEXT_PUBLIC_API_URL ? new URL(process.env.NEXT_PUBLIC_API_URL).origin : null;
  } catch {
    return null;
  }
})();

const connectSrc = [
  "'self'",
  "https:",
  ...(apiOrigin ? [apiOrigin] : []),
  ...(isDevelopment ? ["http://localhost:*", "http://127.0.0.1:*", "ws://localhost:*", "ws://127.0.0.1:*"] : []),
];

// Theme preview art and product media live on the storefront/API origins;
// without them in img-src the catalog renders broken tiles in production.
const storefrontOrigin = (() => {
  try {
    return process.env.NEXT_PUBLIC_STOREFRONT_URL ? new URL(process.env.NEXT_PUBLIC_STOREFRONT_URL).origin : null;
  } catch {
    return null;
  }
})();

const imgSrc = [
  "'self'",
  "data:",
  "blob:",
  "https:",
  ...(apiOrigin ? [apiOrigin] : []),
  ...(storefrontOrigin ? [storefrontOrigin] : []),
  ...(isDevelopment ? ["http://localhost:*", "http://127.0.0.1:*"] : []),
];

const contentSecurityPolicy = [
  "default-src 'self'",
  `script-src ${scriptSrc.join(" ")}`,
  "style-src 'self' 'unsafe-inline'",
  `img-src ${imgSrc.join(" ")}`,
  "font-src 'self' data:",
  "frame-src 'self' https://challenges.cloudflare.com",
  `connect-src ${connectSrc.join(" ")}`,
  "object-src 'none'",
  "base-uri 'self'",
  "frame-ancestors 'none'",
  "form-action 'self'",
].join("; ");

const securityHeaders = [
  { key: "X-Frame-Options", value: "DENY" },
  { key: "X-Content-Type-Options", value: "nosniff" },
  { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
  { key: "X-XSS-Protection", value: "0" },
  {
    key: "Content-Security-Policy",
    value: contentSecurityPolicy,
  },
  {
    key: "Strict-Transport-Security",
    value: "max-age=63072000; includeSubDomains; preload",
  },
];

const nextConfig: NextConfig = {
  basePath: "/admin",
  async headers() {
    return [
      {
        source: "/(.*)",
        headers: securityHeaders,
      },
    ];
  },
};
export default nextConfig;
