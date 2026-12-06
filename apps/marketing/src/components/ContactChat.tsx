"use client";

import { useEffect, useRef, useState, type FormEvent } from "react";
import type { Locale } from "@/content";
import { answerQuestion, assistantStrings, contactStrings } from "@/content/assistant";
import { contactEmail, demoUrl, githubUrl } from "@/lib/site";

export function ContactForm({ locale }: { locale: Locale }) {
  const t = contactStrings[locale];
  const [state, setState] = useState<"idle" | "invalid" | "composed">("idle");
  const [copied, setCopied] = useState(false);
  const formRef = useRef<HTMLFormElement>(null);

  function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    if (String(data.get("website") ?? "").trim() !== "") return; // honeypot
    const name = String(data.get("name") ?? "").trim();
    const email = String(data.get("email") ?? "").trim();
    const company = String(data.get("company") ?? "").trim();
    const topic = String(data.get("topic") ?? t.topics[0]);
    const message = String(data.get("message") ?? "").trim();
    if (!name || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || message.length < 10) {
      setState("invalid");
      return;
    }
    const subject = `[SiroCommerce] ${topic} — ${name}`;
    const body = [
      `${t.name}: ${name}`,
      `${t.email}: ${email}`,
      company ? `${t.company}: ${company}` : null,
      `${t.topic}: ${topic}`,
      "",
      message,
    ]
      .filter(Boolean)
      .join("\n");
    window.location.href = `mailto:${contactEmail}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
    setState("composed");
  }

  async function copyEmail() {
    try {
      await navigator.clipboard.writeText(contactEmail);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  }

  return (
    <div className="contact-grid">
      <form ref={formRef} className="contact-form" onSubmit={onSubmit} noValidate aria-label={t.formTitle}>
        <h3>{t.formTitle}</h3>
        <div className="form-row">
          <label>
            <span>{t.name} *</span>
            <input name="name" autoComplete="name" required />
          </label>
          <label>
            <span>{t.email} *</span>
            <input name="email" type="email" autoComplete="email" required />
          </label>
        </div>
        <div className="form-row">
          <label>
            <span>{t.company}</span>
            <input name="company" autoComplete="organization" />
          </label>
          <label>
            <span>{t.topic}</span>
            <select name="topic" defaultValue={t.topics[0]}>
              {t.topics.map((topic) => (
                <option key={topic} value={topic}>{topic}</option>
              ))}
            </select>
          </label>
        </div>
        <label>
          <span>{t.message} *</span>
          <textarea name="message" rows={5} required placeholder={t.messageHint} />
        </label>
        <label className="hp-field" aria-hidden="true">
          <span>Website</span>
          <input name="website" tabIndex={-1} autoComplete="off" />
        </label>
        {state === "invalid" && <p className="form-error" role="alert">{t.invalid}</p>}
        {state === "composed" && (
          <p className="form-ok" role="status">
            {t.sentNote} <a href={`mailto:${contactEmail}`}>{contactEmail}</a>
          </p>
        )}
        <button type="submit" className="btn btn-solid">{t.send}</button>
        <p className="form-note">{t.sendingNote}</p>
      </form>
      <div className="contact-channels">
        <h3>{t.channelsTitle}</h3>
        <a className="channel" href={demoUrl} target="_blank" rel="noreferrer">
          <strong>{t.demoLabel}</strong>
          <span>{t.demoCopy}</span>
          <em>ecommerce.sirophp.com</em>
        </a>
        <a className="channel" href={githubUrl} target="_blank" rel="noreferrer">
          <strong>{t.githubLabel}</strong>
          <span>{t.githubCopy}</span>
          <em>github.com/SiroSoft/SiroCommerce-Community</em>
        </a>
        <div className="channel">
          <strong>{t.emailLabel}</strong>
          <span><a href={`mailto:${contactEmail}`}>{contactEmail}</a></span>
          <button type="button" className="copy-btn" onClick={copyEmail} aria-live="polite">
            {copied ? t.copied : t.copyEmail}
          </button>
        </div>
      </div>
    </div>
  );
}

type Message = { role: "user" | "bot"; text: string; links?: Array<"demo" | "contact" | "github"> };

export function Chatbot({ locale }: { locale: Locale }) {
  const t = assistantStrings[locale];
  const [open, setOpen] = useState(false);
  const [input, setInput] = useState("");
  const [messages, setMessages] = useState<Message[]>([{ role: "bot", text: t.greeting }]);
  const panelRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const logRef = useRef<HTMLDivElement>(null);
  const toggleRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (open) inputRef.current?.focus();
  }, [open]);

  useEffect(() => {
    logRef.current?.scrollTo({ top: logRef.current.scrollHeight });
  }, [messages, open]);

  useEffect(() => {
    if (!open) return;
    function onKey(event: KeyboardEvent) {
      if (event.key === "Escape") {
        setOpen(false);
        toggleRef.current?.focus();
      }
    }
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [open]);

  function ask(question: string) {
    const trimmed = question.trim();
    if (!trimmed) return;
    const answer = answerQuestion(trimmed, locale);
    setMessages((prev) => [...prev, { role: "user", text: trimmed }, { role: "bot", text: answer.text, links: answer.links }]);
    setInput("");
  }

  function linkFor(kind: "demo" | "contact" | "github") {
    if (kind === "demo") return { href: demoUrl, label: t.demoCta, external: true };
    if (kind === "github") return { href: githubUrl, label: t.githubCta, external: true };
    return { href: "#contact", label: t.contactCta, external: false };
  }

  return (
    <div className="chatbot">
      {open && (
        <div className="chat-panel" ref={panelRef} role="dialog" aria-modal="false" aria-label={t.title}>
          <div className="chat-head">
            <div>
              <strong>{t.title}</strong>
              <span>{t.subtitle}</span>
            </div>
            <button type="button" className="chat-close" aria-label={t.close} onClick={() => { setOpen(false); toggleRef.current?.focus(); }}>
              ×
            </button>
          </div>
          <div className="chat-log" ref={logRef} aria-live="polite">
            {messages.map((message, i) => (
              <div key={i} className={`chat-msg chat-${message.role}`}>
                <p>{message.text}</p>
                {message.links && message.links.length > 0 && (
                  <div className="chat-links">
                    {message.links.map((kind) => {
                      const link = linkFor(kind);
                      return (
                        <a
                          key={kind}
                          href={link.href}
                          {...(link.external ? { target: "_blank", rel: "noreferrer" } : {})}
                          onClick={kind === "contact" ? () => setOpen(false) : undefined}
                        >
                          {link.label}
                        </a>
                      );
                    })}
                  </div>
                )}
              </div>
            ))}
          </div>
          <div className="chat-suggestions">
            {t.suggestions.map((suggestion) => (
              <button key={suggestion} type="button" onClick={() => ask(suggestion)}>{suggestion}</button>
            ))}
          </div>
          <form
            className="chat-form"
            onSubmit={(event) => {
              event.preventDefault();
              ask(input);
            }}
          >
            <label className="sr-only" htmlFor="chat-input">{t.placeholder}</label>
            <input
              id="chat-input"
              ref={inputRef}
              value={input}
              onChange={(event) => setInput(event.target.value)}
              placeholder={t.placeholder}
              autoComplete="off"
            />
            <button type="submit" className="btn btn-solid btn-sm">{t.send}</button>
          </form>
        </div>
      )}
      <button
        ref={toggleRef}
        type="button"
        className="chat-toggle"
        aria-expanded={open}
        aria-label={open ? t.close : t.open}
        onClick={() => setOpen((value) => !value)}
      >
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
          <path d="M21 12a8 8 0 0 1-8 8H4l2.3-2.9A8 8 0 1 1 21 12Z" />
          <path d="M8.5 11h.01M12 11h.01M15.5 11h.01" strokeWidth="2.4" />
        </svg>
        <span>{t.open}</span>
      </button>
    </div>
  );
}
