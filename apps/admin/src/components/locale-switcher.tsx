"use client";

import { useI18n } from "@/providers/i18n-provider";
import { Select, SelectContent, SelectItem, SelectTrigger } from "@/components/ui/select";

const LOCALE_META = {
  en: { flag: "🇬🇧", label: "English" },
  vi: { flag: "🇻🇳", label: "Tiếng Việt" },
  de: { flag: "🇩🇪", label: "Deutsch" },
  zh: { flag: "🇨🇳", label: "中文" },
  ja: { flag: "🇯🇵", label: "日本語" },
} as const;

export function LocaleSwitcher() {
  const { locale, setLocale } = useI18n();
  const meta = LOCALE_META[locale] ?? LOCALE_META.en;

  return (
    <Select value={locale} onValueChange={(v) => setLocale(v as "en" | "vi" | "de" | "zh" | "ja")}>
      {/* Flag-only below `sm`: the fixed 130px trigger alone is a third of a
          390px viewport, and the header's flex row otherwise overflows the
          phone layout (header scrollWidth ~589px). The chevron hides with
          the label; the full language name shows at `sm` and up. The value
          is rendered from the same `locale` state instead of Radix
          SelectValue so the flag/label split can be responsive. */}
      <SelectTrigger className="w-[52px] justify-center px-2 sm:w-[130px] sm:justify-between sm:px-3 [&>svg]:hidden sm:[&>svg]:block" aria-label="Language">
        <span aria-hidden="true">{meta.flag}</span>
        <span className="hidden sm:inline">{meta.label}</span>
      </SelectTrigger>
      <SelectContent>
        <SelectItem value="en">🇬🇧 English</SelectItem>
        <SelectItem value="vi">🇻🇳 Tiếng Việt</SelectItem>
        <SelectItem value="de">🇩🇪 Deutsch</SelectItem>
        <SelectItem value="zh">🇨🇳 中文</SelectItem>
        <SelectItem value="ja">🇯🇵 日本語</SelectItem>
      </SelectContent>
    </Select>
  );
}
