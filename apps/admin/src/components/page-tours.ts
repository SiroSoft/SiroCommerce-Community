// Curated guided tours for every admin page.
//
// This registry is the single source of truth for page tours: the tour
// engine (guided-tour.tsx) resolves the tour for the current route from it,
// and the Help page lists every module from it. Copy describes only
// features that exist on the page — when a page changes, update its tour
// here in the same commit.
//
// Anchors are stable `data-tour` hooks, never visible text:
//   sidebar / global-search   app chrome (every page)
//   page-header               PageHeader component (title + actions)
//   page-content              dashboard layout <main> (every page)
//   dashboard-stats, orders-table, theme-builder, staff-assistant-panel,
//   help-search, api-docs-search   page-specific regions

export interface TourStep {
  target: string;
  title: string;
  body: string;
  href?: string;
}

export interface PageTour {
  /** Stable id, also the localStorage "seen" key suffix. */
  id: string;
  /** Canonical route this tour belongs to (detail routes use the pattern). */
  route: string;
  /** Human label, matching the sidebar where one exists. */
  label: string;
  /** Help-page grouping, matching the sidebar groups. */
  group: string;
  /** One-line summary shown on the Help page. */
  summary: string;
  steps: TourStep[];
}

const header = (title: string, body: string): TourStep => ({
  target: '[data-tour="page-header"]',
  title,
  body,
});
const content = (title: string, body: string): TourStep => ({
  target: '[data-tour="page-content"]',
  title,
  body,
});
const search = (body: string): TourStep => ({
  target: '[data-tour="global-search"]',
  title: "Jump anywhere",
  body,
});

export const WELCOME_TOUR_ID = "admin-welcome";

export const WELCOME_TOUR_STEPS: TourStep[] = [
  {
    target: '[data-tour="sidebar"]',
    title: "Navigation, scoped by role",
    body: "Every section here respects your role. You only see what you are allowed to operate — owners see all 26 sections.",
  },
  {
    target: '[data-tour="global-search"]',
    title: "Search orders, products, customers",
    body: "Type at least 2 characters to search live records. Tip: press Ctrl+K anywhere to jump here instantly.",
    href: "/",
  },
  {
    target: '[data-tour="dashboard-stats"]',
    title: "Store health at a glance",
    body: "Revenue, orders and refunds update live. Click any card to drill into the underlying workspace.",
    href: "/",
  },
  {
    target: '[data-tour="orders-table"]',
    title: "Orders with bulk power",
    body: "Select many orders to transition, refund or print them together. Open one for payments, timeline and returns.",
    href: "/orders",
  },
  {
    target: '[data-tour="staff-assistant-panel"]',
    title: "AI staff assistant",
    body: "Open Extensions -> Staff Assistant, enter a product/order ID and ask in natural language. Read-only, role-gated and owner-only for customer PII.",
    href: "/extensions/siro%2Fstaff-assistant",
  },
  {
    target: '[data-tour="theme-builder"]',
    title: "Theme builder",
    body: "Change any storefront look without a deploy: edit tokens, preview, then publish. Revisions let you roll back.",
    href: "/storefront/theme",
  },
];

export const PAGE_TOUR_CATALOG: readonly PageTour[] = [
  {
    id: WELCOME_TOUR_ID,
    route: "/",
    label: "Dashboard",
    group: "Overview",
    summary: "Store health at a glance: revenue, orders, refunds and what needs attention today.",
    steps: WELCOME_TOUR_STEPS,
  },
  {
    id: "admin-action-center",
    route: "/action-center",
    label: "Action Center",
    group: "Overview",
    summary: "Operational actions that need attention, grouped so you can rescue stuck work fast.",
    steps: [
      header("Action Center", "Review operational actions requiring attention — stuck orders, failed jobs and anything the system flags for a human."),
      content("Work the queue", "Each bucket lists the affected records. Open one to jump straight to the order or job, or run a rescue command from here."),
      content("Execute with care", "Commands run against the real backend and are audit-logged. Search operations first when you know the record you are looking for."),
    ],
  },
  {
    id: "admin-launch",
    route: "/launch",
    label: "Launch checklist",
    group: "Overview",
    summary: "Everything a fresh store needs before it can take orders, checked read-only.",
    steps: [
      header("Launch checklist", "Everything a fresh store needs before it can take orders. Each check is read-only and never exposes provider secrets."),
      content("Fix what is flagged", "Checks cover catalog, payments, shipping and providers. A failed check tells you exactly which workspace fixes it."),
      content("Seed demo data", "On an empty store you can seed demo products, categories and pages to explore safely before going live."),
    ],
  },
  {
    id: "admin-reporting",
    route: "/reporting",
    label: "Reporting",
    group: "Overview",
    summary: "Merchant insights: funnel, retention, product performance and exports for a date window.",
    steps: [
      header("Reporting", "Merchant insights and bounded aggregate signals for the selected date window."),
      content("Pick a window, then read", "Apply a date range to refresh the funnel estimate, retention and product performance panels together."),
      content("Export for deeper work", "Exports download the same aggregates the panels show, so numbers in a spreadsheet always match this page."),
    ],
  },
  {
    id: "admin-orders",
    route: "/orders",
    label: "Orders",
    group: "Orders",
    summary: "Every order in the active store/channel scope, with bulk transition, refund and print.",
    steps: [
      {
        target: '[data-tour="sidebar"]',
        title: "Orders in the admin",
        body: "Use the sidebar to move between order, fulfillment and customer surfaces. Your role controls what is visible.",
      },
      content("Orders workspace", "This page lists orders in the active store/channel scope. Search, filter and open an order to manage payment, timeline, returns and fulfillment."),
      {
        target: '[data-tour="orders-table"]',
        title: "Bulk order actions",
        body: "Select multiple orders to transition, refund or print them together. Open one order for its full timeline.",
      },
    ],
  },
  {
    id: "admin-order-detail",
    route: "/orders/[id]",
    label: "Order detail",
    group: "Orders",
    summary: "One order end to end: items, payments, fulfillment, refunds, returns and timeline.",
    steps: [
      content("One order, whole story", "Items, payments and fulfillment state for this order live here. Amounts and statuses are backend-authoritative — this page never recomputes money."),
      content("Act on the order", "Transition status, capture or refund payments, and handle returns from the panels on this page. Every action is recorded on the timeline."),
      content("Print documents", "Packing slips and invoices print from the bulk print view — select orders on the list, or print this one from its actions."),
    ],
  },
  {
    id: "admin-orders-print",
    route: "/orders/print",
    label: "Print orders",
    group: "Orders",
    summary: "Batch packing slips and invoices for the orders you selected.",
    steps: [
      content("Packing slips & invoices", "This view renders print-ready documents for the selected orders. Switch between packing slips and invoices before printing."),
      content("Check before you print", "Each document shows items, quantities and totals exactly as the backend recorded them."),
      search("Need a different order in the batch? Search it, select it on the orders list, and print again."),
    ],
  },
  {
    id: "admin-fulfillment",
    route: "/fulfillment",
    label: "Fulfillment",
    group: "Orders",
    summary: "Allocate, track, ship, deliver, cancel, return and label through the Admin API contract.",
    steps: [
      header("Fulfillment", "Allocate, track, ship, deliver, cancel, return, and label through the Admin API contract."),
      content("Allocate first", "Reserve stock from a source for an order, then advance it through picking and shipping. Tracking updates flow back to the order."),
      content("Returns and labels", "Request a return against a shipment and create carrier labels from the shipments panel."),
    ],
  },
  {
    id: "admin-pickup-points",
    route: "/pickup-points",
    label: "Pickup points",
    group: "Orders",
    summary: "Click & Collect counters, each drawing stock from one inventory source.",
    steps: [
      header("Pickup points", "Click & Collect counters. Each point draws from one inventory source; quotes fail closed when the source cannot cover the cart."),
      content("Add a counter", "Create a point with its address and source, then shoppers can choose it at checkout when stock allows."),
      content("Disable safely", "Disabling a point stops new pickup orders there without touching orders already placed."),
    ],
  },
  {
    id: "admin-products",
    route: "/products",
    label: "Products",
    group: "Catalog",
    summary: "Manage your product catalog, pricing and stock — create, import, export and bulk-edit.",
    steps: [
      header("Products", "Manage your product catalog, pricing and stock. Create a product here, or import a catalog file in bulk."),
      content("Find and filter", "Search by name or SKU, filter by category and status, then open a product to edit variants, media and pricing."),
      content("Export anytime", "Export the filtered selection to a spreadsheet — the export matches exactly what the table shows."),
      search("Search a SKU or product name from anywhere with Ctrl+K and jump straight to it."),
    ],
  },
  {
    id: "admin-product-detail",
    route: "/products/[id]",
    label: "Product detail",
    group: "Catalog",
    summary: "Edit one product: content, variants, prices, media, categories and SEO.",
    steps: [
      content("Edit the product", "Name, description, pricing and status for this product. Changes save to the backend and reflect on the storefront immediately."),
      content("Variants carry the stock", "Each variant has its own SKU, price and inventory. Add variants for sizes or colors instead of duplicating the product."),
      content("Media and categories", "Upload gallery images and assign categories so shoppers can find this product in browse and search."),
    ],
  },
  {
    id: "admin-categories",
    route: "/categories",
    label: "Categories",
    group: "Catalog",
    summary: "Organize products into categories for browsing and filtering.",
    steps: [
      header("Categories", "Organize products into categories for browsing and filtering on the storefront."),
      content("Build the tree", "Create categories and nest them. A product can sit in several categories at once."),
      content("Rename with care", "Renaming a category updates storefront navigation; product assignments stay intact."),
    ],
  },
  {
    id: "admin-tags",
    route: "/tags",
    label: "Tags",
    group: "Catalog",
    summary: "Labels that group products and posts across the storefront.",
    steps: [
      header("Tags", "Labels that group products and posts across the storefront — lighter-weight than categories."),
      content("Create and reuse", "Add a tag once, then attach it to products or posts wherever the label helps shoppers filter."),
      content("Tags vs categories", "Categories build the browse tree; tags cut across it for campaigns and collections."),
    ],
  },
  {
    id: "admin-inventory",
    route: "/inventory",
    label: "Inventory",
    group: "Catalog",
    summary: "Live stock per variant and source, with adjustments, transfers and low-stock alerts.",
    steps: [
      header("Inventory", "Inspect live stock for a variant across every store and source."),
      content("Adjust and transfer", "Apply an on-hand adjustment with a reason, or transfer stock between sources. Both are audit-logged."),
      content("Alerts and hints", "Product alerts flag low or negative stock; replenishment hints suggest what to reorder first."),
    ],
  },
  {
    id: "admin-vendors",
    route: "/vendors",
    label: "Vendors",
    group: "Catalog",
    summary: "Marketplace-lite vendor ownership for catalog products, with payouts.",
    steps: [
      header("Vendors", "Marketplace-lite vendor ownership for catalog products."),
      content("Assign products", "Each product can belong to a vendor, which drives commission and payout reporting."),
      content("Payouts", "Open a vendor to review what they are owed and record payouts against it."),
    ],
  },
  {
    id: "admin-commerce",
    route: "/commerce",
    label: "Commerce management",
    group: "Catalog",
    summary: "Coupons, promotions, price rules, product types and lifecycle controls.",
    steps: [
      header("Commerce management", "Contract-backed lifecycle, promotion, site, operations, and event controls in one workspace."),
      content("Coupons and promotions", "Build a coupon with the form builder, preview the server-computed discount, then watch coupon P&L as orders come in."),
      content("Taxonomy and types", "Product types and catalog taxonomy shape how products are structured and filtered."),
      content("Decision audit", "The promotion decision audit shows why a discount did or did not apply to a given cart."),
    ],
  },
  {
    id: "admin-customers",
    route: "/customers",
    label: "Customers",
    group: "Customers",
    summary: "Shoppers (not staff users) and their pricing groups.",
    steps: [
      header("Customers", "Shoppers — not staff users — and the pricing groups they belong to."),
      content("Groups drive pricing", "Create a group and assign shoppers to it; group pricing then applies automatically at checkout."),
      content("Open a customer", "A customer profile shows contact details, orders and support actions such as impersonation for troubleshooting."),
    ],
  },
  {
    id: "admin-customer-detail",
    route: "/customers/[id]",
    label: "Customer detail",
    group: "Customers",
    summary: "One shopper: details, group, orders and support actions.",
    steps: [
      content("Customer details", "Contact information, pricing group and account state for this shopper."),
      content("Support actions", "Impersonate the shopper to reproduce a storefront issue exactly as they see it. Impersonation is time-boxed and logged."),
      search("Jump to one of this shopper's orders from global search by order code."),
    ],
  },
  {
    id: "admin-users",
    route: "/users",
    label: "Staff users",
    group: "Customers",
    summary: "Staff accounts and roles — who can operate which part of the admin.",
    steps: [
      header("Staff users", "Staff accounts for this admin. Roles decide which sections each person can see and operate."),
      content("Invite and manage", "Create a user, assign a role, and deactivate accounts that no longer need access. Export the filtered list when you need a record."),
      content("Least privilege wins", "Give each person the narrowest role that covers their job — the backend enforces it on every request."),
    ],
  },
  {
    id: "admin-user-new",
    route: "/users/new",
    label: "New staff user",
    group: "Customers",
    summary: "Create a staff account with the right role from day one.",
    steps: [
      content("Create the account", "Name, email and role. Pick the least-privileged role that covers the job — you can widen it later."),
      content("Roles scope the admin", "The role controls sidebar sections and actions across the whole admin, enforced by the backend."),
      content("First sign-in", "The new user signs in with the email you set and can change their password from their profile."),
    ],
  },
  {
    id: "admin-user-detail",
    route: "/users/[id]",
    label: "Staff user detail",
    group: "Customers",
    summary: "Edit one staff account: profile, role and access state.",
    steps: [
      content("Edit the account", "Update profile details and role. Role changes take effect on the user's next request."),
      content("Revoke access", "Deactivate the account to cut admin access immediately without deleting its audit history."),
      search("Find another staff account quickly with Ctrl+K."),
    ],
  },
  {
    id: "admin-b2b",
    route: "/b2b",
    label: "B2B operations",
    group: "Customers",
    summary: "Organizations, approvals, negotiated pricing, credit and contracts for wholesale buyers.",
    steps: [
      header("B2B operations", "Organizations, approvals, vendors, and scoped commerce data for wholesale buyers."),
      content("Organizations and groups", "Company accounts with members, approval flows and catalog ownership scoped per organization."),
      content("Negotiated pricing and credit", "Set contract pricing per organization and review credit accounts before orders draw against them."),
    ],
  },
  {
    id: "admin-campaigns",
    route: "/campaigns",
    label: "Marketing campaigns",
    group: "Marketing",
    summary: "Consent-aware lifecycle messaging with bounded, server-owned sending controls.",
    steps: [
      header("Campaign automation", "Bounded controls for consent-aware lifecycle messaging. Sending, recipients, prices, stock, and order state remain server-owned."),
      content("Safety limits first", "Caps and consent rules are enforced by the server, so a campaign can never message shoppers who opted out."),
      content("Lifecycle triggers", "Campaigns react to shopper events — signup, abandoned cart, repeat purchase — rather than blasting the whole list."),
    ],
  },
  {
    id: "admin-flash-sales",
    route: "/flash-sales",
    label: "Flash sales",
    group: "Marketing",
    summary: "Time-boxed deals and member pricing with quantity caps.",
    steps: [
      header("Flash sales", "Time-boxed deals: set the window, the sale price per variant and a quantity cap."),
      content("Create a deal", "Pick the variant, sale price and cap. The storefront shows the deal only inside its start/end window."),
      content("Member deals", "Member-only pricing runs alongside public flash sales for signed-in shoppers."),
    ],
  },
  {
    id: "admin-gift-cards",
    route: "/gift-cards",
    label: "Gift cards & credit",
    group: "Marketing",
    summary: "Issue gift value, watch balances drain at checkout, void on fraud.",
    steps: [
      header("Gift cards & store credit", "Issue gift value, watch balances drain at checkout, void on fraud. Refunds land here via Refund to credit on the order."),
      content("Issue credit", "Create a card or credit balance for a customer; it becomes spendable at checkout right away."),
      content("Outstanding value", "Track total outstanding liability so finance always knows how much gift value is still in shoppers' hands."),
    ],
  },
  {
    id: "admin-ai-copilot",
    route: "/ai-copilot",
    label: "AI copilot queue",
    group: "Marketing",
    summary: "Generate product copy and catalog enrichment drafts — nothing applies until you approve.",
    steps: [
      header("AI copilot queue", "Generate product copy, review drafts and catalog enrichment. Nothing is applied until you approve it."),
      content("Generate a draft", "Ask for copy for a product and the draft lands in the review queue, never directly on the storefront."),
      content("Review queue", "Approve, edit or reject each draft. Only approved copy is written to the catalog."),
    ],
  },
  {
    id: "admin-theme",
    route: "/storefront/theme",
    label: "Theme builder",
    group: "Storefront",
    summary: "Change the storefront look without a deploy: tokens, sections, preview, publish, roll back.",
    steps: [
      {
        target: '[data-tour="sidebar"]',
        title: "Theme builder",
        body: "Theme changes are scoped and revisioned.",
      },
      {
        target: '[data-tour="theme-builder"]',
        title: "Edit and publish safely",
        body: "Change tokens, preview the storefront, then publish. Revisions let you roll back.",
      },
      content("Compose the homepage", "Add allowlisted sections, set brand identity and header/footer, then check the preset gallery for a starting point."),
    ],
  },
  {
    id: "admin-themes",
    route: "/storefront/themes",
    label: "Theme catalog",
    group: "Storefront",
    summary: "Browse installable theme packages and presets for the storefront.",
    steps: [
      header("Theme catalog", "Theme packages and presets you can apply to the storefront."),
      content("Filter and compare", "Filter by edition or search by name. Applying a theme feeds the theme builder — nothing goes live until you publish there."),
      content("Presets vs packages", "Presets recolor the current theme; packages can change layout and sections as well."),
    ],
  },
  {
    id: "admin-pages",
    route: "/pages",
    label: "Pages",
    group: "Storefront",
    summary: "CMS pages with structured blocks, storefront preview and publishable revisions.",
    steps: [
      header("Pages", "Create CMS pages, edit structured blocks, preview the storefront, and publish revisions."),
      content("Build with blocks", "Add blocks to compose the page, then preview exactly how shoppers will see it."),
      content("Revisions keep you safe", "Every publish creates a revision you can restore if a change needs to be undone."),
    ],
  },
  {
    id: "admin-posts",
    route: "/posts",
    label: "Posts",
    group: "Storefront",
    summary: "Write and publish journal posts for the storefront.",
    steps: [
      header("Posts", "Write and publish journal posts for the storefront."),
      content("Draft, then publish", "Posts stay hidden while drafted. Publishing makes them live on the storefront journal immediately."),
      content("Tags connect content", "Tag a post with the same labels as products so journal readers land on shoppable collections."),
    ],
  },
  {
    id: "admin-media",
    route: "/media",
    label: "Media library",
    group: "Storefront",
    summary: "Images and videos for products and pages, uploaded once and reused everywhere.",
    steps: [
      header("Media library", "Upload images (up to 10MB) and mp4/webm video (up to 50MB) once, then reuse them across products and pages."),
      content("Search and filter", "Filter by type or search by title to find an asset before uploading a duplicate."),
      content("Delete with care", "Deleting an asset removes it everywhere it is referenced — check product galleries first."),
    ],
  },
  {
    id: "admin-search-seo",
    route: "/search-seo",
    label: "Search SEO",
    group: "Storefront",
    summary: "URL rewrites, search terms, synonyms and sitemaps.",
    steps: [
      header("Search SEO", "URL Rewrites, Search Terms, Synonyms, Sitemaps — the controls that decide how shoppers and crawlers find products."),
      content("Learn from search terms", "Shopper searches are logged automatically. Add synonyms for terms that return nothing so the next search succeeds."),
      content("Rewrites and sitemap", "Redirect old URLs with rewrites and regenerate the sitemap after big catalog changes."),
    ],
  },
  {
    id: "admin-finance",
    route: "/finance",
    label: "Finance",
    group: "Finance",
    summary: "Invoices, credit memos and payment reconciliation with backend-authoritative amounts.",
    steps: [
      header("Finance", "Read-only evidence for invoices, credited amounts, and settlement state. Amounts and statuses are backend-authoritative."),
      content("Invoice operations", "Load an invoice, inspect its evidence, and issue invoices or credit memos from here."),
      content("Payment reconciliation", "Compare payment evidence against orders and apply fixes where they disagree. Corrections write to payment state and are logged."),
    ],
  },
  {
    id: "admin-tax",
    route: "/tax",
    label: "Tax rules",
    group: "Finance",
    summary: "Native tax rules with optional compound rates; the most specific rule wins.",
    steps: [
      header("Tax rules", "Native tax rules with optional compound rates. The most specific single rule wins unless a matching rule opts into compounding."),
      content("Add a rule", "Create a rule for a region and rate. Checkout applies it automatically — totals stay backend-computed."),
      content("Compound carefully", "Compounding stacks a rule on top of another — use it only where the jurisdiction actually taxes that way."),
    ],
  },
  {
    id: "admin-subscriptions",
    route: "/subscriptions",
    label: "Subscriptions",
    group: "Finance",
    summary: "Recurring plans and renewals, with customer identity and payment evidence redacted.",
    steps: [
      header("Subscriptions", "Scoped recurring-commerce operations. Customer identity and payment evidence are redacted."),
      content("Plans and renewals", "Define amount, currency and interval; renewals charge automatically and failed ones can be retried from the queue."),
      content("Cancel cleanly", "Cancelling stops future renewals without touching orders already placed."),
    ],
  },
  {
    id: "admin-extensions",
    route: "/extensions",
    label: "Extensions",
    group: "System",
    summary: "Install, enable, disable and update first-party plugins and themes.",
    steps: [
      {
        target: '[data-tour="sidebar"]',
        title: "Extensions",
        body: "Install, enable and update first-party plugins and themes from this workspace.",
      },
      content("Plugin catalog", "Open Staff Assistant to use the read-only AI assistant with a product or order ID."),
      content("Enable and disable safely", "Drop-in modules: install, enable, disable, uninstall. Disable unmounts routes and listeners; data stays unless removed."),
      content("License and updates", "The update center and license panel manage Pro entitlements for licensed extensions."),
    ],
  },
  {
    id: "admin-extension-detail",
    route: "/extensions/[id]",
    label: "Extension detail",
    group: "System",
    summary: "One extension: its admin views, settings and lifecycle state.",
    steps: [
      content("Extension workspace", "This extension's own admin views and settings live here when it is enabled."),
      content("Lifecycle lives in the catalog", "Enable, disable or uninstall from the Extensions list. Disabling unmounts this workspace but keeps its data."),
      search("Other extensions are one Ctrl+K away — search by plugin name."),
    ],
  },
  {
    id: "admin-staff-assistant",
    route: "/extensions/siro/staff-assistant",
    label: "Staff Assistant",
    group: "System",
    summary: "Read-only AI assistant over products and orders, role-gated.",
    steps: [
      {
        target: '[data-tour="sidebar"]',
        title: "Staff assistant",
        body: "This extension is enabled for the current store/channel.",
      },
      {
        target: '[data-tour="staff-assistant-panel"]',
        title: "AI staff assistant",
        body: "Enter a product or order ID and ask in natural language. Read-only; owner-only for customer PII.",
      },
      content("Read-only by design", "The assistant can look things up and summarize, but it never changes orders, prices or stock."),
    ],
  },
  {
    id: "admin-configuration",
    route: "/configuration",
    label: "Configuration",
    group: "System",
    summary: "Store configuration in groups, sections and fields — searchable, scope-aware.",
    steps: [
      header("Configuration", "Bagisto-style groups, sections and fields. Search to filter instead of hunting through tabs."),
      content("Scoped values", "Settings resolve per store/channel scope, so one store can override a value without touching the others."),
      content("Custom sections", "Extensions can add their own configuration sections here — no fork needed, they appear alongside core groups."),
    ],
  },
  {
    id: "admin-settings",
    route: "/settings",
    label: "Settings",
    group: "System",
    summary: "Admin preferences, store profile and system information.",
    steps: [
      header("Settings", "Preferences for this admin and store, plus system information for support."),
      content("Make it yours", "Language, timezone and appearance apply to your admin session; store profile fields feed invoices and emails."),
      content("System info", "Version and environment details live here — quote them when reporting an issue."),
    ],
  },
  {
    id: "admin-operations",
    route: "/operations",
    label: "Operations",
    group: "System",
    summary: "Scheduled maintenance, reconciliation fixes and anomaly alerts.",
    steps: [
      header("Operations", "The jobs and maintenance that keep the store consistent, with anomaly alerts when something drifts."),
      content("Scheduled maintenance", "Expire promotions and bookings, prune audits and release reservations on demand or on schedule."),
      content("Reconciliation fixes", "Apply payment reconciliation fixes here when evidence and order state disagree."),
    ],
  },
  {
    id: "admin-workbench",
    route: "/admin-workbench",
    label: "Admin workbench",
    group: "System",
    summary: "Saved views, approvals, bulk operations, permission builder and export jobs.",
    steps: [
      header("Admin workbench", "Reusable, server-backed controls for views, approvals, bulk operations, permissions, and exports."),
      content("Saved views and bulk actions", "Save a filtered view once, then run bulk order actions against it whenever you need."),
      content("Approvals and exports", "Approval workflows gate sensitive actions; report and export jobs run server-side and download when ready."),
    ],
  },
  {
    id: "admin-gdpr-requests",
    route: "/gdpr-requests",
    label: "GDPR requests",
    group: "System",
    summary: "Data access, rectification and erasure requests — approve, fulfil or block before their SLA.",
    steps: [
      header("GDPR requests", "Data access, rectification and erasure requests — approve, fulfil or block them before their SLA."),
      content("Work by deadline", "Requests are ordered so the closest SLA is first. Open one to review identity and scope before acting."),
      content("Settings guard the SLA", "Response-time targets are configurable, but they must stay positive — the server rejects values that would break the SLA clock."),
    ],
  },
  {
    id: "admin-gdpr-request-detail",
    route: "/gdpr-requests/[id]",
    label: "GDPR request detail",
    group: "System",
    summary: "One privacy request: dry-run the erasure, then approve, fulfil or block with a reason.",
    steps: [
      content("Review the request", "Who asked, what data is in scope, and the SLA clock for this request."),
      content("Dry-run before erasure", "The erasure dry-run shows exactly what would be deleted or anonymized before anything is touched."),
      content("Decide with a reason", "Approve, fulfil or block — rejections and blocks require a recorded reason, and history keeps the full trail."),
    ],
  },
  {
    id: "admin-parity",
    route: "/parity",
    label: "Parity diagnostics",
    group: "System",
    summary: "Direct probes of jobs, audit logs and notification events for support diagnostics.",
    steps: [
      header("Parity diagnostics", "Low-level probes of the admin API: enqueue jobs, read audit logs and check notification events."),
      content("Jobs probe", "Enqueue a job by type with a JSON payload, then fetch it or run an action such as retry."),
      content("Audit and events", "Load recent audit logs, export them as CSV, or inspect notification events when support asks for evidence."),
    ],
  },
  {
    id: "admin-profile",
    route: "/profile",
    label: "Profile",
    group: "System",
    summary: "Your account: avatar, profile details and password.",
    steps: [
      header("Profile", "Your own account — avatar, profile details and password."),
      content("Keep it current", "Profile changes apply to your admin identity everywhere, including audit trails."),
      content("Security", "Change your password here. Sessions elsewhere stay valid until they expire or you sign out."),
    ],
  },
  {
    id: "admin-help",
    route: "/help",
    label: "Help",
    group: "System",
    summary: "Guides for every module, FAQs, keyboard shortcuts and the API reference.",
    steps: [
      {
        target: '[data-tour="help-search"]',
        title: "Search the help center",
        body: "Type a module or task — refund, coupon, theme — and the guides below filter as you type.",
      },
      content("Start any tour", "Every module card can launch that page's guided tour, even if you have already seen it."),
      content("Shortcuts and API", "Keyboard shortcuts and the full API reference are linked at the bottom of this page."),
    ],
  },
  {
    id: "admin-api-docs",
    route: "/api-docs",
    label: "API reference",
    group: "System",
    summary: "Every API endpoint from the live OpenAPI contract, with try-it-out against this backend.",
    steps: [
      {
        target: '[data-tour="api-docs-search"]',
        title: "Search 637 endpoints",
        body: "Filter by path, method or keyword. Endpoints are grouped by resource so the surface stays browsable.",
      },
      content("Try it out", "Expand an endpoint, fill parameters and execute it against this backend with your admin session token."),
      content("Contract, not a copy", "This page renders the backend's own openapi.json, so it can never drift from the deployed API."),
    ],
  },
];

const byRoute = new Map(PAGE_TOUR_CATALOG.map((tour) => [tour.route, tour]));

/** Route → tour lookup kept for the tour engine and existing tests. */
export const PAGE_TOURS: Record<string, PageTour> = Object.fromEntries(
  PAGE_TOUR_CATALOG.map((tour) => [tour.route, tour]),
);

// Detail routes resolve to their pattern tour regardless of the record id,
// so the "seen" flag is per page type, not per record. Order matters:
// static children (/orders/print, /users/new) win over the detail pattern.
const DETAIL_PATTERNS: readonly (readonly [RegExp, string])[] = [
  [/^\/orders\/[^/]+$/, "/orders/[id]"],
  [/^\/products\/[^/]+$/, "/products/[id]"],
  [/^\/customers\/[^/]+$/, "/customers/[id]"],
  [/^\/users\/[^/]+$/, "/users/[id]"],
  [/^\/gdpr-requests\/[^/]+$/, "/gdpr-requests/[id]"],
  [/^\/extensions\/[^/]+$/, "/extensions/[id]"],
];

export function tourForPath(pathname: string): PageTour {
  const clean = pathname.replace(/^\/admin(?=\/|$)/, "") || "/";
  const exact = byRoute.get(clean);
  if (exact) return exact;
  if (clean === "/storefront") return byRoute.get("/storefront/theme")!;
  if (
    clean.startsWith("/extensions/siro%2Fstaff-assistant") ||
    clean.startsWith("/extensions/siro/staff-assistant")
  ) {
    return byRoute.get("/extensions/siro/staff-assistant")!;
  }
  for (const [pattern, route] of DETAIL_PATTERNS) {
    if (pattern.test(clean)) return byRoute.get(route)!;
  }
  // Unknown route: generic orientation tour, id derived from the path.
  return {
    id: "admin-page-" + clean.replace(/[^a-z0-9]+/gi, "-").replace(/^-|-$/g, ""),
    route: clean,
    label: "This page",
    group: "System",
    summary: "",
    steps: [
      {
        target: '[data-tour="sidebar"]',
        title: "Navigation",
        body: "Every section is scoped to your role and the active store/channel.",
      },
      content("Current workspace", "Use the controls on this page to operate the selected admin surface."),
      search("Search orders, products and customers, or press Ctrl+K."),
    ],
  };
}
