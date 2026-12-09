export type Locale = "en" | "vi" | "de" | "ja" | "zh";
export const locales: Locale[] = ["en", "vi", "de", "ja", "zh"];
export const hreflangByLocale: Record<Locale, string> = { en: "en", vi: "vi", de: "de", ja: "ja", zh: "zh-Hans" };
export const defaultLocale: Locale = "en";

export type IconName =
  | "bag"
  | "building"
  | "store"
  | "box"
  | "card"
  | "truck"
  | "tag"
  | "repeat"
  | "chart"
  | "code"
  | "shield"
  | "check";

export type Capability = { icon: IconName; title: string; copy: string; tag: string };

export type Content = {
  meta: {
    title: string;
    description: string;
    keywords: string[];
    ogLocale: string;
    htmlLang: string;
  };
  ui: {
    skip: string;
    menu: string;
    close: string;
    language: string;
    switchTo: string;
    currentLanguage: string;
    arrow: string;
    external: string;
  };
  nav: Array<{ label: string; href: string }>;
  cta: {
    talk: string;
    features: string;
    demo: string;
    github: string;
    getStarted: string;
    emailSubject: string;
    waitlistSubject: string;
  };
  hero: {
    eyebrow: string;
    title: string;
    lead: string;
    notes: string[];
    shotAlt: string;
    shotCaption: string;
    mobileAlt: string;
  };
  proof: Array<{ value: string; label: string }>;
  proofNote: string;
  video: {
    eyebrow: string;
    title: string;
    lead: string;
    play: string;
    pause: string;
    caption: string;
  };
  usecases: {
    eyebrow: string;
    title: string;
    lead: string;
    tabs: Array<{
      id: "d2c" | "b2b" | "marketplace";
      label: string;
      title: string;
      copy: string;
      points: string[];
      shotAlt: string;
      shotCaption: string;
    }>;
  };
  capabilities: {
    eyebrow: string;
    title: string;
    lead: string;
    items: Capability[];
  };
  marketplace: {
    eyebrow: string;
    title: string;
    lead: string;
    searchLabel: string;
    searchPlaceholder: string;
    filters: { all: string; plugins: string; themes: string; free: string; pro: string; planned: string };
    badges: { free: string; pro: string; planned: string; plugin: string; theme: string };
    empty: string;
    countLabel: string;
    note: string;
  };
  industries: {
    eyebrow: string;
    title: string;
    lead: string;
    note: string;
    items: string[];
    presetAlt: string;
  };
  operations: {
    eyebrow: string;
    title: string;
    lead: string;
    points: string[];
    panelTitle: string;
    panelTag: string;
    panelRows: Array<{ label: string; value: string }>;
  };
  proofSection: {
    eyebrow: string;
    title: string;
    lead: string;
    rows: Array<{ value: string; label: string; source: string }>;
    note: string;
  };
  why: {
    eyebrow: string;
    title: string;
    lead: string;
    reasons: Array<{ title: string; copy: string; evidence: string }>;
    fitTitle: string;
    fit: string[];
    notFitTitle: string;
    notFit: string[];
    note: string;
  };
  editions: {
    eyebrow: string;
    title: string;
    lead: string;
    community: { name: string; badge: string; price: string; copy: string; cta: string };
    pro: { name: string; badge: string; price: string; copy: string; cta: string };
    tableHead: { feature: string; community: string; pro: string };
    rows: Array<{ label: string; community: string; pro: string }>;
    tcoTitle: string;
    tco: string[];
    note: string;
  };
  getStarted: {
    eyebrow: string;
    title: string;
    lead: string;
    paths: Array<{ no: string; title: string; copy: string; cta: string; kind: "demo" | "github" | "contact" }>;
  };
  faq: {
    eyebrow: string;
    title: string;
    lead: string;
    items: Array<{ question: string; answer: string }>;
  };
  contact: {
    eyebrow: string;
    title: string;
    lead: string;
    button: string;
    note: string;
  };
  footer: {
    tagline: string;
    columns: Array<{ title: string; links: Array<{ label: string; href: string }> }>;
    rights: string;
    madeIn: string;
  };
};
