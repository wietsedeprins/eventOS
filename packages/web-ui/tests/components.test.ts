import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import UiButton from '../src/components/UiButton.vue'
import UiColorInput from '../src/components/UiColorInput.vue'
import UiDataTable from '../src/components/UiDataTable.vue'
import UiFileDrop from '../src/components/UiFileDrop.vue'
import UiModal from '../src/components/UiModal.vue'
import UiInput from '../src/components/UiInput.vue'
import { useAsync } from '../src/composables/useAsync'
import { ApiError } from '@eventos/web-core'

const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div/>' } }] })

describe('UiButton', () => {
  it('is disabled and busy while loading', () => {
    const wrapper = mount(UiButton, { props: { loading: true }, slots: { default: 'Opslaan' }, global: { plugins: [router] } })
    const button = wrapper.get('button')
    expect(button.attributes('disabled')).toBeDefined()
    expect(button.attributes('aria-busy')).toBe('true')
  })
})

describe('UiInput', () => {
  it('links label, control and error message accessibly', () => {
    const wrapper = mount(UiInput, { props: { label: 'Naam', error: 'Naam is verplicht.', modelValue: '' } })
    const input = wrapper.get('input')
    expect(wrapper.get('label').attributes('for')).toBe(input.attributes('id'))
    expect(input.attributes('aria-invalid')).toBe('true')
    expect(wrapper.get(`#${input.attributes('aria-describedby')}`).text()).toBe('Naam is verplicht.')
  })
})

describe('UiColorInput', () => {
  it('only emits valid hex colors, normalized to upper case', async () => {
    const wrapper = mount(UiColorInput, { props: { label: 'Primaire kleur', modelValue: '#4F46E5' } })
    const text = wrapper.findAll('input')[1]!

    await text.setValue('red')
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
    expect(wrapper.text()).toContain('hexadecimale kleur')

    await text.setValue('e11d48')
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['#E11D48'])
  })
})

describe('UiFileDrop', () => {
  it('rejects wrong types and files that are too large', async () => {
    const wrapper = mount(UiFileDrop, { props: { accept: ['image/png'], maxBytes: 10 } })
    const input = wrapper.get('input[type=file]')
    const set = (file: File) => {
      Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
      return input.trigger('change')
    }

    await set(new File(['<svg/>'], 'logo.svg', { type: 'image/svg+xml' }))
    await set(new File(['x'.repeat(20)], 'big.png', { type: 'image/png' }))
    await set(new File(['ok'], 'ok.png', { type: 'image/png' }))

    expect(wrapper.emitted('reject')).toHaveLength(2)
    expect((wrapper.emitted('select')?.[0]?.[0] as File).name).toBe('ok.png')
  })
})

describe('UiDataTable', () => {
  it('renders cells, custom cell slots and an empty state', () => {
    const columns = [{ key: 'name', label: 'Naam' }, { key: 'status', label: 'Status' }]
    const wrapper = mount(UiDataTable, {
      props: { columns, rows: [{ id: 1, name: 'Zomerklanken', status: 'live' }], rowKey: 'id' },
      slots: { 'cell-status': '<template #cell-status="{ value }"><b>{{ value.toUpperCase() }}</b></template>' },
    })
    expect(wrapper.text()).toContain('Zomerklanken')
    expect(wrapper.get('b').text()).toBe('LIVE')

    const empty = mount(UiDataTable, { props: { columns, rows: [], rowKey: 'id' } })
    expect(empty.text()).toContain('Geen resultaten')
  })
})

describe('UiModal', () => {
  it('closes on Escape', async () => {
    const wrapper = mount(UiModal, { props: { title: 'Test', open: true }, attachTo: document.body })
    await nextTick()
    const dialog = document.querySelector('[role=dialog]')!
    dialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(wrapper.emitted('update:open')?.[0]).toEqual([false])
    wrapper.unmount()
  })
})

describe('useAsync', () => {
  it('exposes field errors for validation problems and a message otherwise', async () => {
    const validation = useAsync(async () => {
      throw new ApiError(422, { code: 'validation_failed', errors: { name: ['Verplicht.'] } })
    })
    await validation.run()
    expect(validation.field('name')).toBe('Verplicht.')
    expect(validation.message.value).toBeNull()

    const conflict = useAsync(async () => {
      throw new ApiError(409, { code: 'event_locked', detail: 'Dit evenement is vergrendeld.' })
    })
    await conflict.run()
    expect(conflict.message.value).toBe('Dit evenement is vergrendeld.')
    expect(conflict.loading.value).toBe(false)
  })
})
