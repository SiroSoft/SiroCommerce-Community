"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { Plus } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { RichTextEditor } from "@/components/ui/rich-text-editor";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Textarea } from "@/components/ui/textarea";
import { PageHeader } from "@/components/page-header";
import { RoleGate } from "@/components/capability-gate";
import { toast } from "@/hooks/use-toast";
import { useI18n } from "@/providers/i18n-provider";
import {
  blogService,
  type BlogCategory,
  type BlogPost,
  type BlogPostInput,
  type BlogPostStatus,
  type BlogSettings,
  type BlogTag,
} from "@/services/blog.service";

/**
 * Blog admin (siro/blog): post CRUD with categories, tags,
 * draft/published/scheduled states and SEO fields, category/tag
 * management, and blog settings. All copy comes from locale files
 * (EN/VI/DE/JA/ZH); slug generation, sanitization and visibility are
 * backend decisions.
 */

type Tab = "posts" | "categories" | "settings";

interface PostForm {
  id: string | null;
  title: string;
  slug: string;
  excerpt: string;
  body: string;
  cover_image_url: string;
  category_slug: string;
  tags: string;
  status: BlogPostStatus;
  published_at: string;
  author_name: string;
  featured: boolean;
  seo_title: string;
  seo_description: string;
  seo_keywords: string;
  og_image_url: string;
  canonical_url: string;
}

const EMPTY_FORM: PostForm = {
  id: null,
  title: "",
  slug: "",
  excerpt: "",
  body: "",
  cover_image_url: "",
  category_slug: "",
  tags: "",
  status: "draft",
  published_at: "",
  author_name: "",
  featured: false,
  seo_title: "",
  seo_description: "",
  seo_keywords: "",
  og_image_url: "",
  canonical_url: "",
};

function formFromPost(post: BlogPost): PostForm {
  return {
    id: post.id,
    title: post.title,
    slug: post.slug,
    excerpt: post.excerpt,
    body: post.body,
    cover_image_url: post.cover_image_url,
    category_slug: post.category?.slug ?? "",
    tags: post.tags.map((tag) => tag.name).join(", "),
    status: post.status,
    published_at: post.published_at ? post.published_at.replace(" ", "T").slice(0, 16) : "",
    author_name: post.author_name,
    featured: post.featured,
    seo_title: post.seo_title ?? "",
    seo_description: post.seo_description ?? "",
    seo_keywords: post.seo_keywords ?? "",
    og_image_url: post.og_image_url ?? "",
    canonical_url: post.canonical_url ?? "",
  };
}

function isNotInstalled(error: unknown): boolean {
  return (error as { status?: number } | null)?.status === 404;
}

function errorMessage(error: unknown): string | undefined {
  const message = (error as { message?: unknown } | null)?.message;
  return typeof message === "string" && message.trim() !== "" ? message : undefined;
}

function BlogAdmin() {
  const { t } = useI18n();
  const [tab, setTab] = useState<Tab>("posts");
  const [state, setState] = useState<"loading" | "ready" | "error" | "missing">("loading");
  const [posts, setPosts] = useState<BlogPost[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [pages, setPages] = useState(0);
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [categories, setCategories] = useState<BlogCategory[]>([]);
  const [tags, setTags] = useState<BlogTag[]>([]);
  const [settings, setSettings] = useState<BlogSettings | null>(null);
  const [form, setForm] = useState<PostForm | null>(null);
  const [categoryForm, setCategoryForm] = useState({ id: "", name: "", slug: "", description: "", sort: "0" });
  const [saving, setSaving] = useState(false);
  const [postsLoading, setPostsLoading] = useState(false);
  // Monotonic request id: only the latest posts response may write
  // state, so a slow earlier search cannot overwrite a newer one.
  const postsRequestRef = useRef(0);
  const initialLoadDoneRef = useRef(false);

  const loadPosts = useCallback(async () => {
    const requestId = ++postsRequestRef.current;
    setPostsLoading(true);
    try {
      const result = await blogService.posts({
        status: statusFilter || undefined,
        search: debouncedSearch || undefined,
        page,
        per_page: 20,
      });
      if (postsRequestRef.current !== requestId) return;
      setPosts(result.posts);
      setTotal(result.total);
      setPages(result.pages);
    } finally {
      if (postsRequestRef.current === requestId) setPostsLoading(false);
    }
  }, [page, debouncedSearch, statusFilter]);

  const loadAll = useCallback(async () => {
    setState("loading");
    try {
      const [settingsResult, categoriesResult, tagsResult] = await Promise.all([
        blogService.settings(),
        blogService.categories(),
        blogService.tags(),
      ]);
      setSettings(settingsResult);
      setCategories(categoriesResult.categories);
      setTags(tagsResult.tags);
      await loadPosts();
      initialLoadDoneRef.current = true;
      setState("ready");
    } catch (error) {
      setState(isNotInstalled(error) ? "missing" : "error");
    }
  }, [loadPosts]);

  // Initial load runs once; filter changes reload posts only (below),
  // never the whole page. loadAll identity changes with filters, so it
  // is intentionally not an effect dependency here.
  const loadAllRef = useRef(loadAll);
  loadAllRef.current = loadAll;
  useEffect(() => {
    void loadAllRef.current();
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 300);
    return () => window.clearTimeout(timer);
  }, [search]);

  useEffect(() => {
    if (!initialLoadDoneRef.current) return;
    loadPosts().catch((error: unknown) => {
      toast({
        title: t("blogAdmin.loadFailed"),
        description: errorMessage(error),
        variant: "destructive",
      });
    });
    // t identity is stable enough; reloading on locale switch is harmless
    // but not required, so only filter changes drive this effect.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loadPosts]);

  const refreshTaxonomy = useCallback(async () => {
    const [categoriesResult, tagsResult] = await Promise.all([
      blogService.categories(),
      blogService.tags(),
    ]);
    setCategories(categoriesResult.categories);
    setTags(tagsResult.tags);
  }, []);

  async function savePost() {
    if (!form || form.title.trim() === "") return;
    setSaving(true);
    const input: BlogPostInput = {
      title: form.title.trim(),
      slug: form.slug.trim() || undefined,
      excerpt: form.excerpt,
      body: form.body,
      cover_image_url: form.cover_image_url.trim(),
      category_slug: form.category_slug,
      tags: form.tags.split(",").map((tag) => tag.trim()).filter(Boolean),
      status: form.status,
      published_at: form.published_at ? form.published_at.replace("T", " ") + ":00" : null,
      author_name: form.author_name.trim(),
      featured: form.featured,
      seo_title: form.seo_title.trim(),
      seo_description: form.seo_description.trim(),
      seo_keywords: form.seo_keywords.trim(),
      og_image_url: form.og_image_url.trim(),
      canonical_url: form.canonical_url.trim(),
    };
    try {
      if (form.id) {
        await blogService.updatePost(form.id, input);
      } else {
        await blogService.createPost(input);
      }
      toast({ title: t("blogAdmin.postSaved"), variant: "success" });
      setForm(null);
      await loadPosts();
      await refreshTaxonomy();
    } catch (error) {
      toast({ title: t("blogAdmin.saveFailed"), description: errorMessage(error), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  }

  async function deletePost(post: BlogPost) {
    if (!window.confirm(t("blogAdmin.deletePostConfirm"))) return;
    try {
      await blogService.deletePost(post.id);
      toast({ title: t("blogAdmin.postDeleted"), variant: "success" });
      await loadPosts();
      await refreshTaxonomy();
    } catch (error) {
      toast({ title: t("blogAdmin.deleteFailed"), description: errorMessage(error), variant: "destructive" });
    }
  }

  async function saveCategory() {
    if (categoryForm.name.trim() === "") return;
    setSaving(true);
    try {
      await blogService.saveCategory({
        id: categoryForm.id || undefined,
        name: categoryForm.name.trim(),
        slug: categoryForm.slug.trim() || undefined,
        description: categoryForm.description.trim(),
        sort: Number.parseInt(categoryForm.sort, 10) || 0,
      });
      toast({ title: t("blogAdmin.categorySaved"), variant: "success" });
      setCategoryForm({ id: "", name: "", slug: "", description: "", sort: "0" });
      await refreshTaxonomy();
    } catch (error) {
      toast({ title: t("blogAdmin.saveFailed"), description: errorMessage(error), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  }

  async function deleteCategory(category: BlogCategory) {
    if (!window.confirm(t("blogAdmin.deleteCategoryConfirm"))) return;
    try {
      await blogService.deleteCategory(category.slug);
      toast({ title: t("blogAdmin.categoryDeleted"), variant: "success" });
      await refreshTaxonomy();
      await loadPosts();
    } catch (error) {
      toast({ title: t("blogAdmin.deleteFailed"), description: errorMessage(error), variant: "destructive" });
    }
  }

  async function deleteTag(tag: BlogTag) {
    if (!window.confirm(t("blogAdmin.deleteTagConfirm"))) return;
    try {
      await blogService.deleteTag(tag.slug);
      toast({ title: t("blogAdmin.tagDeleted"), variant: "success" });
      await refreshTaxonomy();
    } catch (error) {
      toast({ title: t("blogAdmin.deleteFailed"), description: errorMessage(error), variant: "destructive" });
    }
  }

  async function saveSettings() {
    if (!settings) return;
    setSaving(true);
    try {
      const saved = await blogService.updateSettings(settings);
      setSettings(saved);
      toast({ title: t("blogAdmin.settingsSaved"), variant: "success" });
    } catch (error) {
      toast({ title: t("blogAdmin.saveFailed"), description: errorMessage(error), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  }

  if (state === "loading") return <p role="status">{t("blogAdmin.loading")}</p>;
  if (state === "missing") {
    return (
      <div className="space-y-4">
        <PageHeader title={t("blogAdmin.title")} description={t("blogAdmin.description")} />
        <p role="alert" className="text-sm text-muted-foreground">{t("blogAdmin.notInstalled")}</p>
      </div>
    );
  }
  if (state === "error") {
    return (
      <div className="space-y-4">
        <PageHeader title={t("blogAdmin.title")} description={t("blogAdmin.description")} />
        <p role="alert" className="text-sm text-destructive">{t("blogAdmin.loadFailed")}</p>
        <Button variant="outline" onClick={() => void loadAll()}>{t("blogAdmin.retry")}</Button>
      </div>
    );
  }

  const statusLabel = (status: BlogPostStatus) =>
    status === "published"
      ? t("blogAdmin.statusPublished")
      : status === "scheduled"
        ? t("blogAdmin.statusScheduled")
        : t("blogAdmin.statusDraft");

  return (
    <div className="space-y-5">
      <PageHeader title={t("blogAdmin.title")} description={t("blogAdmin.description")}>
        {tab === "posts" && (
          <Button onClick={() => setForm({ ...EMPTY_FORM })}>
            <Plus className="mr-2 h-4 w-4" />
            {t("blogAdmin.newPost")}
          </Button>
        )}
      </PageHeader>

      <div className="flex flex-wrap gap-1" role="tablist" aria-label={t("blogAdmin.title")}>
        {(
          [
            ["posts", t("blogAdmin.tabPosts")],
            ["categories", t("blogAdmin.tabCategories")],
            ["settings", t("blogAdmin.tabSettings")],
          ] as Array<[Tab, string]>
        ).map(([value, label]) => (
          <Button
            key={value}
            size="sm"
            variant={tab === value ? "default" : "outline"}
            aria-selected={tab === value}
            onClick={() => setTab(value)}
          >
            {label}
          </Button>
        ))}
      </div>

      {tab === "posts" && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <Input
              aria-label={t("blogAdmin.searchPlaceholder")}
              placeholder={t("blogAdmin.searchPlaceholder")}
              value={search}
              onChange={(event) => {
                setSearch(event.target.value);
                setPage(1);
              }}
              className="max-w-xs"
            />
            {postsLoading && (
              <span role="status" className="text-sm text-muted-foreground">
                {t("blogAdmin.loadingPosts")}
              </span>
            )}
            <div className="flex flex-wrap gap-1" aria-label={t("blogAdmin.status")}>
              {["", "draft", "published", "scheduled"].map((value) => (
                <Button
                  key={value || "all"}
                  size="sm"
                  variant={statusFilter === value ? "default" : "outline"}
                  onClick={() => {
                    setStatusFilter(value);
                    setPage(1);
                  }}
                >
                  {value === "" ? t("blogAdmin.allStatuses") : statusLabel(value as BlogPostStatus)}
                </Button>
              ))}
            </div>
          </div>

          {form && (
            <Card>
              <CardHeader>
                <CardTitle>{form.id ? t("blogAdmin.editPost") : t("blogAdmin.newPost")}</CardTitle>
              </CardHeader>
              <CardContent className="grid gap-4 md:grid-cols-2">
                <div className="space-y-2 md:col-span-2">
                  <Label htmlFor="blog-post-title">{t("blogAdmin.postTitle")}</Label>
                  <Input
                    id="blog-post-title"
                    value={form.title}
                    onChange={(event) => setForm({ ...form, title: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-slug">{t("blogAdmin.slug")}</Label>
                  <Input
                    id="blog-post-slug"
                    value={form.slug}
                    placeholder={t("blogAdmin.slugHint")}
                    onChange={(event) => setForm({ ...form, slug: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-category">{t("blogAdmin.category")}</Label>
                  <select
                    id="blog-post-category"
                    className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                    value={form.category_slug}
                    onChange={(event) => setForm({ ...form, category_slug: event.target.value })}
                  >
                    <option value="">{t("blogAdmin.noCategory")}</option>
                    {categories.map((category) => (
                      <option key={category.id} value={category.slug}>
                        {category.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="space-y-2 md:col-span-2">
                  <Label htmlFor="blog-post-excerpt">{t("blogAdmin.excerpt")}</Label>
                  <Textarea
                    id="blog-post-excerpt"
                    value={form.excerpt}
                    onChange={(event) => setForm({ ...form, excerpt: event.target.value })}
                  />
                </div>
                <div className="space-y-2 md:col-span-2">
                  <Label>{t("blogAdmin.body")}</Label>
                  <RichTextEditor
                    key={form.id ?? "new"}
                    value={form.body}
                    onChange={(html) => setForm((current) => (current ? { ...current, body: html } : current))}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-cover">{t("blogAdmin.coverImageUrl")}</Label>
                  <Input
                    id="blog-post-cover"
                    value={form.cover_image_url}
                    onChange={(event) => setForm({ ...form, cover_image_url: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-tags">{t("blogAdmin.tags")}</Label>
                  <Input
                    id="blog-post-tags"
                    value={form.tags}
                    placeholder={t("blogAdmin.tagsHint")}
                    onChange={(event) => setForm({ ...form, tags: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-status">{t("blogAdmin.status")}</Label>
                  <select
                    id="blog-post-status"
                    className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                    value={form.status}
                    onChange={(event) => setForm({ ...form, status: event.target.value as BlogPostStatus })}
                  >
                    <option value="draft">{t("blogAdmin.statusDraft")}</option>
                    <option value="published">{t("blogAdmin.statusPublished")}</option>
                    <option value="scheduled">{t("blogAdmin.statusScheduled")}</option>
                  </select>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-published-at">{t("blogAdmin.publishedAt")}</Label>
                  <Input
                    id="blog-post-published-at"
                    type="datetime-local"
                    value={form.published_at}
                    onChange={(event) => setForm({ ...form, published_at: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-author">{t("blogAdmin.author")}</Label>
                  <Input
                    id="blog-post-author"
                    value={form.author_name}
                    onChange={(event) => setForm({ ...form, author_name: event.target.value })}
                  />
                </div>
                <div className="flex items-center gap-2 pt-8">
                  <Switch
                    id="blog-post-featured"
                    checked={form.featured}
                    onCheckedChange={(checked) => setForm({ ...form, featured: checked })}
                  />
                  <Label htmlFor="blog-post-featured">{t("blogAdmin.featured")}</Label>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-seo-title">{t("blogAdmin.seoTitle")}</Label>
                  <Input
                    id="blog-post-seo-title"
                    value={form.seo_title}
                    onChange={(event) => setForm({ ...form, seo_title: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-seo-keywords">{t("blogAdmin.seoKeywords")}</Label>
                  <Input
                    id="blog-post-seo-keywords"
                    value={form.seo_keywords}
                    onChange={(event) => setForm({ ...form, seo_keywords: event.target.value })}
                  />
                </div>
                <div className="space-y-2 md:col-span-2">
                  <Label htmlFor="blog-post-seo-description">{t("blogAdmin.seoDescription")}</Label>
                  <Textarea
                    id="blog-post-seo-description"
                    value={form.seo_description}
                    onChange={(event) => setForm({ ...form, seo_description: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-og-image">{t("blogAdmin.ogImageUrl")}</Label>
                  <Input
                    id="blog-post-og-image"
                    value={form.og_image_url}
                    onChange={(event) => setForm({ ...form, og_image_url: event.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="blog-post-canonical">{t("blogAdmin.canonicalUrl")}</Label>
                  <Input
                    id="blog-post-canonical"
                    value={form.canonical_url}
                    onChange={(event) => setForm({ ...form, canonical_url: event.target.value })}
                  />
                </div>
                <div className="flex gap-2 md:col-span-2">
                  <Button onClick={() => void savePost()} disabled={saving || form.title.trim() === ""}>
                    {t("blogAdmin.savePost")}
                  </Button>
                  <Button variant="outline" onClick={() => setForm(null)}>
                    {t("blogAdmin.cancel")}
                  </Button>
                </div>
              </CardContent>
            </Card>
          )}

          {posts.length === 0 ? (
            <p className="text-sm text-muted-foreground">{search.trim() !== "" || statusFilter !== "" ? t("blogAdmin.emptySearch") : t("blogAdmin.emptyPosts")}</p>
          ) : (
            <Table className="min-w-[640px]">
              <TableHeader>
                <TableRow>
                  <TableHead>{t("blogAdmin.columnTitle")}</TableHead>
                  <TableHead>{t("blogAdmin.columnStatus")}</TableHead>
                  <TableHead>{t("blogAdmin.columnCategory")}</TableHead>
                  <TableHead>{t("blogAdmin.columnPublished")}</TableHead>
                  <TableHead>{t("blogAdmin.actions")}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {posts.map((post) => (
                  <TableRow key={post.id}>
                    <TableCell>
                      <span className="font-medium">{post.title}</span>
                      <span className="block text-xs text-muted-foreground">/blog/{post.slug}</span>
                    </TableCell>
                    <TableCell>
                      <Badge variant={post.is_live ? "default" : "secondary"}>
                        {statusLabel(post.status)} · {post.is_live ? t("blogAdmin.live") : t("blogAdmin.notLive")}
                      </Badge>
                    </TableCell>
                    <TableCell>{post.category?.name ?? "—"}</TableCell>
                    <TableCell>{post.published_at ?? "—"}</TableCell>
                    <TableCell>
                      <div className="flex gap-1">
                        <Button size="sm" variant="outline" onClick={() => setForm(formFromPost(post))}>
                          {t("blogAdmin.edit")}
                        </Button>
                        <Button size="sm" variant="outline" onClick={() => void deletePost(post)}>
                          {t("blogAdmin.delete")}
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}

          {pages > 1 && (
            <div className="flex items-center gap-3">
              <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                {t("blogAdmin.previous")}
              </Button>
              <span className="text-sm">{t("blogAdmin.pageOf", { page, pages })}</span>
              <Button size="sm" variant="outline" disabled={page >= pages} onClick={() => setPage(page + 1)}>
                {t("blogAdmin.next")}
              </Button>
              <span className="text-sm text-muted-foreground">{total}</span>
            </div>
          )}
        </div>
      )}

      {tab === "categories" && (
        <div className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>{categoryForm.id ? t("blogAdmin.editCategory") : t("blogAdmin.newCategory")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 md:grid-cols-2">
              <div className="space-y-2">
                <Label htmlFor="blog-category-name">{t("blogAdmin.categoryName")}</Label>
                <Input
                  id="blog-category-name"
                  value={categoryForm.name}
                  onChange={(event) => setCategoryForm({ ...categoryForm, name: event.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="blog-category-slug">{t("blogAdmin.slug")}</Label>
                <Input
                  id="blog-category-slug"
                  value={categoryForm.slug}
                  placeholder={t("blogAdmin.slugHint")}
                  onChange={(event) => setCategoryForm({ ...categoryForm, slug: event.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="blog-category-description">{t("blogAdmin.categoryDescription")}</Label>
                <Input
                  id="blog-category-description"
                  value={categoryForm.description}
                  onChange={(event) => setCategoryForm({ ...categoryForm, description: event.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="blog-category-sort">{t("blogAdmin.categorySort")}</Label>
                <Input
                  id="blog-category-sort"
                  type="number"
                  value={categoryForm.sort}
                  onChange={(event) => setCategoryForm({ ...categoryForm, sort: event.target.value })}
                />
              </div>
              <div className="flex gap-2 md:col-span-2">
                <Button onClick={() => void saveCategory()} disabled={saving || categoryForm.name.trim() === ""}>
                  {t("blogAdmin.saveCategory")}
                </Button>
                <Button
                  variant="outline"
                  onClick={() => setCategoryForm({ id: "", name: "", slug: "", description: "", sort: "0" })}
                >
                  {t("blogAdmin.cancel")}
                </Button>
              </div>
            </CardContent>
          </Card>

          {categories.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("blogAdmin.emptyCategories")}</p>
          ) : (
            <Table className="min-w-[480px]">
              <TableHeader>
                <TableRow>
                  <TableHead>{t("blogAdmin.categoryName")}</TableHead>
                  <TableHead>{t("blogAdmin.slug")}</TableHead>
                  <TableHead>{t("blogAdmin.categoryPosts")}</TableHead>
                  <TableHead>{t("blogAdmin.actions")}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {categories.map((category) => (
                  <TableRow key={category.id}>
                    <TableCell className="font-medium">{category.name}</TableCell>
                    <TableCell>{category.slug}</TableCell>
                    <TableCell>{category.posts}</TableCell>
                    <TableCell>
                      <div className="flex gap-1">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() =>
                            setCategoryForm({
                              id: category.id,
                              name: category.name,
                              slug: category.slug,
                              description: category.description,
                              sort: String(category.sort),
                            })
                          }
                        >
                          {t("blogAdmin.edit")}
                        </Button>
                        <Button size="sm" variant="outline" onClick={() => void deleteCategory(category)}>
                          {t("blogAdmin.delete")}
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}

          <Card>
            <CardHeader>
              <CardTitle>{t("blogAdmin.tagsTitle")}</CardTitle>
            </CardHeader>
            <CardContent>
              {tags.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("blogAdmin.emptyTags")}</p>
              ) : (
                <div className="flex flex-wrap gap-2">
                  {tags.map((tag) => (
                    <span key={tag.slug} className="inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm">
                      #{tag.name} · {t("blogAdmin.tagPosts", { count: tag.posts })}
                      <button
                        type="button"
                        aria-label={`${t("blogAdmin.deleteTag")}: ${tag.name}`}
                        onClick={() => void deleteTag(tag)}
                      >
                        ×
                      </button>
                    </span>
                  ))}
                </div>
              )}
            </CardContent>
          </Card>
        </div>
      )}

      {tab === "settings" && settings && (
        <Card>
          <CardHeader>
            <CardTitle>{t("blogAdmin.tabSettings")}</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4 md:grid-cols-2">
            <div className="flex items-center gap-2 md:col-span-2">
              <Switch
                id="blog-settings-enabled"
                checked={settings.enabled}
                onCheckedChange={(checked) => setSettings({ ...settings, enabled: checked })}
              />
              <div>
                <Label htmlFor="blog-settings-enabled">{t("blogAdmin.settingsEnabled")}</Label>
                <p className="text-xs text-muted-foreground">{t("blogAdmin.settingsEnabledHint")}</p>
              </div>
            </div>
            <div className="space-y-2">
              <Label htmlFor="blog-settings-title">{t("blogAdmin.settingsTitle")}</Label>
              <Input
                id="blog-settings-title"
                value={settings.title}
                onChange={(event) => setSettings({ ...settings, title: event.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="blog-settings-per-page">{t("blogAdmin.postsPerPage")}</Label>
              <Input
                id="blog-settings-per-page"
                type="number"
                min={1}
                max={50}
                value={settings.posts_per_page}
                onChange={(event) =>
                  setSettings({ ...settings, posts_per_page: Number.parseInt(event.target.value, 10) || 12 })
                }
              />
            </div>
            <div className="space-y-2 md:col-span-2">
              <Label htmlFor="blog-settings-description">{t("blogAdmin.settingsDescription")}</Label>
              <Textarea
                id="blog-settings-description"
                value={settings.description}
                onChange={(event) => setSettings({ ...settings, description: event.target.value })}
              />
            </div>
            <div className="md:col-span-2">
              <Button onClick={() => void saveSettings()} disabled={saving}>
                {t("blogAdmin.saveSettings")}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
}

export default function BlogPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <BlogAdmin />
    </RoleGate>
  );
}
