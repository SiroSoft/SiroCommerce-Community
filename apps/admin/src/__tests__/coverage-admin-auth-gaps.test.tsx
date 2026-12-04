import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import ForgotPasswordPage from "@/app/(auth)/forgot-password/page";
import VerifyEmailPage from "@/app/(auth)/verify-email/page";

const authServiceMock = vi.hoisted(() => ({
  forgotPassword: vi.fn(),
  verifyEmail: vi.fn(),
  resendVerificationEmail: vi.fn(),
}));
vi.mock("@/services/auth.service", () => ({ authService: authServiceMock }));
const useAuthMock = vi.hoisted(() => ({ refetchSession: vi.fn() }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => useAuthMock }));
const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
const searchParamsValue = vi.hoisted(() => ({ q: "" }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  useParams: () => ({}),
  usePathname: () => "/forgot-password",
  useSearchParams: () => new URLSearchParams(searchParamsValue.q),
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
  searchParamsValue.q = "";
  authServiceMock.forgotPassword.mockResolvedValue({});
  authServiceMock.verifyEmail.mockResolvedValue({});
  authServiceMock.resendVerificationEmail.mockResolvedValue({});
});

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

describe("forgot password gaps", () => {
  it("sends the turnstile token with the reset request", async () => {
    vi.stubEnv("NEXT_PUBLIC_TURNSTILE_SITE_KEY", "test-site-key");
    render(<I18nProvider><ForgotPasswordPage /></I18nProvider>);
    fireEvent.click(await screen.findByRole("button", { name: "Simulate turnstile success" }));
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.click(screen.getByRole("button", { name: /submit|send/i }));
    await waitFor(() => expect(authServiceMock.forgotPassword).toHaveBeenCalledWith("ada@example.test", "tok-1"));
  });

  it("shows a toast when the reset request fails", async () => {
    authServiceMock.forgotPassword.mockRejectedValue(new Error("reset down"));
    render(<I18nProvider><ForgotPasswordPage /></I18nProvider>);
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.click(screen.getByRole("button", { name: /submit|send/i }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ variant: "destructive", description: "reset down" })));
    expect(screen.queryByText(/check your inbox|email sent/i)).toBeNull();
  });
});

describe("verify email gaps", () => {
  it("shows a toast when verification fails", async () => {
    searchParamsValue.q = "token=<redacted>";
    authServiceMock.verifyEmail.mockRejectedValue(new Error("bad token"));
    render(<I18nProvider><VerifyEmailPage /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: /verify|submit/i }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ variant: "destructive" })));
    expect(useAuthMock.refetchSession).not.toHaveBeenCalled();
  });

  it("shows a toast when the resend fails", async () => {
    authServiceMock.resendVerificationEmail.mockRejectedValue(new Error("resend down"));
    render(<I18nProvider><VerifyEmailPage /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: /resend/i }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ variant: "destructive" })));
  });
});
