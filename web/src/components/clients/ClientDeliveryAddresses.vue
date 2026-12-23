<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { clientsApi, type ClientDeliveryAddress, type ClientDeliveryAddressInput } from '@/api/clients'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import CountrySelect from '@/components/ui/CountrySelect.vue'
import { deliveryAddressContact, deliveryAddressLines } from '@/utils/deliveryAddress'

/**
 * Karta odběratele: dodací adresy (např. stavby) s vlastním kontaktem. Adresa se nemaže,
 * jen archivuje (odkazují ji staré doklady). Jedna aktivní adresa může být výchozí a předvybírá se
 * na novém dokladu.
 */
const props = defineProps<{
  clientId: number
  /** Země odběratele: výchozí země nové adresy. */
  countryIso2?: string | null
  canWrite: boolean
}>()
const emit = defineEmits<{ change: [addresses: ClientDeliveryAddress[]] }>()

const { t, locale } = useI18n()
const toast = useToast()

const addresses = ref<ClientDeliveryAddress[]>([])
const loading = ref(true)
const showArchived = ref(false)
const busyIds = ref<Set<number>>(new Set())
const editing = ref<number | 'new' | null>(null)
const saving = ref(false)
const errors = ref<Record<string, string>>({})

interface AddressForm {
  label: string
  recipient_name: string
  street: string
  city: string
  zip: string
  country_iso2: string
  contact_name: string
  phone: string
  email: string
  note: string
  is_default: boolean
}
function blankForm(): AddressForm {
  return {
    label: '', recipient_name: '', street: '', city: '', zip: '',
    country_iso2: props.countryIso2 || 'CZ', contact_name: '', phone: '', email: '', note: '', is_default: false,
  }
}
const form = ref<AddressForm>(blankForm())

async function load(silent = false) {
  loading.value = !silent
  try {
    addresses.value = await clientsApi.listDeliveryAddresses(props.clientId, showArchived.value)
    emit('change', addresses.value.filter(a => !a.archived_at))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('delivery_address.load_failed'))
  } finally {
    loading.value = false
  }
}
watch(() => [props.clientId, showArchived.value] as const, () => { editing.value = null; void load() }, { immediate: true })
// Obnova okna a sloučení karet v detailu odběratele: tiché načtení, rozepsaný formulář zůstane.
defineExpose({ reload: () => load(true) })


function startAdd() {
  form.value = blankForm()
  errors.value = {}
  editing.value = 'new'
}
function startEdit(address: ClientDeliveryAddress) {
  form.value = {
    label: address.label,
    recipient_name: address.recipient_name ?? '',
    street: address.street ?? '',
    city: address.city ?? '',
    zip: address.zip ?? '',
    country_iso2: address.country_iso2,
    contact_name: address.contact_name ?? '',
    phone: address.phone ?? '',
    email: address.email ?? '',
    note: address.note ?? '',
    is_default: address.is_default,
  }
  errors.value = {}
  editing.value = address.id
}
function cancelEdit() {
  editing.value = null
  errors.value = {}
}

function validate(): boolean {
  const next: Record<string, string> = {}
  if (!form.value.label.trim()) next.label = t('delivery_address.errors.label_required')
  if (!form.value.street.trim() && !form.value.city.trim()) next.city = t('delivery_address.errors.place_required')
  const email = form.value.email.trim()
  if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) next.email = t('delivery_address.errors.email_invalid')
  errors.value = next
  return Object.keys(next).length === 0
}

function payload(): ClientDeliveryAddressInput {
  const f = form.value
  const text = (v: string) => v.trim() || null
  return {
    label: f.label.trim(),
    recipient_name: text(f.recipient_name),
    street: text(f.street),
    city: text(f.city),
    zip: text(f.zip),
    country_iso2: f.country_iso2 || null,
    contact_name: text(f.contact_name),
    phone: text(f.phone),
    email: text(f.email),
    note: text(f.note),
    is_default: f.is_default,
  }
}

async function save() {
  if (saving.value || !validate()) return
  saving.value = true
  try {
    if (editing.value === 'new') {
      await clientsApi.addDeliveryAddress(props.clientId, payload())
      toast.success(t('delivery_address.added'))
    } else if (typeof editing.value === 'number') {
      await clientsApi.updateDeliveryAddress(props.clientId, editing.value, payload())
      toast.success(t('delivery_address.saved'))
    }
    editing.value = null
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('delivery_address.save_failed'))
  } finally {
    saving.value = false
  }
}

async function run(address: ClientDeliveryAddress, action: () => Promise<unknown>, success: string, failure: string) {
  if (busyIds.value.has(address.id)) return
  busyIds.value = new Set([...busyIds.value, address.id])
  try {
    await action()
    toast.success(success)
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || failure)
  } finally {
    const ids = new Set(busyIds.value)
    ids.delete(address.id)
    busyIds.value = ids
  }
}
const makeDefault = (a: ClientDeliveryAddress) =>
  run(a, () => clientsApi.updateDeliveryAddress(props.clientId, a.id, { is_default: true }), t('delivery_address.default_set'), t('delivery_address.save_failed'))
function archive(a: ClientDeliveryAddress) {
  if (!confirm(t('delivery_address.archive_confirm', { label: a.label }))) return
  void run(a, () => clientsApi.archiveDeliveryAddress(props.clientId, a.id), t('delivery_address.archived_done'), t('delivery_address.archive_failed'))
}
const restore = (a: ClientDeliveryAddress) =>
  run(a, () => clientsApi.unarchiveDeliveryAddress(props.clientId, a.id), t('delivery_address.restored'), t('delivery_address.archive_failed'))

const inputClass = 'h-9 w-full px-3 border border-neutral-300 rounded-md bg-surface text-sm'
</script>

<template>
  <section class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm" data-test="client-delivery-addresses">
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
      <div>
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('delivery_address.title') }}</h3>
        <p class="text-xs text-neutral-500 mt-1">{{ t('delivery_address.hint') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <label class="inline-flex items-center gap-2 text-xs text-neutral-600 cursor-pointer">
          <input v-model="showArchived" type="checkbox" class="rounded border-neutral-300" data-test="delivery-show-archived" />
          {{ t('delivery_address.show_archived') }}
        </label>
        <button v-if="canWrite && editing === null" type="button" data-test="delivery-add" :class="btnFilled('primary')" @click="startAdd">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('delivery_address.add') }}
        </button>
      </div>
    </div>

    <div v-if="addresses.length" class="divide-y divide-neutral-200 border border-neutral-200 rounded-lg mb-4">
      <div v-for="a in addresses" :key="a.id" class="flex flex-wrap items-start gap-3 px-3 py-3"
        :class="a.archived_at ? 'bg-neutral-50' : ''" data-test="delivery-row">
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-medium text-neutral-900" :class="a.archived_at ? 'text-neutral-500' : ''">{{ a.label }}</span>
            <span v-if="a.is_default" class="px-2 py-0.5 rounded-full bg-success-50 border border-success-200 text-success-700 text-xs">{{ t('delivery_address.default') }}</span>
            <span v-if="a.archived_at" class="px-2 py-0.5 rounded-full bg-neutral-100 border border-neutral-200 text-neutral-600 text-xs">{{ t('delivery_address.archived') }}</span>
          </div>
          <div class="text-sm text-neutral-700">{{ deliveryAddressLines(a, locale).join(', ') }}</div>
          <div v-if="deliveryAddressContact(a)" class="text-xs text-neutral-500">{{ t('delivery_address.contact_prefix') }} {{ deliveryAddressContact(a) }}</div>
          <div v-if="a.note" class="text-xs text-neutral-400 italic">{{ a.note }}</div>
        </div>
        <div v-if="canWrite" class="flex flex-wrap items-center gap-2">
          <template v-if="!a.archived_at">
            <button v-if="!a.is_default" type="button" :disabled="busyIds.has(a.id)" :class="btnOutline('primary')" @click="makeDefault(a)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ t('delivery_address.make_default') }}
            </button>
            <button type="button" :disabled="busyIds.has(a.id)" :class="btnOutline('neutral')" data-test="delivery-edit" @click="startEdit(a)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
              {{ t('delivery_address.edit') }}
            </button>
            <button type="button" :disabled="busyIds.has(a.id)" :class="btnOutline('warning')" data-test="delivery-archive" @click="archive(a)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.archive" /></svg>
              {{ t('delivery_address.archive') }}
            </button>
          </template>
          <button v-else type="button" :disabled="busyIds.has(a.id)" :class="btnOutline('success')" data-test="delivery-restore" @click="restore(a)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
            {{ t('delivery_address.restore') }}
          </button>
        </div>
      </div>
    </div>
    <EmptyState v-else-if="!loading" dense accent="neutral" icon="inbox" class="mb-4" :title="t('delivery_address.empty')" />

    <form v-if="canWrite && editing !== null" class="rounded-lg border border-neutral-200 bg-neutral-50 p-4 space-y-3" data-test="delivery-form" novalidate @submit.prevent="save">
      <h4 class="text-sm font-semibold text-neutral-800">{{ editing === 'new' ? t('delivery_address.form_new') : t('delivery_address.form_edit') }}</h4>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <label class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.label') }} *</span>
          <input v-model="form.label" maxlength="120" :placeholder="t('delivery_address.fields.label_placeholder')" data-test="delivery-label" :class="inputClass" />
          <span v-if="errors.label" class="text-xs text-danger-600">{{ errors.label }}</span>
        </label>
        <label class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.recipient_name') }}</span>
          <input v-model="form.recipient_name" maxlength="190" :placeholder="t('delivery_address.fields.recipient_placeholder')" :class="inputClass" />
        </label>
        <label class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.street') }}</span>
          <input v-model="form.street" maxlength="190" data-test="delivery-street" :class="inputClass" />
        </label>
        <label class="block">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.city') }}</span>
          <input v-model="form.city" maxlength="120" data-test="delivery-city" :class="inputClass" />
          <span v-if="errors.city" class="text-xs text-danger-600">{{ errors.city }}</span>
        </label>
        <label class="block">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.zip') }}</span>
          <input v-model="form.zip" maxlength="10" :class="inputClass" />
        </label>
        <div class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.country') }}</span>
          <CountrySelect v-model="form.country_iso2" :clearable="false" />
        </div>
        <label class="block">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.contact_name') }}</span>
          <input v-model="form.contact_name" maxlength="120" :class="inputClass" />
        </label>
        <label class="block">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.phone') }}</span>
          <input v-model="form.phone" maxlength="40" inputmode="tel" :class="inputClass" />
        </label>
        <label class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.email') }}</span>
          <input v-model="form.email" maxlength="190" type="email" :class="inputClass" />
          <span v-if="errors.email" class="text-xs text-danger-600">{{ errors.email }}</span>
        </label>
        <label class="block md:col-span-2">
          <span class="block text-xs font-medium text-neutral-500 mb-1">{{ t('delivery_address.fields.note') }}</span>
          <input v-model="form.note" maxlength="1000" :placeholder="t('delivery_address.fields.note_placeholder')" :class="inputClass" />
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-neutral-700 md:col-span-2">
          <input v-model="form.is_default" type="checkbox" class="rounded border-neutral-300" />
          {{ t('delivery_address.fields.is_default') }}
        </label>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button type="submit" :disabled="saving" :class="btnFilled('primary')" data-test="delivery-save">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ saving ? t('common.loading') : t('delivery_address.save') }}
        </button>
        <button type="button" :disabled="saving" :class="btnOutline('neutral')" @click="cancelEdit">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('delivery_address.cancel') }}
        </button>
      </div>
    </form>
  </section>
</template>
