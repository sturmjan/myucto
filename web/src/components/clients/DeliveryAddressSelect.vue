<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { clientsApi, type ClientDeliveryAddress, type DocumentDeliveryAddress } from '@/api/clients'
import { deliveryAddressContact, deliveryAddressLines } from '@/utils/deliveryAddress'

/**
 * Výběr dodací adresy odběratele na dokladu (faktura, záloha, dobropis, šablona pravidelné fakturace).
 * Nabízí aktivní adresy odběratele; skrytý je, když žádnou nemá (a doklad žádnou nevybral).
 * Změna odběratele výběr zruší a předvybere výchozí adresu nového odběratele.
 */
const props = withDefaults(defineProps<{
  clientId: number | null
  modelValue: number | null
  /** Adresa uložená na dokladu: nabídne se i archivovaná, ať ji uložení konceptu nezruší. */
  current?: DocumentDeliveryAddress | null
  /** Při prvním načtení předvybrat výchozí adresu (nový doklad); úprava uloženého dokladu hodnotu nemění. */
  preselectDefault?: boolean
  disabled?: boolean
  clientName?: string | null
  idPrefix?: string
}>(), { current: null, preselectDefault: false, disabled: false, clientName: null, idPrefix: 'delivery-address' })
const emit = defineEmits<{ 'update:modelValue': [value: number | null] }>()

const { t, locale } = useI18n()
const addresses = ref<ClientDeliveryAddress[]>([])
const ready = ref(false)
let request = 0
async function load(clientId: number | null) {
  const mine = ++request
  if (!clientId) {
    addresses.value = []
    return
  }
  try {
    const rows = await clientsApi.listDeliveryAddresses(clientId)
    if (mine !== request) return
    addresses.value = rows
    ready.value = true
  } catch {
    if (mine !== request) return
    addresses.value = []
  }
}

watch(() => props.clientId, async (clientId, previous) => {
  // První přiřazení odběratele (otevření dokladu, načtení uloženého dokladu) uloženou volbu nemění;
  // skutečná změna odběratele ji zruší a předvybere výchozí adresu nového.
  const initial = previous == null
  await load(clientId)
  if (initial) {
    if (clientId !== null && props.preselectDefault && props.modelValue === null) {
      emit('update:modelValue', addresses.value.find(a => a.is_default)?.id ?? null)
    }
  } else if (clientId !== previous) {
    emit('update:modelValue', clientId === null ? null : (addresses.value.find(a => a.is_default)?.id ?? null))
  }
}, { immediate: true })

const options = computed(() => {
  const rows = addresses.value.map(a => ({ id: a.id, label: a.label, archived: false }))
  const cur = props.current
  if (props.modelValue !== null && cur && cur.id === props.modelValue && !rows.some(r => r.id === cur.id)) {
    rows.push({ id: cur.id, label: cur.label, archived: true })
  } else if (ready.value && props.modelValue !== null && !rows.some(r => r.id === props.modelValue)) {
    rows.push({ id: props.modelValue, label: `#${props.modelValue}`, archived: true })
  }
  return rows
})
const visible = computed(() => props.clientId !== null && (addresses.value.length > 0 || props.modelValue !== null))

const selected = computed<ClientDeliveryAddress | DocumentDeliveryAddress | null>(() => {
  if (props.modelValue === null) return null
  return addresses.value.find(a => a.id === props.modelValue)
    ?? (props.current && props.current.id === props.modelValue ? props.current : null)
})
const lines = computed(() => selected.value ? deliveryAddressLines(selected.value, locale.value, props.clientName) : [])
const contact = computed(() => selected.value ? deliveryAddressContact(selected.value) : '')

function onChange(event: Event) {
  const value = (event.target as HTMLSelectElement).value
  emit('update:modelValue', value === '' ? null : Number(value))
}
</script>

<template>
  <div v-if="visible" data-test="delivery-address-field">
    <label :for="`${idPrefix}-select`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('delivery_address.field_label') }}</label>
    <select :id="`${idPrefix}-select`" :value="modelValue ?? ''" :disabled="disabled" data-test="delivery-address-select"
      class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm" @change="onChange">
      <option value="">{{ t('delivery_address.none') }}</option>
      <option v-for="o in options" :key="o.id" :value="o.id">{{ o.label }}{{ o.archived ? ` (${t('delivery_address.archived')})` : '' }}</option>
    </select>
    <div v-if="selected" data-test="delivery-address-preview"
      class="mt-2 rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm text-neutral-700">
      <div class="font-medium text-neutral-900">{{ selected.label }}</div>
      <div v-for="(line, i) in lines" :key="i">{{ line }}</div>
      <div v-if="contact" class="text-neutral-600">{{ t('delivery_address.contact_prefix') }} {{ contact }}</div>
    </div>
  </div>
</template>
