import { describe, it, expect } from 'vitest'
import { deliveryAddressContact, deliveryAddressLines } from '../deliveryAddress'

const base = {
  label: 'Stavba Lesní', recipient_name: null, street: 'Lesní 5', city: 'Brno', zip: '60200',
  country_iso2: 'CZ', contact_name: null, phone: null, email: null,
}

describe('deliveryAddress', () => {
  it('řádky: příjemce z odběratele, ulice, PSČ a město, tuzemská země se netiskne', () => {
    expect(deliveryAddressLines(base, 'cs', 'Stavby s.r.o.')).toEqual(['Stavby s.r.o.', 'Lesní 5', '60200 Brno'])
  })

  it('vlastní příjemce adresy má přednost před názvem odběratele', () => {
    expect(deliveryAddressLines({ ...base, recipient_name: 'Správce stavby' }, 'cs', 'Stavby s.r.o.')[0]).toBe('Správce stavby')
  })

  it('zahraniční země se vypíše podle jazyka, bez názvu zkratkou', () => {
    const sk = { ...base, country_iso2: 'SK', country_name_cs: 'Slovensko', country_name_en: 'Slovakia' }
    expect(deliveryAddressLines(sk, 'cs').at(-1)).toBe('Slovensko')
    expect(deliveryAddressLines(sk, 'en').at(-1)).toBe('Slovakia')
    expect(deliveryAddressLines({ ...base, country_iso2: 'de' }, 'cs').at(-1)).toBe('DE')
  })

  it('adresa jen s městem nemá prázdné řádky', () => {
    expect(deliveryAddressLines({ ...base, street: null, zip: null }, 'cs')).toEqual(['Brno'])
  })

  it('kontakt spojí jméno, telefon a e-mail a vynechá prázdné', () => {
    expect(deliveryAddressContact({ contact_name: 'Karel Mistr', phone: ' +420 777 000 111 ', email: null }))
      .toBe('Karel Mistr, +420 777 000 111')
    expect(deliveryAddressContact({ contact_name: null, phone: '', email: null })).toBe('')
  })
})
