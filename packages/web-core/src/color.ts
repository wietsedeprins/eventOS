/** Branding colors are validated hex values (#RRGGBB) – never free CSS. */

const HEX = /^#[0-9a-fA-F]{6}$/

export function isHexColor(value: unknown): value is string {
  return typeof value === 'string' && HEX.test(value)
}

export function hexToRgb(hex: string): [number, number, number] {
  if (!isHexColor(hex)) throw new Error(`Invalid color: ${hex}`)
  const n = Number.parseInt(hex.slice(1), 16)
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255]
}

/** WCAG relative luminance (0 = black, 1 = white). */
export function luminance(hex: string): number {
  const [r, g, b] = hexToRgb(hex).map((c) => {
    const s = c / 255
    return s <= 0.039_28 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
  }) as [number, number, number]
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

export function contrastRatio(a: string, b: string): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x) as [number, number]
  return (hi + 0.05) / (lo + 0.05)
}

/** Readable text color (white or near-black) on top of `background`. */
export function readableTextColor(background: string): '#FFFFFF' | '#111827' {
  return contrastRatio(background, '#FFFFFF') >= contrastRatio(background, '#111827') ? '#FFFFFF' : '#111827'
}

export interface BrandColors {
  primary: string
  accent: string
}

export const DEFAULT_BRAND: BrandColors = { primary: '#4F46E5', accent: '#0EA5E9' }

/** CSS custom properties consumed by the web-ui theme (packages/web-ui/src/theme.css). */
export function brandCssVariables(colors: Partial<BrandColors>): Record<string, string> {
  const primary = isHexColor(colors.primary) ? colors.primary : DEFAULT_BRAND.primary
  const accent = isHexColor(colors.accent) ? colors.accent : DEFAULT_BRAND.accent
  return {
    '--brand-primary': primary,
    '--brand-primary-contrast': readableTextColor(primary),
    '--brand-accent': accent,
    '--brand-accent-contrast': readableTextColor(accent),
  }
}

export function applyBrand(colors: Partial<BrandColors>, element: HTMLElement = document.documentElement): void {
  for (const [name, value] of Object.entries(brandCssVariables(colors))) {
    element.style.setProperty(name, value)
  }
}
