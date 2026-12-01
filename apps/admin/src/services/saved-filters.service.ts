import api from "./api";

export type SavedFilter = { id: string; name: string; resource: string; filters: Record<string, unknown>; columns: string[] };

const data = <T>(response: { data: { data: T } }) => response.data.data;

/**
 * C1 per-list saved filters — first-class replacement for Quick Filters
 * reusing the Workbench saved-views endpoint. GET is scoped by ?resource=
 * server-side, so the component no longer fetches every view and filters
 * client-side.
 */
export const savedFiltersService = {
  async list(resource: string) {
    return data(await api.get<{ data: SavedFilter[] }>("/api/v2/admin/saved-filters", { params: { resource } }));
  },
  async save(input: { name: string; resource: string; filters: Record<string, unknown>; columns?: string[] }) {
    return data(await api.post<{ data: SavedFilter }>("/api/v2/admin/saved-filters", input));
  },
  async delete(id: string) {
    await api.delete(`/api/v2/admin/saved-filters/${encodeURIComponent(id)}`);
  },
};
