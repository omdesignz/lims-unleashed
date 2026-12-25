<script setup>
import { computed, onUnmounted, ref, useId } from 'vue'
import { Link, useForm, useHttp } from '@inertiajs/vue3'
import { Wrench } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import Combobox from '@/Components/combobox.vue'
import RadioInput from '@/Components/base/RadioInput.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ panel: { type: Object, default: null } })
const id = useId()
const showing = ref(false)
const source = ref(null)
const lookup = useHttp({})
const form = useForm({ choice: null, operation: 'link', reason: '', affected_from: '', link_id: null })
const withdrawing = computed(() => form.operation === 'withdraw')
const request = computed(() => form.operation === 'request')
const save = computed(() => withdrawing.value ? 'Retirar pedido' : request.value ? 'Suspender e pedir verificação' : 'Associar equipamento')
const option = record => ({ value: record.id, label: [record.code, record.name].filter(Boolean).join(' · '), optionDetail: record.label, record })
async function choices(term) {
  const rows = await lookup.get(route('vap-inventory.equipment.choices', { q: term }))
  return rows.map(option)
}
onUnmounted(() => lookup.cancel())
function open(link = null, suggestion = null) {
  const { source_type, source_id, source_revision, context_lab_id } = props.panel
  source.value = { source_type, source_id, source_revision, context_lab_id }
  form.defaults({ choice: link || suggestion ? option(link?.item || suggestion) : null, operation: link ? 'withdraw' : 'link', link_id: link?.id || null, reason: '', affected_from: '' })
  form.reset()
  form.clearErrors()
  showing.value = true
}
function submit() {
  const item = form.choice?.record
  if (!item) return form.setError('choice', 'Seleccione o equipamento.')
  if (request.value && item.retired) return form.setError('choice', 'O equipamento foi retirado de serviço.')
  form.transform(data => ({
    ...source.value, operation: data.operation, revision: item.revision, reason: data.reason,
    ...(withdrawing.value ? { link_id: data.link_id } : { affected_from: request.value ? data.affected_from : null }),
  })).post(route('vap-inventory.equipment.work', item.id), { preserveScroll: true, onSuccess: () => { showing.value = false } })
}
</script>

<template>
  <section v-if="panel && (panel.can_request || panel.links?.length || panel.blocked)" class="pl-panel min-w-0" :aria-labelledby="id">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 :id="id" class="pl-k">Equipamentos</h2>
      <button v-if="panel.can_request" type="button" class="ds-table-action" @click="open()"><Wrench aria-hidden="true" /> Associar equipamento</button>
    </header>
    <p v-if="panel.blocked" class="pl-banner pl-banner-warn mx-4 my-3 text-sm">Há equipamento por avaliar. A confirmação do seguimento fica pendente até haver uma decisão.</p>
    <div v-else-if="!panel.links?.length" class="grid gap-2 px-5 py-4 text-sm">
      <p class="pl-muted">Identifique o instrumento utilizado ou peça uma verificação antes de voltar a usá-lo.</p>
      <button v-for="suggestion in panel.suggested" :key="suggestion.id" type="button" class="ds-link justify-self-start text-left" @click="open(null, suggestion)">
        Usado na medição · {{ suggestion.code }} {{ suggestion.name }}
      </button>
    </div>
    <ul class="text-sm">
      <li v-for="row in panel.links" :key="row.id" class="grid gap-2 border-t border-[var(--pl-line)] px-5 py-4 wrap-anywhere">
        <div class="flex flex-wrap items-center gap-2">
          <Link v-if="!row.archived" :href="row.item.url" class="ds-link">{{ row.item.code }} {{ row.item.name }}</Link>
          <span v-else>{{ row.item.name }} · Arquivado</span>
          <StatusChip :tone="row.resolution ? 'neutral' : 'wait'">{{ row.resolution || 'Por verificar' }}</StatusChip>
        </div>
        <Link v-if="row.chart_url" :href="row.chart_url" class="ds-link justify-self-start">Pedido na carta de controlo</Link>
        <p>{{ row.reason }}</p>
        <p v-if="row.result_count" class="pl-muted">Resultados no período em avaliação · {{ row.result_count }}</p>
        <p v-if="row.resolved_at" class="pl-muted">{{ formatDate(row.resolved_at) }}<template v-if="row.conclusion && row.conclusion !== row.reason"> · {{ row.conclusion }}</template></p>
        <button v-if="row.can_withdraw" type="button" class="ds-table-action justify-self-start" @click="open(row)">Retirar pedido</button>
      </li>
    </ul>
    <FormPanel v-if="showing" :form="form" :title="withdrawing ? 'Retirar pedido de verificação' : 'Associar equipamento'" :save="save"
      :general="Object.keys(form.errors)" @submit="submit" @closed="showing = false">
      <template v-if="!withdrawing">
        <Combobox v-model="form.choice" :load-options="choices" title-label="Equipamento" placeholder="Procurar por nome, código ou série" required
          :has-error="form.errors.choice || false" @update:model-value="form.clearErrors('choice')" />
        <p v-if="form.choice" class="text-sm pl-muted">Estado actual · {{ form.choice.record.label }}</p>
        <fieldset class="pl-choices">
          <legend class="ds-field-label mb-2">Finalidade</legend>
          <label class="pl-choice">
            <RadioInput v-model="form.operation" name="equipment-purpose" value="link" />
            <span><strong>Registar utilização</strong><small>Associa a ficha sem alterar o estado de serviço.</small></span>
          </label>
          <label class="pl-choice">
            <RadioInput v-model="form.operation" name="equipment-purpose" value="request" />
            <span><strong>Suspender e pedir verificação</strong><small>Impede o uso em ensaios e aguarda uma decisão na ficha do equipamento.</small></span>
          </label>
        </fieldset>
        <BaseInput v-if="request" v-model="form.affected_from" type="date" label="Avaliar resultados desde" :error="form.errors.affected_from"
          hint="Sem data, o período começa na última verificação ou calibração disponível. Lotes de CQ afectados voltam a revisão." />
      </template>
      <p v-else class="pl-banner pl-banner-warn text-sm">{{ form.choice.label }} · A retirada do pedido mantém o histórico e não autoriza o uso do equipamento.</p>
      <BaseTextarea v-model="form.reason" :label="withdrawing ? 'Motivo da retirada' : request ? 'Desvio e verificação solicitada' : 'Como foi utilizado'" required :error="form.errors.reason" />
    </FormPanel>
  </section>
</template>
