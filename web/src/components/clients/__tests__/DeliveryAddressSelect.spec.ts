import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

/** Výběr dodací adresy na dokladu: nabídka adres odběratele, předvýběr výchozí, reset při změně odběratele. */
const m = vi.hoisted(() => ({ list: vi.fn() }))
vi.mock('@/api/clients', () => ({ clientsApi: { listDeliveryAddresses: m.list } }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

import DeliveryAddressSelect from '../DeliveryAddressSelect.vue'

const addr = (id: number, extra: Record<string, unknown> = {}) => ({
  id, client_id: 1, label: `Stavba ${id}`, recipient_name: null, street: `Ulice ${id}`, city: 'Brno', zip: '60200',
  country_iso2: 'CZ', contact_name: 'Karel', phone: '123', email: null, note: null, is_default: false, sort_order: id * 10,
  archived_at: null, ...extra,
})

describe('DeliveryAddressSelect', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('bez adres odběratele se pole nezobrazí', async () => {
    m.list.mockResolvedValue([])
    const w = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: null } })
    await flushPromises()
    expect(w.find('[data-test="delivery-address-field"]').exists()).toBe(false)
  })

  it('nabídne Bez adresy a aktivní adresy, vybraná se ukáže v náhledu s kontaktem', async () => {
    m.list.mockResolvedValue([addr(1), addr(2)])
    const w = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: 2 } })
    await flushPromises()
    const options = w.findAll('option').map(o => o.text())
    expect(options).toEqual(['delivery_address.none', 'Stavba 1', 'Stavba 2'])
    expect(w.get('[data-test="delivery-address-preview"]').text()).toContain('Ulice 2')
    expect(w.get('[data-test="delivery-address-preview"]').text()).toContain('Karel, 123')
  })

  it('nový doklad předvybere výchozí adresu, uložený doklad hodnotu nemění', async () => {
    m.list.mockResolvedValue([addr(1), addr(2, { is_default: true })])
    const fresh = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: null, preselectDefault: true } })
    await flushPromises()
    expect(fresh.emitted('update:modelValue')?.[0]).toEqual([2])

    const saved = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: null, preselectDefault: false } })
    await flushPromises()
    expect(saved.emitted('update:modelValue')).toBeUndefined()
  })

  it('změna odběratele výběr zruší a předvybere výchozí adresu nového odběratele', async () => {
    m.list.mockResolvedValueOnce([addr(1)]).mockResolvedValueOnce([addr(7, { is_default: true })])
    const w = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: 1 } })
    await flushPromises()
    await w.setProps({ clientId: 2 })
    await flushPromises()
    expect(w.emitted('update:modelValue')?.at(-1)).toEqual([7])
  })

  it('archivovaná adresa uložená na dokladu zůstane v nabídce označená', async () => {
    m.list.mockResolvedValue([addr(1)])
    const current = { id: 9, label: 'Stará stavba', recipient_name: null, street: 'Stará 1', city: 'Praha', zip: null, country_iso2: 'CZ', contact_name: null, phone: null, email: null }
    const w = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: 9, current } })
    await flushPromises()
    expect(w.findAll('option').map(o => o.text())).toContain('Stará stavba (delivery_address.archived)')
  })

  it('výběr hodnoty a Bez adresy emitují id respektive null', async () => {
    m.list.mockResolvedValue([addr(1)])
    const w = mount(DeliveryAddressSelect, { props: { clientId: 1, modelValue: null } })
    await flushPromises()
    await w.get('select').setValue('1')
    await w.get('select').setValue('')
    expect(w.emitted('update:modelValue')).toEqual([[1], [null]])
  })
})
