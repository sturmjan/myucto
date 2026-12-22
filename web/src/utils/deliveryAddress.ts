import type { ClientDeliveryAddress, DocumentDeliveryAddress } from '@/api/clients'

/** Údaje dodací adresy společné kartě odběratele a dokladu. */
export type DeliveryAddressLike = Pick<
  ClientDeliveryAddress | DocumentDeliveryAddress,
  'label' | 'recipient_name' | 'street' | 'city' | 'zip' | 'country_iso2' | 'contact_name' | 'phone' | 'email'
> & { country_name_cs?: string | null; country_name_en?: string | null }

/**
 * Řádky adresy pro náhled: příjemce (jinak označení), ulice, PSČ a město, země jen když není ČR.
 * `fallbackName` je název odběratele, který platí, když adresa nemá vlastního příjemce.
 */
export function deliveryAddressLines(address: DeliveryAddressLike, locale: string, fallbackName?: string | null): string[] {
  const lines: string[] = []
  const recipient = address.recipient_name?.trim() || fallbackName?.trim() || ''
  if (recipient) lines.push(recipient)
  if (address.street?.trim()) lines.push(address.street.trim())
  const town = [address.zip?.trim(), address.city?.trim()].filter(Boolean).join(' ')
  if (town) lines.push(town)
  if (address.country_iso2 && address.country_iso2.toUpperCase() !== 'CZ') {
    const name = locale === 'en' ? address.country_name_en : address.country_name_cs
    lines.push(name || address.country_iso2.toUpperCase())
  }
  return lines
}

/** Kontaktní osoba, telefon a e-mail dodací adresy oddělené čárkou (prázdné, když kontakt chybí). */
export function deliveryAddressContact(address: Pick<DeliveryAddressLike, 'contact_name' | 'phone' | 'email'>): string {
  return [address.contact_name, address.phone, address.email].map(v => v?.trim()).filter(Boolean).join(', ')
}
