import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import WeeklyBarChart from '../src/components/WeeklyBarChart.vue'

describe('WeeklyBarChart', () => {
  const points = [
    { week: '2027-01-04', value: 0 },
    { week: '2027-01-11', value: 2 },
    { week: '2027-01-18', value: 4 },
  ]

  it('shows the total and a table view for screen readers', () => {
    const wrapper = mount(WeeklyBarChart, { props: { title: 'Nieuwe organisaties', points } })
    expect(wrapper.text()).toContain('6')
    const rows = wrapper.findAll('table tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[2]?.text()).toContain('4')
  })

  it('shows a tooltip for the hovered bar', async () => {
    const wrapper = mount(WeeklyBarChart, { props: { title: 'Nieuwe organisaties', points } })
    const bars = wrapper.findAll('.group')
    await bars[1]?.trigger('mouseenter')
    expect(wrapper.text()).toContain('2 · week van')
  })
})
