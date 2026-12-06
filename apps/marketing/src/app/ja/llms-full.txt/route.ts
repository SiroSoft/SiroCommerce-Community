import { llmsFullText } from "@/lib/llms-full";

export const dynamic = "force-static";

export function GET() {
  return new Response(llmsFullText("ja"), { headers: { "content-type": "text/plain; charset=utf-8" } });
}
