<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import SlideOver from '@/Components/slide-over.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { plannedRound, planTones, roundLabels, scoring } from '@/Utils/proficiencyRound.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

/** What a round is, who runs it and by when. Its results are written on its own page. */
const props = defineProps({
  round: { type: Object, default: null },
  // Active lines of the participation plan, and the ones already chosen for a new round.
  plan: { type: Array, default: () => [] },
  chosen: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  laboratory: { type: String, default: '' },
})
const emit = defineEmits(['close'])
const fields = ['name', 'provider_name', 'organizer_name', 'round_reference', 'scheduled_at', 'enrollment_deadline_at', 'submission_deadline_at', 'closed_at', 'scope']
const form = useForm({
  ...Object.fromEntries(fields.map(key => [key, props.round?.[key] ?? ''])),
  scheme_type: props.round?.scheme_type ?? 'proficiency',
  role: props.round?.role ?? 'participant',
  scoring_method: props.round?.scoring_method ?? 'z',
  status: props.round?.status ?? 'planned',
  date: props.round?.date ?? laboratoryDate(new Date()),
  owner_id: props.round?.owner_id ?? '',
  ...(props.round ? { revision: props.round.revision } : { planned: [...props.chosen] }),
})
if (!props.round) form.transform(({ planned, ...data }) => ({ ...data, ...plannedRound(props.plan.filter(entry => planned.includes(entry.id)), props.laboratory, data.role) }))
const organises = computed(() => form.role === 'organizer')
// Whoever already follows the round stays on the list after leaving the team.
const people = computed(() => (props.round?.owner_id && !props.team.some(member => member.id === props.round.owner_id) ? [{ id: props.round.owner_id, name: props.round.owner }, ...props.team] : props.team))
const rosterErrors = computed(() => Object.keys(form.errors).filter(key => /^(parameters|participants)/.test(key)).map(key => form.errors[key]))
function submit() {
  const options = { preserveScroll: true, onSuccess: () => emit('close') }
  if (props.round) form.put(route('proficiency_tests.update', props.round.id), options)
  else form.post(route('proficiency_tests.store'), options)
}
const roles = [
  ['participant', 'Participamos', 'Recebemos a amostra e enviamos resultados ao provedor.'],
  ['organizer', 'Organizamos', 'Enviamos a amostra e tratamos os resultados de todos.'],
]
</script>

<template>
  <SlideOver :title="round ? 'Editar ronda' : 'Nova ronda'" :disabled="form.processing" @closed="$emit('close')">
    <template #content>
      <form id="programme-form" class="grid gap-8 px-6 py-5" @submit.prevent="submit">
        <p v-if="form.errors.revision || form.errors.request" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.revision || form.errors.request }}</p>
        <fieldset>
          <legend class="ds-field-label mb-2">Papel do laboratório</legend>
          <div class="pl-choices">
            <label v-for="[value, label, note] in roles" :key="value" class="pl-choice"><RadioInput v-model="form.role" name="round-role" :value="value" /><span><strong>{{ label }}</strong><small>{{ note }}</small></span></label>
          </div>
        </fieldset>
        <div class="pl-form-grid">
          <BaseInput v-model="form.name" class="pl-span-2" label="Programa" placeholder="Ex.: Metais em águas naturais, 2026-2" :error="form.errors.name" maxlength="255" required />
          <BaseInput v-model="form.round_reference" label="Referência da ronda" :error="form.errors.round_reference" maxlength="255" required />
          <BaseInput v-model="form.provider_name" label="Provedor" :error="form.errors.provider_name" maxlength="255" required />
          <BaseInput v-if="organises" v-model="form.organizer_name" label="Responsável pela organização" :error="form.errors.organizer_name" maxlength="255" />
          <BaseSelect v-model="form.scheme_type" label="Tipo" :error="form.errors.scheme_type">
            <option value="proficiency">Ensaio de proficiência</option>
            <option value="interlaboratory">Comparação interlaboratorial</option>
          </BaseSelect>
          <BaseSelect v-if="team.length" v-model="form.owner_id" label="Responsável pela ronda" :error="form.errors.owner_id">
            <option value="">Por atribuir</option>
            <option v-for="member in people" :key="member.id" :value="member.id">{{ member.name }}</option>
          </BaseSelect>
          <BaseSelect v-if="!round" v-model="form.status" label="Etapa" :error="form.errors.status">
            <option v-for="status in ['planned', 'in_progress', 'completed', 'reviewed', 'closed']" :key="status" :value="status">{{ roundLabels[status] }}</option>
          </BaseSelect>
        </div>
        <fieldset v-if="!round && plan.length" class="grid gap-2">
          <legend class="ds-field-label mb-2">Parâmetros do plano nesta ronda</legend>
          <ul class="max-h-64 divide-y divide-[var(--pl-line)] overflow-y-auto border border-[var(--pl-line)] text-sm">
            <li v-for="entry in plan" :key="entry.id">
              <label class="flex cursor-pointer items-center gap-3 px-3 py-2">
                <CheckboxInput v-model="form.planned" :value="entry.id" class="shrink-0" />
                <span class="min-w-0 flex-1 wrap-anywhere">{{ entry.label }}</span>
                <StatusChip :tone="planTones[entry.state]">{{ entry.state_label }}</StatusChip>
              </label>
            </li>
          </ul>
          <p class="ds-field-hint">Podem juntar-se outros parâmetros na página da ronda.</p>
          <p v-if="rosterErrors.length" role="alert" class="ds-field-error">{{ rosterErrors[0] }}</p>
        </fieldset>
        <div class="pl-form-grid">
          <BaseInput v-model="form.date" type="date" label="Data da ronda" :error="form.errors.date" required />
          <BaseInput v-model="form.enrollment_deadline_at" type="date" label="Inscrição até" :error="form.errors.enrollment_deadline_at" />
          <BaseInput v-model="form.scheduled_at" type="date" label="Chegada da amostra" :error="form.errors.scheduled_at" />
          <BaseInput v-model="form.submission_deadline_at" type="date" label="Enviar resultados até" :error="form.errors.submission_deadline_at" />
          <BaseInput v-if="!round && form.status === 'closed'" v-model="form.closed_at" type="date" label="Fechada em" :error="form.errors.closed_at" />
        </div>
        <div class="grid gap-2">
          <BaseSelect v-model="form.scoring_method" label="Pontuação usada pelo provedor" :error="form.errors.scoring_method">
            <option v-for="(rule, key) in scoring" :key="key" :value="key">{{ rule.symbol }}</option>
          </BaseSelect>
          <p class="ds-field-hint">{{ scoring[form.scoring_method].note }}</p>
        </div>
        <BaseTextarea v-model="form.scope" label="Âmbito" :rows="2" :error="form.errors.scope" maxlength="500" placeholder="Matriz, parâmetros, gama." />
        <p v-if="form.errors.corrective_actions" role="alert" class="ds-field-error">{{ form.errors.corrective_actions }}</p>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">Cancelar</button>
        <button type="submit" form="programme-form" class="ds-button ds-button-primary" :disabled="form.processing">{{ round ? 'Guardar' : 'Criar ronda' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
