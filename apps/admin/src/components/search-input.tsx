"use client";

import { Search, X } from "lucide-react";
import { Input } from "@/components/ui/input";
import { useDebounce } from "@/hooks/use-debounce";
import { useEffect, useRef, useState } from "react";
import { useI18n } from "@/providers/i18n-provider";

interface SearchInputProps {
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
}

export function SearchInput({ value, onChange, placeholder }: SearchInputProps) {
  const { t } = useI18n();
  const resolvedPlaceholder = placeholder ?? t("forms.search");
  const [local, setLocal] = useState(value);
  const debounced = useDebounce(local);

  // Hold onChange in a ref: parents usually pass an inline arrow, so its
  // identity changes on every render. Listing it in the effect deps below
  // re-fires onChange after every parent render (and, when the parent stores
  // the value in state, loops render -> onChange -> setState -> render).
  // The ref keeps the effect firing only when the debounced value changes,
  // while still calling the latest callback. The sync effect is declared
  // first so it runs before the notify effect on every commit.
  const onChangeRef = useRef(onChange);
  useEffect(() => {
    onChangeRef.current = onChange;
  });

  useEffect(() => {
    onChangeRef.current(debounced);
  }, [debounced]);

  useEffect(() => {
    setLocal(value);
  }, [value]);

  return (
    <div className="relative">
      <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
      <Input
        value={local}
        onChange={(e) => setLocal(e.target.value)}
        placeholder={resolvedPlaceholder}
        aria-label={resolvedPlaceholder}
        className="pl-9 pr-8"
      />
      {local && (
        <button
          type="button"
          aria-label={t("a11y.clearSearch")}
          onClick={() => setLocal("")}
          className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
        >
          <X className="h-4 w-4" />
        </button>
      )}
    </div>
  );
}
