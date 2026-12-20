<script setup>
import { nextTick, ref } from 'vue'
import { Plus, Trash2 } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { editRoster, roundLabels } from '@/Utils/proficiencyRound.mjs'

const props = defineProps({
  form: { type: Object, required: true },
  canEdit: { type: Boolean, default: true },
})

const removal = ref(null)
const statuses = ['pending', 'enrolled', 'submitted', 'reviewed', 'requires_action'].map(value => ({ value, label: roundLabels[value] }))

// Only one row can be this laboratory.
function own(index, chosen) {
  props.form.participants.forEach((person, position) => { person.own = chosen && position === index })
}

async function change(type, index) {
  if (!props.canEdit || props.form.processing || props.form.conflict) return
  editRoster(props.form, type, index)
  removal.value = null
  const errors = Object.keys(props.form.errors).filter(key => key.startsWith(type) || key.startsWith('participant_results'))
  if (errors.length) props.form.clearErrors(...errors)
  await nextTick()
  const last = props.form[type].length - 1
  const target = last < 0 ? `add-${type}` : `${type}-${Math.min(index ?? last, last)}`
  document.getElementById(target)?.focus()
}
</script>

<template>
  <div class="grid items-start gap-4 lg:grid-cols-2">
    <p v-if="form.conflict" role="alert" class="ds-field-error lg:col-span-2">
      Há resultados repetidos para o mesmo participante e parâmetro. Peça a revisão do histórico antes de editar.
    </p>
    <section v-for="type in ['participants', 'parameters']" :key="type" class="ds-panel min-w-0">
      <header class="flex flex-wrap items-center justify-between gap-3 p-4">
        <h2 class="text-base font-semibold">{{ type === 'participants' ? 'Participantes' : 'Parâmetros' }}
          <span class="pl-muted ml-1 tabular-nums">{{ form[type].length }}</span>
        </h2>
        <button v-if="canEdit" :id="`add-${type}`" type="button" class="ds-button ds-button-secondary"
          :disabled="form.conflict" @click="change(type)">
          <Plus class="size-4" aria-hidden="true" />
          {{ type === 'participants' ? 'Adicionar participante' : 'Adicionar parâmetro' }}
        </button>
      </header>
      <p v-if="!form[type].length" class="pl-muted px-4 pb-5 text-sm">
        {{ type === 'participants' ? 'Sem participantes inscritos.' : 'Sem parâmetros registados.' }}
      </p>
      <fieldset v-for="(row, index) in form[type]" :key="index" class="grid min-w-0 gap-3 border-t border-[var(--pl-line)] p-4 sm:grid-cols-2">
        <legend class="sr-only">{{ type === 'participants' ? 'Participante' : 'Parâmetro' }} {{ index + 1 }}</legend>
        <BaseInput :id="`${type}-${index}`" v-model="row.code" label="Código" maxlength="100" :error="form.errors[`${type}.${index}.code`]" />
        <BaseInput v-model="row.name" :label="type === 'participants' ? 'Laboratório ou participante' : 'Nome do parâmetro'"
          maxlength="255" :error="form.errors[`${type}.${index}.name`]" />
        <template v-if="type === 'participants'">
          <BaseSelect v-model="row.status" label="Estado" :options="statuses" :error="form.errors[`participants.${index}.status`]" :disabled="!canEdit" />
          <BaseInput v-model="row.contact" label="Contacto" maxlength="255" :error="form.errors[`participants.${index}.contact`]" />
        </template>
        <template v-else>
          <BaseInput v-model="row.unit" label="Unidade" maxlength="100" :error="form.errors[`parameters.${index}.unit`]" />
          <BaseInput v-model="row.assigned_value" type="number" step="any" label="Valor atribuído" :error="form.errors[`parameters.${index}.assigned_value`]" />
        </template>
        <label v-if="type === 'participants'" class="flex items-center gap-2 text-sm">
          <CheckboxInput :checked="Boolean(row.own)" :disabled="!canEdit" @change="own(index, $event.target.checked)" /> É este laboratório
        </label>
        <button v-if="canEdit" type="button" class="ds-button ds-button-ghost justify-self-end"
          :aria-label="`Remover ${type === 'participants' ? 'participante' : 'parâmetro'} ${index + 1}`"
          @click="removal = { type, index, name: row.name || row.code || 'esta linha' }">
          <Trash2 class="size-4" aria-hidden="true" /> Remover
        </button>
      </fieldset>
    </section>
    <ConfirmDialog v-if="removal" title="Remover da ronda?" variant="danger" confirm="Remover"
      :description="`Ao guardar, também serão removidos os resultados associados a ${removal.name}.`"
      @canceled="removal = null" @confirmed="change(removal.type, removal.index)" />
  </div>
</template>
