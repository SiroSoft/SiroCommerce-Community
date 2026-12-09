import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/blog";

export type BlogSettings = {
  id?: string | null;
  enabled: boolean;
  title: string;
  description: string;
  posts_per_page: number;
};

export type BlogCategory = {
  id: string;
  slug: string;
  name: string;
  description: string;
  sort: number;
  posts: number;
};

export type BlogTag = { name: string; slug: string; posts: number };

export type BlogPostStatus = "draft" | "published" | "scheduled";

export type BlogPost = {
  id: string;
  slug: string;
  title: string;
  excerpt: string;
  body: string;
  cover_image_url: string;
  category: { id: string; slug: string; name: string } | null;
  category_id?: string | null;
  tags: Array<{ name: string; slug: string }>;
  status: BlogPostStatus;
  is_live: boolean;
  published_at: string | null;
  author_name: string;
  featured: boolean;
  reading_minutes: number;
  seo_title?: string;
  seo_description?: string;
  seo_keywords?: string;
  og_image_url?: string;
  canonical_url?: string;
  created_at: string | null;
  updated_at: string | null;
};

export type BlogPostInput = {
  title: string;
  slug?: string;
  excerpt?: string;
  body?: string;
  cover_image_url?: string;
  category_slug?: string;
  tags?: string[];
  status?: BlogPostStatus;
  published_at?: string | null;
  author_name?: string;
  featured?: boolean;
  seo_title?: string;
  seo_description?: string;
  seo_keywords?: string;
  og_image_url?: string;
  canonical_url?: string;
};

export type BlogPostList = {
  posts: BlogPost[];
  total: number;
  page: number;
  per_page: number;
  pages: number;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for the siro/blog extension. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware, RULE-E4) — every
 * mutating call sends one. Visibility/slug/sanitization decisions are
 * the backend's; this service only transports merchant input.
 */
export const blogService = {
  async settings() {
    return data(await api.get<{ data: BlogSettings }>(`${BASE}/admin/settings`));
  },

  async updateSettings(input: Partial<BlogSettings>) {
    return data(await api.put<{ data: BlogSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },

  async posts(params: { status?: string; search?: string; page?: number; per_page?: number } = {}) {
    const query = new URLSearchParams();
    if (params.status) query.set("status", params.status);
    if (params.search) query.set("search", params.search);
    if (params.page) query.set("page", String(params.page));
    if (params.per_page) query.set("per_page", String(params.per_page));
    const suffix = query.toString() ? `?${query.toString()}` : "";
    return data(await api.get<{ data: BlogPostList }>(`${BASE}/admin/posts${suffix}`));
  },

  async post(id: string) {
    return data(await api.get<{ data: BlogPost }>(`${BASE}/admin/posts/${encodeURIComponent(id)}`));
  },

  async createPost(input: BlogPostInput) {
    return data(await api.post<{ data: BlogPost }>(`${BASE}/admin/posts`, input, withKey()));
  },

  async updatePost(id: string, input: BlogPostInput) {
    return data(
      await api.put<{ data: BlogPost }>(`${BASE}/admin/posts/${encodeURIComponent(id)}`, input, withKey()),
    );
  },

  async deletePost(id: string) {
    return data(
      await api.post<{ data: { id: string; deleted: boolean } }>(
        `${BASE}/admin/posts/${encodeURIComponent(id)}/delete`,
        {},
        withKey(),
      ),
    );
  },

  async categories() {
    return data(
      await api.get<{ data: { categories: BlogCategory[] } }>(`${BASE}/admin/categories`),
    );
  },

  async saveCategory(input: { id?: string; slug?: string; name: string; description?: string; sort?: number }) {
    return data(await api.put<{ data: BlogCategory }>(`${BASE}/admin/categories`, input, withKey()));
  },

  async deleteCategory(slug: string) {
    return data(
      await api.post<{ data: { slug: string; deleted: boolean; posts_uncategorized: number } }>(
        `${BASE}/admin/categories/delete`,
        { slug },
        withKey(),
      ),
    );
  },

  async tags() {
    return data(await api.get<{ data: { tags: BlogTag[] } }>(`${BASE}/admin/tags`));
  },

  async deleteTag(slug: string) {
    return data(
      await api.post<{ data: { slug: string; deleted: boolean; posts_updated: number } }>(
        `${BASE}/admin/tags/delete`,
        { slug },
        withKey(),
      ),
    );
  },
};
