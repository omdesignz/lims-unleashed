<script setup>
import { computed, nextTick, ref, useAttrs, useId, watch } from 'vue'
import { CalendarDays, ChevronLeft, ChevronRight, Clock, X } from '@lucide/vue'
import { laboratoryDate, laboratoryInstant, laboratoryTimeZone, shiftCalendarDay } from '@/Utils/presentation.mjs'

defineOptions({ inheritAttrs: false })
const props = defineProps({
  modelValue: [String, Date],
  type: { type: String, default: 'date', validator: value => ['date', 'datetime-local', 'time'].includes(value) },
  label: String,
  placeholder: String,
  hint: String,
  error: String,
  required: Boolean,
  disabled: Boolean,
  clearable: { type: Boolean, default: true },
  min: [String, Date],
  max: [String, Date],
  locale: { type: String, default: 'pt-AO' },
})
const emit = defineEmits(['update:modelValue', 'change'])
const attrs = useAttrs()
const id = useId()
const controlId = computed(() => attrs.id || attrs.name || `date-${id}`)
const withTime = computed(() => props.type === 'datetime-local')
const mask = computed(() => withTime.value ? 'dd/mm/aaaa hh:mm' : 'dd/mm/aaaa')
const input = ref(null)
const draft = ref(null)
const invalid = ref('')
const problem = computed(() => invalid.value || props.error)
const describedBy = computed(() => [
  attrs['aria-describedby'],
  problem.value ? `${id}-error` : (props.hint && `${id}-hint`),
].filter(Boolean).join(' ') || undefined)
const selected = computed(() => laboratoryDate(props.modelValue, withTime.value))
const display = computed(() => {
  if (draft.value !== null) return draft.value
  if (!selected.value) return ''
  const [day, clock] = selected.value.split('T')
  return day.split('-').reverse().join('/') + (clock ? ' ' + clock : '')
})

function resetDraft() {
  draft.value = null
  invalid.value = ''
  input.value?.setCustomValidity('')
}

watch(() => props.modelValue, resetDraft)

function commit(value) {
  resetDraft()
  emit('update:modelValue', value)
  emit('change', value)
}

const first = computed(() => laboratoryDate(props.min) || '0001-01-01')
const last = computed(() => laboratoryDate(props.max) || '9999-12-31')
const earliest = computed(() => withTime.value && (props.min instanceof Date || props.min?.length > 10)
  ? laboratoryDate(props.min, true) : first.value)
const latest = computed(() => withTime.value && (props.max instanceof Date || props.max?.length > 10)
  ? laboratoryDate(props.max, true) : last.value + 'T23:59')

function commitDraft() {
  if (draft.value === null) return
  const text = draft.value.trim()
  if (!text) return commit('')
  const parts = /^(\d{2})\/(\d{2})\/(\d{4})(?: (\d{2}:\d{2}))?$/.exec(text)
  const value = parts && Boolean(parts[4]) === withTime.value
    ? `${parts[3]}-${parts[2]}-${parts[1]}${withTime.value ? 'T' + parts[4] : ''}` : ''
  if (!laboratoryInstant(value)) invalid.value = `Indique uma data válida no formato ${mask.value}.`
  else if (value < earliest.value || value > latest.value) invalid.value = 'A data está fora do intervalo permitido.'
  else return commit(value)
  input.value.setCustomValidity(invalid.value)
}

const dialog = ref(null)
const cursor = ref('')
const today = ref('')
const clock = ref(['00', '00'])
const minutes = computed(() => Array.from({ length: 60 }, (_, minute) => String(minute).padStart(2, '0')))
const choice = computed(() => withTime.value ? `${cursor.value}T${clock.value.join(':')}` : cursor.value)
const month = computed(() => cursor.value.slice(0, 7))
const heading = computed(() => new Intl.DateTimeFormat(props.locale, {
  month: 'long', year: 'numeric', timeZone: laboratoryTimeZone,
}).format(new Date(cursor.value)))
const dayName = computed(() => new Intl.DateTimeFormat(props.locale, {
  dateStyle: 'full', timeZone: laboratoryTimeZone,
}))
const weeks = computed(() => {
  const start = month.value + '-01'
  const offset = (new Date(start).getUTCDay() + 6) % 7
  return Array.from({ length: 6 }, (_, week) => Array.from({ length: 7 }, (_, day) => {
    const date = shiftCalendarDay(start, week * 7 + day - offset)
    return date.startsWith(month.value) && Number(date.slice(-2)) === week * 7 + day - offset + 1 ? date : ''
  }))
})

async function move(day, focus = true) {
  cursor.value = day < first.value ? first.value : day > last.value ? last.value : day
  if (!focus) return
  await nextTick()
  dialog.value?.querySelector('[tabindex="0"]')?.focus({ preventScroll: true })
}

async function openCalendar() {
  if (props.disabled) return
  const now = laboratoryDate(new Date(), true)
  today.value = now.slice(0, 10)
  clock.value = (selected.value.slice(11) || now.slice(11)).split(':')
  await move(selected.value.slice(0, 10) || today.value, false)
  dialog.value.showModal()
  await move(cursor.value)
}

function choose(day) {
  cursor.value = day
  if (choice.value < earliest.value || choice.value > latest.value) return
  commit(choice.value)
  dialog.value.close()
}

function navigate(event) {
  const weekday = (new Date(cursor.value).getUTCDay() + 6) % 7
  const days = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -weekday, End: 6 - weekday }
  const months = { PageUp: -1, PageDown: 1 }
  if (!Object.hasOwn(days, event.key) && !Object.hasOwn(months, event.key)) return
  event.preventDefault()
  move(shiftCalendarDay(cursor.value, days[event.key] || 0, (months[event.key] || 0) * (event.shiftKey ? 12 : 1)))
}
</script>

<template>
  <BaseInput
    v-if="type === 'time'" v-bind="attrs" :id="controlId" type="time"
    :model-value="modelValue instanceof Date ? laboratoryDate(modelValue, true).slice(11) : modelValue"
    :label="label" :error="error" :hint="hint" :required="required"
    :disabled="disabled" :min="min" :max="max" @update:model-value="commit"
  />
  <div v-else class="ds-field-group">
    <label v-if="label" :for="controlId" class="ds-field-label">
      {{ label }} <span v-if="required" class="ds-field-required" aria-hidden="true">*</span>
    </label>
    <div class="relative">
      <input
        v-bind="attrs" :id="controlId" ref="input" type="text" :value="display" :placeholder="placeholder || mask"
        :disabled="disabled" :required="required" :aria-invalid="Boolean(problem)" :aria-describedby="describedBy"
        aria-keyshortcuts="Alt+ArrowDown" autocomplete="off" class="ds-field pl-10 pr-10 tabular-nums"
        @input="draft = $event.target.value" @blur="commitDraft"
        @keydown.enter.prevent="$event.target.blur()" @keydown.esc="resetDraft" @keydown.alt.down.prevent="openCalendar"
      />
      <button type="button" class="ds-date-time-clear ds-calendar-trigger" aria-haspopup="dialog"
        :aria-label="`Abrir calendário · ${label || attrs['aria-label'] || placeholder || 'Data'}`"
        :disabled="disabled" @click="openCalendar">
        <component :is="withTime ? Clock : CalendarDays" class="size-4" aria-hidden="true" />
      </button>
      <button v-if="clearable && display && !disabled" type="button" class="ds-date-time-clear"
        :aria-label="`Limpar ${label || attrs['aria-label'] || placeholder || 'data'}`" @click="commit(''); input.focus()">
        <X class="size-4" aria-hidden="true" />
      </button>
    </div>
    <p v-if="hint && !problem" :id="`${id}-hint`" class="ds-field-hint">{{ hint }}</p>
    <p v-if="problem" :id="`${id}-error`" class="ds-field-error" role="alert">{{ problem }}</p>

    <dialog ref="dialog" class="ds-calendar" :aria-labelledby="`${id}-title`" closedby="any"
      @close="cursor = ''" @keydown.esc.stop.prevent="dialog.close()">
      <div v-if="cursor" class="grid gap-4">
        <header class="flex items-center justify-between gap-2">
          <h2 :id="`${id}-title`" class="font-semibold wrap-anywhere">{{ label || attrs['aria-label'] || 'Escolher data' }}</h2>
          <button type="button" class="ds-icon-button" aria-label="Fechar calendário" @click="dialog.close()"><X class="size-4" aria-hidden="true" /></button>
        </header>
        <div class="flex items-center justify-between gap-2">
          <button type="button" class="ds-icon-button" aria-label="Mês anterior" :disabled="month <= first.slice(0, 7)" @click="move(shiftCalendarDay(cursor, 0, -1), false)">
            <ChevronLeft class="size-5" aria-hidden="true" />
          </button>
          <p :id="`${id}-month`" aria-live="polite" class="text-base font-bold first-letter:uppercase">{{ heading }}</p>
          <button type="button" class="ds-icon-button" aria-label="Mês seguinte" :disabled="month >= last.slice(0, 7)" @click="move(shiftCalendarDay(cursor, 0, 1), false)">
            <ChevronRight class="size-5" aria-hidden="true" />
          </button>
        </div>
        <div role="grid" :aria-labelledby="`${id}-month`" @keydown="navigate" @keydown.enter.prevent="choose(cursor)">
          <div role="row">
            <div role="columnheader" v-for="day in ['Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado', 'Domingo']" :key="day">
              <abbr :title="day">{{ day.slice(0, 3) }}</abbr>
            </div>
          </div>
          <div role="row" v-for="(week, row) in weeks" :key="row">
            <div role="gridcell" v-for="(day, column) in week" :key="column" :aria-selected="day ? day === cursor : undefined">
              <button v-if="day" type="button" :disabled="day < first || day > last" :aria-label="dayName.format(new Date(day))"
                :aria-current="day === today ? 'date' : undefined" :tabindex="day === cursor ? 0 : -1"
                @click="withTime ? move(day) : choose(day)">
                {{ Number(day.slice(-2)) }}
              </button>
            </div>
          </div>
        </div>
        <div v-if="withTime" class="flex items-center justify-between gap-2 text-sm font-medium">
          Hora de Luanda
          <div class="flex items-center gap-1 tabular-nums">
            <div class="w-20"><BaseSelect v-model="clock[0]" aria-label="Horas" :options="minutes.slice(0, 24)" /></div>
            <span aria-hidden="true">:</span>
            <div class="w-20"><BaseSelect v-model="clock[1]" aria-label="Minutos" :options="minutes" /></div>
          </div>
        </div>
        <p v-if="withTime && (choice < earliest || choice > latest)" class="ds-field-error" role="alert">Indique uma hora dentro do intervalo permitido.</p>
        <footer class="flex justify-between gap-2">
          <button class="ds-button ds-button-secondary" type="button" :disabled="today < first || today > last" @click="move(today)">Hoje</button>
          <button class="ds-button ds-button-primary" type="button" :disabled="choice < earliest || choice > latest" @click="choose(cursor)">Aplicar</button>
        </footer>
      </div>
    </dialog>
  </div>
</template>
