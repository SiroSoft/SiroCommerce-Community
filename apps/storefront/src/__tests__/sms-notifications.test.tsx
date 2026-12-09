import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  SmsNotificationsAccount,
  SmsNotificationsCheckout,
} from "@/plugins/sms-notifications";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const CONFIG_ON = {
  success: true,
  data: { enabled: true, otp_enabled: true, default_country_code: "+84" },
};
const CONFIG_OFF = {
  success: true,
  data: { enabled: false, otp_enabled: false, default_country_code: "" },
};

describe("SMS notifications storefront slots", () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("renders nothing at checkout when the plugin is disabled", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => jsonResponse(CONFIG_OFF)),
    );
    const { container } = render(<SmsNotificationsCheckout />);
    await waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it("requires explicit consent before saving at checkout", async () => {
    const calls: Array<{ url: string; body: Record<string, unknown> }> = [];
    vi.stubGlobal(
      "fetch",
      vi.fn(async (url: string, init?: RequestInit) => {
        if (url.includes("public/config")) return jsonResponse(CONFIG_ON);
        calls.push({
          url,
          body: JSON.parse(String(init?.body ?? "{}")) as Record<string, unknown>,
        });
        return jsonResponse({
          success: true,
          data: {
            phone: "+84•••••567",
            locale: "en",
            status: "opted_in",
            source: "checkout",
          },
        });
      }),
    );
    render(<SmsNotificationsCheckout />);
    const phone = await screen.findByLabelText("Mobile phone");
    const save = screen.getByRole("button", { name: "Save SMS updates" });
    expect(save).toBeDisabled();

    fireEvent.change(phone, { target: { value: "+84901234567" } });
    expect(save).toBeDisabled();

    fireEvent.click(screen.getByLabelText(/I agree to receive SMS updates/));
    expect(save).toBeEnabled();
    fireEvent.click(save);

    expect(await screen.findByText(/SMS updates are on for \+84•••••567/)).toBeInTheDocument();
    expect(calls).toHaveLength(1);
    const call = calls[0];
    if (!call) throw new Error("consent call missing");
    expect(call.url).toContain("/api/ext/siro/sms-notifications/consent");
    expect(call.body.consent).toBe(true);
    expect(call.body.phone).toBe("+84901234567");
    expect(call.body.source).toBe("checkout");
  });

  it("shows account consent status and opts out", async () => {
    const calls: string[] = [];
    vi.stubGlobal(
      "fetch",
      vi.fn(async (url: string) => {
        calls.push(url);
        if (url.includes("my-consent")) {
          return jsonResponse({
            success: true,
            data: {
              consent: {
                phone: "+84•••••567",
                locale: "vi",
                status: "opted_in",
                source: "checkout",
              },
              config: CONFIG_ON.data,
            },
          });
        }
        return jsonResponse({
          success: true,
          data: {
            phone: "+84•••••567",
            locale: "vi",
            status: "opted_out",
            source: "storefront",
          },
        });
      }),
    );
    render(<SmsNotificationsAccount />);
    expect(await screen.findByText(/SMS updates are on for \+84•••••567/)).toBeInTheDocument();

    const inputs = screen.getAllByLabelText("Mobile phone");
    const optOutInput = inputs[inputs.length - 1];
    if (!optOutInput) throw new Error("opt-out input missing");
    fireEvent.change(optOutInput, {
      target: { value: "+84901234567" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Turn off SMS updates" }));
    expect(await screen.findByText("SMS updates are off.")).toBeInTheDocument();
    expect(calls.some((url) => url.includes("/opt-out"))).toBe(true);
  });
});
