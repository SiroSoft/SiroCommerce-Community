import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { I18nProvider, useI18n } from "@/providers/i18n-provider";

function Consumer() {
  const { locale, setLocale, t } = useI18n();
  return (
    <div>
      <p>Locale: {locale}</p>
      <p>{t("common.save")}</p>
      <button type="button" onClick={() => setLocale("vi")}>Switch to Vietnamese</button>
    </div>
  );
}

beforeEach(() => {
  localStorage.clear();
  document.cookie = "siro_locale=; Path=/; Max-Age=0";
  document.documentElement.lang = "en";
});

afterEach(() => {
  cleanup();
  localStorage.clear();
  document.cookie = "siro_locale=; Path=/; Max-Age=0";
  document.documentElement.lang = "en";
});

describe("i18n provider gaps", () => {
  it("restores a saved locale from localStorage on mount", () => {
    localStorage.setItem("siro_locale", "vi");
    render(<I18nProvider><Consumer /></I18nProvider>);
    expect(screen.getByText("Locale: vi")).toBeInTheDocument();
    expect(document.documentElement.lang).toBe("vi");
    expect(screen.getByText("Lưu")).toBeInTheDocument();
  });

  it("restores a saved locale from the cookie when localStorage is empty", () => {
    document.cookie = "siro_locale=vi; Path=/; Max-Age=31536000; SameSite=Lax";
    render(<I18nProvider><Consumer /></I18nProvider>);
    expect(screen.getByText("Locale: vi")).toBeInTheDocument();
    expect(document.documentElement.lang).toBe("vi");
  });

  it("ignores an invalid saved locale and keeps English", () => {
    localStorage.setItem("siro_locale", "xx");
    render(<I18nProvider><Consumer /></I18nProvider>);
    expect(screen.getByText("Locale: en")).toBeInTheDocument();
    expect(document.documentElement.lang).toBe("en");
    expect(screen.getByText("Save")).toBeInTheDocument();
  });

  it("persists a locale change to localStorage, cookie and document lang", () => {
    render(<I18nProvider><Consumer /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Switch to Vietnamese" }));
    expect(screen.getByText("Locale: vi")).toBeInTheDocument();
    expect(localStorage.getItem("siro_locale")).toBe("vi");
    expect(document.cookie).toContain("siro_locale=vi");
    expect(document.documentElement.lang).toBe("vi");
    expect(screen.getByText("Lưu")).toBeInTheDocument();
  });
});
