import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { CampaignHero } from "@/components/merchandising/CampaignHero";
import { products } from "@/services/catalog";

describe("campaign hero", () => {
  it("starts the seeded catalog journey from the campaign product category", () => {
    render(<CampaignHero product={products[0]!} />);

    expect(screen.getByRole("link", { name: "Shop the collection" }).getAttribute("href")).toBe("/category/apparel");
  });

  it("renders the per-theme hero description from the section props (N3)", () => {
    render(<CampaignHero product={products[0]!} hero={{ title: "The noir collection", description: "Monochrome couture with gold detail, season-led and made to be kept." }} />);

    expect(screen.getByText("Monochrome couture with gold detail, season-led and made to be kept.")).toBeInTheDocument();
    expect(screen.queryByText("Small-batch objects and easy layers for a life well lived.")).toBeNull();
  });

  it("falls back to the generic hero description when the props carry none (N3)", () => {
    render(<CampaignHero product={products[0]!} hero={{ title: "The noir collection" }} />);

    expect(screen.getByText("Small-batch objects and easy layers for a life well lived.")).toBeInTheDocument();
  });

  it("uses only local image assets for the populated hero", () => {
    const { container } = render(<CampaignHero product={products[0]!} />);

    const image = container.querySelector("img");
    expect(image?.getAttribute("src")).toBe("/catalog/b2c/linen-mandarin-shirt-front.svg");
    expect(image?.getAttribute("alt")).toBe("Natural linen shirt illustration");
  });

  it("renders the section props (H1) instead of the generic hero copy", () => {
    render(<CampaignHero product={products[0]!} hero={{ title: "The noir collection", eyebrow: "Atelier Noir", cta: { label: "Explore the collection", href: "/search?tag=new" } }} />);

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("The noir collection");
    expect(screen.getByText("Atelier Noir")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Explore the collection" })).toHaveAttribute("href", "/search?tag=new");
  });

  it("falls back to the campaign product copy when hero props are absent", () => {
    render(<CampaignHero product={products[0]!} hero={{}} />);

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Useful things, beautifully considered.");
    expect(screen.getByRole("link", { name: "Shop the collection" })).toHaveAttribute("href", "/category/apparel");
  });

  it("never renders a relative theme-package assets/ image (H1)", () => {
    const { container } = render(<CampaignHero product={products[0]!} hero={{ title: "The noir collection", image: "assets/hero.jpg", image_alt: "Black couture gown" }} />);

    const image = container.querySelector("img");
    expect(image?.getAttribute("src")).toBe("/catalog/b2c/linen-mandarin-shirt-front.svg");
    expect(image?.getAttribute("alt")).toBe("Natural linen shirt illustration");
  });

  it("uses a servable absolute hero image when the section provides one", () => {
    const { container } = render(<CampaignHero product={products[0]!} hero={{ title: "The noir collection", image: "/media/theme-previews/atelier-noir.jpg", image_alt: "Black couture gown" }} />);

    const image = container.querySelector("img");
    expect(image?.getAttribute("src")).toBe("/media/theme-previews/atelier-noir.jpg");
    expect(image?.getAttribute("alt")).toBe("Black couture gown");
  });
});
