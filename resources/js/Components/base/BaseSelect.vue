<template>
  <Listbox
    as="div"
    :model-value="selectedOptions"
    :disabled="disabled"
    :multiple="multiple"
    class="ds-field-group min-w-0"
    @update:model-value="updateValue"
  >
    <ListboxLabel v-if="label" :for="controlId" class="ds-field-label">
      {{ label }}
      <span v-if="required" class="ds-field-required" aria-hidden="true">*</span>
    </ListboxLabel>

    <div class="relative min-w-0">
      <ListboxButton
        ref="control"
        v-bind="controlAttrs"
        :id="controlId"
        class="ds-combobox-control group flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm focus:outline-none"
        :class="attrs.class"
        :data-invalid="invalid"
        :data-disabled="disabled"
        :aria-invalid="invalid"
        :aria-describedby="[attrs['aria-describedby'], describedBy].filter(Boolean).join(' ') || undefined"
      >
        <span class="block min-w-0 flex-1 wrap-anywhere whitespace-normal py-2" :class="hasSelection ? 'text-[var(--ds-text)]' : 'text-[var(--ds-text-soft)]'">
          {{ selectionLabel }}
        </span>
        <ChevronUpDownIcon class="h-4 w-4 shrink-0 text-[var(--ds-text-soft)] transition group-hover:text-[var(--ds-text-muted)]" aria-hidden="true" />
      </ListboxButton>

      <ListboxOptions v-field-options="control" class="ds-floating-panel ds-field-options">
        <li v-if="!normalizedOptions.length" class="px-3 py-3 text-sm text-[var(--ds-text-soft)]">
          {{ emptyText }}
        </li>
        <ListboxOption
          v-for="option in normalizedOptions"
          :key="option.key"
          v-slot="{ active, selected }"
          as="template"
          :value="option"
          :disabled="option.disabled"
        >
          <li
            class="ds-option ds-option-compact"
            :class="[
              active ? 'ds-option-active' : '',
              option.disabled ? 'cursor-not-allowed opacity-50' : '',
            ]"
          >
            <span class="block min-w-0 flex-1 wrap-anywhere whitespace-normal py-2" :class="selected ? 'font-medium' : ''">
              {{ option.label }}
            </span>
            <CheckIcon v-if="selected" class="h-4 w-4 shrink-0 text-[rgb(var(--primary-700-rgb))]" aria-hidden="true" />
          </li>
        </ListboxOption>
      </ListboxOptions>
    </div>

    <input
      v-if="attrs.name && !multiple"
      :name="attrs.name"
      :value="modelValue ?? ''"
      :required="required"
      :disabled="disabled"
      type="hidden"
    />
    <p v-if="hint && !error" :id="hintId" class="ds-field-hint">{{ hint }}</p>
    <p v-if="error" :id="errorId" class="ds-field-error" role="alert">{{ error }}</p>
  </Listbox>
</template>

<script setup>
import { Check as CheckIcon, ChevronsUpDown as ChevronUpDownIcon } from '@lucide/vue'
import { Listbox, ListboxButton, ListboxLabel, ListboxOption, ListboxOptions } from '@headlessui/vue'
import { computed, ref, useAttrs, useId, useSlots } from 'vue'
import { vFieldOptions } from '@/Support/fieldOptions'

defineOptions({
  inheritAttrs: false,
})

const attrs = useAttrs()
const slots = useSlots()
const generatedId = useId()
const control = ref(null)

const props = defineProps({
  modelValue: {
    type: [Array, Object, String, Number, Boolean],
    default: '',
  },
  options: {
    type: Array,
    default: () => [],
  },
  label: {
    type: String,
    default: '',
  },
  placeholder: {
    type: String,
    default: 'Seleccione uma opção',
  },
  emptyText: {
    type: String,
    default: 'Sem opções disponíveis',
  },
  error: {
    type: String,
    default: '',
  },
  hint: {
    type: String,
    default: '',
  },
  required: {
    type: Boolean,
    default: false,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  multiple: {
    type: Boolean,
    default: false,
  },
  modelModifiers: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['update:modelValue', 'change'])

const controlId = computed(() => attrs.id || attrs.name || `field-${generatedId}`)
const hintId = computed(() => `${controlId.value}-hint`)
const errorId = computed(() => `${controlId.value}-error`)
const invalid = computed(() => Boolean(props.error) || String(attrs['aria-invalid']) === 'true')
const describedBy = computed(() => props.error ? errorId.value : (props.hint ? hintId.value : undefined))
const controlAttrs = computed(() => {
  const { class: classes, id, name, 'aria-label': label, 'aria-labelledby': labelledBy, ...control } = attrs
  if (labelledBy) {
    control['aria-labelledby'] = `${labelledBy} ${controlId.value}`
  } else if (label && !props.label) {
    control['aria-label'] = `${label} · ${selectionLabel.value}`
  }
  return control
})

const normalizedOptions = computed(() => {
  if (!props.options.length) {
    return extractOptions(slots.default?.() ?? [])
  }

  return props.options.map((option, index) => {
    if (option && typeof option === 'object' && Object.prototype.hasOwnProperty.call(option, 'value')) {
      return {
        key: option.key ?? `${String(option.value)}-${index}`,
        value: option.value,
        label: String(option.label ?? option.value ?? ''),
        disabled: Boolean(option.disabled),
      }
    }

    return {
      key: `${String(option)}-${index}`,
      value: option,
      label: String(option ?? ''),
      disabled: false,
    }
  })
})

const selectedOptions = computed(() => {
  if (props.multiple) {
    const values = Array.isArray(props.modelValue) ? props.modelValue : []

    return normalizedOptions.value.filter((option) => values.some((value) => valuesMatch(option.value, value)))
  }

  return normalizedOptions.value.find((option) => valuesMatch(option.value, props.modelValue)) ?? null
})

const hasSelection = computed(() => props.multiple ? selectedOptions.value.length > 0 : selectedOptions.value !== null)
const selectionLabel = computed(() => {
  if (props.multiple && selectedOptions.value.length) {
    return selectedOptions.value.map((option) => option.label).join(', ')
  }

  return selectedOptions.value?.label || props.placeholder
})

function extractOptions(nodes, groupDisabled = false) {
  return nodes.flatMap((node, index) => {
    if (!node) {
      return []
    }

    const disabled = groupDisabled || node.props?.disabled === '' || Boolean(node.props?.disabled)
    if (node.type !== 'option') {
      return Array.isArray(node.children) ? extractOptions(node.children, disabled) : []
    }

    const label = vnodeText(node.children)
    const value = Object.hasOwn(node.props ?? {}, 'value') ? node.props.value : label

    return [{
      key: node.key ?? `${String(value)}-${index}`,
      value,
      label,
      disabled,
    }]
  })
}

function vnodeText(children) {
  if (typeof children === 'string' || typeof children === 'number') {
    return String(children).trim()
  }

  if (!Array.isArray(children)) {
    return ''
  }

  return children.map((child) => {
    if (typeof child === 'string' || typeof child === 'number') {
      return String(child)
    }

    return vnodeText(child?.children)
  }).join('').trim()
}

function valuesMatch(optionValue, modelValue) {
  if (Object.is(optionValue, modelValue)) {
    return true
  }

  if (optionValue === null || optionValue === undefined || modelValue === null || modelValue === undefined) {
    return false
  }

  return typeof optionValue !== 'object' && typeof modelValue !== 'object' && String(optionValue) === String(modelValue)
}

function normalizeValue(value) {
  if (!props.modelModifiers.number || value === '' || value === null) {
    return value
  }

  const numberValue = Number(value)

  return Number.isNaN(numberValue) ? value : numberValue
}

function updateValue(selection) {
  const value = props.multiple
    ? selection.map((option) => normalizeValue(option.value))
    : normalizeValue(selection ? selection.value : '')

  emit('update:modelValue', value)
  emit('change', { target: { value } })
}
</script>
