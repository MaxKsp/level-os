import { ApiError, normalizeApiErrorCode } from "../../lib/apiErrors"
import type { FinanceBootstrap } from "./contracts"
import type { OfxPreviewRow } from "./ofx"

declare global {
  interface Window {
    CSRF_TOKEN?: string
  }
}

const FINANCE_KEYS = ["accounts_v2", "income_lines", "expense_lines_v4", "ifood-entries"] as const
export type FinanceSetKey = (typeof FINANCE_KEYS)[number]
export type FinanceAuxKey = "bank_favorites" | "transfers"

export function hasFinanceBackend(): boolean {
  return typeof window !== "undefined" && Boolean(window.CSRF_TOKEN)
}

function errorField(body: unknown, field: "code" | "error" | "required_plan"): string | null {
  if (!body || typeof body !== "object" || !(field in body)) return null
  const value = (body as Record<string, unknown>)[field]
  return typeof value === "string" && value.trim() ? value : null
}

async function readJson(response: Response): Promise<unknown> {
  const body = await response.json().catch(() => null)
  if (!response.ok) {
    // O código interno nunca vira mensagem de tela: ele é classificado aqui e
    // traduzido pelo mapa central de erros.
    const raw = errorField(body, "code") ?? errorField(body, "error")
    throw new ApiError(normalizeApiErrorCode(raw, response.status), response.status, errorField(body, "required_plan"))
  }
  return body
}

export async function loadFinanceBootstrap(): Promise<FinanceBootstrap> {
  const response = await fetch("/api/data.php?all=1", { credentials: "same-origin", headers: { Accept: "application/json" } })
  const body = await readJson(response)
  if (!body || typeof body !== "object") throw new Error("Resposta financeira inválida.")
  const data = body as Record<string, unknown>

  return {
    accounts_v2: Array.isArray(data.accounts_v2) ? data.accounts_v2 as FinanceBootstrap["accounts_v2"] : [],
    income_lines: Array.isArray(data.income_lines) ? data.income_lines as FinanceBootstrap["income_lines"] : [],
    expense_lines_v4: Array.isArray(data.expense_lines_v4) ? data.expense_lines_v4 as FinanceBootstrap["expense_lines_v4"] : [],
    "ifood-entries": Array.isArray(data["ifood-entries"]) ? data["ifood-entries"] as FinanceBootstrap["ifood-entries"] : [],
    vaults: Array.isArray(data.vaults) ? data.vaults as FinanceBootstrap["vaults"] : [],
    transfers: Array.isArray(data.transfers) ? data.transfers as FinanceBootstrap["transfers"] : [],
    acc_view: data.acc_view === "banco" ? "banco" : "conta",
    bank_favorites: Array.isArray(data.bank_favorites) ? data.bank_favorites.filter((bank): bank is string => typeof bank === "string").slice(0, 5) : [],
  }
}

export async function saveFinanceSets(sets: Partial<Record<FinanceSetKey, unknown[]>>): Promise<void> {
  const response = await fetch("/api/finance.php", {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json", "X-CSRF-Token": window.CSRF_TOKEN ?? "" },
    body: JSON.stringify({ sets }),
  })
  await readJson(response)
}

export async function saveFinanceSet(key: FinanceSetKey, value: unknown[]): Promise<void> {
  await saveFinanceSets({ [key]: value })
}

export async function saveFinanceAuxiliary(key: FinanceAuxKey, value: unknown): Promise<void> {
  const response = await fetch("/api/data.php", {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json", "X-CSRF-Token": window.CSRF_TOKEN ?? "" },
    body: JSON.stringify({ key, value }),
  })
  await readJson(response)
}

interface ServerOfxRow {
  date?: unknown
  value?: unknown
  kind?: unknown
  desc?: unknown
  fitid?: unknown
  dup?: unknown
  already_imported?: unknown
  fitid_duplicate?: unknown
}

export async function previewOfxServer(file: File, accountId: string): Promise<{ rows: OfxPreviewRow[]; skipped: number }> {
  const form = new FormData()
  form.append("ofx", file)
  form.append("account_id", accountId)
  const response = await fetch("/api/import-ofx.php", {
    method: "POST",
    credentials: "same-origin",
    headers: { "X-CSRF-Token": window.CSRF_TOKEN ?? "" },
    body: form,
  })
  const body = await readJson(response)
  const rows = body && typeof body === "object" && "rows" in body && Array.isArray(body.rows) ? body.rows as ServerOfxRow[] : []
  const skipped = body && typeof body === "object" && "skipped" in body ? Number(body.skipped) || 0 : 0

  return { skipped, rows: rows.flatMap((row, index) => {
    const value = Number(row.value)
    if (!Number.isFinite(value) || value <= 0 || typeof row.date !== "string") return []
    const fitid = typeof row.fitid === "string" && row.fitid ? row.fitid : null
    return [{
      id: `ofx-server-${fitid ?? row.date}-${index}`,
      date: row.date,
      value,
      kind: row.kind === "income" ? "entrada" as const : "saida" as const,
      desc: typeof row.desc === "string" && row.desc.trim() ? row.desc.trim() : "Lançamento OFX",
      fitid,
      alreadyImported: Boolean(row.already_imported),
      fitidDuplicate: Boolean(row.fitid_duplicate),
      duplicate: Boolean(row.dup),
    }]
  }) }
}
