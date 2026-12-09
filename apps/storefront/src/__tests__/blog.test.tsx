import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getCopy } from "@/lib/i18n";
import { BlogFooterLink } from "@/plugins/blog";
import { BlogApiError, fetchBlogPost, fetchBlogPosts, isBlogNotInstalled, type BlogList, type BlogPost } from "@/plugins/blog/api";
import { sanitizeCmsHtml } from "@/lib/cms";
import { BlogDetailView, BlogListView } from "@/plugins/blog/components";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const POST: BlogPost = {
  id: "post-1",
  slug: "hello-world",
  title: "Hello world",
  excerpt: "First post excerpt.",
  body: "<p>Body <strong>text</strong></p><script>alert(1)</script>",
  cover_image_url: "https://cdn.example/cover.jpg",
  category: { id: "cat-1", slug: "guides", name: "Guides" },
  tags: [{ name: "Sale", slug: "sale" }],
  status: "published",
  is_live: true,
  published_at: "2026-12-01 10:00:00",
  author_name: "Felix",
  featured: false,
  reading_minutes: 3,
  seo: {
    title: "Hello world",
    description: "First post excerpt.",
    keywords: "",
    og_image_url: "https://cdn.example/cover.jpg",
    canonical_url: "",
  },
};

const LIST: BlogList = {
  enabled: true,
  title: "Journal",
  description: "Store stories",
  posts: [POST],
  categories: [{ id: "cat-1", slug: "guides", name: "Guides", description: "", posts: 1 }],
  tags: [{ name: "Sale", slug: "sale", posts: 1 }],
  total: 1,
  page: 1,
  per_page: 12,
  pages: 1,
};

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "USD");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("BlogFooterLink", () => {
  it("renders the /blog link with the merchant title while enabled", async () => {
    const fetchMock = vi.fn(async () =>
      jsonResponse({ success: true, data: { ...LIST, posts: [POST] } }),
    );
    vi.stubGlobal("fetch", fetchMock);
    render(<BlogFooterLink locale="en" />);
    const link = await screen.findByRole("link", { name: "Journal" });
    expect(link).toHaveAttribute("href", "/blog");
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(new URL(url).pathname).toBe("/api/ext/siro/blog/public/posts");
    expect(new Headers(init.headers as HeadersInit).get("X-Store-Id")).toBe("store-1");
  });

  it("renders nothing while the blog is disabled", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => jsonResponse({ success: true, data: { ...LIST, enabled: false, posts: [] } })),
    );
    const { container } = render(<BlogFooterLink locale="en" />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
  });
});

describe("blog api client", () => {
  it("passes category/tag/search/page filters and parses the list", async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ success: true, data: LIST }));
    vi.stubGlobal("fetch", fetchMock);
    const list = await fetchBlogPosts({ category: "guides", tag: "sale", search: "hello", page: 2 });
    expect(list.enabled).toBe(true);
    expect(list.posts[0]?.slug).toBe("hello-world");
    expect(list.categories[0]?.posts).toBe(1);
    const url = new URL(String((fetchMock.mock.calls[0] as unknown[] | undefined)?.[0]));
    expect(url.searchParams.get("category")).toBe("guides");
    expect(url.searchParams.get("tag")).toBe("sale");
    expect(url.searchParams.get("search")).toBe("hello");
    expect(url.searchParams.get("page")).toBe("2");
  });

  it("returns null for a missing/draft post (backend 404)", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 404)));
    await expect(fetchBlogPost("draft-post")).resolves.toBeNull();
  });

  it("distinguishes backend failure from not-installed (404)", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 500)));
    await expect(fetchBlogPosts()).rejects.toBeInstanceOf(BlogApiError);
    await expect(fetchBlogPosts()).rejects.toMatchObject({ status: 500 });
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 404)));
    const error = await fetchBlogPosts().catch((caught: unknown) => caught);
    expect(isBlogNotInstalled(error)).toBe(true);
    // A 5xx on detail must not collapse into a 404/null.
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 503)));
    await expect(fetchBlogPost("hello-world")).rejects.toMatchObject({ status: 503 });
  });
});

describe("BlogListView", () => {
  it("renders cards, category/tag chips, search and RSS link", () => {
    render(<BlogListView list={LIST} copy={getCopy("en").blog} locale="en" basePath="/blog" />);
    expect(screen.getByTestId("blog-post-card")).toHaveTextContent("Hello world");
    expect(screen.getByRole("link", { name: "Guides (1)" })).toHaveAttribute(
      "href",
      "/blog/category/guides",
    );
    expect(screen.getByRole("link", { name: "#Sale" })).toHaveAttribute("href", "/blog?tag=sale");
    expect(screen.getByTestId("blog-search-input")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "RSS feed" })).toHaveAttribute("href", "/blog/rss.xml");
    expect(screen.getByTestId("blog-list")).toHaveTextContent("3 min read");
  });

  it("shows the empty-search and disabled states", () => {
    const copy = getCopy("en").blog;
    const { rerender } = render(
      <BlogListView
        list={{ ...LIST, posts: [], total: 0 }}
        copy={copy}
        locale="en"
        search="nope"
        basePath="/blog"
      />,
    );
    expect(screen.getByTestId("blog-empty")).toHaveTextContent("No articles match your filters.");
    expect(screen.getByTestId("blog-results-for")).toHaveTextContent("nope");
    rerender(
      <BlogListView list={{ ...LIST, enabled: false, posts: [] }} copy={copy} locale="en" basePath="/blog" />,
    );
    expect(screen.getByTestId("blog-disabled")).toHaveTextContent("not available");
  });

  it("shows the unavailable state with retry, distinct from disabled", () => {
    const copy = getCopy("en").blog;
    render(
      <BlogListView list={{ ...LIST, enabled: false, posts: [] }} copy={copy} locale="en" basePath="/blog" unavailable />,
    );
    expect(screen.getByTestId("blog-unavailable")).toHaveTextContent("temporarily unavailable");
    expect(screen.getByRole("link", { name: "Try again" })).toHaveAttribute("href", "/blog");
    expect(screen.queryByTestId("blog-disabled")).not.toBeInTheDocument();
  });

  it("renders pagination links preserving filters", () => {
    render(
      <BlogListView
        list={{ ...LIST, total: 30, page: 2, pages: 3 }}
        copy={getCopy("en").blog}
        locale="en"
        tag="sale"
        basePath="/blog"
      />,
    );
    expect(screen.getByTestId("blog-pagination")).toHaveTextContent("Page 2 of 3");
    expect(screen.getByRole("link", { name: /Next/ })).toHaveAttribute("href", "/blog?tag=sale&page=3");
  });
});

describe("BlogDetailView", () => {
  it("renders sanitized body, meta, tags and related posts", () => {
    const related: BlogPost = { ...POST, id: "post-2", slug: "second", title: "Second post" };
    render(<BlogDetailView post={POST} related={[related]} copy={getCopy("en").blog} locale="en" />);
    const body = screen.getByTestId("blog-post-body");
    expect(body).toHaveTextContent("Body text");
    expect(body.innerHTML).not.toContain("<script");
    expect(screen.getByTestId("blog-post")).toHaveTextContent("By Felix");
    expect(screen.getByRole("link", { name: "#Sale" })).toHaveAttribute("href", "/blog?tag=sale");
    expect(screen.getByTestId("blog-related")).toHaveTextContent("Second post");
  });
});

describe("blog body sanitizer (storefront re-sanitize)", () => {
  it("strips javascript/style/event payloads incl. unquoted and entity forms", () => {
    const dirty =
      '<p><a href=javascript:alert(1)>a</a><a href="java&#115;cript:alert(2)">b</a></p>' +
      '<p style="position:fixed;inset:0">c</p><img src=x onerror=alert(3)>' +
      '<p onclick=alert(4)>d</p><a href="//evil.example/x">e</a>';
    const clean = sanitizeCmsHtml(dirty);
    expect(clean).not.toContain("javascript:");
    expect(clean).not.toContain("style=");
    expect(clean).not.toContain("onerror");
    expect(clean).not.toContain("onclick");
    expect(clean).not.toContain("//evil.example");
    expect(clean).not.toContain("<img");
  });

  it("keeps body images, tables, fragment and mailto links", () => {
    const clean = sanitizeCmsHtml(
      '<p><img src="https://cdn.example/a.png" alt="A" width="640"></p>' +
        '<table><thead><tr><th colspan="2">H</th></tr></thead><tbody><tr><td>c</td></tr></tbody></table>' +
        '<p><a href="#section">jump</a> <a href="mailto:shop@example.com">mail</a> ' +
        '<a href="https://example.com/x?a=1&amp;b=2">query</a></p>',
    );
    expect(clean).toContain('src="https://cdn.example/a.png"');
    expect(clean).toContain('alt="A"');
    expect(clean).toContain("<table>");
    expect(clean).toContain('colspan="2"');
    expect(clean).toContain('href="#section"');
    expect(clean).toContain('href="mailto:shop@example.com"');
    expect(clean).toContain('href="https://example.com/x?a=1&amp;b=2"');
  });
});
