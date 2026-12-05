"use client";

import Link from "next/link";
import { CircleHelp } from "lucide-react";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { ApiDocsExplorer } from "@/components/api-docs-explorer";

export default function ApiDocsPage() {
  return (
    <div className="space-y-6">
      <PageHeader
        title="API reference"
        description="Every endpoint from this backend's live OpenAPI contract — grouped by resource, searchable, and executable with your admin session."
      >
        <Button asChild variant="outline">
          <Link href="/help">
            <CircleHelp className="mr-2 h-4 w-4" aria-hidden="true" />
            Help center
          </Link>
        </Button>
      </PageHeader>
      <ApiDocsExplorer />
    </div>
  );
}
