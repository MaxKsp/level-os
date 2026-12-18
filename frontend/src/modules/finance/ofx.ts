export interface OfxPreviewRow {
  id: string
  date: string
  value: number
  kind: "entrada" | "saida"
  desc: string
  fitid: string | null
  duplicate: boolean
  alreadyImported: boolean
  fitidDuplicate: boolean
}

export interface ExistingTransaction {
  date: string | null
  value: number
  kind?: "entrada" | "saida"
  fitid?: string | null
}

const normalize = (value: string) => value.replace(/\r/g, "")

function field(block: string, name: string): string {
  const match = block.match(new RegExp(`<${name}>\\s*([^<\\n]+)`, "i"))
  return match?.[1]?.trim() ?? ""
}

/** Mesma regra de ofx_amount() em ofx.php: o último separador é o decimal, os demais são milhar. NaN se inválido. */
function parseOfxAmount(raw: string): number {
  const clean = raw.replace(/[^\d,.-]/g, "")
  if (!/^-?[\d.,]*\d[\d.,]*$/.test(clean)) return Number.NaN
  const last = Math.max(clean.lastIndexOf(","), clean.lastIndexOf("."))
  if (last < 0 || clean.split(clean[last]).length > 2) return Number(clean.replace(/[.,]/g, ""))
  return Number(`${clean.slice(0, last).replace(/[.,]/g, "")}.${clean.slice(last + 1)}`)
}

/** Parser leve para preview local. O deploy autenticado continua usando api/import-ofx.php. */
export function parseOfxClient(content: string, existing: ExistingTransaction[] = []): OfxPreviewRow[] {
  const text = normalize(content)
  const blocks = text.match(/<STMTTRN>[\s\S]*?(?:<\/STMTTRN>|(?=<STMTTRN>)|$)/gi) ?? []
  const seenFitid = new Set<string>()
  const known = new Set(existing.filter((item) => item.date).map((item) => `${item.kind ?? "any"}|${item.date}|${Math.abs(item.value).toFixed(2)}`))

  return blocks.flatMap((block, index) => {
    const rawDate = field(block, "DTPOSTED")
    const value = parseOfxAmount(field(block, "TRNAMT"))
    // Centavos como round(abs($value), 2) em ofx.php, para preview e gravação concordarem.
    const amount = Math.round(Math.abs(value) * 100) / 100
    const dateDigits = rawDate.replace(/\D/g, "").slice(0, 8)
    if (dateDigits.length !== 8 || !Number.isFinite(value) || amount === 0) return []

    const date = `${dateDigits.slice(0, 4)}-${dateDigits.slice(4, 6)}-${dateDigits.slice(6, 8)}`
    const year = Number(dateDigits.slice(0, 4))
    const month = Number(dateDigits.slice(4, 6))
    const day = Number(dateDigits.slice(6, 8))
    const parsedDate = new Date(Date.UTC(year, month - 1, day))
    if (parsedDate.getUTCFullYear() !== year || parsedDate.getUTCMonth() + 1 !== month || parsedDate.getUTCDate() !== day) return []
    const fitid = field(block, "FITID") || null
    const repeatedFitid = fitid !== null && seenFitid.has(fitid)
    if (fitid !== null) seenFitid.add(fitid)
    const alreadyImported = fitid !== null && existing.some((item) => item.fitid === fitid)
    const desc = field(block, "NAME") || field(block, "MEMO") || field(block, "TRNTYPE") || "Lançamento OFX"
    const matchKey = `${date}|${amount.toFixed(2)}`
    return [{
      id: `ofx-${date}-${fitid ?? "no-fitid"}-${index}`,
      date,
      value: amount,
      kind: value > 0 ? "entrada" as const : "saida" as const,
      desc: desc.replace(/\s+/g, " ").trim(),
      fitid,
      alreadyImported,
      fitidDuplicate: alreadyImported || repeatedFitid,
      duplicate: alreadyImported || repeatedFitid || known.has(`${value > 0 ? "entrada" : "saida"}|${matchKey}`) || known.has(`any|${matchKey}`),
    }]
  })
}
