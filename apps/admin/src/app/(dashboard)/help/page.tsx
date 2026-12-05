"use client";

import { useMemo, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  BookOpen,
  ChevronDown,
  CircleHelp,
  Code2,
  Keyboard,
  Play,
  Rocket,
  Search,
  SearchX,
} from "lucide-react";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { PAGE_TOUR_CATALOG, type PageTour } from "@/components/page-tours";
import { requestTour } from "@/components/guided-tour";
import { cn } from "@/lib/utils";

// Module guides come from the tour registry so Help can never list a page
// that has no tour, or describe it differently from its tour. Detail pages
// (patterns like /orders/[id]) are reached from their list page, so they
// are not listed as separate modules.
const MODULES = PAGE_TOUR_CATALOG.filter(
  (tour) => !tour.route.includes("[") && tour.route !== "/extensions/siro/staff-assistant",
);

const GROUP_ORDER = ["Overview", "Orders", "Catalog", "Customers", "Marketing", "Storefront", "Finance", "System"];

const GETTING_STARTED = [
  {
    title: "Run the launch checklist",
    body: "The checklist verifies catalog, payments, shipping and providers read-only, and points at the exact workspace that fixes each gap.",
    href: "/launch",
    cta: "Open launch checklist",
  },
  {
    title: "Add your first products",
    body: "Create products one by one or import a catalog file. Variants carry SKU, price and stock; categories make them browsable.",
    href: "/products",
    cta: "Open products",
  },
  {
    title: "Make the storefront yours",
    body: "Edit theme tokens and homepage sections, preview, then publish. Every publish is a revision you can roll back.",
    href: "/storefront/theme",
    cta: "Open theme builder",
  },
  {
    title: "Turn on extensions",
    body: "Install and enable first-party plugins — gift cards, loyalty, staff assistant and more. Disabling never deletes data.",
    href: "/extensions",
    cta: "Open extensions",
  },
];

const FAQS = [
  {
    q: "How do I refund an order?",
    a: "Open the order from Orders and use the refund panel — refund to the original payment method or to store credit. Refund to credit lands in Gift cards & credit, and every step is recorded on the order timeline.",
  },
  {
    q: "Why didn't a coupon apply to a cart?",
    a: "Commerce management includes a promotion decision audit that shows, per cart, why a discount did or did not apply — expired window, cap reached, or conditions not met. Preview the server-computed discount there before publishing a coupon.",
  },
  {
    q: "I published a theme change I regret. Can I undo it?",
    a: "Yes. Theme builder keeps revisions of every publish; restore the previous revision and the storefront returns to exactly that state. CMS pages work the same way.",
  },
  {
    q: "What happens to data when I disable an extension?",
    a: "Disabling unmounts the extension's routes, listeners and admin views, but its data stays. Only uninstall/remove deletes data. Licensed Pro features stay enabled until the next entitlement check after a license is removed.",
  },
  {
    q: "How do I see the storefront exactly as a shopper sees it?",
    a: "Open the customer and use impersonation from the support panel. It is time-boxed and audit-logged, so use it to reproduce issues, not to place orders for shoppers.",
  },
  {
    q: "Stock looks wrong. Where do I fix it?",
    a: "Inventory shows live stock per variant and source. Apply an adjustment with a reason or transfer between sources — both are audit-logged. Low-stock alerts and replenishment hints flag what to reorder first.",
  },
  {
    q: "A shopper asked to be forgotten. What do I do?",
    a: "GDPR requests queues data access, rectification and erasure with SLA deadlines. Open the request, run the erasure dry-run to see exactly what would be deleted, then fulfil or block with a recorded reason.",
  },
  {
    q: "How do I replay a page tour?",
    a: "Every page has a Guide tour button in the header, and each module card on this page can start that page's tour. Tours also auto-start the first time you visit a page.",
  },
  {
    q: "Where is the API documentation?",
    a: "The API reference in this admin renders the backend's live OpenAPI contract — every endpoint, with try-it-out using your admin session. It can never drift from the deployed API.",
  },
];

const SHORTCUTS = [
  { keys: "Ctrl / Cmd + K", action: "Open global search and quick actions from anywhere" },
  { keys: "Esc", action: "Close the guided tour or dialog" },
  { keys: "Tab / Shift + Tab", action: "Move through controls; every action is keyboard reachable" },
];

function matches(tour: PageTour, query: string): boolean {
  const haystack = `${tour.label} ${tour.group} ${tour.summary} ${tour.route}`.toLowerCase();
  return query
    .toLowerCase()
    .split(/\s+/)
    .filter(Boolean)
    .every((word) => haystack.includes(word));
}

export default function HelpPage() {
  const router = useRouter();
  const [query, setQuery] = useState("");
  const [openFaq, setOpenFaq] = useState<number | null>(0);

  const groups = useMemo(() => {
    const visible = MODULES.filter((tour) => matches(tour, query));
    return GROUP_ORDER.map((group) => ({
      group,
      tours: visible.filter((tour) => tour.group === group),
    })).filter((entry) => entry.tours.length > 0);
  }, [query]);

  const visibleFaqs = useMemo(
    () =>
      FAQS.map((faq, index) => ({ ...faq, index })).filter(
        (faq) => !query || `${faq.q} ${faq.a}`.toLowerCase().includes(query.toLowerCase()),
      ),
    [query],
  );

  const startTour = (tour: PageTour) => {
    requestTour(tour.id);
    router.push(tour.route);
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Help center"
        description="Guides for every module, answers to common questions, keyboard shortcuts and the API reference."
      >
        <Button asChild variant="outline">
          <Link href="/api-docs">
            <Code2 className="mr-2 h-4 w-4" aria-hidden="true" />
            API reference
          </Link>
        </Button>
      </PageHeader>

      <div data-tour="help-search" className="relative max-w-xl">
        <Search
          className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden="true"
        />
        <Input
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder="Search guides — try “refund”, “coupon” or “theme”"
          aria-label="Search help guides"
          className="pl-9"
        />
      </div>

      {!query && (
        <section aria-labelledby="help-getting-started" className="space-y-3">
          <h2 id="help-getting-started" className="flex items-center gap-2 text-lg font-semibold">
            <Rocket className="h-5 w-5" aria-hidden="true" />
            Getting started
          </h2>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {GETTING_STARTED.map((step, index) => (
              <Card key={step.href} className="flex flex-col">
                <CardHeader>
                  <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    Step {index + 1}
                  </p>
                  <CardTitle className="text-base">{step.title}</CardTitle>
                  <CardDescription>{step.body}</CardDescription>
                </CardHeader>
                <CardContent className="mt-auto">
                  <Button asChild variant="outline" size="sm">
                    <Link href={step.href}>{step.cta}</Link>
                  </Button>
                </CardContent>
              </Card>
            ))}
          </div>
        </section>
      )}

      <section aria-labelledby="help-modules" className="space-y-4">
        <h2 id="help-modules" className="flex items-center gap-2 text-lg font-semibold">
          <BookOpen className="h-5 w-5" aria-hidden="true" />
          Module guides
        </h2>
        {groups.length === 0 ? (
          <Card>
            <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
              <SearchX className="h-8 w-8 text-muted-foreground" aria-hidden="true" />
              <p className="font-medium">No guides match “{query}”</p>
              <p className="max-w-md text-sm text-muted-foreground">
                Try a module name like “orders” or a task like “refund”. Every admin page also has a
                Guide tour button in the header.
              </p>
              <Button variant="outline" size="sm" onClick={() => setQuery("")}>
                Clear search
              </Button>
            </CardContent>
          </Card>
        ) : (
          groups.map(({ group, tours }) => (
            <div key={group} className="space-y-2">
              <h3 className="text-sm font-medium uppercase tracking-wide text-muted-foreground">{group}</h3>
              <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                {tours.map((tour) => (
                  <Card key={tour.id} className="flex flex-col">
                    <CardHeader>
                      <CardTitle className="text-base">{tour.label}</CardTitle>
                      <CardDescription>{tour.summary}</CardDescription>
                    </CardHeader>
                    <CardContent className="mt-auto flex flex-wrap gap-2">
                      <Button asChild variant="outline" size="sm">
                        <Link href={tour.route}>Open page</Link>
                      </Button>
                      <Button variant="ghost" size="sm" onClick={() => startTour(tour)}>
                        <Play className="mr-1.5 h-3.5 w-3.5" aria-hidden="true" />
                        Start tour
                      </Button>
                    </CardContent>
                  </Card>
                ))}
              </div>
            </div>
          ))
        )}
      </section>

      {visibleFaqs.length > 0 && (
        <section aria-labelledby="help-faq" className="space-y-3">
          <h2 id="help-faq" className="flex items-center gap-2 text-lg font-semibold">
            <CircleHelp className="h-5 w-5" aria-hidden="true" />
            Frequently asked questions
          </h2>
          <Card>
            <CardContent className="divide-y p-0">
              {visibleFaqs.map((faq) => {
                const open = openFaq === faq.index;
                return (
                  <div key={faq.index}>
                    <button
                      type="button"
                      aria-expanded={open}
                      onClick={() => setOpenFaq(open ? null : faq.index)}
                      className="flex w-full items-center justify-between gap-4 px-4 py-3 text-left text-sm font-medium transition-colors hover:bg-muted/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                      {faq.q}
                      <ChevronDown
                        className={cn("h-4 w-4 shrink-0 text-muted-foreground transition-transform", open && "rotate-180")}
                        aria-hidden="true"
                      />
                    </button>
                    {open && <p className="px-4 pb-4 text-sm text-muted-foreground">{faq.a}</p>}
                  </div>
                );
              })}
            </CardContent>
          </Card>
        </section>
      )}

      <div className="grid gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Keyboard className="h-4 w-4" aria-hidden="true" />
              Keyboard shortcuts
            </CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="space-y-2 text-sm">
              {SHORTCUTS.map((shortcut) => (
                <div key={shortcut.keys} className="flex items-baseline justify-between gap-4">
                  <dt>
                    <kbd className="rounded-md border bg-muted px-1.5 py-0.5 font-mono text-xs">{shortcut.keys}</kbd>
                  </dt>
                  <dd className="text-right text-muted-foreground">{shortcut.action}</dd>
                </div>
              ))}
            </dl>
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Code2 className="h-4 w-4" aria-hidden="true" />
              Building on the API?
            </CardTitle>
            <CardDescription>
              The API reference renders this backend&apos;s live OpenAPI contract — every endpoint grouped by
              resource, with parameters, schemas and try-it-out using your admin session.
            </CardDescription>
          </CardHeader>
          <CardContent>
            <Button asChild>
              <Link href="/api-docs">Open API reference</Link>
            </Button>
          </CardContent>
        </Card>
      </div>
    </div>
  );
}
