"use client";

/**
 * Blog footer slot (siro/blog): a link to /blog that only renders while
 * the backend public contract confirms the blog is enabled. The blog
 * itself lives at /blog (list), /blog/{slug} (detail) and
 * /blog/category/{slug}; this slot is just the discovery link.
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { useCopy } from "@/lib/i18n-client";
import { fetchBlogPosts } from "./api";

export const BLOG_ID = "siro/blog";

const navStyle: CSSProperties = { margin: "16px 0" };

export function BlogFooterLink(_props: SlotProps) {
  const copy = useCopy().blog;
  const [enabled, setEnabled] = useState(false);
  const [title, setTitle] = useState("");

  useEffect(() => {
    let cancelled = false;
    fetchBlogPosts({ perPage: 1 })
      .then((list) => {
        if (cancelled) return;
        setEnabled(list.enabled);
        setTitle(list.title);
      })
      .catch(() => {
        if (!cancelled) setEnabled(false);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  if (!enabled) return null;
  return (
    <nav aria-label={copy.title} data-testid="blog-footer-link" style={navStyle}>
      <a href="/blog">{title || copy.title}</a>
    </nav>
  );
}
