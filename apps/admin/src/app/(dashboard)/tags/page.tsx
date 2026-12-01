"use client";

import { useState, useCallback } from "react";
import { Plus } from "lucide-react";
import { Button } from "@/components/ui/button";
import { PageHeader } from "@/components/page-header";
import { SearchInput } from "@/components/search-input";
import { TagTable } from "@/modules/tags/components/tag-table";
import { TagFormDialog } from "@/modules/tags/components/tag-form-dialog";
import { useCreateTag, useUpdateTag } from "@/hooks/use-tags";
import { useI18n } from "@/providers/i18n-provider";
import { QuickFilters } from "@/modules/quick-filters/quick-filters";
import type { components } from "@/types/api";
import type { CreateTagFormData, UpdateTagFormData } from "@/modules/tags/schemas/tag.schema";

type Tag = components["schemas"]["Tag"];

export default function TagsPage() {
  const { t } = useI18n();
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [sort, setSort] = useState<string | undefined>(undefined);
  const [order, setOrder] = useState<string | undefined>(undefined);
  const [editTag, setEditTag] = useState<Tag | null>(null);
  const [showCreate, setShowCreate] = useState(false);

  const createMutation = useCreateTag();
  const updateMutation = useUpdateTag(editTag?.id ?? 0);

  const params = { page, search: search || undefined, sort, order, per_page: perPage };

  const handleEdit = useCallback((tag: Tag) => setEditTag(tag), []);

  // Stable identity: SearchInput's effect depends on `onChange`, so an
  // inline arrow would re-fire on every render and reset the page to 1.
  const handleSearchChange = useCallback((value: string) => { setSearch(value); setPage(1); }, []);

  const handleCreateSubmit = useCallback(
    (data: CreateTagFormData | UpdateTagFormData) => createMutation.mutate(data as components["schemas"]["CreateTagRequest"], { onSuccess: () => setShowCreate(false) }),
    [createMutation],
  );

  const handleEditSubmit = useCallback(
    (data: CreateTagFormData | UpdateTagFormData) => updateMutation.mutate(data as components["schemas"]["UpdateTagRequest"], { onSuccess: () => setEditTag(null) }),
    [updateMutation],
  );

  return (
    <div className="space-y-4">
      <PageHeader title={t("tags.title")} description="Labels that group products and posts across the storefront.">
        <Button onClick={() => setShowCreate(true)}>
          <Plus className="mr-2 h-4 w-4" />
          {t("tags.create")}
        </Button>
      </PageHeader>

      <div className="flex flex-wrap items-center gap-2">
        <SearchInput value={search} onChange={handleSearchChange} placeholder={t("common.search") + " " + t("tags.title") + "..."} />
      </div>

      <QuickFilters
        resource="tags"
        filters={{ search }}
        onApply={(filters) => {
          setSearch(String(filters.search ?? ""));
          setPage(1);
        }}
      />

      <TagTable
        onEdit={handleEdit}
        onCreate={() => setShowCreate(true)}
        params={params}
        onParamsChange={(p) => { if (p.page) setPage(p.page as number);
          if ("per_page" in p) setPerPage(p.per_page as number);
          if ("sort" in p) setSort(p.sort as string | undefined);
          if ("order" in p) setOrder(p.order as string | undefined); }}
      />

      <TagFormDialog
        open={showCreate}
        onOpenChange={setShowCreate}
        onSubmit={handleCreateSubmit}
        isPending={createMutation.isPending}
      />

      {editTag && (
        <TagFormDialog
          open={!!editTag}
          onOpenChange={() => setEditTag(null)}
          tag={editTag}
          onSubmit={handleEditSubmit}
          isPending={updateMutation.isPending}
        />
      )}
    </div>
  );
}
