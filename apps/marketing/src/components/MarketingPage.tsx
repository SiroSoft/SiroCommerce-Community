import type { ReactNode } from "react";
import { contactEmail, demoUrl, githubUrl } from "@/lib/site";
import { locales, type Content, type IconName, type Locale } from "@/content";
import { localePath } from "@/content";
import { IntroVideo, Marketplace, UseCases } from "./Islands";
import { Chatbot, ContactForm } from "./ContactChat";

function Icon({ name, size = 22 }: { name: IconName; size?: number }) {
  const paths: Record<IconName, ReactNode> = {
    bag: <><path d="M5 8h14l-1.2 11H6.2L5 8Z" /><path d="M9 8V6.5a3 3 0 0 1 6 0V8" /></>,
    building: <><path d="M4 21h16" /><path d="M6 21V5h9v16" /><path d="M15 10h3v11" /><path d="M9 9h3M9 13h3M9 17h3" /></>,
    store: <><path d="M4 10v10h16V10" /><path d="M3 10l2-6h14l2 6" /><path d="M3 10a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0" /><path d="M9 20v-5h6v5" /></>,
    box: <><path d="M4 7l8-4 8 4v10l-8 4-8-4V7Z" /><path d="M4 7l8 4 8-4M12 11v10" /></>,
    card: <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M3 10h18M7 15h4" /></>,
    truck: <><path d="M3 6h11v10H3zM14 10h4l3 3v3h-7" /><circle cx="7" cy="18" r="2" /><circle cx="17" cy="18" r="2" /></>,
    tag: <><path d="M4 4h7l9 9-7 7-9-9V4Z" /><circle cx="8.5" cy="8.5" r="1.5" /></>,
    repeat: <><path d="M4 9a5 5 0 0 1 5-5h9l-3-3M20 15a5 5 0 0 1-5 5H6l3 3" /></>,
    chart: <><path d="M4 20V4M4 20h16" /><path d="M8 16v-5M12 16V7M16 16v-8M20 16v-3" /></>,
    code: <><path d="M9 7l-5 5 5 5M15 7l5 5-5 5" /></>,
    shield: <><path d="M12 3l7 3v6c0 4-3 7-7 9-4-2-7-5-7-9V6l7-3Z" /><path d="M9 12l2 2 4-4" /></>,
    check: <path d="M4 12l5 5L20 6" />,
  };
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
      {paths[name]}
    </svg>
  );
}

function SectionHead({ eyebrow, title, lead }: { eyebrow: string; title: string; lead: string }) {
  return (
    <div className="section-head">
      <p className="eyebrow">{eyebrow}</p>
      <h2>{title}</h2>
      <p className="lead">{lead}</p>
    </div>
  );
}

const PRESET_IMAGES = ["fashion", "beauty", "pharmacy", "fnb", "electronics", "b2b", "grocery", "jewelry", "furniture"];

export function MarketingPage({ locale, content }: { locale: Locale; content: Content }) {
  const mailto = (subject: string) => `mailto:${contactEmail}?subject=${encodeURIComponent(subject)}`;
  const href = (anchor: string) => `${localePath(locale)}${anchor}`;
  const ext = { target: "_blank", rel: "noreferrer" } as const;

  return (
    <>
      <header className="site-header">
        <div className="wrap header-row">
          <a className="brand" href={localePath(locale)} aria-label="SiroCommerce">
            <span className="brand-mark">siro</span>
            <span className="brand-slash" aria-hidden="true">/</span>
            <span className="brand-word">commerce</span>
          </a>
          <nav className="desk-nav" aria-label={content.ui.menu}>
            {content.nav.map((item) => (
              <a key={item.href} href={href(item.href)}>{item.label}</a>
            ))}
          </nav>
          <div className="header-actions">
            <div className="lang-switch" role="group" aria-label={content.ui.language}>
              {locales.map((code) => (
                <a key={code} href={localePath(code)} hrefLang={code} lang={code} aria-current={code === locale ? "true" : undefined}>
                  {code.toUpperCase()}
                </a>
              ))}
            </div>
            <a className="btn btn-solid btn-sm desk-cta" href={demoUrl} {...ext}>
              {content.cta.demo}<span className="sr-only"> {content.ui.external}</span>
            </a>
            <details className="mobile-menu">
              <summary>{content.ui.menu}</summary>
              <div className="mobile-panel">
                <nav aria-label={content.ui.menu}>
                  {content.nav.map((item) => (
                    <a key={item.href} href={href(item.href)}>{item.label}</a>
                  ))}
                  <a href={demoUrl} {...ext}>{content.cta.demo}</a>
                  <a href={githubUrl} {...ext}>{content.cta.github}</a>
                </nav>
                <div className="mobile-langs">
                  <span>{content.ui.language}</span>
                  <div>
                    {locales.map((code) => (
                      <a key={code} href={localePath(code)} hrefLang={code} lang={code} aria-current={code === locale ? "true" : undefined}>
                        {code.toUpperCase()}
                      </a>
                    ))}
                  </div>
                </div>
              </div>
            </details>
          </div>
        </div>
      </header>

      <main id="main">
        <section className="hero">
          <div className="wrap hero-grid">
            <div className="hero-copy">
              <p className="eyebrow">{content.hero.eyebrow}</p>
              <h1>{content.hero.title}</h1>
              <p className="lead">{content.hero.lead}</p>
              <div className="hero-actions">
                <a className="btn btn-solid" href={demoUrl} {...ext}>
                  {content.cta.demo} <span aria-hidden="true">{content.ui.arrow}</span>
                  <span className="sr-only"> {content.ui.external}</span>
                </a>
                <a className="btn btn-ghost" href={href("#get-started")}>{content.cta.getStarted}</a>
              </div>
              <ul className="hero-notes">
                {content.hero.notes.map((note) => (
                  <li key={note}><Icon name="check" size={16} />{note}</li>
                ))}
              </ul>
            </div>
            <div className="hero-visual">
              <figure className="browser-frame browser-frame-hero">
                <div className="browser-bar" aria-hidden="true">
                  <span className="browser-dots"><i /><i /><i /></span>
                  <span className="browser-url">ecommerce.sirophp.com</span>
                </div>
                {/* eslint-disable-next-line @next/next/no-img-element */}
                <img src="/media/screens/storefront-home.webp" alt={content.hero.shotAlt} width={1680} height={1050} fetchPriority="high" />
                <figcaption>{content.hero.shotCaption}</figcaption>
              </figure>
              <figure className="phone-frame" aria-hidden="true">
                {/* eslint-disable-next-line @next/next/no-img-element */}
                <img src="/media/screens/storefront-mobile.webp" alt="" width={520} height={1125} loading="lazy" />
              </figure>
            </div>
          </div>
          <div className="wrap">
            <div className="proof-strip">
              {content.proof.map((item) => (
                <div className="proof-item" key={item.label}>
                  <strong>{item.value}</strong>
                  <span>{item.label}</span>
                </div>
              ))}
            </div>
            <p className="proof-note">{content.proofNote}</p>
          </div>
        </section>

        <section className="section" id="video">
          <div className="wrap split-video">
            <SectionHead eyebrow={content.video.eyebrow} title={content.video.title} lead={content.video.lead} />
            <IntroVideo content={content} />
          </div>
        </section>

        <section className="section section-alt" id="usecases">
          <div className="wrap">
            <SectionHead eyebrow={content.usecases.eyebrow} title={content.usecases.title} lead={content.usecases.lead} />
            <UseCases content={content} />
          </div>
        </section>

        <section className="section" id="capabilities">
          <div className="wrap">
            <SectionHead eyebrow={content.capabilities.eyebrow} title={content.capabilities.title} lead={content.capabilities.lead} />
            <div className="cards-4">
              {content.capabilities.items.map((item) => (
                <article className="card capability-card" key={item.title}>
                  <div className="card-top">
                    <span className="icon-box"><Icon name={item.icon} /></span>
                    <span className="tag">{item.tag}</span>
                  </div>
                  <h3>{item.title}</h3>
                  <p>{item.copy}</p>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section className="section section-alt" id="marketplace">
          <div className="wrap">
            <SectionHead eyebrow={content.marketplace.eyebrow} title={content.marketplace.title} lead={content.marketplace.lead} />
            <Marketplace content={content} locale={locale} />
          </div>
        </section>

        <section className="section" id="industries">
          <div className="wrap">
            <SectionHead eyebrow={content.industries.eyebrow} title={content.industries.title} lead={content.industries.lead} />
            <ul className="preset-grid">
              {PRESET_IMAGES.map((img, i) => (
                <li key={img}>
                  <figure>
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img src={`/media/presets/${img}.webp`} alt={`${content.industries.items[i]} ${content.industries.presetAlt}`} width={720} height={720} loading="lazy" />
                    <figcaption>
                      <span className="industry-no">{String(i + 1).padStart(2, "0")}</span>
                      {content.industries.items[i]}
                    </figcaption>
                  </figure>
                </li>
              ))}
            </ul>
            <ul className="industry-list industry-list-rest">
              {content.industries.items.slice(PRESET_IMAGES.length).map((item, i) => (
                <li key={item}>
                  <span className="industry-no">{String(i + PRESET_IMAGES.length + 1).padStart(2, "0")}</span>
                  {item}
                </li>
              ))}
            </ul>
            <p className="note-box">{content.industries.note}</p>
          </div>
        </section>

        <section className="section section-alt" id="operations">
          <div className="wrap split">
            <div>
              <SectionHead eyebrow={content.operations.eyebrow} title={content.operations.title} lead={content.operations.lead} />
              <ul className="check-list check-list-lg">
                {content.operations.points.map((point) => <li key={point}><Icon name="shield" size={18} />{point}</li>)}
              </ul>
            </div>
            <div className="ops-panel">
              <div className="ops-head"><span>{content.operations.panelTitle}</span><span className="tag">{content.operations.panelTag}</span></div>
              {content.operations.panelRows.map((row) => (
                <div className="ops-row" key={row.label}>
                  <span>{row.label}</span>
                  <b>{row.value}</b>
                </div>
              ))}
            </div>
          </div>
        </section>

        <section className="section" id="proof">
          <div className="wrap">
            <SectionHead eyebrow={content.proofSection.eyebrow} title={content.proofSection.title} lead={content.proofSection.lead} />
            <div className="proof-table" role="table" aria-label={content.proofSection.title}>
              {content.proofSection.rows.map((row) => (
                <div className="proof-row" role="row" key={row.label}>
                  <strong role="cell">{row.value}</strong>
                  <span role="cell">{row.label}</span>
                  <em role="cell">{row.source}</em>
                </div>
              ))}
            </div>
            <p className="note-box">{content.proofSection.note}</p>
          </div>
        </section>

        <section className="section section-alt" id="why">
          <div className="wrap">
            <SectionHead eyebrow={content.why.eyebrow} title={content.why.title} lead={content.why.lead} />
            <div className="cards-4">
              {content.why.reasons.map((reason) => (
                <article className="card capability-card" key={reason.title}>
                  <h3>{reason.title}</h3>
                  <p>{reason.copy}</p>
                  <p className="why-evidence">{reason.evidence}</p>
                </article>
              ))}
            </div>
            <div className="edition-grid why-fit">
              <article className="card">
                <h3>{content.why.fitTitle}</h3>
                <ul className="check-list">
                  {content.why.fit.map((line) => <li key={line}><Icon name="check" size={16} />{line}</li>)}
                </ul>
              </article>
              <article className="card">
                <h3>{content.why.notFitTitle}</h3>
                <ul className="check-list">
                  {content.why.notFit.map((line) => <li key={line}><Icon name="shield" size={16} />{line}</li>)}
                </ul>
              </article>
            </div>
            <p className="note-box">{content.why.note}</p>
          </div>
        </section>

        <section className="section" id="editions">
          <div className="wrap">
            <SectionHead eyebrow={content.editions.eyebrow} title={content.editions.title} lead={content.editions.lead} />
            <div className="edition-grid">
              <article className="card edition-card">
                <div className="card-top">
                  <h3>{content.editions.community.name}</h3>
                  <span className="tag tag-strong">{content.editions.community.badge}</span>
                </div>
                <p className="edition-price">{content.editions.community.price}</p>
                <p>{content.editions.community.copy}</p>
                <a className="btn btn-solid btn-block" href={githubUrl} {...ext}>
                  {content.editions.community.cta}<span className="sr-only"> {content.ui.external}</span>
                </a>
              </article>
              <article className="card edition-card edition-pro">
                <div className="card-top">
                  <h3>{content.editions.pro.name}</h3>
                  <span className="tag">{content.editions.pro.badge}</span>
                </div>
                <p className="edition-price">{content.editions.pro.price}</p>
                <p>{content.editions.pro.copy}</p>
                <a className="btn btn-outline btn-block" href={mailto(content.cta.waitlistSubject)}>{content.editions.pro.cta}</a>
              </article>
            </div>
            <div className="compare-wrap">
              <table className="compare-table">
                <thead>
                  <tr>
                    <th scope="col">{content.editions.tableHead.feature}</th>
                    <th scope="col">{content.editions.tableHead.community}</th>
                    <th scope="col">{content.editions.tableHead.pro}</th>
                  </tr>
                </thead>
                <tbody>
                  {content.editions.rows.map((row) => (
                    <tr key={row.label}>
                      <th scope="row">{row.label}</th>
                      <td>{row.community}</td>
                      <td>{row.pro}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="tco-box">
              <h3>{content.editions.tcoTitle}</h3>
              <ul className="check-list">
                {content.editions.tco.map((line) => (
                  <li key={line}><Icon name="check" size={16} />{line}</li>
                ))}
              </ul>
            </div>
            <p className="note-box">{content.editions.note}</p>
          </div>
        </section>

        <section className="section section-alt" id="get-started">
          <div className="wrap">
            <SectionHead eyebrow={content.getStarted.eyebrow} title={content.getStarted.title} lead={content.getStarted.lead} />
            <ol className="steps">
              {content.getStarted.paths.map((path) => (
                <li key={path.no}>
                  <span className="step-no">{path.no}</span>
                  <h3>{path.title}</h3>
                  <p>{path.copy}</p>
                  {path.kind === "demo" && (
                    <a className="btn btn-solid" href={demoUrl} {...ext}>{path.cta} <span aria-hidden="true">{content.ui.arrow}</span></a>
                  )}
                  {path.kind === "github" && (
                    <a className="btn btn-outline" href={githubUrl} {...ext}>{path.cta} <span aria-hidden="true">{content.ui.arrow}</span></a>
                  )}
                  {path.kind === "contact" && (
                    <a className="btn btn-outline" href={mailto(content.cta.emailSubject)}>{path.cta}</a>
                  )}
                </li>
              ))}
            </ol>
          </div>
        </section>

        <section className="section" id="faq">
          <div className="wrap narrow">
            <SectionHead eyebrow={content.faq.eyebrow} title={content.faq.title} lead={content.faq.lead} />
            <div className="faq">
              {content.faq.items.map((item) => (
                <details key={item.question}>
                  <summary>{item.question}<span aria-hidden="true">+</span></summary>
                  <p>{item.answer}</p>
                </details>
              ))}
            </div>
          </div>
        </section>

        <section className="section contact-section" id="contact">
          <div className="wrap">
            <div className="contact-card">
              <p className="eyebrow">{content.contact.eyebrow}</p>
              <h2>{content.contact.title}</h2>
              <p className="lead">{content.contact.lead}</p>
              <p className="muted">{content.contact.note} · {contactEmail}</p>
              <ContactForm locale={locale} />
            </div>
          </div>
        </section>
      </main>

      <footer className="site-footer">
        <div className="wrap footer-grid">
          <div className="footer-brand">
            <a className="brand" href={localePath(locale)} aria-label="SiroCommerce">
              <span className="brand-mark">siro</span><span className="brand-slash" aria-hidden="true">/</span><span className="brand-word">commerce</span>
            </a>
            <p>{content.footer.tagline}</p>
            <p className="muted">{contactEmail}</p>
          </div>
          {content.footer.columns.map((column) => (
            <nav key={column.title} aria-label={column.title}>
              <h3>{column.title}</h3>
              {column.links.map((link) =>
                link.href.startsWith("http") ? (
                  <a key={link.label} href={link.href} {...ext}>{link.label}</a>
                ) : (
                  <a key={link.label} href={href(link.href)}>{link.label}</a>
                ),
              )}
            </nav>
          ))}
        </div>
        <div className="wrap footer-bottom">
          <span>{content.footer.rights}</span>
          <span>{content.footer.madeIn}</span>
        </div>
      </footer>
      <Chatbot locale={locale} />
    </>
  );
}
