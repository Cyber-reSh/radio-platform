/** Mediadaten eines Monats, wie MediaReport sie liefert. Zahlen sind schon für die Anzeige formatiert. */
export interface ReportFigure {
  key: string
  label: string
  value: string
  previous_month: string | null
  previous_year: string | null
  definition: string
}

export interface ReportSection {
  key: string
  title: string
  definition: string
  columns: string[]
  rows: string[][]
  chart: string | null
}

export interface MediaReportData {
  station: { name: string; slug: string }
  period: string
  period_label: string
  version: number
  version_created_at: string
  current: boolean
  brand: { color: string; text: string; logo: boolean }
  figures: ReportFigure[]
  sections: ReportSection[]
  rules: { label: string; value: string }[]
  definition: string
  attribution: string
  pdf_url: string
  logo_url: string | null
  expires_at?: string
}

export interface ReportVersionSummary {
  id: string
  period: string
  version: number
  created_at: string
  created_by: string | null
  reason: string | null
  current: boolean
  late_data: boolean
}

export interface ReportShare {
  id: string
  period: string
  label: string | null
  by_mail: boolean
  created_by: string
  created_at: string
  expires_at: string
  revoked_at: string | null
  active: boolean
  url?: string
}

export interface Branding {
  brand_color: string | null
  default_brand_color: string
  logo_url: string | null
  logo_type: string | null
  logo_max_bytes: number
}

const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']

/** „2026-11“ als „November 2026“. */
export function periodLabel(period: string): string {
  const [year, month] = period.split('-').map(Number)

  return `${MONTHS[(month ?? 1) - 1] ?? period} ${year}`
}
