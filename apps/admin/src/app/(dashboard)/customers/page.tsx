"use client";

import { useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/page-header";
import { SearchInput } from "@/components/search-input";
import { Badge } from "@/components/ui/badge";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import {
  useArchiveCustomerGroup,
  useCreateCustomerGroup,
  useCustomerGroups,
  useCustomers,
  useUpdateCustomerGroup,
} from "@/hooks/use-customers";
import { CapabilityGate } from "@/components/capability-gate";
import { toast } from "@/hooks/use-toast";
import type { CustomerGroup } from "@/services/customers.service";

type Tab = "customers" | "groups";

function CustomersTab() {
  const [search, setSearch] = useState("");
  const [groupId, setGroupId] = useState("");
  const [page, setPage] = useState(1);
  const { data: groups } = useCustomerGroups();
  const { customers, meta, isLoading, isError } = useCustomers({
    page,
    per_page: 10,
    q: search.trim() || undefined,
    group_id: groupId || undefined,
  });

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <SearchInput value={search} onChange={(value) => { setSearch(value); setPage(1); }} placeholder="Search by name or email" />
        <select
          aria-label="Filter by group"
          className="h-10 rounded-md border bg-background px-3"
          value={groupId}
          onChange={(event) => { setGroupId(event.target.value); setPage(1); }}
        >
          <option value="">All groups</option>
          <option value="__none__">No group</option>
          {(groups ?? []).filter((group) => group.state === "active").map((group) => (
            <option key={group.id} value={group.id}>{group.name}</option>
          ))}
        </select>
      </div>
      {isError ? (
        <p role="alert" className="text-sm text-destructive">Failed to load customers.</p>
      ) : isLoading ? (
        <p className="text-sm text-muted-foreground">Loading customers…</p>
      ) : customers.length === 0 ? (
        <p className="text-sm text-muted-foreground">No customers yet. Shoppers appear here after they register or check out.</p>
      ) : (
        <>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Name</TableHead>
                <TableHead>Email</TableHead>
                <TableHead>Group</TableHead>
                <TableHead>Registered</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {customers.map((customer) => (
                <TableRow key={customer.id}>
                  <TableCell>
                    <Link href={`/customers/${customer.id}`} className="font-medium underline-offset-4 hover:underline">
                      {customer.name || "—"}
                    </Link>
                  </TableCell>
                  <TableCell>{customer.email}</TableCell>
                  <TableCell>{customer.group?.name ?? <span className="text-muted-foreground">No group</span>}</TableCell>
                  <TableCell>{customer.created_at ? String(customer.created_at).slice(0, 10) : "—"}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
          <div className="flex items-center gap-3">
            <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
            <span className="text-sm text-muted-foreground">Page {meta?.page ?? page} of {meta?.last_page ?? 1} ({meta?.total ?? 0} customers)</span>
            <Button variant="outline" size="sm" disabled={!meta || page >= meta.last_page} onClick={() => setPage(page + 1)}>Next</Button>
          </div>
        </>
      )}
    </div>
  );
}

function GroupsTab() {
  const [code, setCode] = useState("");
  const [name, setName] = useState("");
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editingName, setEditingName] = useState("");
  const { data: groups, isLoading, isError } = useCustomerGroups();
  const createMutation = useCreateCustomerGroup();
  const updateMutation = useUpdateCustomerGroup();
  const archiveMutation = useArchiveCustomerGroup();

  const handleCreate = () => {
    if (!code.trim() || !name.trim()) {
      toast({ title: "Missing fields", description: "Code and name are both required.", variant: "destructive" });
      return;
    }
    createMutation.mutate({ code: code.trim(), name: name.trim() }, {
      onSuccess: () => { setCode(""); setName(""); },
    });
  };

  return (
    <div className="space-y-4">
      <p className="text-sm text-muted-foreground">
        Groups are the pricing lever: shoppers in a group get that group&apos;s prices at checkout.
        Groups are archived, never deleted — prices may reference them.
      </p>
      <div className="flex flex-wrap items-end gap-3">
        <div className="space-y-1">
          <label htmlFor="group-code" className="text-sm font-medium">Code</label>
          <Input id="group-code" value={code} onChange={(event) => setCode(event.target.value)} placeholder="vip" />
        </div>
        <div className="space-y-1">
          <label htmlFor="group-name" className="text-sm font-medium">Name</label>
          <Input id="group-name" value={name} onChange={(event) => setName(event.target.value)} placeholder="VIP" />
        </div>
        <Button onClick={handleCreate} disabled={createMutation.isPending}>Create group</Button>
      </div>
      {isError ? (
        <p role="alert" className="text-sm text-destructive">Failed to load groups.</p>
      ) : isLoading ? (
        <p className="text-sm text-muted-foreground">Loading groups…</p>
      ) : (groups ?? []).length === 0 ? (
        <p className="text-sm text-muted-foreground">No groups yet.</p>
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Code</TableHead>
              <TableHead>Name</TableHead>
              <TableHead>State</TableHead>
              <TableHead>Actions</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {(groups ?? []).map((group: CustomerGroup) => (
              <TableRow key={group.id}>
                <TableCell className="font-mono text-sm">{group.code}</TableCell>
                <TableCell>
                  {editingId === group.id ? (
                    <Input
                      aria-label="Group name"
                      value={editingName}
                      onChange={(event) => setEditingName(event.target.value)}
                    />
                  ) : (
                    group.name
                  )}
                </TableCell>
                <TableCell>
                  <Badge variant={group.state === "active" ? "default" : "secondary"}>{group.state}</Badge>
                </TableCell>
                <TableCell>
                  <div className="flex gap-2">
                    {editingId === group.id ? (
                      <>
                        <Button
                          size="sm"
                          disabled={updateMutation.isPending || !editingName.trim()}
                          onClick={() => {
                            updateMutation.mutate({ id: group.id, input: { name: editingName.trim() } }, {
                              onSuccess: () => setEditingId(null),
                            });
                          }}
                        >
                          Save
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>Cancel</Button>
                      </>
                    ) : (
                      <Button size="sm" variant="outline" onClick={() => { setEditingId(group.id); setEditingName(group.name); }}>
                        Rename
                      </Button>
                    )}
                    {group.state === "active" && (
                      <Button
                        size="sm"
                        variant="outline"
                        disabled={archiveMutation.isPending}
                        onClick={() => archiveMutation.mutate(group.id)}
                      >
                        Archive
                      </Button>
                    )}
                  </div>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
    </div>
  );
}

export default function CustomersPage() {
  const [tab, setTab] = useState<Tab>("customers");

  return (
    <CapabilityGate capability="users">
      <div className="space-y-6">
        <PageHeader
          title="Customers"
          description="Shoppers (not staff users) and their pricing groups"
        />
        <div role="tablist" aria-label="Customers sections" className="flex max-w-full gap-2 overflow-x-auto border-b pb-2">
          {(["customers", "groups"] as const).map((item) => (
            <button
              key={item}
              type="button"
              role="tab"
              aria-selected={tab === item}
              onClick={() => setTab(item)}
              className={`rounded-md px-3 py-2 text-sm font-medium ${tab === item ? "bg-primary text-primary-foreground" : "hover:bg-muted"}`}
            >
              {item === "customers" ? "Customers" : "Customer groups"}
            </button>
          ))}
        </div>
        {tab === "customers" ? <CustomersTab /> : <GroupsTab />}
      </div>
    </CapabilityGate>
  );
}
