import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { useDashboardWidgets } from "@/hooks/use-dashboard-widgets";

const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/hooks/use-toast")>();
  return { ...original, toast: toastMock };
});

const tagsMock = vi.hoisted(() => ({ list: vi.fn(), get: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn() }));
const postsMock = vi.hoisted(() => ({ list: vi.fn(), get: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn() }));
const categoriesMock = vi.hoisted(() => ({ list: vi.fn(), get: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/tags.service", () => ({ tagsService: tagsMock }));
vi.mock("@/services/posts.service", () => ({ postsService: postsMock }));
vi.mock("@/services/categories.service", () => ({ categoriesService: categoriesMock }));

const vendorsMock = vi.hoisted(() => ({
  update: vi.fn(), createPayout: vi.fn(), markPayoutPaid: vi.fn(), cancelPayout: vi.fn(),
  reconcilePayouts: vi.fn(), delete: vi.fn(),
}));
vi.mock("@/services/vendors.service", () => ({ vendorsService: vendorsMock }));

const productsMock = vi.hoisted(() => ({
  get: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn(),
  bulkUpdate: vi.fn(), importCsv: vi.fn(), transition: vi.fn(),
}));
vi.mock("@/services/products.service", () => ({ productsService: productsMock }));

const ordersMock = vi.hoisted(() => ({
  getAdmin: vi.fn(), create: vi.fn(), update: vi.fn(), cancel: vi.fn(), refund: vi.fn(),
  refundRemaining: vi.fn(), refundToCredit: vi.fn(), delete: vi.fn(),
}));
vi.mock("@/services/orders.service", () => ({ ordersService: ordersMock }));

const customersMock = vi.hoisted(() => ({
  createGroup: vi.fn(), updateGroup: vi.fn(), archiveGroup: vi.fn(), assignGroup: vi.fn(), impersonate: vi.fn(),
}));
vi.mock("@/services/customers.service", () => ({ customersService: customersMock }));

const usersMock = vi.hoisted(() => ({ create: vi.fn(), update: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/users.service", () => ({ usersService: usersMock }));

const taxRulesMock = vi.hoisted(() => ({ create: vi.fn(), update: vi.fn(), remove: vi.fn() }));
vi.mock("@/services/tax-rules.service", () => ({ taxRulesService: taxRulesMock }));
const subscriptionPlansMock = vi.hoisted(() => ({ createPlan: vi.fn(), updatePlan: vi.fn(), deletePlan: vi.fn() }));
vi.mock("@/services/subscriptions.service", () => ({ subscriptionsService: subscriptionPlansMock }));
const promotionRulesMock = vi.hoisted(() => ({ create: vi.fn(), update: vi.fn(), remove: vi.fn() }));
vi.mock("@/services/promotion-rules.service", () => ({ promotionRulesService: promotionRulesMock }));

const merchantMock = vi.hoisted(() => ({
  allocate: vi.fn(), ship: vi.fn(), deliver: vi.fn(), cancelFulfillment: vi.fn(),
}));
vi.mock("@/services/merchant.service", () => ({
  merchantService: merchantMock,
  idempotencyKey: () => "test-key-1",
}));

const gdprMock = vi.hoisted(() => ({ block: vi.fn(), fulfil: vi.fn(), updateSettings: vi.fn() }));
vi.mock("@/services/gdpr-requests.service", () => ({ gdprRequestsService: gdprMock }));
const settingsMock = vi.hoisted(() => ({ update: vi.fn() }));
vi.mock("@/services/settings.service", () => ({ settingsService: settingsMock }));
const profileMock = vi.hoisted(() => ({ update: vi.fn(), changePassword: vi.fn() }));
vi.mock("@/services/profile.service", () => ({ profileService: profileMock }));

import { useTag, useCreateTag, useUpdateTag, useDeleteTag } from "@/hooks/use-tags";
import { usePost, useCreatePost, useUpdatePost, useDeletePost } from "@/hooks/use-posts";
import { useCategory, useCreateCategory, useUpdateCategory, useDeleteCategory } from "@/hooks/use-categories";
import { useUpdateVendor, useCreateVendorPayout, useMarkVendorPayoutPaid, useCancelVendorPayout, useReconcileVendorPayouts, useDeleteVendor } from "@/hooks/use-vendors";
import { useCreateProduct, useUpdateProduct, useDeleteProduct, useBulkUpdateProducts, useImportProducts, useTransitionProduct } from "@/hooks/use-products";
import { useAdminOrder, useCreateOrder, useUpdateOrder, useCancelOrder, useRefundOrder, useRefundRemaining, useRefundToCredit, useDeleteOrder } from "@/hooks/use-orders";
import { useCreateCustomerGroup, useUpdateCustomerGroup, useArchiveCustomerGroup, useAssignCustomerGroup, useImpersonateCustomer } from "@/hooks/use-customers";
import { useCreateUser, useUpdateUser, useDeleteUser } from "@/hooks/use-users";
import { useCreateTaxRule, useUpdateTaxRule, useDeleteTaxRule } from "@/hooks/use-tax-rules";
import { useCreateSubscriptionPlan, useUpdateSubscriptionPlan, useDeleteSubscriptionPlan } from "@/hooks/use-subscription-plans";
import { useCreatePromotionRule, useUpdatePromotionRule, useDeletePromotionRule } from "@/hooks/use-promotion-rules";
import { useAllocateFulfillment, useFulfillmentAction, useCancelFulfillment } from "@/hooks/use-merchant";
import { useGdprBlock, useGdprFulfil, useGdprUpdateSettings } from "@/hooks/use-gdpr-requests";
import { useUpdateSettings } from "@/hooks/use-settings";
import { useUpdateProfile, useChangePassword } from "@/hooks/use-profile";

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  return { client, wrapper };
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
});

async function mutateError(result: { current: { mutate: (arg: never) => void; isError: boolean } }, arg: never) {
  await act(async () => { result.current.mutate(arg); });
  await waitFor(() => expect(result.current.isError).toBe(true));
}

async function mutateOk(result: { current: { mutate: (arg: never) => void; isSuccess: boolean } }, arg: never) {
  await act(async () => { result.current.mutate(arg); });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
}

describe("tag/post/category hooks", () => {
  it.each([
    ["tag", tagsMock, useTag, useCreateTag, useUpdateTag, useDeleteTag, "Tag"],
    ["post", postsMock, usePost, useCreatePost, useUpdatePost, useDeletePost, "Post"],
    ["category", categoriesMock, useCategory, useCreateCategory, useUpdateCategory, useDeleteCategory, "Category"],
  ] as const)("covers %s query and create/update/delete success and error", async (_name, service, useSingle, useCreate, useUpdate, useDelete, label) => {
    const { wrapper } = setup();
    service.get.mockResolvedValue({ id: 7, name: "Seven" });
    const single = renderHook(() => useSingle(7), { wrapper });
    await waitFor(() => expect(single.result.current.data).toEqual({ id: 7, name: "Seven" }));
    expect(service.get).toHaveBeenCalledWith(7);

    service.create.mockResolvedValue({ id: 8 });
    const created = renderHook(() => useCreate(), { wrapper });
    await mutateOk(created.result, { name: "Eight" } as never);
    expect(service.create).toHaveBeenCalled();
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: `${label} created` }));

    service.create.mockRejectedValueOnce(new Error("create down"));
    const createdFail = renderHook(() => useCreate(), { wrapper });
    await mutateError(createdFail.result, { name: "Nine" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Error", variant: "destructive" }));

    service.update.mockResolvedValue({ id: 7 });
    const updated = renderHook(() => useUpdate(7), { wrapper });
    await mutateOk(updated.result, { name: "Seven 2" } as never);
    expect(service.update).toHaveBeenCalledWith(7, { name: "Seven 2" }, "test-key-1");
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: `${label} updated` }));

    service.update.mockRejectedValueOnce(new Error("update down"));
    const updatedFail = renderHook(() => useUpdate(7), { wrapper });
    await mutateError(updatedFail.result, { name: "Seven 3" } as never);

    service.delete.mockResolvedValue(undefined);
    const deleted = renderHook(() => useDelete(), { wrapper });
    await mutateOk(deleted.result, 7 as never);
    expect(service.delete).toHaveBeenCalledWith(7, "test-key-1");
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: `${label} deleted` }));

    service.delete.mockRejectedValueOnce(new Error("delete down"));
    const deletedFail = renderHook(() => useDelete(), { wrapper });
    await mutateError(deletedFail.result, 7 as never);
  });
});

describe("vendor finance hooks", () => {
  it("reports update, payout and delete errors", async () => {
    const { wrapper } = setup();
    vendorsMock.update.mockRejectedValueOnce(new Error("update down"));
    const upd = renderHook(() => useUpdateVendor(), { wrapper });
    await mutateError(upd.result, { id: "v1", data: { name: "V" } } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Error" }));

    vendorsMock.createPayout.mockRejectedValueOnce(new Error("payout down"));
    const payout = renderHook(() => useCreateVendorPayout("v1"), { wrapper });
    await mutateError(payout.result, {} as never);

    vendorsMock.markPayoutPaid.mockRejectedValueOnce(new Error("paid down"));
    const paid = renderHook(() => useMarkVendorPayoutPaid("v1"), { wrapper });
    await mutateError(paid.result, "p1" as never);

    vendorsMock.cancelPayout.mockRejectedValueOnce(new Error("cancel down"));
    const cancelled = renderHook(() => useCancelVendorPayout("v1"), { wrapper });
    await mutateError(cancelled.result, "p1" as never);

    vendorsMock.delete.mockRejectedValueOnce(new Error("delete down"));
    const deleted = renderHook(() => useDeleteVendor(), { wrapper });
    await mutateError(deleted.result, "v1" as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "delete down" }));
  });

  it("reconciles payouts with ok and error results", async () => {
    const { wrapper } = setup();
    vendorsMock.reconcilePayouts.mockResolvedValue({ ok: true, paid: 2, failed: 0, returned: 0, skipped: 0, errors: 0 });
    const ok = renderHook(() => useReconcileVendorPayouts("v1"), { wrapper });
    await mutateOk(ok.result, { csv: "a,b", dryRun: false } as never);
    expect(vendorsMock.reconcilePayouts).toHaveBeenCalledWith("a,b", "test-key-1", false);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Payouts reconciled" }));

    vendorsMock.reconcilePayouts.mockResolvedValue({ ok: false, paid: 1, failed: 1, returned: 0, skipped: 0, errors: 1 });
    const partial = renderHook(() => useReconcileVendorPayouts("v1"), { wrapper });
    await mutateOk(partial.result, { csv: "a,b" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Reconciled with errors", variant: "destructive" }));

    vendorsMock.reconcilePayouts.mockRejectedValueOnce(new Error("reconcile down"));
    const failed = renderHook(() => useReconcileVendorPayouts("v1"), { wrapper });
    await mutateError(failed.result, { csv: "a,b" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "reconcile down" }));
  });
});

describe("product hooks", () => {
  it("reports create/update/delete/bulk/import/transition errors", async () => {
    const { wrapper } = setup();
    productsMock.create.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateProduct(), { wrapper }).result, {} as never);
    productsMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateProduct(1), { wrapper }).result, {} as never);
    productsMock.delete.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeleteProduct(), { wrapper }).result, 1 as never);
    productsMock.importCsv.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useImportProducts(), { wrapper }).result, { csv: "a" } as never);
    productsMock.transition.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useTransitionProduct(), { wrapper }).result, { id: 1, state: "archived" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "The lifecycle change was not accepted. Refresh before retrying." }));
  });

  it("reports a partial bulk edit in the success toast", async () => {
    const { wrapper } = setup();
    productsMock.bulkUpdate.mockResolvedValue({ succeeded: ["1"], failed: [{ id: "2", message: "locked" }] });
    const result = renderHook(() => useBulkUpdateProducts(), { wrapper });
    await mutateOk(result.result, { ids: [1, 2], patch: { status: "active" } } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Bulk edit partially applied" }));
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: expect.stringContaining("1 updated, 1 failed: 2 (locked)") }));

    productsMock.bulkUpdate.mockResolvedValue({ succeeded: ["1", "2"], failed: [] });
    const clean = renderHook(() => useBulkUpdateProducts(), { wrapper });
    await mutateOk(clean.result, { ids: [1, 2], patch: { status: "active" } } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Bulk edit applied", description: "2 product(s) updated." }));

    productsMock.bulkUpdate.mockRejectedValueOnce(new Error("down"));
    const failed = renderHook(() => useBulkUpdateProducts(), { wrapper });
    await mutateError(failed.result, { ids: [1], patch: {} } as never);
  });
});

describe("order hooks", () => {
  it("loads the admin order detail", async () => {
    const { wrapper } = setup();
    ordersMock.getAdmin.mockResolvedValue({ id: "o1", lines: [] });
    const result = renderHook(() => useAdminOrder("o1"), { wrapper });
    await waitFor(() => expect(result.result.current.data).toEqual({ id: "o1", lines: [] }));
    expect(ordersMock.getAdmin).toHaveBeenCalledWith("o1");
  });

  it("reports create/update/cancel/refund/delete errors", async () => {
    const { wrapper } = setup();
    ordersMock.create.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateOrder(), { wrapper }).result, {} as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to create order." }));
    ordersMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateOrder("o1"), { wrapper }).result, {} as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to update order." }));
    ordersMock.cancel.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCancelOrder("o1"), { wrapper }).result, "nope" as never);
    ordersMock.refund.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useRefundOrder("o1"), { wrapper }).result, { amount_minor: 100 } as never);
    ordersMock.refundRemaining.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useRefundRemaining("o1"), { wrapper }).result, "reason" as never);
    ordersMock.refundToCredit.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useRefundToCredit("o1"), { wrapper }).result, "reason" as never);
    ordersMock.delete.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeleteOrder(), { wrapper }).result, "o1" as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to delete order." }));
  });
});

describe("customer group hooks", () => {
  it("reports group create/update/archive/assign/impersonate errors", async () => {
    const { wrapper } = setup();
    customersMock.createGroup.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateCustomerGroup(), { wrapper }).result, { code: "vip", name: "VIP" } as never);
    customersMock.updateGroup.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateCustomerGroup(), { wrapper }).result, { id: "g1", input: { name: "V" } } as never);
    customersMock.archiveGroup.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useArchiveCustomerGroup(), { wrapper }).result, "g1" as never);
    customersMock.assignGroup.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useAssignCustomerGroup(), { wrapper }).result, { id: "c1", groupId: "g1" } as never);
    customersMock.impersonate.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useImpersonateCustomer(), { wrapper }).result, "c1" as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to start impersonation." }));
  });
});

describe("user/tax/subscription/promotion hooks", () => {
  it("reports create/update/delete errors for users", async () => {
    const { wrapper } = setup();
    usersMock.create.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateUser(), { wrapper }).result, {} as never);
    usersMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateUser(1), { wrapper }).result, {} as never);
    usersMock.delete.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeleteUser(), { wrapper }).result, 1 as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to delete user." }));
  });

  it("reports create/update/delete errors for tax rules", async () => {
    const { wrapper } = setup();
    taxRulesMock.create.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateTaxRule(), { wrapper }).result, {} as never);
    taxRulesMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateTaxRule(), { wrapper }).result, { id: "t1", data: {} } as never);
    taxRulesMock.remove.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeleteTaxRule(), { wrapper }).result, "t1" as never);
  });

  it("reports create/update/delete errors for subscription plans", async () => {
    const { wrapper } = setup();
    subscriptionPlansMock.createPlan.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreateSubscriptionPlan(), { wrapper }).result, {} as never);
    subscriptionPlansMock.updatePlan.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateSubscriptionPlan(), { wrapper }).result, { id: "p1", data: {} } as never);
    subscriptionPlansMock.deletePlan.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeleteSubscriptionPlan(), { wrapper }).result, "p1" as never);
  });

  it("reports create/update/delete errors for promotion rules", async () => {
    const { wrapper } = setup();
    promotionRulesMock.create.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCreatePromotionRule(), { wrapper }).result, {} as never);
    promotionRulesMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdatePromotionRule(), { wrapper }).result, { id: "r1", data: {} } as never);
    promotionRulesMock.remove.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useDeletePromotionRule(), { wrapper }).result, "r1" as never);
  });
});

describe("merchant hooks", () => {
  it("reports allocate/ship/deliver/cancel errors", async () => {
    const { wrapper } = setup();
    merchantMock.allocate.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useAllocateFulfillment(), { wrapper }).result, {} as never);
    merchantMock.ship.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useFulfillmentAction("ship"), { wrapper }).result, { id: "f1" } as never);
    expect(merchantMock.ship).toHaveBeenCalledWith("f1", undefined, "test-key-1");
    merchantMock.deliver.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useFulfillmentAction("deliver"), { wrapper }).result, { id: "f1" } as never);
    expect(merchantMock.deliver).toHaveBeenCalledWith("f1", "test-key-1");
    merchantMock.cancelFulfillment.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useCancelFulfillment(), { wrapper }).result, { id: "f1" } as never);
  });
});

describe("gdpr/settings/profile hooks", () => {
  it("reports gdpr block/fulfil/settings errors", async () => {
    const { wrapper } = setup();
    gdprMock.block.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useGdprBlock(), { wrapper }).result, { id: "r1", arg: "fraud" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to blocked the request." }));
    gdprMock.fulfil.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useGdprFulfil(), { wrapper }).result, { id: "r1", dryRunConfirmed: true } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: expect.stringContaining("Erasure needs a confirmed dry-run") }));
    gdprMock.updateSettings.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useGdprUpdateSettings(), { wrapper }).result, { enabled: false } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to save settings." }));
  });

  it("saves settings on success and reports failures", async () => {
    const { wrapper } = setup();
    settingsMock.update.mockResolvedValue({});
    await mutateOk(renderHook(() => useUpdateSettings(), { wrapper }).result, { theme: "dark" } as never);
    expect(settingsMock.update).toHaveBeenCalledWith({ theme: "dark" }, "test-key-1");
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Settings updated" }));
    settingsMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateSettings(), { wrapper }).result, { theme: "light" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to update settings." }));
  });

  it("reports profile update and password change failures", async () => {
    const { wrapper } = setup();
    profileMock.update.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useUpdateProfile(), { wrapper }).result, { name: "Ada" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to update profile." }));
    profileMock.changePassword.mockRejectedValueOnce(new Error("down"));
    await mutateError(renderHook(() => useChangePassword(), { wrapper }).result, { current_password: "a", password: "b" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to change password." }));
  });

  it("updates the profile user and changes the password", async () => {
    const { wrapper } = setup();
    profileMock.update.mockResolvedValue({ id: 1, name: "Ada" });
    await mutateOk(renderHook(() => useUpdateProfile(), { wrapper }).result, { name: "Ada" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Profile updated" }));
    profileMock.changePassword.mockResolvedValue({});
    await mutateOk(renderHook(() => useChangePassword(), { wrapper }).result, { current_password: "a", password: "b" } as never);
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Password changed" }));
  });
});

describe("useDashboardWidgets", () => {
  it("falls back to no hidden widgets on corrupt stored state", () => {
    localStorage.setItem("siro-dashboard-widgets-hidden", "{not json");
    const { result } = renderHook(() => useDashboardWidgets());
    expect(result.current.hidden).toEqual([]);
    expect(result.current.visible("stats")).toBe(true);
    act(() => { result.current.toggle("stats"); });
    expect(result.current.hidden).toEqual(["stats"]);
    expect(result.current.visible("stats")).toBe(false);
    expect(localStorage.getItem("siro-dashboard-widgets-hidden")).toBe(JSON.stringify(["stats"]));
  });

  it("loads stored hidden widgets and filters unknown ids", () => {
    localStorage.setItem("siro-dashboard-widgets-hidden", JSON.stringify(["stats", "nope"]));
    const { result } = renderHook(() => useDashboardWidgets());
    expect(result.current.hidden).toEqual(["stats"]);
  });
});
