import { describe, expect, it } from 'vitest'
import { brandCssVariables, contrastRatio, isHexColor, readableTextColor } from '../src/color'

describe('brand colors', () => {
  it('accepts only #RRGGBB', () => {
    expect(isHexColor('#E11D48')).toBe(true)
    for (const bad of ['red', '#fff', 'url(javascript:alert(1))', '#E11D48;color:red', null]) {
      expect(isHexColor(bad)).toBe(false)
    }
  })

  it('chooses a readable text color', () => {
    expect(readableTextColor('#111827')).toBe('#FFFFFF')
    expect(readableTextColor('#FDE68A')).toBe('#111827')
    expect(contrastRatio('#000000', '#FFFFFF')).toBeCloseTo(21, 0)
  })

  it('falls back to defaults for invalid input instead of injecting it', () => {
    const vars = brandCssVariables({ primary: 'red;}body{display:none', accent: '#0F766E' })
    expect(vars['--brand-primary']).toBe('#4F46E5')
    expect(vars['--brand-accent']).toBe('#0F766E')
    expect(vars['--brand-accent-contrast']).toBe('#FFFFFF')
  })
})
