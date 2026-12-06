import { getContent, locales, type Locale } from "@/content";
import { catalog } from "@/content/catalog";
import { contactEmail, demoUrl, githubUrl, siteUrl } from "./site";
import { llmsText } from "./llms";

/**
 * Full-text companion to llms.txt: the short summary plus every FAQ answer,
 * edition row and catalog entry, so answer engines can cite exact facts
 * without executing JavaScript.
 */
export function llmsFullText(locale: Locale): string {
  const content = getContent(locale);
  const lines: string[] = [llmsText(locale).trimEnd(), ""];

  lines.push(`## ${content.faq.title}`, "");
  for (const item of content.faq.items) {
    lines.push(`### ${item.question}`, "", item.answer, "");
  }

  lines.push(`## ${content.editions.title}`, "");
  lines.push(`- ${content.editions.community.name}: ${content.editions.community.price}. ${content.editions.community.copy}`);
  lines.push(`- ${content.editions.pro.name}: ${content.editions.pro.price}. ${content.editions.pro.copy}`);
  for (const row of content.editions.rows) {
    lines.push(`- ${row.label}: Community = ${row.community}; Pro = ${row.pro}`);
  }
  lines.push("", content.editions.note, "");

  lines.push(`## ${content.marketplace.title}`, "");
  for (const item of catalog) {
    const description = item.desc[locale] ?? item.desc.en;
    lines.push(`- ${item.name} (${item.type}, ${item.edition}, ${item.status}): ${description}`);
  }
  lines.push("", content.marketplace.note, "");

  lines.push(`## ${content.capabilities.title}`, "");
  for (const item of content.capabilities.items) {
    lines.push(`- ${item.title}: ${item.copy}`);
  }
  lines.push("");

  lines.push("## Links", "");
  lines.push(`- Canonical: ${siteUrl}/${locale}/`);
  for (const code of locales) lines.push(`- ${code}: ${siteUrl}/${code}/`);
  lines.push(`- Live demo: ${demoUrl}`);
  lines.push(`- Community source: ${githubUrl}`);
  lines.push(`- Contact: ${contactEmail}`);
  lines.push("");
  return lines.join("\n");
}
