"use client";

import { useState, useCallback, useRef } from "react";
import { Plus, Download, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { PageHeader } from "@/components/page-header";
import { SearchInput } from "@/components/search-input";
import { UserTable } from "@/modules/users/components/user-table";
import { UserFormDialog } from "@/modules/users/components/user-form-dialog";
import { useCreateUser, useUpdateUser, useUsers } from "@/hooks/use-users";
import { useI18n } from "@/providers/i18n-provider";
import { DeleteDialog } from "@/components/delete-dialog";
import { toast } from "@/hooks/use-toast";
import type { components } from "@/types/api";
import type { CreateUserFormData, UpdateUserFormData } from "@/modules/users/schemas/user.schema";
import { CapabilityGate } from "@/components/capability-gate";
import { usersToCsv } from "@/modules/users/csv";
import { idempotencyKey } from "@/services/merchant.service";

type User = components["schemas"]["User"];
export default function UsersPage() {
  const { t } = useI18n();
  const [search, setSearch] = useState("");
  const [role, setRole] = useState("");
  const [status, setStatus] = useState("");
  const [exporting, setExporting] = useState(false);
  const [page, setPage] = useState(1);
  const [sort, setSort] = useState<string | undefined>(undefined);
  const [order, setOrder] = useState<string | undefined>(undefined);
  const [editUser, setEditUser] = useState<User | null>(null);
  const [showCreate, setShowCreate] = useState(false);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [showBulkDelete, setShowBulkDelete] = useState(false);
  const [bulkDeletePending, setBulkDeletePending] = useState(false);
  const bulkDeleteLock = useRef(false);

  const createMutation = useCreateUser();
  const updateMutation = useUpdateUser(editUser?.id ?? 0);

  const params = {
    page,
    search: search.trim() || undefined,
    role: role || undefined,
    status: status || undefined,
    per_page: 10,
    sort,
    order,
  };

  const { users, refetch } = useUsers(params);

  const handleEdit = useCallback((user: User) => {
    setEditUser(user);
  }, []);

  const handleCreateSubmit = useCallback(
    (data: CreateUserFormData | UpdateUserFormData) => {
      createMutation.mutate(data as components["schemas"]["CreateUserRequest"], {
        onSuccess: () => setShowCreate(false),
      });
    },
    [createMutation],
  );

  const handleEditSubmit = useCallback(
    (data: CreateUserFormData | UpdateUserFormData) => {
      updateMutation.mutate(data as components["schemas"]["UpdateUserRequest"], {
        onSuccess: () => setEditUser(null),
      });
    },
    [updateMutation],
  );

  const handleSelectionChange = useCallback((ids: number[]) => {
    setSelectedIds(ids);
  }, []);

  const handleBulkDelete = useCallback(() => {
    setShowBulkDelete(true);
  }, []);

  const confirmBulkDelete = useCallback(async () => {
    if (bulkDeletePending || bulkDeleteLock.current) return;
    const ids = [...new Set(selectedIds)].filter((id) => Number.isInteger(id));
    if (!ids.length) return;
    setBulkDeletePending(true);
    bulkDeleteLock.current = true;
    try {
      const { usersService } = await import("@/services/users.service");
      const results = await Promise.allSettled(ids.map((id) => usersService.delete(id, idempotencyKey())));
      const failed = results.filter((result) => result.status === "rejected").length;
      if (failed) throw new Error(`${failed} user deletion${failed === 1 ? "" : "s"} failed`);
      setSelectedIds([]);
      setShowBulkDelete(false);
      refetch();
      toast({ title: t("users.deleted"), description: `${ids.length} ${t("users.deletedDescription")}` });
    } catch {
      toast({ title: "Error", description: "Failed to delete some users.", variant: "destructive" });
    } finally {
      setBulkDeletePending(false);
      bulkDeleteLock.current = false;
    }
  }, [bulkDeletePending, selectedIds, refetch, t]);

  const handleExport = useCallback(async () => {
    if (exporting) return;
    setExporting(true);
    try {
      const { usersService } = await import("@/services/users.service");
      const rows = await usersService.listAll({ search: search.trim() || undefined, role: role || undefined, status: status || undefined });
      const blob = new Blob([usersToCsv(rows)], { type: "text/csv;charset=utf-8;" });
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = `users-export-${new Date().toISOString().slice(0, 10)}.csv`;
      a.click();
      URL.revokeObjectURL(url);
      toast({ title: t("users.exportStarted"), description: `${rows.length} filtered users exported.` });
    } catch {
      toast({ title: "Export failed", description: "Could not export the filtered users.", variant: "destructive" });
    } finally {
      setExporting(false);
    }
  }, [exporting, role, search, status, t]);

  return (
    <CapabilityGate capability="users">
    <div className="space-y-4">
      <PageHeader title={t("users.title")} description={t("users.title")}>
        <Button variant="outline" onClick={() => void handleExport()} disabled={exporting}>
          <Download className="mr-2 h-4 w-4" />
          {exporting ? "Exporting..." : t("common.export")}
        </Button>
        <Button onClick={() => setShowCreate(true)}>
          <Plus className="mr-2 h-4 w-4" />
          {t("users.create")}
        </Button>
      </PageHeader>

      <div className="flex flex-wrap items-end gap-2" aria-label="User filters">
        <SearchInput
          value={search}
          onChange={(v) => {
            setSearch(v);
            setPage(1);
          }}
          placeholder={t("common.search") + " " + t("users.title") + "..."}
        />
        <label className="grid gap-1 text-sm">Role<select className="h-10 rounded-md border bg-background px-3" value={role} onChange={(event) => { setRole(event.target.value); setPage(1); }} aria-label="Filter users by role"><option value="">All roles</option>{["owner", "admin", "finance", "support", "marketer", "viewer", "customer"].map((value) => <option key={value} value={value}>{value}</option>)}</select></label>
        <label className="grid gap-1 text-sm">Status<select className="h-10 rounded-md border bg-background px-3" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }} aria-label="Filter users by status"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="suspended">Suspended</option></select></label>
        <Button size="sm" variant="ghost" onClick={() => { setRole("admin"); setStatus(""); setPage(1); }}>Admins</Button>
        <Button size="sm" variant="ghost" onClick={() => { setStatus("active"); setRole(""); setPage(1); }}>Active</Button>
        <Button size="sm" variant="ghost" onClick={() => { setSearch(""); setRole(""); setStatus(""); setPage(1); }}>Reset</Button>
      </div>

      {selectedIds.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 rounded-md border p-3" role="region" aria-label="User bulk actions">
          <span className="text-sm font-medium">{selectedIds.length} selected</span>
          <Button variant="destructive" size="sm" onClick={handleBulkDelete}><Trash2 className="mr-2 h-4 w-4" />{t("common.delete")}</Button>
          <Button variant="ghost" size="sm" onClick={() => setSelectedIds([])}>Clear</Button>
        </div>
      )}

      <UserTable
        onEdit={handleEdit}
        onCreate={() => setShowCreate(true)}
        params={params}
        onParamsChange={(p) => {
          if (p.page) setPage(p.page as number);
          if ("sort" in p) setSort(p.sort as string | undefined);
          if ("order" in p) setOrder(p.order as string | undefined);
        }}
        selectedIds={selectedIds}
        onSelectionChange={handleSelectionChange}
      />

      <UserFormDialog
        open={showCreate}
        onOpenChange={setShowCreate}
        onSubmit={handleCreateSubmit}
        isPending={createMutation.isPending}
      />

      {editUser && (
        <UserFormDialog
          open={!!editUser}
          onOpenChange={() => setEditUser(null)}
          user={editUser}
          onSubmit={handleEditSubmit}
          isPending={updateMutation.isPending}
        />
      )}

      <DeleteDialog
        open={showBulkDelete}
        onOpenChange={setShowBulkDelete}
        onConfirm={confirmBulkDelete}
        isPending={bulkDeletePending}
      />
    </div>
    </CapabilityGate>
  );
}
