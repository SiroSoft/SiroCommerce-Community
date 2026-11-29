"use client";

import Link from "next/link";
import { useRef, useState } from "react";
import { CheckCircle2, Upload } from "lucide-react";
import { Button } from "@/components/ui/button";
import { idempotencyKey } from "@/services/merchant.service";
import { storefrontThemeService } from "@/services/storefront-theme.service";

export function ThemePackageInstall() {
  const inputRef = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");

  const install = async (file: File | undefined) => {
    if (!file || busy) return;
    setNotice("");
    setError("");
    if (!file.name.toLowerCase().endsWith(".zip")) {
      setError("Choose a .zip theme package.");
      return;
    }
    setBusy(true);
    try {
      await storefrontThemeService.importThemeArchive(file, undefined, idempotencyKey());
      setNotice(`${file.name} imported as a draft. Review it in the theme builder.`);
    } catch {
      setError("The theme package could not be imported. Check the archive and license, then try again.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex max-w-sm flex-col items-end gap-1 text-right">
      <input
        ref={inputRef}
        type="file"
        accept=".zip,application/zip"
        aria-label="Theme package zip"
        className="sr-only"
        disabled={busy}
        onChange={(event) => {
          void install(event.target.files?.[0]);
          event.target.value = "";
        }}
      />
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => inputRef.current?.click()}>
        <Upload className="mr-2 h-3.5 w-3.5" aria-hidden="true" />
        {busy ? "Installing..." : "Install theme package"}
      </Button>
      {notice && (
        <p role="status" className="flex flex-wrap items-center justify-end gap-1 text-xs text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 className="h-3.5 w-3.5" aria-hidden="true" />
          {notice}
          <Link className="underline" href="/storefront/theme">Open theme builder</Link>
        </p>
      )}
      {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
    </div>
  );
}
