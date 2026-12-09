import type { Metadata } from "next";
import { FormBuilderForm } from "@/plugins/form-builder";
import { requestLocale } from "@/lib/request-locale";
import { getCopy } from "@/lib/i18n";

export async function generateMetadata(): Promise<Metadata> {
  const copy = getCopy(await requestLocale()).formBuilder;
  return { title: copy.pageTitle };
}

/**
 * Published merchant form page (siro/form-builder). The slug resolves
 * against the backend public contract in the client component; draft
 * and unknown slugs render the localized not-found message.
 */
export default async function FormPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  return (
    <section className="page-intro">
      <FormBuilderForm slug={decodeURIComponent(slug)} />
    </section>
  );
}
