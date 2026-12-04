import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import LoginPage from "@/app/(auth)/login/page";

const useAuthMock = vi.hoisted(() => ({
  login: vi.fn(),
  isLoginPending: false,
  loginError: null as unknown,
  isLoading: false,
  user: null as unknown,
  refetchSession: vi.fn(),
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => useAuthMock }));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useParams: () => ({}),
  usePathname: () => "/login",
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
  localStorage.clear();
  useAuthMock.login.mockReset();
  useAuthMock.isLoginPending = false;
  useAuthMock.loginError = null;
});

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

function fillAndSubmit() {
  fireEvent.change(screen.getByLabelText("Email *"), { target: { value: "ada@example.test" } });
  fireEvent.change(screen.getByLabelText("Password *"), { target: { value: "password-1" } });
  fireEvent.change(screen.getByLabelText("Admin access code *"), { target: { value: "123456" } });
  fireEvent.submit(screen.getByRole("button", { name: "Login" }).closest("form")!);
}

describe("login page gaps", () => {
  it("removes the remembered email when the box is unchecked before submit", async () => {
    localStorage.setItem("siro_remember_email", "ada@example.test");
    render(<I18nProvider><LoginPage /></I18nProvider>);
    expect(await screen.findByDisplayValue("ada@example.test")).toBeVisible();
    const remember = screen.getByRole("checkbox", { name: "Remember me" });
    expect(remember).toHaveAttribute("data-state", "checked");
    fireEvent.click(remember);
    expect(remember).toHaveAttribute("data-state", "unchecked");
    fireEvent.change(screen.getByLabelText("Password *"), { target: { value: "password-1" } });
    fireEvent.change(screen.getByLabelText("Admin access code *"), { target: { value: "123456" } });
    fireEvent.submit(screen.getByRole("button", { name: "Login" }).closest("form")!);
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledWith(expect.objectContaining({ email: "ada@example.test", code: "123456" })));
    expect(localStorage.getItem("siro_remember_email")).toBeNull();
  });

  it("sends the turnstile token and clears it on expire and error", async () => {
    vi.stubEnv("NEXT_PUBLIC_TURNSTILE_SITE_KEY", "test-site-key");
    render(<I18nProvider><LoginPage /></I18nProvider>);
    expect(await screen.findByText("Simulate turnstile success")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile success" }));
    fillAndSubmit();
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledWith(expect.objectContaining({ "cf-turnstile-response": "tok-1" })));

    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile expire" }));
    fillAndSubmit();
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledTimes(2));
    expect(useAuthMock.login.mock.calls[1]![0]).not.toHaveProperty("cf-turnstile-response");

    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile success" }));
    fireEvent.click(screen.getByRole("button", { name: "Simulate turnstile error" }));
    fillAndSubmit();
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledTimes(3));
    expect(useAuthMock.login.mock.calls[2]![0]).not.toHaveProperty("cf-turnstile-response");
  });
});
