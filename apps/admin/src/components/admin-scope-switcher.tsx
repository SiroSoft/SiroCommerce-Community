"use client";

import { useEffect, useState } from "react";
import { Globe2 } from "lucide-react";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { setApiScope } from "@/services/api";

const SCOPES = [
  { id: "default:default:USD", label: "Default / default / USD" },
  { id: "default:web:USD", label: "Default / web / USD" },
  { id: "default:web:VND", label: "Default / web / VND" },
  { id: "default:default:VND", label: "Default / default / VND" },
  { id: "demo-store-main:demo-channel-1:USD", label: "Demo store / demo channel / USD" },
] as const;

type ScopeId = (typeof SCOPES)[number]["id"];

function currentScopeId(): ScopeId {
  if (typeof window === "undefined") return "default:default:USD";
  const store = window.localStorage.getItem("siro_store_id") || "default";
  const channel = window.localStorage.getItem("siro_channel_id") || "default";
  const currency = window.localStorage.getItem("siro_currency") || "USD";
  const id = `${store}:${channel}:${currency}`;
  return SCOPES.some((scope) => scope.id === id) ? id as ScopeId : "default:default:USD";
}

export function AdminScopeSwitcher() {
  const [scope, setScope] = useState<ScopeId>("default:default:USD");
  useEffect(() => { setScope(currentScopeId()); }, []);

  const change = (next: string) => {
    const selected = SCOPES.find((item) => item.id === next);
    if (!selected) return;
    const [store_id, channel_id, currency] = selected.id.split(":");
    window.localStorage.setItem("siro_store_id", store_id);
    window.localStorage.setItem("siro_channel_id", channel_id);
    window.localStorage.setItem("siro_currency", currency);
    setApiScope({ store_id, channel_id, locale: "en", currency });
    setScope(selected.id);
    window.location.reload();
  };

  return (
    <div className="hidden items-center gap-1.5 lg:flex" aria-label="Commerce scope">
      <Globe2 className="h-4 w-4 text-muted-foreground" aria-hidden="true" />
      <Select value={scope} onValueChange={change}>
        <SelectTrigger className="h-8 w-56 text-xs" aria-label="Admin commerce scope">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          {SCOPES.map((item) => <SelectItem key={item.id} value={item.id}>{item.label}</SelectItem>)}
        </SelectContent>
      </Select>
    </div>
  );
}
