<script setup>
import { computed, ref, useId, watch } from 'vue'
import {
  Combobox, ComboboxButton, ComboboxInput, ComboboxLabel, ComboboxOption, ComboboxOptions,
} from '@headlessui/vue'
import { Check, ChevronsUpDown, LoaderCircle, X } from '@lucide/vue'
import { vFieldOptions } from '@/Support/fieldOptions'

defineOptions({ inheritAttrs: false })
const emit = defineEmits(['update:modelValue'])
const props = defineProps({
  modelValue: [Object, Array],
  multiple: Boolean,
  previewCount: Number,
  titleLabel: String,
  inputLabel: String,
  placeholder: String,
  loadingLabel: String,
  noResultsLabel: String,
  hasError: [Boolean, String],
  // Why the choice was refused, shown below the field. `hasError` only marks it.
  error: { type: String, default: '' },
  disableInput: Boolean,
  loading: Boolean,
  options: { type: Array, default: () => [] },
  loadOptions: Function,
})

const errorId = `${useId()}-error`
const invalid = computed(() => Boolean(props.hasError || props.error))
const input = ref(null)
const disclosure = ref(null)
const control = ref(null)
const options = ref([])
const isLoading = ref(false)
const loadFailed = ref(false)
const busy = computed(() => isLoading.value || props.loading)
const fieldName = computed(() => props.titleLabel || props.inputLabel || props.placeholder || 'Selecção')
const selections = computed(() => props.multiple && Array.isArray(props.modelValue) ? props.modelValue : [])
const expanded = ref(false)
const concealed = computed(() => Math.max(0, selections.value.length - (props.previewCount ?? selections.value.length)))
const chips = computed(() => !expanded.value && concealed.value ? selections.value.slice(0, props.previewCount) : selections.value)
watch(concealed, count => { if (!count) expanded.value = false })
const query = ref('')
const refresh = ref(0)

watch(() => props.disableInput, disabled => {
  if (disabled) {
    query.value = ''
    refresh.value++
    loadFailed.value = false
    options.value = []
  }
})

watch([query, refresh], ([text], _, onCleanup) => {
  if (!props.loadOptions || props.disableInput) return

  isLoading.value = true
  loadFailed.value = false
  let active = true
  const apply = rows => {
    if (!active) return
    active = false
    options.value = Array.isArray(rows) ? [...rows] : []
    if (!text && !props.multiple && props.modelValue && !options.value.some(row => row.value === props.modelValue.value)) {
      options.value.unshift(props.modelValue)
    }
    isLoading.value = false
  }

  const load = () => Promise.resolve()
    .then(() => active && props.loadOptions(text, apply))
    .then(rows => { if (Array.isArray(rows)) apply(rows) })
    .catch(() => {
      if (!active) return
      loadFailed.value = true
      apply([])
    })
  const timer = text ? setTimeout(load, 160) : null
  if (!timer) load()
  onCleanup(() => {
    clearTimeout(timer)
    active = false
    isLoading.value = false
  })
}, { flush: 'sync' })

const filteredOptions = computed(() => {
  const rows = props.loadOptions ? options.value : props.options
  const selected = new Set(selections.value.map(option => String(option.value)))
  const normalize = text => String(text ?? '').normalize('NFD').replace(/[\p{M}\s]+/gu, '').toLowerCase()
  const search = normalize(query.value)
  return rows.filter(row => !selected.has(String(row.value)) && (
    props.loadOptions || !search || normalize(row.label).includes(search) || normalize(row.optionDetail).includes(search)
  ))
})

function update(value) {
  emit('update:modelValue', value)
  query.value = ''
}

function clear() {
  update(null)
  input.value?.$el?.focus()
}

function remove(index) {
  update(selections.value.filter((_, position) => position !== index))
  input.value?.$el?.focus()
}
</script>

<template>
  <div class="min-w-0" :class="$attrs.class">
    <Combobox
      by="value"
      :disabled="props.disableInput"
      :key="$attrs.id"
      v-slot="{ open }"
      :multiple="props.multiple"
      :model-value="props.multiple ? selections : props.modelValue"
      as="div"
      @update:model-value="update"
    >
      <ComboboxLabel v-if="props.titleLabel" class="ds-field-label mb-2 block">{{ props.titleLabel }}<span v-if="$attrs.required" class="ds-field-required" aria-hidden="true"> *</span></ComboboxLabel>
      <ComboboxLabel v-else-if="props.inputLabel" class="sr-only">{{ props.inputLabel }}</ComboboxLabel>
      <div class="relative">
        <div class="ds-combobox-control flex flex-wrap items-center gap-x-2 pl-3 pr-10 text-left"
          ref="control"
          :data-invalid="invalid" :data-disabled="props.disableInput">
          <span v-for="(option, index) in chips" :key="option.value" class="ds-chip">
            <span class="min-w-0 wrap-anywhere">{{ option.label }}</span>
            <button type="button" class="grid size-8 shrink-0 place-items-center" :disabled="props.disableInput"
              :aria-label="'Remover ' + option.label" @mousedown.prevent @click="remove(index)">
              <X class="size-4" aria-hidden="true" />
            </button>
          </span>
          <button v-if="concealed" type="button" class="ds-link min-h-9 text-sm" :disabled="props.disableInput"
            :aria-expanded="expanded" @mousedown.prevent @click="expanded = !expanded">
            {{ expanded ? 'Mostrar menos' : 'Ver mais ' + concealed }}
          </button>
          <div class="grid min-w-0 flex-1 basis-24 grid-cols-[minmax(0,1fr)] items-center"
            :class="{ 'pr-10': busy || (!props.multiple && props.modelValue) }">
            <ComboboxInput
              ref="input"
              :id="$attrs.id"
              :aria-label="$attrs['aria-label'] || fieldName"
              :aria-labelledby="$attrs['aria-labelledby'] || undefined"
              :aria-describedby="$attrs['aria-describedby'] || (props.error ? errorId : undefined)"
              :aria-invalid="invalid"
              :aria-busy="busy"
              :aria-required="$attrs.required || undefined"
              class="peer col-start-1 row-start-1 w-full min-w-0 text-ellipsis border-0 bg-transparent p-0 text-sm text-[var(--pl-fg)] placeholder:text-[var(--pl-muted)] focus:ring-0"
              :class="{ 'opacity-0 focus:opacity-100': !props.multiple && props.modelValue?.label }"
              :display-value="option => props.multiple ? '' : option?.label ?? ''"
              :placeholder="selections.length ? '' : props.placeholder"
              :title="props.multiple ? undefined : props.modelValue?.label"
              @focus="!busy && refresh++"
              @click="!open && disclosure?.$el.click()"
              @change="query = $event.target.value"
            />
            <span v-if="!props.multiple && props.modelValue?.label" aria-hidden="true"
              class="ds-combobox-value pointer-events-none col-start-1 row-start-1 min-w-0 wrap-anywhere py-2 text-sm peer-focus:invisible">
              {{ props.modelValue.label }}
            </span>
          </div>
          <button v-if="!props.multiple && props.modelValue && !busy" type="button"
            class="absolute inset-y-0 right-10 flex w-10 items-center justify-center text-[var(--pl-muted)]"
            :aria-label="'Limpar ' + fieldName" :disabled="props.disableInput" @mousedown.prevent @click="clear">
            <X class="size-4" aria-hidden="true" />
          </button>
          <LoaderCircle v-if="busy" class="pointer-events-none absolute right-12 size-4 animate-spin text-[var(--pl-accent-text)]" aria-hidden="true" />
          <ComboboxButton ref="disclosure" :aria-label="'Mostrar opções de ' + fieldName"
            class="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-[var(--pl-muted)]">
            <ChevronsUpDown class="size-4" aria-hidden="true" />
          </ComboboxButton>
        </div>
        <ComboboxOptions v-if="open" class="ds-floating-panel ds-field-options" v-field-options="control" @vue:unmounted="query = ''">
          <li v-if="loadFailed" class="p-3 text-sm text-[var(--pl-bad)]" role="alert">
            Não foi possível obter as opções. Volte a pesquisar.
          </li>
          <li v-else-if="busy || !filteredOptions.length" class="p-3 text-sm text-[var(--pl-muted)]" role="status">
            {{ busy ? (loadingLabel || $t('gestlab.general.buttons.searching')) : (noResultsLabel || $t('gestlab.general.messages.no_items')) }}
          </li>
          <template v-else>
            <ComboboxOption v-for="option in filteredOptions" :key="option.value" v-slot="{ selected, active }"
              as="template" :value="option" :disabled="Boolean(option.disabled)">
              <li class="ds-option" :class="{ 'ds-option-active': active, 'font-medium': selected }">
                <span class="min-w-0 flex-1 wrap-anywhere">
                  {{ option.label }}
                  <span v-if="option.optionDetail" class="mt-1 block text-xs leading-5">{{ option.optionDetail }}</span>
                </span>
                <Check v-if="selected" class="ds-option-check size-4" aria-hidden="true" />
              </li>
            </ComboboxOption>
          </template>
        </ComboboxOptions>
      </div>
    </Combobox>
    <p v-if="props.error" :id="errorId" class="ds-field-error mt-2" role="alert">{{ props.error }}</p>
  </div>
</template>
