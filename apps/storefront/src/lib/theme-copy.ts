import type { StorefrontCopy } from "./i18n";

/**
 * Theme-authored copy (nav labels, footer columns, homepage section
 * titles/FAQ) ships in English inside theme packages. The dictionary in
 * locales/<locale>/common.json `themeCopy` maps each shipped English
 * string to its translation, so a Vietnamese/German shopper no longer
 * reads an English nav and hero on an otherwise translated page (audit:
 * i18n 7.5 on all three free themes). Merchant-authored strings that are
 * not in the dictionary pass through unchanged.
 */
export function localizeThemeText(value: string, copy: StorefrontCopy): string {
  const dictionary = copy.themeCopy as Record<string, string>;
  return dictionary[value] ?? value;
}

export type VerticalCopy = StorefrontCopy["verticalCopy"]["pharmacy"];

/**
 * Shared-surface copy that used to be fashion-flavoured for every vertical
 * (footer slogan "Useful things for everyday rituals", search "Search the
 * collection", banner "Ways to wear it" on a food theme). Pharmacy and
 * F&B get their own lines; fashion/general keep the original copy.
 */
export function verticalCopyFor(themeKey: string | undefined, verticalKey: string | undefined, copy: StorefrontCopy): Partial<VerticalCopy> {
  const key = (themeKey ?? "").toLowerCase();
  const vertical = (verticalKey ?? "").toLowerCase();
  if (key === "atelier-noir") return copy.verticalCopy.noir;
  if (key === "apothecary-calm") return copy.verticalCopy.apothecary;
  if (key === "fashion") return copy.verticalCopy.fashion;
  if (key === "pharmacy" || vertical === "pharmacy") return copy.verticalCopy.pharmacy;
  if (key === "fnb" || vertical === "fnb" || vertical === "food_beverage" || vertical === "food-beverage") return copy.verticalCopy.fnb;
  return {};
}
