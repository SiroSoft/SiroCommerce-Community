import { useState } from "react";
import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { SearchInput } from "@/components/search-input";
import { LocaleSwitcher } from "@/components/locale-switcher";
import { SearchableSelect } from "@/components/ui/searchable-select";
import { ListPager } from "@/modules/list-controls/list-pager";

beforeEach(() => {
  localStorage.clear();
  document.cookie = "siro_locale=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/";
  document.documentElement.lang = "en";
  window.HTMLElement.prototype.scrollIntoView = () => undefined;
});

afterEach(() => {
  cleanup();
  delete (window.HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView;
});

describe("ui controls gaps", () => {
  it("clears the search text and notifies the parent", async () => {
    const onChange = vi.fn();
    function Wrapper() {
      const [value, setValue] = useState("ada");
      return <SearchInput value={value} onChange={(v) => { setValue(v); onChange(v); }} />;
    }
    render(<I18nProvider><Wrapper /></I18nProvider>);
    const input = screen.getByLabelText("Search…") as HTMLInputElement;
    expect(input.value).toBe("ada");
    fireEvent.click(screen.getByRole("button", { name: "Clear search" }));
    expect(input.value).toBe("");
    await waitFor(() => expect(onChange).toHaveBeenCalledWith(""));
  });

  it("switches the locale through the select", async () => {
    render(<I18nProvider><LocaleSwitcher /></I18nProvider>);
    fireEvent.click(screen.getByRole("combobox", { name: "Language" }));
    fireEvent.click(await screen.findByRole("option", { name: /Tiếng Việt/ }));
    await waitFor(() => expect(document.documentElement.lang).toBe("vi"));
    expect(screen.getByText("Tiếng Việt")).toBeVisible();
  });

  it("filters options as the user types in the searchable select", async () => {
    const onValueChange = vi.fn();
    render(
      <I18nProvider>
        <SearchableSelect
          options={[
            { label: "Alpha", value: "a" },
            { label: "Beta", value: "b" },
          ]}
          onValueChange={onValueChange}
        />
      </I18nProvider>,
    );
    fireEvent.click(screen.getByRole("combobox"));
    const search = await screen.findByPlaceholderText("Search…");
    fireEvent.change(search, { target: { value: "alp" } });
    expect(await screen.findByText("Alpha")).toBeVisible();
    expect(screen.queryByText("Beta")).toBeNull();
  });

  it("keeps the draft when jumping to the current page", () => {
    const onPageChange = vi.fn();
    render(<ListPager page={2} lastPage={5} perPage={10} onPerPageChange={vi.fn()} onPageChange={onPageChange} />);
    const input = screen.getByLabelText("Go to page") as HTMLInputElement;
    expect(input.value).toBe("2");
    fireEvent.change(input, { target: { value: "2" } });
    fireEvent.submit(input.closest("form")!);
    expect(onPageChange).not.toHaveBeenCalled();
    expect(input.value).toBe("2");
  });
});
