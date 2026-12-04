import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import RegisterPage from "@/app/(auth)/register/page";

const authServiceMock = vi.hoisted(() => ({ register: vi.fn() }));
vi.mock("@/services/auth.service", () => ({ authService: authServiceMock }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  useParams: () => ({}),
  usePathname: () => "/register",
  useSearchParams: () => new URLSearchParams(""),
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));
vi.mock("@marsidev/react-turnstile", () => ({
  Turnstile: ({ onSuccess, onExpire, onError }: { onSuccess?: (token: string) => void; onExpire?: () => void; onError?: () => void }) => (
    <div>
      <button type="button" onClick={() => onSuccess?.("tok-1")}>Simulate turnstile success</button>
      <button type="button" onClick={() => onExpire?.()}>Simulate turnstile expire</button>
      <button type="button" onClick={() => onError?.()}>Simulate turnstile error</button>
    </div>
  ),
}));

beforeEach(() => {
  vi.clearAllMocks();
  authServiceMock.register.mockResolvedValue({});
});

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

function fillAndSubmit() {
  fireEvent.change(screen.getByLabelText("Name *"), { target: { value: "Ada Admin" } });
  fireEvent.change(screen.getByLabelText("Email *"), { target: { value: "ada@example.test" } });
  fireEvent.change(screen.getByLabelText("Password *"), { target: { value: "password-1" } });
  fireEvent.change(screen.getByLabelText("Passwords do not match *"), { target: { value: "password-1" } });
  fireEvent.submit(screen.getByRole("button", { name: /Create account|Register|Sign up/i }).closest("form")!);
}

describe("register page turnstile gaps", () => {
  it("sends the turnstile token and clears it on expire and error", async () => {
    vi.stubEnv("NEXT_PUBLIC_TURNSTILE_SITE_KEY", "test-site-key");
    render(<I18nProvider><RegisterPage /></I18nProvider>);
    expect(await screen.findByText("Simulate turnstile success")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile success" }));
    fillAndSubmit();
    await waitFor(() => expect(authServiceMock.register).toHaveBeenCalledWith(expect.objectContaining({ "cf-turnstile-response": "tok-1" })));
    expect(pushMock).toHaveBeenCalledWith("/login");

    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile expire" }));
    fillAndSubmit();
    await waitFor(() => expect(authServiceMock.register).toHaveBeenCalledTimes(2));
    expect(authServiceMock.register.mock.calls[1]![0]).not.toHaveProperty("cf-turnstile-response");

    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile success" }));
    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile error" }));
    fillAndSubmit();
    await waitFor(() => expect(authServiceMock.register).toHaveBeenCalledTimes(3));
    expect(authServiceMock.register.mock.calls[2]![0]).not.toHaveProperty("cf-turnstile-response");
  });
});
