import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectSeparator, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Card, CardContent, CardFooter, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCaption, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { UnavailableState } from "@/modules/merchant/api-state";
import { Toaster } from "@/components/ui/toast";
import { toast } from "@/hooks/use-toast";
import { getLocaleDictionary } from "@/lib/i18n";
import { derivativeSummary } from "@/lib/media-derivatives";
import { parseJsonArraySafe } from "@/app/(dashboard)/fulfillment/validators";

beforeEach(() => {
  window.HTMLElement.prototype.scrollIntoView = () => undefined;
});

afterEach(() => {
  cleanup();
  delete (window.HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView;
});

describe("ui primitives gaps", () => {
  it("renders select label and separator", async () => {
    render(
      <Select value="a" onValueChange={() => undefined}>
        <SelectTrigger><SelectValue /></SelectTrigger>
        <SelectContent>
          <SelectGroup>
            <SelectLabel>Group A</SelectLabel>
            <SelectItem value="a">Alpha</SelectItem>
            <SelectSeparator />
            <SelectItem value="b">Beta</SelectItem>
          </SelectGroup>
        </SelectContent>
      </Select>,
    );
    fireEvent.click(screen.getByRole("combobox"));
    expect(await screen.findByText("Group A")).toBeInTheDocument();
    expect(await screen.findByText("Beta")).toBeInTheDocument();
  });

  it("renders table footer and caption", () => {
    render(
      <Table>
        <TableCaption>Totals caption</TableCaption>
        <TableHeader><TableRow><TableHead>Item</TableHead></TableRow></TableHeader>
        <TableBody><TableRow><TableCell>One</TableCell></TableRow></TableBody>
        <TableFooter><TableRow><TableCell>Footer total</TableCell></TableRow></TableFooter>
      </Table>,
    );
    expect(screen.getByText("Totals caption")).toBeVisible();
    expect(screen.getByText("Footer total")).toBeVisible();
  });

  it("renders a card footer", () => {
    render(
      <Card>
        <CardHeader><CardTitle>Card</CardTitle></CardHeader>
        <CardContent>Body</CardContent>
        <CardFooter>Footer actions</CardFooter>
      </Card>,
    );
    expect(screen.getByText("Footer actions")).toBeVisible();
  });

  it("renders the unavailable state", () => {
    render(<UnavailableState title="Service down" reason="The backend is unreachable." />);
    expect(screen.getByText("Service down")).toBeVisible();
    expect(screen.getByText("Unavailable: The backend is unreachable.")).toBeVisible();
  });

  it("dismisses a toast from the toaster", async () => {
    render(<I18nProvider><Toaster /></I18nProvider>);
    toast({ title: "Hello toast" });
    expect(await screen.findByText("Hello toast")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /Dismiss notification/i }));
    expect(screen.queryByText("Hello toast")).toBeNull();
  });
});

describe("lib utils gaps", () => {
  it("returns the Vietnamese dictionary for vi", () => {
    const dict = getLocaleDictionary("vi");
    expect(dict.common.save).toBe("Lưu");
    expect(getLocaleDictionary("xx")).toBe(getLocaleDictionary());
    expect(getLocaleDictionary(null)).toBe(getLocaleDictionary());
  });

  it("sorts non-preferred derivative formats alphabetically", () => {
    expect(derivativeSummary([
      { w: 100, url: "u1", format: "png" },
      { w: 100, url: "u2", format: "jpeg" },
    ])).toBe("JPEG 100 · PNG 100");
  });

  it("rejects invalid JSON arrays", () => {
    expect(parseJsonArraySafe("not json", "Lines")).toEqual({ ok: false, error: "Lines must be valid JSON." });
    expect(parseJsonArraySafe("[1, 2]", "Lines")).toEqual({ ok: true, value: [1, 2] });
    expect(parseJsonArraySafe("{}", "Lines")).toEqual({ ok: false, error: "Lines must be a JSON array." });
  });
});
