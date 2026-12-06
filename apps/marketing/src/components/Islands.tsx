"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { catalog } from "@/content/catalog";
import type { Content, Locale } from "@/content";

const SHOTS: Record<string, string> = {
  d2c: "/media/screens/storefront-pdp.webp",
  b2b: "/media/screens/storefront-category.webp",
  marketplace: "/media/screens/storefront-search.webp",
};

export function UseCases({ content }: { content: Content }) {
  const [active, setActive] = useState(0);
  const tab = content.usecases.tabs[active] ?? content.usecases.tabs[0]!;
  return (
    <div className="usecase">
      <div className="usecase-tabs" role="tablist" aria-label={content.usecases.eyebrow}>
        {content.usecases.tabs.map((t, i) => (
          <button
            key={t.id}
            role="tab"
            aria-selected={i === active}
            className={i === active ? "uc-tab is-active" : "uc-tab"}
            onClick={() => setActive(i)}
          >
            <span className="uc-tab-no">{String(i + 1).padStart(2, "0")}</span>
            {t.label}
          </button>
        ))}
      </div>
      <div className="usecase-panel" role="tabpanel">
        <div className="usecase-copy">
          <h3>{tab.title}</h3>
          <p>{tab.copy}</p>
          <ul className="check-list">
            {tab.points.map((p) => (
              <li key={p}>
                <span className="tick" aria-hidden="true">✓</span>
                {p}
              </li>
            ))}
          </ul>
        </div>
        <figure className="browser-frame">
          <div className="browser-bar" aria-hidden="true">
            <span className="browser-dots"><i /><i /><i /></span>
            <span className="browser-url">ecommerce.sirophp.com</span>
          </div>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={SHOTS[tab.id]} alt={tab.shotAlt} width={1440} height={900} loading="lazy" />
          <figcaption>{tab.shotCaption}</figcaption>
        </figure>
      </div>
    </div>
  );
}

type Filter = "all" | "plugins" | "themes" | "free" | "pro" | "planned";

export function Marketplace({ content, locale }: { content: Content; locale: Locale }) {
  const [filter, setFilter] = useState<Filter>("all");
  const [query, setQuery] = useState("");
  const m = content.marketplace;
  const items = useMemo(() => {
    const q = query.trim().toLowerCase();
    return catalog.filter((item) => {
      if (filter === "plugins" && item.type !== "plugin") return false;
      if (filter === "themes" && item.type !== "theme") return false;
      if (filter === "free" && !(item.edition === "free" && item.status === "published")) return false;
      if (filter === "pro" && !(item.edition === "pro" && item.status === "published")) return false;
      if (filter === "planned" && item.status !== "planned") return false;
      if (q && !`${item.name} ${item.desc[locale]}`.toLowerCase().includes(q)) return false;
      return true;
    });
  }, [filter, query, locale]);
  const filters: Array<{ id: Filter; label: string }> = [
    { id: "all", label: m.filters.all },
    { id: "plugins", label: m.filters.plugins },
    { id: "themes", label: m.filters.themes },
    { id: "free", label: m.filters.free },
    { id: "pro", label: m.filters.pro },
    { id: "planned", label: m.filters.planned },
  ];
  return (
    <div className="marketplace">
      <div className="market-controls">
        <div className="market-filters" role="group" aria-label={m.eyebrow}>
          {filters.map((f) => (
            <button
              key={f.id}
              className={filter === f.id ? "chip is-active" : "chip"}
              aria-pressed={filter === f.id}
              onClick={() => setFilter(f.id)}
            >
              {f.label}
            </button>
          ))}
        </div>
        <label className="market-search">
          <span className="sr-only">{m.searchLabel}</span>
          <input
            type="search"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={m.searchPlaceholder}
          />
        </label>
      </div>
      <p className="market-count" aria-live="polite">
        {items.length} / {catalog.length} {m.countLabel}
      </p>
      {items.length === 0 ? (
        <p className="note-box">{m.empty}</p>
      ) : (
        <ul className="market-grid">
          {items.map((item) => (
            <li key={item.name} className="market-item">
              <div className="market-item-top">
                <span className="market-kind">{item.type === "plugin" ? m.badges.plugin : m.badges.theme}</span>
                <span className={`badge badge-${item.status === "planned" ? "planned" : item.edition}`}>
                  {item.status === "planned" ? m.badges.planned : item.edition === "free" ? m.badges.free : m.badges.pro}
                </span>
              </div>
              <h3>{item.name}</h3>
              <p>{item.desc[locale]}</p>
            </li>
          ))}
        </ul>
      )}
      <p className="note-box">{m.note}</p>
    </div>
  );
}

export function IntroVideo({ content }: { content: Content }) {
  const ref = useRef<HTMLVideoElement>(null);
  const [playing, setPlaying] = useState(false);
  useEffect(() => {
    const video = ref.current;
    if (!video) return;
    const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (!reduced) {
      video.play().then(() => setPlaying(true)).catch(() => setPlaying(false));
    }
  }, []);
  const toggle = () => {
    const video = ref.current;
    if (!video) return;
    if (video.paused) {
      video.play().then(() => setPlaying(true)).catch(() => undefined);
    } else {
      video.pause();
      setPlaying(false);
    }
  };
  return (
    <figure className="video-frame">
      <video
        ref={ref}
        muted
        loop
        playsInline
        preload="metadata"
        poster="/media/intro-poster.webp"
        aria-label={content.video.title}
        onPlay={() => setPlaying(true)}
        onPause={() => setPlaying(false)}
      >
        <source src="/media/intro.mp4" type="video/mp4" />
        <source src="/media/intro.webm" type="video/webm" />
      </video>
      <button type="button" className="video-toggle" onClick={toggle} aria-pressed={playing}>
        {playing ? content.video.pause : content.video.play}
      </button>
      <figcaption>{content.video.caption}</figcaption>
    </figure>
  );
}
