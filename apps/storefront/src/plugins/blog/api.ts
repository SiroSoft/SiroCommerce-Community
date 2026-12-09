import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Blog storefront client (siro/blog).
 *
 * Reads the backend public contract (live posts only; draft/scheduled
 * visibility is a backend decision). Used by the /blog server pages and
 * by the footer slot link, so this module carries no "use client".
 */

export interface BlogTag {
  name: string;
  slug: string;
  posts?: number;
}

export interface BlogCategory {
  id: string;
  slug: string;
  name: string;
  description: string;
  posts: number;
}

export interface BlogPostSeo {
  title: string;
  description: string;
  keywords: string;
  og_image_url: string;
  canonical_url: string;
}

export interface BlogPost {
  id: string;
  slug: string;
  title: string;
  excerpt: string;
  body: string;
  cover_image_url: string;
  category: { id: string; slug: string; name: string } | null;
  tags: BlogTag[];
  status: string;
  is_live: boolean;
  published_at: string | null;
  author_name: string;
  featured: boolean;
  reading_minutes: number;
  seo: BlogPostSeo;
}

export interface BlogList {
  enabled: boolean;
  title: string;
  description: string;
  posts: BlogPost[];
  categories: BlogCategory[];
  tags: BlogTag[];
  total: number;
  page: number;
  per_page: number;
  pages: number;
}

export interface BlogListQuery {
  category?: string;
  tag?: string;
  search?: string;
  page?: number;
  perPage?: number;
}

export function blogApiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
  };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readNumber(value: unknown): number {
  return typeof value === "number" && Number.isFinite(value) ? value : 0;
}

function readTag(value: unknown): BlogTag | null {
  if (!isRecord(value)) return null;
  const slug = readString(value.slug);
  if (slug === "") return null;
  return {
    name: readString(value.name) || slug,
    slug,
    ...(typeof value.posts === "number" ? { posts: value.posts } : {}),
  };
}

function readCategory(value: unknown): BlogCategory | null {
  if (!isRecord(value)) return null;
  const slug = readString(value.slug);
  if (slug === "") return null;
  return {
    id: readString(value.id),
    slug,
    name: readString(value.name) || slug,
    description: readString(value.description),
    posts: readNumber(value.posts),
  };
}

export function readBlogPost(value: unknown): BlogPost | null {
  if (!isRecord(value)) return null;
  const slug = readString(value.slug);
  const title = readString(value.title);
  if (slug === "" || title === "") return null;
  const category = isRecord(value.category) ? readCategory(value.category) : null;
  const seo = isRecord(value.seo) ? value.seo : {};
  return {
    id: readString(value.id),
    slug,
    title,
    excerpt: readString(value.excerpt),
    body: readString(value.body),
    cover_image_url: readString(value.cover_image_url),
    category: category ? { id: category.id, slug: category.slug, name: category.name } : null,
    tags: Array.isArray(value.tags)
      ? value.tags.map(readTag).filter((tag): tag is BlogTag => tag !== null)
      : [],
    status: readString(value.status),
    is_live: value.is_live === true,
    published_at: typeof value.published_at === "string" ? value.published_at : null,
    author_name: readString(value.author_name),
    featured: value.featured === true,
    reading_minutes: Math.max(1, readNumber(value.reading_minutes) || 1),
    seo: {
      title: readString(seo.title) || title,
      description: readString(seo.description) || readString(value.excerpt),
      keywords: readString(seo.keywords),
      og_image_url: readString(seo.og_image_url) || readString(value.cover_image_url),
      canonical_url: readString(seo.canonical_url),
    },
  };
}

/** Disabled-state list used when the plugin is off or not installed. */
export const DISABLED_BLOG_LIST: BlogList = {
  enabled: false,
  title: "",
  description: "",
  posts: [],
  categories: [],
  tags: [],
  total: 0,
  page: 1,
  per_page: 12,
  pages: 0,
};

/** Backend HTTP failure; `status` lets pages tell 404 (not installed) from 5xx. */
export class BlogApiError extends Error {
  readonly status: number;
  constructor(status: number, message: string) {
    super(message);
    this.name = "BlogApiError";
    this.status = status;
  }
}

export function isBlogNotInstalled(error: unknown): boolean {
  return error instanceof BlogApiError && error.status === 404;
}

/** Live posts + categories/tags; `enabled: false` when the merchant turned the blog off. */
export async function fetchBlogPosts(query: BlogListQuery = {}): Promise<BlogList> {
  const params = new URLSearchParams();
  if (query.category) params.set("category", query.category);
  if (query.tag) params.set("tag", query.tag);
  if (query.search) params.set("search", query.search);
  if (query.page && query.page > 1) params.set("page", String(query.page));
  if (query.perPage) params.set("per_page", String(query.perPage));
  const suffix = params.toString() ? `?${params.toString()}` : "";
  const response = await fetch(`${blogApiBaseUrl()}/api/ext/siro/blog/public/posts${suffix}`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new BlogApiError(response.status, `Blog posts failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (data === null) throw new BlogApiError(502, "Blog posts failed: malformed payload");
  return {
    enabled: data.enabled === true,
    title: readString(data.title),
    description: readString(data.description),
    posts: Array.isArray(data.posts)
      ? data.posts.map(readBlogPost).filter((post): post is BlogPost => post !== null)
      : [],
    categories: Array.isArray(data.categories)
      ? data.categories.map(readCategory).filter((category): category is BlogCategory => category !== null)
      : [],
    tags: Array.isArray(data.tags)
      ? data.tags.map(readTag).filter((tag): tag is BlogTag => tag !== null)
      : [],
    total: readNumber(data.total),
    page: Math.max(1, readNumber(data.page) || 1),
    per_page: readNumber(data.per_page) || 12,
    pages: readNumber(data.pages),
  };
}

/** One live post + related; null when missing/draft/disabled (backend 404). */
export async function fetchBlogPost(
  slug: string,
): Promise<{ post: BlogPost; related: BlogPost[] } | null> {
  const response = await fetch(
    `${blogApiBaseUrl()}/api/ext/siro/blog/public/posts/${encodeURIComponent(slug)}`,
    { method: "GET", cache: "no-store", headers: scopeHeaders() },
  );
  if (response.status === 404) return null;
  if (!response.ok) {
    throw new BlogApiError(response.status, `Blog post failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const post = data !== null ? readBlogPost(data.post) : null;
  if (post === null) return null;
  return {
    post,
    related: Array.isArray(data?.related)
      ? data.related.map(readBlogPost).filter((entry): entry is BlogPost => entry !== null)
      : [],
  };
}

/** Backend RSS URL for the current scope (proxied by /blog/rss.xml). */
export function blogRssBackendUrl(siteUrl: string): string {
  const params = new URLSearchParams({ site_url: siteUrl });
  return `${blogApiBaseUrl()}/api/ext/siro/blog/public/rss?${params.toString()}`;
}

export { scopeHeaders as blogScopeHeaders };
