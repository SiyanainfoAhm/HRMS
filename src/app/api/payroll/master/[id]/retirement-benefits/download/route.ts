import { NextRequest } from "next/server";
import { proxyBinaryToLaravel } from "@/lib/apiProxyBinary";

type Params = { params: Promise<{ id: string }> };

/** Gratuity + Leave Encashment Excel of one deactivated employee (downloaded right after the Deactivate dialog). */
export async function GET(request: NextRequest, { params }: Params) {
  const { id } = await params;
  return proxyBinaryToLaravel(request, `/payroll/master/${encodeURIComponent(id)}/retirement-benefits/download`, { requireAdmin: true });
}
