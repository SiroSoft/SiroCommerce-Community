"use client";

import { useState, useCallback, useEffect } from "react";
import { useRouter, usePathname } from "next/navigation";
import { Download, FileSpreadsheet, Plus, Upload } from "lucide-react";
import * as XLSX from "xlsx";
import { Button } from "@/components/ui/button";
import { PageHeader } from "@/components/page-header";
import { SearchInput } from "@/components/search-input";
import { ProductTable } from "@/modules/products/components/product-table";
import { ProductFormDialog } from "@/modules/products/components/product-form-dialog";
import { ProductImportDialog } from "@/modules/products/components/product-import-dialog";
import { ProductBulkEditDialog } from "@/modules/products/components/product-bulk-edit-dialog";
import { useCreateProduct, useBulkUpdateProducts, useUpdateProduct } from "@/hooks/use-products";
import { useI18n } from "@/providers/i18n-provider";
import { productsService } from "@/services/products.service";
import { downloadCsv } from "@/lib/csv";
import { toMinor } from "@/lib/utils";
import { toast } from "@/hooks/use-toast";
import type { components } from "@/types/api";
import type { CreateProductFormData, UpdateProductFormData } from "@/modules/products/schemas/product.schema";
import { CapabilityGate } from "@/components/capability-gate";
import { useCategories } from "@/hooks/use-categories";
import { QuickFilters } from "@/modules/quick-filters/quick-filters";

type Product = components["schemas"]["Product"];

const scopeCurrency = () => (typeof window === "undefined" ? "VND" : window.localStorage.getItem("siro_currency") || "VND");

export default function ProductsPage() {
  const { t } = useI18n();
  const router = useRouter();
  const pathname = usePathname();
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [sort, setSort] = useState<string | undefined>(undefined);
  const [order, setOrder] = useState<string | undefined>(undefined);
  const [categoryId, setCategoryId] = useState<string>("");
  const [minPrice, setMinPrice] = useState("");
  const [maxPrice, setMaxPrice] = useState("");
  const [status, setStatus] = useState("");
  const [editProduct, setEditProduct] = useState<Product | null>(null);
  const [showCreate, setShowCreate] = useState(false);
  const [showImport, setShowImport] = useState(false);
  const [isExporting, setIsExporting] = useState(false);
  const [selectedIds, setSelectedIds] = useState<string[]>([]);
  const [showBulkEdit, setShowBulkEdit] = useState(false);

  const createMutation = useCreateProduct();
  const updateMutation = useUpdateProduct(editProduct?.id ?? 0);
  const bulkEditMutation = useBulkUpdateProducts();
  const { categories } = useCategories({ per_page: 100 });

  const params = { page, search: search || undefined, sort, order, status: status || undefined, category_id: categoryId || undefined, min_price: minPrice ? toMinor(Number(minPrice), scopeCurrency()) : undefined, max_price: maxPrice ? toMinor(Number(maxPrice), scopeCurrency()) : undefined, per_page: perPage };

  // Sync list state to the URL with Next's router (not raw
  // history.replaceState: the App Router intercepts raw history writes and
  // remounts the route, which reset page state to 1 on every page change).
  // usePathname strips basePath ("/admin"), which router.replace expects;
  // the replace is skipped when the target equals the current URL.
  useEffect(() => {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries({ search, page: page > 1 ? String(page) : "", sort, order, status, category_id: categoryId, min_price: minPrice, max_price: maxPrice, per_page: perPage !== 10 ? String(perPage) : "" })) {
      if (value) params.set(key, value);
    }
    const query = params.toString();
    const target = query ? `${pathname}?${query}` : pathname;
    if (target !== `${pathname}${window.location.search}`) router.replace(target, { scroll: false });
  }, [search, page, sort, order, status, categoryId, minPrice, maxPrice, perPage, pathname, router]);

  const handleEdit = useCallback((product: Product) => setEditProduct(product), []);

  // Stable identity: SearchInput's effect depends on `onChange`, so an
  // inline arrow would re-fire on every render and reset the page to 1.
  const handleSearchChange = useCallback((value: string) => { setSearch(value); setPage(1); }, []);

  const exportRows = useCallback(async () => {
    return productsService.listAll({ search: search || undefined, status: status || undefined, category_id: categoryId || undefined, min_price: minPrice ? toMinor(Number(minPrice), scopeCurrency()) : undefined, max_price: maxPrice ? toMinor(Number(maxPrice), scopeCurrency()) : undefined });
  }, [categoryId, maxPrice, minPrice, search, status]);

  const handleExport = useCallback(async () => {
    setIsExporting(true);
    try {
      const rows = await exportRows();
      downloadCsv(`products-${new Date().toISOString().slice(0, 10)}.csv`, [["ID", "Name", "SKU", "Price", "Stock", "Status"], ...rows.map((product) => [product.id, product.name, product.sku ?? "", product.price ?? "", product.stock ?? "", product.status ?? ""])]);
      toast({ title: "Product export ready", description: `${rows.length} filtered products exported.` });
    } catch (error) {
      toast({ title: "Export failed", description: error instanceof Error ? error.message : "Could not export products.", variant: "destructive" });
    } finally {
      setIsExporting(false);
    }
  }, [exportRows]);

  const handleExportXlsx = useCallback(async () => {
    setIsExporting(true);
    try {
      const rows = await exportRows();
      const sheet = XLSX.utils.aoa_to_sheet([["ID", "Name", "SKU", "Price", "Stock", "Status"], ...rows.map((product) => [product.id, product.name, product.sku ?? "", product.price ?? "", product.stock ?? "", product.status ?? ""])]);
      const workbook = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(workbook, sheet, "Products");
      XLSX.writeFile(workbook, `products-${new Date().toISOString().slice(0, 10)}.xlsx`);
      toast({ title: "Product export ready", description: `${rows.length} filtered products exported.` });
    } catch (error) {
      toast({ title: "Export failed", description: error instanceof Error ? error.message : "Could not export products.", variant: "destructive" });
    } finally {
      setIsExporting(false);
    }
  }, [exportRows]);

  const exportSelected = useCallback(async () => {
    if (isExporting || selectedIds.length === 0) return;
    setIsExporting(true);
    try {
      const rows = await productsService.listAll({ search: search || undefined, status: status || undefined, category_id: categoryId || undefined, min_price: minPrice ? toMinor(Number(minPrice), scopeCurrency()) : undefined, max_price: maxPrice ? toMinor(Number(maxPrice), scopeCurrency()) : undefined });
      const selected = rows.filter((product) => selectedIds.includes(String(product.id)));
      downloadCsv(`products-selected-${new Date().toISOString().slice(0, 10)}.csv`, [["ID", "Name", "SKU", "Price", "Stock", "Status"], ...selected.map((product) => [product.id, product.name, product.sku ?? "", product.price ?? "", product.stock ?? "", product.status ?? ""])]);
      toast({ title: "Selection exported", description: `${selected.length} products exported.` });
    } catch {
      toast({ title: "Export failed", description: "Could not export the selected products.", variant: "destructive" });
    } finally {
      setIsExporting(false);
    }
  }, [categoryId, isExporting, maxPrice, minPrice, search, selectedIds, status]);

  const handleCreateSubmit = useCallback(
    (data: CreateProductFormData | UpdateProductFormData) => createMutation.mutate(data as components["schemas"]["CreateProductRequest"], { onSuccess: () => setShowCreate(false) }),
    [createMutation],
  );

  const handleEditSubmit = useCallback(
    (data: CreateProductFormData | UpdateProductFormData) => updateMutation.mutate(data as components["schemas"]["UpdateProductRequest"], { onSuccess: () => setEditProduct(null) }),
    [updateMutation],
  );

  return <CapabilityGate capability="products">
    <>
    <div className="space-y-4">
      <PageHeader title={t("products.title")} description="Manage your product catalog, pricing and stock.">
        <div className="flex flex-wrap items-center gap-2">
        <Button variant="outline" onClick={handleExport} disabled={isExporting}>
          <Download className="mr-2 h-4 w-4" />
          {isExporting ? "Exporting..." : "Export CSV"}
        </Button>
        <Button variant="outline" onClick={() => void handleExportXlsx()} disabled={isExporting}>
          <FileSpreadsheet className="mr-2 h-4 w-4" />
          {isExporting ? "Exporting..." : "Export XLSX"}
        </Button>
        <Button variant="outline" onClick={() => setShowImport(true)}>
          <Upload className="mr-2 h-4 w-4" />
          Import CSV
        </Button>
        <Button onClick={() => setShowCreate(true)}>
          <Plus className="mr-2 h-4 w-4" />
          {t("products.create")}
        </Button>
        </div>
      </PageHeader>

      <div className="flex flex-wrap items-end gap-2" aria-label="Product filters">
        <SearchInput value={search} onChange={handleSearchChange} placeholder={t("common.search") + " " + t("products.title") + "..."} />
        <label className="grid gap-1 text-sm">Status<select className="h-10 rounded-md border bg-background px-3" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }} aria-label="Filter by product lifecycle"><option value="">All statuses</option><option value="draft">Draft</option><option value="scheduled">Scheduled</option><option value="published">Published</option><option value="archived">Archived</option></select></label>
        <label className="grid gap-1 text-sm">Category<select className="h-10 w-full max-w-56 rounded-md border bg-background px-3" value={categoryId} onChange={(event) => { setCategoryId(event.target.value); setPage(1); }} aria-label="Filter by category"><option value="">All categories</option>{categories.filter((category, index, values) => category.id != null && values.findIndex((item) => item.id === category.id) === index).map((category) => <option key={category.id} value={String((category as { real_id?: string }).real_id ?? category.id)}>{category.name}</option>)}</select></label>
        <label className="grid gap-1 text-sm">Min price<input className="h-10 w-28 rounded-md border bg-background px-3" type="number" min="0" step="0.01" value={minPrice} onChange={(event) => { setMinPrice(event.target.value); setPage(1); }} aria-label="Minimum price" /></label>
        <label className="grid gap-1 text-sm">Max price<input className="h-10 w-28 rounded-md border bg-background px-3" type="number" min="0" step="0.01" value={maxPrice} onChange={(event) => { setMaxPrice(event.target.value); setPage(1); }} aria-label="Maximum price" /></label>
      </div>

      <QuickFilters
        resource="products"
        filters={{ search, status, category_id: categoryId, min_price: minPrice, max_price: maxPrice }}
        onApply={(filters) => {
          setSearch(String(filters.search ?? ""));
          setStatus(String(filters.status ?? ""));
          setCategoryId(String(filters.category_id ?? ""));
          setMinPrice(String(filters.min_price ?? ""));
          setMaxPrice(String(filters.max_price ?? ""));
          setPage(1);
        }}
      />

      {selectedIds.length > 0 && <div className="flex flex-wrap items-center gap-2 rounded-md border p-3" role="region" aria-label="Product bulk actions"><span className="text-sm font-medium">{selectedIds.length} selected</span><Button size="sm" onClick={() => setShowBulkEdit(true)}>Bulk edit</Button><Button size="sm" variant="outline" onClick={() => void exportSelected()} disabled={isExporting}><Download className="mr-2 h-4 w-4" />Export selected</Button><Button size="sm" variant="ghost" onClick={() => setSelectedIds([])}>Clear</Button></div>}
      <ProductTable
        onEdit={handleEdit}
        onCreate={() => setShowCreate(true)}
        params={params}
        onParamsChange={(p) => { if (p.page) setPage(p.page as number);
          if ("per_page" in p) setPerPage(p.per_page as number);
          if ("sort" in p) setSort(p.sort as string | undefined);
          if ("order" in p) setOrder(p.order as string | undefined); }}
        selectedIds={selectedIds}
        onSelectionChange={(ids: (string | number)[]) => setSelectedIds(ids.map(String))}
      />

      <ProductBulkEditDialog
        open={showBulkEdit}
        selectedCount={selectedIds.length}
        onOpenChange={setShowBulkEdit}
        isPending={bulkEditMutation.isPending}
        onSubmit={(patch) => bulkEditMutation.mutate({ ids: selectedIds, patch }, { onSuccess: () => { setShowBulkEdit(false); setSelectedIds([]); } })}
      />

      <ProductFormDialog
        open={showCreate}
        onOpenChange={setShowCreate}
        onSubmit={handleCreateSubmit}
        isPending={createMutation.isPending}
      />

      <ProductImportDialog open={showImport} onOpenChange={setShowImport} />

      {editProduct && (
        <ProductFormDialog
          open={!!editProduct}
          onOpenChange={() => setEditProduct(null)}
          product={editProduct}
          onSubmit={handleEditSubmit}
          isPending={updateMutation.isPending}
        />
      )}
    </div>
    </>
  </CapabilityGate>;
}
