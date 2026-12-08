import { NextRequest } from "next/server";
import { proxyToLaravel } from "@/lib/apiProxy";

type Params = { params: Promise<{ id: string }> };

/** Gratuity and leave encashment preview for the Deactivate employee dialog (nothing is saved). */
export async function GET(request: NextRequest, { params }: Params) {
  const { id } = await params;
  return proxyToLaravel(request, `/payroll/master/${id}/retirement-benefits`);
}
