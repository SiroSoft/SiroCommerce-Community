import type { components } from "@/types/api";

export type DashboardStats = NonNullable<components["schemas"]["DashboardStatsResponse"]>;
export type ActivityItem = NonNullable<components["schemas"]["ActivityItem"]>;
export type ApiStatus = NonNullable<components["schemas"]["ApiStatus"]>;
export type DashboardBi = components["schemas"]["DashboardBi"];
export type DashboardBiSalesBlock = components["schemas"]["DashboardBiSalesBlock"];
/**
 * B1 period picker ranges. Coupled to the generated DashboardBi["range"]
 * enum (regenerated from the OpenAPI spec, which carries the backend
 * DashboardBiService ranges); the picker must match the backend.
 */
export type DashboardBiRange = DashboardBi["range"];
export type DashboardBiCompare = "previous_period" | "previous_year";
export interface DashboardBiSelection {
  range: DashboardBiRange;
  compare: DashboardBiCompare;
  from?: string;
  to?: string;
}
