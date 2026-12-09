import Link from "next/link";
import type { Product } from "@/types";
import { fill, getCopy, type Locale } from "@/lib/i18n";
import { Reveal } from "@/components/Reveal";
import { preferRasterRendition } from "@/lib/product-image";

export function EditorialStory({ product, locale, story }: { product: Product; locale?: Locale; story?: { eyebrow?: string; title?: string; description?: string; note?: string; ctaLabel?: string; ctaHref?: string; image?: string; imageAlt?: string } }) {
  const copy = getCopy(locale).story;
  return <section className="section editorial-story" aria-labelledby="story-title"><Reveal>
    <div className="story">
      <div className="story-media">
        <img src={story?.image ? preferRasterRendition(story.image) : product.image ? preferRasterRendition(product.image) : "/placeholder-product.svg"} alt={story?.imageAlt || product.imageAlt || product.name} loading="lazy" decoding="async" width="900" height="1100" />
      </div>
      <div className="story-copy">
        <p className="eyebrow">{story?.eyebrow ?? copy.eyebrow}</p>
        <h2 id="story-title">{story?.title ?? copy.title}</h2>
        <p className="description">{story?.description ?? product.description}</p>
        <p className="muted">{story?.note ?? copy.note}</p>
        <p><Link className="text-link" href={story?.ctaHref ?? `/product/${product.slug}`}>{story?.ctaLabel ?? `${copy.discover} ${product.name}`}</Link></p>
      </div>
    </div>
  </Reveal></section>;
}