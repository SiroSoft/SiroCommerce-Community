"use client";

/**
 * Community-safe fallback for `gift-cards-pro/api` (B1). Same exported
 * types and function signatures as the Pro module, but the Pro
 * endpoints do not exist in this tree, so every reader reports
 * "nothing here" and `fetchPrintable` resolves to null. The base-URL
 * helpers are re-exported from the Free gift-cards API (present in
 * every tree) so callers keep compiling unchanged.
 */
export { apiBase, proExtensionBase, scopeHeaders } from "@/plugins/gift-cards/api";

export interface GiftCardProStatus {
  enabled: boolean;
  max_schedule_days_ahead: number;
}

export interface GiftCardScheduled {
  gift_order_id: string;
  deliver_at: string | null;
  status: string;
  recipient_name: string | null;
  recipient_email: string | null;
  amount_minor: number;
  currency: string;
  purchase_status: string;
  print_url: string;
}

export interface GiftCardPrintableCard {
  gift_order_id: string;
  recipient_name: string | null;
  recipient_email: string | null;
  amount_minor: number;
  currency: string;
  code_masked: string;
  expires_at: string | null;
  print_url: string;
}

export interface GiftCardPrintable {
  gift_order_id: string;
  code: string;
  amount_minor: number;
  currency: string;
  balance_minor: number;
  recipient_name: string | null;
  sender_name: string | null;
  message: string | null;
  expires_at: string | null;
  design: {
    id: string;
    name: string;
    header_text: string | null;
    footer_text: string | null;
    layout: string;
  } | null;
}

export function readProStatus(_payload: unknown): GiftCardProStatus | null {
  return null;
}

export function readScheduled(_payload: unknown): GiftCardScheduled[] {
  return [];
}

export function readPrintableCards(_payload: unknown): GiftCardPrintableCard[] {
  return [];
}

export function readPrintable(_payload: unknown): GiftCardPrintable | null {
  return null;
}

/** The Pro printable endpoint does not exist in this tree. */
export async function fetchPrintable(
  _giftOrderId: string,
  _token: string,
): Promise<GiftCardPrintable | null> {
  return null;
}
