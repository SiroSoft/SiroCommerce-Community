import { describe, expect, it } from "vitest";
import { resolveFbtVariantIds } from "@/lib/fbt-variant-ids";

describe("resolveFbtVariantIds (T-verify-3 fix)", () => {
  it("simple product with no options falls back to the default variant id", () => {
    expect(resolveFbtVariantIds({ id: "p-serum", defaultVariantId: "v-serum" })).toEqual([
      "p-serum",
      "v-serum",
    ]);
  });

  it("variable product keeps product id + every option variant + default, deduped", () => {
    expect(
      resolveFbtVariantIds({
        id: "p-tee",
        variantOptions: [
          { variantId: "v-s", options: { Size: "S" }, price: 100 },
          { variantId: "v-m", options: { Size: "M" }, price: 100 },
        ],
        defaultVariantId: "v-s",
      }),
    ).toEqual(["p-tee", "v-s", "v-m"]);
  });

  it("no default variant id means product id only", () => {
    expect(resolveFbtVariantIds({ id: "p-1" })).toEqual(["p-1"]);
  });

  it("ignores empty or non-string ids", () => {
    expect(
      resolveFbtVariantIds({
        id: "p-1",
        variantOptions: [{ variantId: "", options: {}, price: 0 }],
        defaultVariantId: "",
      }),
    ).toEqual(["p-1"]);
  });
});
