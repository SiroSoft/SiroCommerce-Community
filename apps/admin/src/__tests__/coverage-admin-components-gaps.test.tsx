import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { RichTextEditor } from "@/components/ui/rich-text-editor";
import { AdminScopeSwitcher } from "@/components/admin-scope-switcher";
import {
  DropdownMenu,
  DropdownMenuTrigger,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuCheckboxItem,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuShortcut,
  DropdownMenuSub,
  DropdownMenuSubTrigger,
  DropdownMenuSubContent,
} from "@/components/ui/dropdown-menu";

beforeEach(() => {
  vi.clearAllMocks();
  window.HTMLElement.prototype.scrollIntoView = () => {};
  // ProseMirror scrolls the selection into view on focus; jsdom's Range
  // has no getClientRects, which otherwise throws uncaught after each
  // toolbar command.
  Range.prototype.getClientRects = () => [] as unknown as DOMRectList;
  Range.prototype.getBoundingClientRect = () => ({ top: 0, left: 0, bottom: 0, right: 0, width: 0, height: 0, x: 0, y: 0, toJSON: () => ({}) }) as DOMRect;
  window.localStorage.clear();
});

afterEach(() => {
  cleanup();
  window.localStorage.clear();
});

function renderWithI18n(ui: React.ReactElement) {
  return render(<I18nProvider>{ui}</I18nProvider>);
}

describe("rich text editor gaps", () => {
  it("runs every toolbar command and reports content changes", async () => {
    const onChange = vi.fn();
    renderWithI18n(<RichTextEditor value="<p>Hello</p>" onChange={onChange} />);
    const editor = await screen.findByRole("textbox");
    expect(editor).toHaveTextContent("Hello");

    fireEvent.click(screen.getByRole("button", { name: "Heading 1" }));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith(expect.stringContaining("<h1>Hello</h1>")));

    fireEvent.click(screen.getByRole("button", { name: "Bold" }));
    fireEvent.click(screen.getByRole("button", { name: "Italic" }));
    fireEvent.click(screen.getByRole("button", { name: "Heading 2" }));
    fireEvent.click(screen.getByRole("button", { name: "Bullet list" }));
    fireEvent.click(screen.getByRole("button", { name: "Ordered list" }));
    fireEvent.click(screen.getByRole("button", { name: "Quote" }));
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    fireEvent.click(screen.getByRole("button", { name: "Redo" }));
    expect(onChange.mock.calls.length).toBeGreaterThan(0);
  });

  it("renders disabled and with an error", () => {
    const { container } = renderWithI18n(<RichTextEditor value="" disabled error="Content is required" />);
    expect(screen.getByText("Content is required")).toBeVisible();
    expect(screen.getByRole("button", { name: "Bold" })).toBeDisabled();
    expect(container.querySelector(".ProseMirror")).toHaveAttribute("contenteditable", "false");
  });
});

describe("admin scope switcher gaps", () => {
  it("reads the persisted scope on mount and switches scope on change", async () => {
    window.localStorage.setItem("siro_store_id", "default");
    window.localStorage.setItem("siro_channel_id", "web");
    window.localStorage.setItem("siro_currency", "VND");
    const reload = vi.fn();
    Object.defineProperty(window, "location", { value: { ...window.location, reload }, writable: true });
    renderWithI18n(<AdminScopeSwitcher />);
    expect(await screen.findByText("Default / web / VND")).toBeVisible();

    fireEvent.click(screen.getByRole("combobox", { name: "Admin commerce scope" }));
    fireEvent.click(await screen.findByRole("option", { name: "Default / default / USD" }));
    expect(window.localStorage.getItem("siro_store_id")).toBe("default");
    expect(window.localStorage.getItem("siro_channel_id")).toBe("default");
    expect(window.localStorage.getItem("siro_currency")).toBe("USD");
    expect(reload).toHaveBeenCalled();
  });

  it("falls back to the default scope for an unknown persisted scope", async () => {
    window.localStorage.setItem("siro_store_id", "nope");
    window.localStorage.setItem("siro_channel_id", "nope");
    window.localStorage.setItem("siro_currency", "EUR");
    renderWithI18n(<AdminScopeSwitcher />);
    expect(await screen.findByText("Default / default / USD")).toBeVisible();
  });
});

describe("dropdown menu gaps", () => {
  it("renders items, checkbox and radio items, labels, separators, shortcuts and a submenu", async () => {
    const onItem = vi.fn();
    const onChecked = vi.fn();
    const onRadio = vi.fn();
    renderWithI18n(
      <DropdownMenu>
        <DropdownMenuTrigger>Open menu</DropdownMenuTrigger>
        <DropdownMenuContent>
          <DropdownMenuLabel>Actions</DropdownMenuLabel>
          <DropdownMenuItem onSelect={onItem}>Edit</DropdownMenuItem>
          <DropdownMenuItem inset>Details <DropdownMenuShortcut>⌘D</DropdownMenuShortcut></DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuCheckboxItem checked={false} onCheckedChange={onChecked}>Show archived</DropdownMenuCheckboxItem>
          <DropdownMenuRadioGroup value="a" onValueChange={onRadio}>
            <DropdownMenuRadioItem value="a">Option A</DropdownMenuRadioItem>
            <DropdownMenuRadioItem value="b">Option B</DropdownMenuRadioItem>
          </DropdownMenuRadioGroup>
          <DropdownMenuSub>
            <DropdownMenuSubTrigger inset>More</DropdownMenuSubTrigger>
            <DropdownMenuSubContent>
              <DropdownMenuItem onSelect={onItem}>Nested action</DropdownMenuItem>
            </DropdownMenuSubContent>
          </DropdownMenuSub>
        </DropdownMenuContent>
      </DropdownMenu>,
    );
    // Radix opens the menu on pointerdown, not on click.
    const openMenu = () => {
      const trigger = screen.getByRole("button", { name: "Open menu" });
      fireEvent.pointerDown(trigger, { button: 0 });
      fireEvent.click(trigger);
    };
    openMenu();
    expect(await screen.findByRole("menuitem", { name: "Edit" })).toBeVisible();
    expect(screen.getByText("Actions")).toBeVisible();
    expect(screen.getByText("⌘D")).toBeVisible();
    fireEvent.click(screen.getByRole("menuitem", { name: "Edit" }));
    expect(onItem).toHaveBeenCalled();

    openMenu();
    fireEvent.click(await screen.findByRole("menuitemcheckbox", { name: "Show archived" }));
    expect(onChecked).toHaveBeenCalledWith(true);

    openMenu();
    fireEvent.click(await screen.findByRole("menuitemradio", { name: "Option B" }));
    expect(onRadio).toHaveBeenCalledWith("b");

    openMenu();
    const subTrigger = await screen.findByRole("menuitem", { name: "More" });
    subTrigger.focus();
    fireEvent.keyDown(subTrigger, { key: "ArrowRight" });
    expect(await screen.findByRole("menuitem", { name: "Nested action" })).toBeVisible();
    fireEvent.click(screen.getByRole("menuitem", { name: "Nested action" }));
    expect(onItem).toHaveBeenCalledTimes(2);
  });
});
