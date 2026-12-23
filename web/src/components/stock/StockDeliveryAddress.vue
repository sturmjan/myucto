<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Client } from '@/api/clients'
import type { StockDeliveryAddressView } from '@/api/stock'
import { useAuthStore } from '@/stores/auth'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import DeliveryAddressSelect from '@/components/clients/DeliveryAddressSelect.vue'
import { deliveryAddressContact, deliveryAddressLines } from '@/utils/deliveryAddress'

/**
 * Dodací adresa na výdejce. Ruční koncept: výběr odběratele a jeho adresy. Zaúčtovaný doklad,
 * doklad k faktuře nebo uživatel bez práva na odběratele: jen údaje adresy.
 */
const props = defineProps<{
  modelValue: number | null
  current: StockDeliveryAddressView | null
  fromInvoice: boolean
  readOnly: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [value: number | null]; 'client-picked': [name: string] }>()

const { t, locale } = useI18n()
const auth = useAuthStore()

const editable = computed(() => !props.readOnly && !props.fromInvoice && auth.canRead('clients'))
const clientId = ref<number | null>(props.current?.client_id ?? null)
watch(() => props.current, current => { if (current?.client_id) clientId.value = current.client_id })
const lines = computed(() => props.current ? deliveryAddressLines(props.current, locale.value, props.current.client_name) : [])
const contact = computed(() => props.current ? deliveryAddressContact(props.current) : '')

function onClientChange(value: number | null) {
  clientId.value = value
  if (value === null) emit('update:modelValue', null)
}
function onSelected(client: Client | null) {
  if (client) emit('client-picked', client.company_name)
}
</script>

<template>
  <div v-if="editable" class="grid grid-cols-1 sm:grid-cols-2 gap-3" data-test="stock-delivery-address">
    <div>
      <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('delivery_address.stock_client') }}</label>
      <ClientSearchSelect :model-value="clientId" :selected-label="current?.client_name ?? null" role="customers" teleport
        :placeholder="t('delivery_address.stock_client_placeholder')" @update:model-value="onClientChange" @selected="onSelected" />
    </div>
    <DeliveryAddressSelect :model-value="modelValue" :client-id="clientId" :current="current" preselect-default
      id-prefix="stock-delivery-address" @update:model-value="value => emit('update:modelValue', value)" />
  </div>
  <div v-else-if="current" class="text-sm text-neutral-700" data-test="stock-delivery-address-view">
    <div class="text-sm font-medium text-neutral-700 mb-1">{{ t('delivery_address.field_label') }}: {{ current.label }}</div>
    <div>{{ lines.join(', ') }}</div>
    <div v-if="contact" class="text-neutral-600">{{ t('delivery_address.contact_prefix') }} {{ contact }}</div>
  </div>
</template>
