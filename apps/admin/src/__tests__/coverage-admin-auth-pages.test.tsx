import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import LoginPage from "@/app/(auth)/login/page";
import RegisterPage from "@/app/(auth)/register/page";
import ForgotPasswordPage from "@/app/(auth)/forgot-password/page";
import ResetPasswordPage from "@/app/(auth)/reset-password/page";
import VerifyEmailPage from "@/app/(auth)/verify-email/page";

const authServiceMock = vi.hoisted(() => ({
  register: vi.fn(),
  forgotPassword: vi.fn(),
  resetPassword: vi.fn(),
  verifyEmail: vi.fn(),
  resendVerificationEmail: vi.fn(),
}));
vi.mock("@/services/auth.service", () => ({ authService: authServiceMock }));

const useAuthMock = vi.hoisted(() => ({
  login: vi.fn(),
  isLoginPending: false,
  loginError: null as unknown,
  isLoading: false,
  user: null as unknown,
  refetchSession: vi.fn(),
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => useAuthMock }));

const searchParamsValue = vi.hoisted(() => ({ q: "" }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  useParams: () => ({}),
  usePathname: () => "/login",
  useSearchParams: () => new URLSearchParams(searchParamsValue.q),
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));

function renderWithProviders(ui: React.ReactElement) {
  return render(<I18nProvider>{ui}</I18nProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  searchParamsValue.q = "";
  useAuthMock.login.mockReset();
  useAuthMock.isLoginPending = false;
  useAuthMock.loginError = null;
  useAuthMock.user = null;
  authServiceMock.register.mockResolvedValue({});
  authServiceMock.forgotPassword.mockResolvedValue({});
  authServiceMock.resetPassword.mockResolvedValue({});
  authServiceMock.verifyEmail.mockResolvedValue({});
  authServiceMock.resendVerificationEmail.mockResolvedValue({});
  useAuthMock.refetchSession.mockResolvedValue(undefined);
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("login page", () => {
  it("prefills a remembered email and submits with the access code", async () => {
    localStorage.setItem("siro_remember_email", "ada@example.test");
    renderWithProviders(<LoginPage />);
    const email = await screen.findByLabelText(/email/i) as HTMLInputElement;
    expect(email.value).toBe("ada@example.test");
    fireEvent.change(screen.getByLabelText(/password/i, { selector: "input" }), { target: { value: "secret123" } });
    fireEvent.change(screen.getByLabelText(/admin access code/i), { target: { value: "12ab34" } });
    // Access code strips non-digits
    expect((screen.getByLabelText(/admin access code/i) as HTMLInputElement).value).toBe("1234");
    fireEvent.click(screen.getByRole("button", { name: "Login" }));
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledWith(
      expect.objectContaining({ email: "ada@example.test", password: "secret123", code: "1234" }),
    ));
    expect(localStorage.getItem("siro_remember_email")).toBe("ada@example.test");
  });

  it("toggles password visibility and logs in with the demo account", async () => {
    renderWithProviders(<LoginPage />);
    fireEvent.click(screen.getByLabelText(/show password/i));
    expect(screen.getByLabelText(/hide password/i)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /try live demo/i }));
    await waitFor(() => expect(useAuthMock.login).toHaveBeenCalledWith(
      expect.objectContaining({ email: "demo@skeleton.sirophp.com", password: "Demo123!" }),
    ));
  });

  it("shows the login error and validates the email", async () => {
    useAuthMock.loginError = { message: "Invalid credentials" };
    renderWithProviders(<LoginPage />);
    expect(await screen.findByText("Invalid credentials")).toBeVisible();
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "not-an-email" } });
    fireEvent.change(screen.getByLabelText(/password/i, { selector: "input" }), { target: { value: "x" } });
    fireEvent.submit(screen.getByRole("button", { name: "Login" }).closest("form")!);
    expect(await screen.findByText(/valid email/i)).toBeVisible();
    expect(useAuthMock.login).not.toHaveBeenCalled();
  });
});

describe("register page", () => {
  it("registers and routes to login", async () => {
    renderWithProviders(<RegisterPage />);
    fireEvent.change(screen.getByLabelText(/name/i), { target: { value: "Ada Admin" } });
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.change(screen.getByLabelText(/password/i, { selector: "#password" }), { target: { value: "secret123" } });
    const confirm = screen.getAllByLabelText(/password/i).find((el) => el.id === "password_confirmation") as HTMLInputElement;
    fireEvent.change(confirm, { target: { value: "secret123" } });
    fireEvent.click(screen.getByRole("button", { name: /register|sign up|create/i }));
    await waitFor(() => expect(authServiceMock.register).toHaveBeenCalledWith(
      expect.objectContaining({ name: "Ada Admin", email: "ada@example.test" }),
    ));
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith("/login"));
  });

  it("rejects mismatched passwords and shows server errors", async () => {
    renderWithProviders(<RegisterPage />);
    fireEvent.change(screen.getByLabelText(/name/i), { target: { value: "Ada" } });
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.change(screen.getByLabelText(/password/i, { selector: "#password" }), { target: { value: "secret123" } });
    const confirm = screen.getAllByLabelText(/password/i).find((el) => el.id === "password_confirmation") as HTMLInputElement;
    fireEvent.change(confirm, { target: { value: "different" } });
    fireEvent.submit(screen.getByRole("button", { name: /register|sign up|create/i }).closest("form")!);
    expect(await screen.findByText(/password.*match|do not match/i)).toBeVisible();
    expect(authServiceMock.register).not.toHaveBeenCalled();

    cleanup();
    authServiceMock.register.mockRejectedValue({ response: { data: { message: "Email taken" } } });
    renderWithProviders(<RegisterPage />);
    fireEvent.change(screen.getByLabelText(/name/i), { target: { value: "Ada Admin" } });
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.change(screen.getByLabelText(/password/i, { selector: "#password" }), { target: { value: "secret123" } });
    const confirm2 = screen.getAllByLabelText(/password/i).find((el) => el.id === "password_confirmation") as HTMLInputElement;
    fireEvent.change(confirm2, { target: { value: "secret123" } });
    fireEvent.click(screen.getByRole("button", { name: /register|sign up|create/i }));
    expect(await screen.findByText("Email taken")).toBeVisible();
  });
});

describe("forgot password page", () => {
  it("sends the reset email and shows the confirmation card", async () => {
    renderWithProviders(<ForgotPasswordPage />);
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "ada@example.test" } });
    fireEvent.click(screen.getByRole("button", { name: /submit|send/i }));
    await waitFor(() => expect(authServiceMock.forgotPassword).toHaveBeenCalledWith("ada@example.test", undefined));
    expect(await screen.findByText(/check your inbox|email sent|sent/i)).toBeVisible();
  });

  it("validates the email before sending", async () => {
    renderWithProviders(<ForgotPasswordPage />);
    fireEvent.change(screen.getByLabelText(/email/i), { target: { value: "bad" } });
    fireEvent.submit(screen.getByRole("button", { name: /submit|send/i }).closest("form")!);
    expect(await screen.findByText(/valid email/i)).toBeVisible();
    expect(authServiceMock.forgotPassword).not.toHaveBeenCalled();
  });
});

describe("reset password page", () => {
  it("shows the invalid-token card without a token", async () => {
    renderWithProviders(<ResetPasswordPage />);
    expect(await screen.findByText(/invalid|expired/i)).toBeVisible();
    expect(screen.getByRole("link", { name: /forgot password/i })).toBeVisible();
  });

  it("resets the password with the query token", async () => {
    searchParamsValue.q = "token=tok-abc";
    renderWithProviders(<ResetPasswordPage />);
    fireEvent.change(await screen.findByLabelText(/password/i, { selector: "#password" }), { target: { value: "newsecret1" } });
    const confirm = screen.getAllByLabelText(/password/i).find((el) => el.id === "password_confirmation") as HTMLInputElement;
    fireEvent.change(confirm, { target: { value: "newsecret1" } });
    fireEvent.click(screen.getByRole("button", { name: /reset|save|submit/i }));
    await waitFor(() => expect(authServiceMock.resetPassword).toHaveBeenCalledWith(
      expect.objectContaining({ token: "tok-abc", password: "newsecret1" }),
    ));
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith("/login"));
  });

  it("shows a server error when the reset fails", async () => {
    searchParamsValue.q = "token=tok-bad";
    authServiceMock.resetPassword.mockRejectedValue({ response: { data: { message: "Token expired" } } });
    renderWithProviders(<ResetPasswordPage />);
    fireEvent.change(await screen.findByLabelText(/password/i, { selector: "#password" }), { target: { value: "newsecret1" } });
    const confirm = screen.getAllByLabelText(/password/i).find((el) => el.id === "password_confirmation") as HTMLInputElement;
    fireEvent.change(confirm, { target: { value: "newsecret1" } });
    fireEvent.click(screen.getByRole("button", { name: /reset|save|submit/i }));
    expect(await screen.findByText("Token expired")).toBeVisible();
  });
});

describe("verify email page", () => {
  it("verifies the token from the URL and shows the success card", async () => {
    searchParamsValue.q = "token=verify-1";
    renderWithProviders(<VerifyEmailPage />);
    const tokenInput = await screen.findByLabelText(/token|verification code/i) as HTMLInputElement;
    expect(tokenInput.value).toBe("verify-1");
    fireEvent.click(screen.getByRole("button", { name: /verify|submit/i }));
    await waitFor(() => expect(authServiceMock.verifyEmail).toHaveBeenCalledWith({ token: "verify-1" }));
    await waitFor(() => expect(useAuthMock.refetchSession).toHaveBeenCalled());
  });

  it("requires a token and resends the verification email", async () => {
    renderWithProviders(<VerifyEmailPage />);
    fireEvent.click(screen.getByRole("button", { name: /verify|submit/i }));
    expect(await screen.findByText(/token.*required|required/i)).toBeVisible();
    expect(authServiceMock.verifyEmail).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: /resend/i }));
    await waitFor(() => expect(authServiceMock.resendVerificationEmail).toHaveBeenCalled());
  });

  it("shows the already-verified state for a verified user", async () => {
    useAuthMock.user = { email_verified_at: "2026-12-01T00:00:00Z" };
    renderWithProviders(<VerifyEmailPage />);
    expect(await screen.findByText(/already verified|verified/i)).toBeVisible();
  });
});
