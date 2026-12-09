import type { Content } from "./types";

export const en: Content = {
  meta: {
    title: "SiroCommerce — Self-hosted ecommerce for D2C, B2B and marketplaces",
    description:
      "Open-source, self-hosted ecommerce: one core for D2C, B2B wholesale and marketplace-lite. 52 first-party plugins, 18 industry presets, an 879-operation OpenAPI, and a live demo you can open now.",
    keywords: [
      "self-hosted ecommerce",
      "open source ecommerce platform",
      "B2B commerce",
      "marketplace software",
      "headless commerce",
      "Vietnam payment gateway",
      "SiroCommerce",
    ],
    ogLocale: "en_US",
    htmlLang: "en",
  },
  ui: {
    skip: "Skip to content",
    menu: "Menu",
    close: "Close",
    language: "Language",
    switchTo: "Switch to Vietnamese",
    currentLanguage: "English",
    arrow: "→",
    external: "(opens in a new tab)",
  },
  nav: [
    { label: "Use cases", href: "#usecases" },
    { label: "Capabilities", href: "#capabilities" },
    { label: "Marketplace", href: "#marketplace" },
    { label: "Why Siro", href: "#why" },
    { label: "Editions", href: "#editions" },
    { label: "FAQ", href: "#faq" },
  ],
  cta: {
    talk: "Talk to us",
    features: "Explore capabilities",
    demo: "Open the live demo",
    github: "Community on GitHub",
    getStarted: "Get started",
    emailSubject: "SiroCommerce introduction",
    waitlistSubject: "SiroCommerce Pro updates",
  },
  hero: {
    eyebrow: "Open source · Self-hosted · MIT Community edition",
    title: "One commerce core for D2C, B2B and marketplace — on your infrastructure.",
    lead:
      "SiroCommerce runs the storefront in this screenshot in production today. Install the free Community edition on your own server, connect your own payment and shipping providers, and keep every order, price and customer record in your database — not in a vendor's.",
    notes: ["No per-order platform fee", "Your server, your database", "Demo is the real product"],
    shotAlt: "The live SiroCommerce demo storefront homepage",
    shotCaption: "Live demo storefront at ecommerce.sirophp.com — the same code you install.",
    mobileAlt: "The live demo storefront on a phone",
  },
  proof: [
    { value: "52", label: "first-party plugins in the merged catalog" },
    { value: "49", label: "plugins published today" },
    { value: "18", label: "industry presets, one click to apply" },
    { value: "879", label: "OpenAPI operations (749 paths)" },
    { value: "MIT", label: "Community license, free to self-host" },
  ],
  proofNote: "Counts from the first-party catalog and the published OpenAPI contract — see the proof section for sources.",
  video: {
    eyebrow: "22 seconds, no sales deck",
    title: "See the actual storefront move.",
    lead: "A short tour built from real screenshots of the live demo: home, category, product page, and the numbers behind the catalog.",
    play: "Play video",
    pause: "Pause video",
    caption: "Recorded from the live demo storefront. Silent by design — open the demo to click through it yourself.",
  },
  usecases: {
    eyebrow: "One core, three ways to sell",
    title: "Start with one business model. Add the next without a replatform.",
    lead:
      "Catalog, pricing, checkout, orders and fulfillment are shared. Channels and policies change per store, so a wholesale account and a retail buyer can run on the same catalog without stepping on each other.",
    tabs: [
      {
        id: "d2c",
        label: "D2C store",
        title: "A storefront that reads like a magazine, checks out like a machine.",
        copy: "Editorial product pages, guest checkout, promotions and subscriptions — with Vietnamese and international payment rails activated by your own merchant credentials.",
        points: ["18 industry presets, then your own theme", "Guest and account checkout, COD to Stripe", "Vouchers, gift cards, store credit, loyalty points"],
        shotAlt: "Product page on the live demo storefront",
        shotCaption: "Product page from the live demo.",
      },
      {
        id: "b2b",
        label: "B2B wholesale",
        title: "Quotes and contract pricing in the same order pipeline as retail.",
        copy: "Company accounts, buyer roles, price lists and quote-to-order approvals sit next to the retail checkout. No second system to reconcile at month end.",
        points: ["Company accounts and buyer approvals", "Price lists and negotiated pricing", "Quote-to-order with an audit trail"],
        shotAlt: "Category page with filters on the live demo storefront",
        shotCaption: "Category browsing with filters, live demo.",
      },
      {
        id: "marketplace",
        label: "Marketplace lite",
        title: "Bring third-party sellers in early, without betting the company on it.",
        copy: "Vendor catalogs, commission snapshots and a payout ledger with bank CSV export. Start lite; the full marketplace package is on the roadmap, and we say so plainly.",
        points: ["Vendor catalog and visibility controls", "Commission snapshots per order", "Payout ledger with bank export"],
        shotAlt: "Search results on the live demo storefront",
        shotCaption: "Search and featured products, live demo.",
      },
    ],
  },
  capabilities: {
    eyebrow: "What ships in the box",
    title: "Commerce depth without a stack of third-party plugins.",
    lead:
      "The core covers the work that usually gets stitched together from a cart plugin, a tax plugin, a subscription app and a reporting tool.",
    items: [
      { icon: "box", title: "Catalog and media", copy: "Variants, multi-warehouse stock, WebP/AVIF derivatives and CDN-ready media URLs.", tag: "Included" },
      { icon: "card", title: "Checkout and payments", copy: "COD, bank transfer, VNPay, MoMo, Stripe and PayPal. Activate each with your own credentials.", tag: "Included" },
      { icon: "truck", title: "Shipping and pickup", copy: "GHN, Viettel Post and DHL adapters, plus click-and-collect with pickup points.", tag: "Included" },
      { icon: "tag", title: "Pricing, tax and promotions", copy: "B2B price lists, tax zones, vouchers, gift cards, store credit and member deals.", tag: "Included" },
      { icon: "repeat", title: "Subscriptions", copy: "Plans, recurring orders, renewal handling and a subscriber portal.", tag: "Included" },
      { icon: "store", title: "Marketplace lite", copy: "Vendors, commission snapshots and a payout ledger with bank CSV export.", tag: "Lite" },
      { icon: "chart", title: "Operations", copy: "Health checks, Prometheus metrics, backup drills, audit trail and consent controls.", tag: "Included" },
      { icon: "code", title: "Headless API", copy: "REST and OpenAPI (749 paths, 879 operations), webhooks, a decoupled storefront and a separate admin app.", tag: "Included" },
    ],
  },
  marketplace: {
    eyebrow: "First-party marketplace",
    title: "Every plugin and theme, with its real status.",
    lead:
      "52 first-party plugins in the merged catalog: 49 published (48 free, Affiliate under a Pro license) and 3 planned. 5 themes published: Fashion, Pharmacy and Food & Beverage free; Atelier Noir and Apothecary Calm under a Pro license. Planned means not downloadable today — we label it instead of hiding it.",
    searchLabel: "Search the catalog",
    searchPlaceholder: "Search plugins and themes…",
    filters: { all: "All", plugins: "Plugins", themes: "Themes", free: "Free", pro: "Pro license", planned: "Planned" },
    badges: { free: "Free", pro: "Pro license", planned: "Planned", plugin: "Plugin", theme: "Theme" },
    empty: "Nothing matches that search yet.",
    countLabel: "items shown",
    note: "Catalog snapshot from the first-party ecosystem registry. A Pro license covers the named add-on; the full Pro edition is still in development.",
  },
  industries: {
    eyebrow: "Themes that start close to done",
    title: "18 industry presets, then make it yours.",
    lead:
      "Apply a preset in the admin, then adjust color, type, header, footer, product cards and homepage sections. No template marketplace required.",
    note: "Presets are starting points, not locked templates. A store can clone a preset, keep its own theme key and change layout per channel.",
    items: [
      "Fashion", "Beauty", "Pharmacy", "Food & beverage", "Electronics", "B2B",
      "Grocery", "Cosmetics", "Footwear", "Jewelry", "Furniture", "Sports",
      "Pets", "Baby", "Books", "Flowers", "Supplements", "Auto parts",
    ],
    presetAlt: "preset preview",
  },
  operations: {
    eyebrow: "Built for people who run the store",
    title: "Run it like infrastructure, not a black box.",
    lead:
      "You get the endpoints, jobs and records needed to operate commerce after launch: health, metrics, backups, audit and consent.",
    points: [
      "Your database and your backups",
      "Health and readiness endpoints",
      "Queue-backed jobs with retries",
      "Audit trail and privacy controls",
    ],
    panelTitle: "Operations surface",
    panelTag: "Included",
    panelRows: [
      { label: "API health and readiness", value: "Endpoints included" },
      { label: "Background jobs", value: "Queue-backed" },
      { label: "Backups and restore", value: "Runbook ready" },
      { label: "Metrics", value: "Prometheus" },
      { label: "Audit and consent", value: "Built in" },
    ],
  },
  proofSection: {
    eyebrow: "Capability proof",
    title: "Numbers you can check, not logos you can't.",
    lead: "We are early, so we publish counts with their sources instead of borrowing credibility. Every figure below traces to the catalog, the API contract or the live demo.",
    rows: [
      { value: "52", label: "first-party plugins in the merged catalog", source: "Ecosystem registry snapshot" },
      { value: "49", label: "plugins published (48 free + Affiliate Pro license)", source: "Ecosystem registry snapshot" },
      { value: "5", label: "themes published (3 free, 2 Pro license)", source: "Ecosystem registry snapshot" },
      { value: "18", label: "industry presets in the admin", source: "Theme preset registry" },
      { value: "749 / 879", label: "OpenAPI paths / operations", source: "Published OpenAPI contract" },
      { value: "Live", label: "demo storefront running this codebase", source: "ecommerce.sirophp.com" },
    ],
    note: "No customer logos, testimonials or growth figures on this page — when we have named customers who agree to be named, they will appear here with dates.",
  },
  why: {
    "eyebrow": "Why teams choose SiroCommerce",
    "title": "The honest reasons to pick us — and the cases where you shouldn't.",
    "lead": "Hosted SaaS wins on zero-ops and app ecosystems. WordPress and enterprise suites win on installed base. We win where ownership, one core for several models, and no platform tax on growth matter more.",
    "reasons": [
      {
        "title": "No platform tax on growth",
        "copy": "Community is MIT and self-hosted: no per-order fee, no revenue tier that forces an upgrade, no surcharge for using your own payment gateway. Growth raises your server bill, not a platform invoice.",
        "evidence": "MIT license · editions & TCO below"
      },
      {
        "title": "One core, several business models",
        "copy": "D2C checkout, B2B companies with price lists and quote approvals, marketplace-lite vendors and subscriptions share one catalog and one order pipeline — instead of a paid add-on per model.",
        "evidence": "Use cases above · B2B, vendor and subscription modules in the core"
      },
      {
        "title": "Free first-party depth",
        "copy": "48 of the 49 published plugins are free and first-party — abandoned cart, loyalty, wallet, POS, auctions, bulk import and more — so common features are not rented app by app.",
        "evidence": "Marketplace catalog above, with Free / Pro / Planned badges"
      },
      {
        "title": "Local rails, open API",
        "copy": "VNPay, MoMo, COD, bank transfer, GHN and Viettel Post sit next to Stripe, PayPal and DHL, activated with your credentials. The 879-operation OpenAPI is the same surface our storefront and admin use.",
        "evidence": "Payment/shipping code · published OpenAPI contract"
      }
    ],
    "fitTitle": "Choose SiroCommerce if…",
    "fit": [
      "You have (or can hire) engineering capacity and want to own code and data",
      "You sell retail and wholesale, or plan marketplace/subscription revenue",
      "Vietnamese or regional payment and shipping rails matter to your checkout",
      "You refuse per-order platform fees and revenue-tier pricing"
    ],
    "notFitTitle": "Pick something else if…",
    "notFit": [
      "You want hosted, zero-ops commerce and never want to run a server",
      "Your sales depend today on Amazon, eBay or TikTok Shop connectors — ours are not shipped yet",
      "You need a niche app from a marketplace of thousands; our catalog is first-party only",
      "You need a named SLA and 24/7 support contract today; Pro is still in development"
    ],
    "note": "We would rather lose a deal on this page than win it on a claim we cannot prove. Check the live demo and the catalog status badges — planned means planned."
  },
  editions: {
    eyebrow: "Editions, honestly",
    title: "Community is free and complete. Pro is not finished — here's the line.",
    lead:
      "The Community edition is the full commerce core under MIT, self-hosted. Pro add-ons are licensed per add-on today; the packaged Pro edition is in development and not on sale.",
    community: {
      name: "Community",
      badge: "Free · MIT",
      price: "Self-hosted, no license fee",
      copy: "For teams that want to own the stack and have the engineering capacity to run it.",
      cta: "Get Community on GitHub",
    },
    pro: {
      name: "Pro",
      badge: "In development",
      price: "Add-ons licensed; edition not on sale",
      copy: "For multi-store operators who need packaged theming, governance and support when it ships.",
      cta: "Get Pro updates",
    },
    tableHead: { feature: "Capability", community: "Community (today)", pro: "Pro (planned)" },
    rows: [
      { label: "Commerce core: catalog, checkout, orders", community: "Included", pro: "Included" },
      { label: "D2C + B2B + marketplace lite", community: "Included", pro: "Included" },
      { label: "18 industry presets, 3 free themes", community: "Included", pro: "Included" },
      { label: "48 free first-party plugins", community: "Included", pro: "Included" },
      { label: "Pro-license add-ons (Affiliate, 2 themes)", community: "Licensed per add-on", pro: "Bundled (planned)" },
      { label: "Packaged multi-store theming", community: "Manual per store", pro: "Planned" },
      { label: "SSO / SAML, audit export", community: "—", pro: "Planned" },
      { label: "Priority support and SLA", community: "Community", pro: "Planned" },
      { label: "Hosting", community: "Your infrastructure", pro: "Your infrastructure" },
    ],
    tcoTitle: "What it actually costs to run",
    tco: [
      "License: Community is MIT — no per-order or per-seat platform fee, ever.",
      "Infrastructure: you pay your own server, database, cache and object storage bills.",
      "Providers: payment and shipping fees go to your providers under your contracts.",
      "People: budget engineering time for deployment, upgrades and backups — or talk to us about help.",
    ],
    note: "Pro is not on sale yet. We publish final scope and pricing when it ships; nothing in the Pro column is sold as an existing feature today.",
  },
  getStarted: {
    eyebrow: "Get started",
    title: "Three ways in. Pick by how much time you have.",
    lead: "Two minutes to look, an afternoon to install, or one email if you want a second pair of eyes first.",
    paths: [
      {
        no: "01",
        title: "Open the live demo",
        copy: "The real storefront, running this codebase in production. Browse, search, open a product, start a checkout.",
        cta: "Open the live demo",
        kind: "demo",
      },
      {
        no: "02",
        title: "Install Community yourself",
        copy: "Clone the Community repository and self-host under MIT. Your server, your data, upgrade at your own pace.",
        cta: "Community on GitHub",
        kind: "github",
      },
      {
        no: "03",
        title: "Talk to the team",
        copy: "Send your business model, rough catalog size and providers. We reply by email with the next technical questions.",
        cta: "Email the team",
        kind: "contact",
      },
    ],
  },
  faq: {
    eyebrow: "Questions, answered",
    title: "What teams ask before they start.",
    lead: "Short answers, including the ones about money and limits.",
    items: [
      { question: "Why choose SiroCommerce over a hosted SaaS or a WordPress/Bagisto stack?", answer: "Choose it for ownership without giving up depth: MIT self-hosting with no per-order platform fee, D2C + B2B + marketplace-lite + subscriptions in one free core, 48 free first-party plugins, Vietnamese payment/shipping rails in the code, and an 879-operation OpenAPI. Hosted SaaS still wins on zero-ops and app ecosystems; WordPress/Bagisto still win on installed base and third-party extensions." },
      { question: "When should we not choose SiroCommerce?", answer: "If you want hosted zero-ops commerce, if your sales depend today on Amazon/eBay/TikTok Shop connectors (not shipped yet), if you need a niche app from a marketplace of thousands, or if you need a named SLA and 24/7 support today. We list these limits on the page instead of burying them." },
      {
        question: "Is SiroCommerce free? What will it cost in total?",
        answer:
          "Community is MIT-licensed and free to self-host, with no per-order platform fee. Your real costs are infrastructure (server, database, cache, storage), payment/shipping provider fees under your own contracts, and engineering time for deployment and upgrades. Pro add-ons are licensed per add-on; the packaged Pro edition is not on sale yet.",
      },
      {
        question: "Do I have to run it on SiroCommerce cloud?",
        answer:
          "No — there is no required cloud. You install on infrastructure you control and keep the database. This marketing site is static; the demo at ecommerce.sirophp.com is our own deployment of the same code.",
      },
      {
        question: "Can I migrate from Shopify, WooCommerce or Bagisto?",
        answer:
          "Catalog, customers and orders can be imported through the API and admin importers; redirects and SEO mapping need a plan per store. We would rather scope your migration honestly by email than promise a one-click move we have not tested on your data.",
      },
      {
        question: "Does it support Vietnamese payments and shipping?",
        answer:
          "Yes. VNPay, MoMo, GHN and Viettel Post integrations are in the codebase and activate with your merchant credentials. International options include Stripe, PayPal and DHL.",
      },
      {
        question: "What are the limits today?",
        answer:
          "Marketplace is 'lite' — vendors, commissions and payouts, not a full multi-vendor suite. The packaged Pro edition (SSO, audit export, SLA) is in development. Three catalog plugins are planned, not published. We label all of this on the page instead of burying it.",
      },
      {
        question: "Can we run D2C and B2B on one catalog?",
        answer:
          "Yes. Companies, price lists, quotes and approvals sit next to retail checkout. Store and channel scope keep catalogs, pricing and themes separate where they need to be.",
      },
      {
        question: "Is this a SaaS product?",
        answer:
          "No. It is self-hosted software. Your team owns the deployment, data and upgrades. Paid add-ons and the future Pro edition add licensing and support on top of the same codebase.",
      },
    ],
  },
  contact: {
    eyebrow: "Contact",
    title: "Tell us what you are building.",
    lead:
      "Send the business model, rough catalog size and the providers you need. We will reply by email with the next technical questions.",
    button: "Email the team",
    note: "Prefer a short call? Mention your timezone and we will propose a slot.",
  },
  footer: {
    tagline: "Self-hosted commerce for teams that want to own the stack.",
    columns: [
      {
        title: "Product",
        links: [
          { label: "Use cases", href: "#usecases" },
          { label: "Capabilities", href: "#capabilities" },
          { label: "Marketplace", href: "#marketplace" },
          { label: "Industries", href: "#industries" },
          { label: "Editions", href: "#editions" },
        ],
      },
      {
        title: "Ecosystem",
        links: [
          { label: "Live demo", href: "https://ecommerce.sirophp.com" },
          { label: "Community on GitHub", href: "https://github.com/SiroSoft/SiroCommerce-Community" },
          { label: "FAQ", href: "#faq" },
          { label: "Get started", href: "#get-started" },
        ],
      },
      {
        title: "Contact",
        links: [
          { label: "Email", href: "#contact" },
          { label: "Talk to us", href: "#contact" },
        ],
      },
    ],
    rights: "© 2026 SiroCommerce. All rights reserved.",
    madeIn: "Self-hosted commerce, made in Vietnam.",
  },
};
