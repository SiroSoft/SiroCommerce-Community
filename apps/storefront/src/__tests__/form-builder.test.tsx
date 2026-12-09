import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { FormBuilderFooter, FormBuilderForm } from "@/plugins/form-builder";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const FORM = {
  success: true,
  data: {
    slug: "contact",
    title: "Contact us",
    description: "We reply soon.",
    published: true,
    success_message: "Thanks, we got it.",
    honeypot_field: "_hp",
    fields: [
      {
        key: "name", type: "text", required: true, label: "Your name", labels: { en: "Your name" },
        placeholder: null, help_text: null, options: [], min_length: 2, max_length: 80, pattern: null,
      },
      {
        key: "topic", type: "select", required: true, label: "Topic", labels: { en: "Topic" },
        placeholder: null, help_text: null,
        options: [{ value: "sales", label: "Sales" }, { value: "support", label: "Support" }],
        min_length: null, max_length: null, pattern: null,
      },
      {
        key: "interests", type: "checkbox", required: false, label: "Interests", labels: { en: "Interests" },
        placeholder: null, help_text: null,
        options: [{ value: "news", label: "News" }],
        min_length: null, max_length: null, pattern: null,
      },
      {
        key: "consent", type: "checkbox", required: true, label: "I agree", labels: { en: "I agree" },
        placeholder: null, help_text: null, options: [], min_length: null, max_length: null, pattern: null,
      },
    ],
  },
};

function stubFetch(submitStatus = 201) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input));
    if (url.pathname.endsWith("/public/forms")) {
      return jsonResponse({
        success: true,
        data: { forms: [{ slug: "contact", title: "Contact us" }, { slug: "quote", title: "Request a quote" }] },
      });
    }
    if (url.pathname.endsWith("/public/forms/contact/submit")) {
      if (submitStatus !== 201) {
        return jsonResponse(
          { success: false, message: "Too many submissions for this form. Please try again later." },
          submitStatus,
        );
      }
      return jsonResponse(
        { success: true, data: { accepted: true, id: "sub-1", success_message: "Thanks, we got it." } },
        201,
      );
    }
    if (url.pathname.endsWith("/public/forms/contact")) return jsonResponse(FORM);
    if (url.pathname.endsWith("/public/forms/draft")) {
      return jsonResponse({ success: false, message: "Form not found" }, 404);
    }
    throw new Error(`Unexpected fetch ${url.pathname} ${init?.method ?? "GET"}`);
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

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

describe("form builder storefront (siro/form-builder)", () => {
  it("footer embed links published forms to /forms/<slug>", async () => {
    stubFetch();
    render(<FormBuilderFooter />);
    const contact = await screen.findByRole("link", { name: "Contact us" });
    expect(contact).toHaveAttribute("href", "/forms/contact");
    expect(screen.getByRole("link", { name: "Request a quote" })).toHaveAttribute("href", "/forms/quote");
  });

  it("renders typed fields with a honeypot and submits values", async () => {
    const fetchMock = stubFetch();
    render(<FormBuilderForm slug="contact" />);
    expect(await screen.findByRole("heading", { name: "Contact us" })).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText(/Your name/), { target: { value: "An Nguyen" } });
    fireEvent.change(screen.getByLabelText(/Topic/), { target: { value: "sales" } });
    fireEvent.click(screen.getByLabelText("News"));
    fireEvent.click(screen.getByLabelText(/I agree/));
    fireEvent.click(screen.getByRole("button", { name: "Submit" }));

    expect(await screen.findByText("Thanks, we got it.")).toBeInTheDocument();
    const submitCall = fetchMock.mock.calls.find(([input]) =>
      String(input).endsWith("/public/forms/contact/submit"),
    );
    expect(submitCall).toBeDefined();
    const init = submitCall?.[1] as RequestInit;
    const headers = init.headers as Record<string, string>;
    expect(headers["Idempotency-Key"]).toMatch(/^form-builder-/);
    const body = JSON.parse(String(init.body)) as { values: Record<string, unknown>; _hp: string };
    expect(body._hp).toBe("");
    expect(body.values).toEqual({
      name: "An Nguyen",
      topic: "sales",
      interests: ["news"],
      consent: true,
    });
  });

  it("blocks a required multi-choice group client-side with localized copy", async () => {
    const fetchMock = stubFetch();
    const form = JSON.parse(JSON.stringify(FORM)) as typeof FORM;
    form.data.fields = form.data.fields.map((field) =>
      field.key === "interests" ? { ...field, required: true } : field,
    );
    fetchMock.mockImplementation(async (input: RequestInfo | URL) => {
      const url = new URL(String(input));
      if (url.pathname.endsWith("/public/forms/contact")) return jsonResponse(form);
      throw new Error(`Unexpected fetch ${url.pathname}`);
    });
    render(<FormBuilderForm slug="contact" />);
    expect(await screen.findByRole("heading", { name: "Contact us" })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText(/Your name/), { target: { value: "An Nguyen" } });
    fireEvent.change(screen.getByLabelText(/Topic/), { target: { value: "sales" } });
    fireEvent.click(screen.getByLabelText(/I agree/));
    fireEvent.click(screen.getByRole("button", { name: "Submit" }));
    expect(await screen.findByText("Please complete: Interests")).toBeInTheDocument();
    expect(
      fetchMock.mock.calls.some(([input]) => String(input).endsWith("/submit")),
    ).toBe(false);
  });

  it("shows localized copy (not the backend message) when rate limited", async () => {
    stubFetch(429);
    render(<FormBuilderForm slug="contact" />);
    expect(await screen.findByRole("heading", { name: "Contact us" })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText(/Your name/), { target: { value: "An Nguyen" } });
    fireEvent.change(screen.getByLabelText(/Topic/), { target: { value: "sales" } });
    fireEvent.click(screen.getByLabelText(/I agree/));
    fireEvent.click(screen.getByRole("button", { name: "Submit" }));
    expect(
      await screen.findByText("Too many submissions. Please wait a while and try again."),
    ).toBeInTheDocument();
  });

  it("shows the not-found message for draft/unknown slugs", async () => {
    stubFetch();
    render(<FormBuilderForm slug="draft" />);
    expect(await screen.findByText("This form is not available.")).toBeInTheDocument();
  });
});
