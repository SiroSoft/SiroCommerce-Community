"use client";

import { useMemo, useState, useEffect } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { z } from "zod";
import Link from "next/link";
import { Eye, EyeOff, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input"; import { OpenSourceLinks } from "@/components/open-source-links"; import { ApiStatusFooter } from "@/components/api-status-footer"; import { Turnstile } from "@marsidev/react-turnstile";
import { Checkbox } from "@/components/ui/checkbox";
import { Label } from "@/components/ui/label";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { useAuth } from "@/hooks/use-auth";
import { useI18n } from "@/providers/i18n-provider";
import { APP_NAME, LOGO_SRC } from "@/lib/constants";

const REMEMBER_EMAIL_KEY = "siro_remember_email";

export default function LoginPage() {
  const { login, isLoginPending, loginError, isLoading: isAuthLoading } = useAuth();
  const { t, locale } = useI18n();
  const [showPassword, setShowPassword] = useState(false);
  const [remember, setRemember] = useState(false);
  const [accessCode, setAccessCode] = useState("");
  // The submit button stays disabled until hydration: a pre-hydration
  // submit would fall back to a native form post (credentials leaving the
  // page before React owns the form). method="post" below is the second
  // layer — it can never degrade to a GET with credentials in the URL.
  const [mounted, setMounted] = useState(false);
  useEffect(() => { setMounted(true); }, []);

  // Built per-render so validation messages follow the active locale
  // without a page reload.
  const loginSchema = useMemo(
    () =>
      z.object({
        email: z.string().email(t("validation.invalidEmail")),
        password: z.string().min(8, t("validation.passwordMin8")),
      }),
    [t],
  );
  type LoginForm = z.infer<typeof loginSchema>;

  const {
    register,
    handleSubmit,
    setValue,
    formState: { errors },
  } = useForm<LoginForm>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: "", password: "" },
  });

  useEffect(() => {
    const savedEmail = localStorage.getItem(REMEMBER_EMAIL_KEY);
    if (savedEmail) {
      setValue("email", savedEmail);
      setRemember(true);
    }
  }, [setValue]);

  const demoEmail = process.env.NEXT_PUBLIC_DEMO_EMAIL || "demo@skeleton.sirophp.com"; const demoPassword = process.env.NEXT_PUBLIC_DEMO_PASSWORD || "Demo123!"; const demoEnabled = process.env.NEXT_PUBLIC_DEMO_ENABLED !== "false"; const turnstileSiteKey = process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY || ""; const [turnstileToken, setTurnstileToken] = useState(""); const onDemoLogin = () => { login({ email: demoEmail, password: demoPassword, code: accessCode, ...(turnstileToken ? { "cf-turnstile-response": turnstileToken } : {}) }); }; const onSubmit = (data: LoginForm) => {
    if (remember) {
      localStorage.setItem(REMEMBER_EMAIL_KEY, data.email);
    } else {
      localStorage.removeItem(REMEMBER_EMAIL_KEY);
    }
    login({ ...data, code: accessCode, ...(turnstileToken ? { "cf-turnstile-response": turnstileToken } : {}) });
  };

return (
    <Card className="shadow-lg">
      <CardHeader className="space-y-4 text-center">
        <img src={LOGO_SRC} alt={t("a11y.appLogo")} className="mx-auto h-12 w-12" />
        <div>
          <CardTitle className="text-2xl font-bold">{APP_NAME}</CardTitle>
          <CardDescription>{t("auth.signIn")}</CardDescription>
        </div>
      </CardHeader>
      <CardContent>
        {/* method="post": a submit before hydration must never fall back to a
            native GET, which would put the email + password in the URL. */}
        <form key={locale} method="post" onSubmit={handleSubmit(onSubmit)} className="space-y-4">
          <div className="space-y-2">
            <Label htmlFor="email">{t("auth.email")} <span className="text-destructive">*</span></Label>
            <Input
              id="email"
              type="email"
              placeholder={t("login.emailPlaceholder")}
              {...register("email")}
              autoComplete="email"
              autoFocus
            />
            {errors.email && (
              <p className="text-sm text-destructive">{errors.email.message}</p>
            )}
          </div>

          <div className="space-y-2">
            <Label htmlFor="password">{t("auth.password")} <span className="text-destructive">*</span></Label>
            <div className="relative">
              <Input
                id="password"
                type={showPassword ? "text" : "password"}
                placeholder={t("login.passwordPlaceholder")}
                {...register("password")}
                autoComplete="current-password"
              />
              <button
                type="button"
                onClick={() => setShowPassword(!showPassword)}
                className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground"
                aria-label={showPassword ? t("login.hidePassword") : t("login.showPassword")}
              >
                {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
              </button>
            </div>
            {errors.password && (
              <p className="text-sm text-destructive">{errors.password.message}</p>
            )}
          </div>

          <div className="space-y-2">
            <Label htmlFor="access-code">Admin access code <span className="text-destructive">*</span></Label>
            <Input id="access-code" inputMode="numeric" pattern="[0-9]*" maxLength={32} placeholder="Enter the numeric admin code" value={accessCode} onChange={(event) => setAccessCode(event.target.value.replace(/[^0-9]/g, ""))} autoComplete="one-time-code" />
          </div>

          {loginError && (
            <p className="text-sm text-destructive">
              {(loginError as { message?: string })?.message || t("login.invalidCredentials")}
            </p>
          )}

          <div className="flex items-center justify-between">
            <label className="flex items-center gap-2 text-sm cursor-pointer">
              <Checkbox
                checked={remember}
                onCheckedChange={(v) => setRemember(v === true)}
              />
              {t("auth.rememberMe")}
            </label>
            <Link href="/forgot-password" className="text-sm text-primary underline">{t("auth.forgotPassword")}</Link>
          </div>

          {turnstileSiteKey !== "" && (
            <Turnstile
              siteKey={turnstileSiteKey}
              onSuccess={(token) => setTurnstileToken(token)}
              onExpire={() => setTurnstileToken("")}
              onError={() => setTurnstileToken("")}
            />
          )}
          {demoEnabled && ( <Button type="button" variant="outline" className="w-full" onClick={onDemoLogin} disabled={isLoginPending}> {t("login.tryDemo")} </Button> )} <Button type="submit" className="w-full" disabled={isLoginPending || !mounted}>
            {isLoginPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {t("common.login")}
          </Button>
          <div className="mt-4"><OpenSourceLinks /></div> <p className="text-sm text-center text-muted-foreground mt-4">
            {t("auth.noAccount")}{' '}
            <Link href="/register" className="text-primary underline">{t("auth.signUp")}</Link>
          </p>
          <ApiStatusFooter />
        </form>
      </CardContent>
    </Card>
  );
}
