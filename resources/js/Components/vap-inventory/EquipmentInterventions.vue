<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { maintenanceRows } from '@/Support/equipment.mjs'
import StatusChip from '@/Components/plano/StatusChip.vue'

const props = defineProps({ record: { type: Object, required: true } })
defineEmits(['work'])
const active = computed(() => !['retired', 'calibrating'].includes(props.record.status.key))
const limit = ref(8)
const rows = computed(() => maintenanceRows(props.record))
const open = computed(() => rows.value.filter(task => !task.is_executed).length)
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="instrument-jobs">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 id="instrument-jobs" class="pl-k">Manutenção e calibração</h2>
      <button v-if="record.can.plan && active" type="button" class="ds-table-action" @click="$emit('work', 'plan')"><Plus aria-hidden="true" /> Planear intervenção</button>
    </header>
    <p v-if="!record.can.tasks" class="p-5 text-sm pl-muted">A consulta das intervenções requer acesso às tarefas de manutenção.</p>
    <div v-else-if="!rows.length" class="grid gap-1 p-5 text-sm">
      <strong>Sem intervenções registadas</strong>
      <p class="pl-muted">{{ record.can.plan && active ? 'Escolha o tipo de trabalho e a data prevista. O planeamento mantém a disponibilidade actual.' : 'As intervenções deste equipamento ficam reunidas aqui.' }}</p>
    </div>
    <ol v-else>
      <li v-for="(task, index) in rows.slice(0, limit)" :key="task.id" class="grid gap-3 border-b border-[var(--pl-line)] p-5 text-sm last:border-b-0">
        <p v-if="index === open && open" class="pl-k">Concluídas</p>
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div class="grid min-w-0 gap-1">
            <Link :href="route('vap-maintenance.tasks.show', task.id)" class="ds-link justify-self-start wrap-anywhere">{{ task.name }}</Link>
            <p class="pl-muted wrap-anywhere">{{ task.number }} · {{ task.category }}<template v-if="task.supplier"> · {{ task.supplier }}</template></p>
          </div>
          <div class="flex items-center gap-2">
            <span class="pl-num">{{ formatDate(task.is_executed ? task.performed_on : task.due_date) }}</span>
            <StatusChip v-if="task.is_executed" :tone="task.calibration_status === 'rejected' ? 'bad' : task.calibration && task.calibration_status !== 'approved' ? 'wait' : 'ok'">
              {{ !task.calibration ? 'Concluída' : task.calibration_status === 'rejected' ? 'Reprovada' : task.calibration_status === 'approved' ? 'Aprovada' : 'Sem aprovação' }}
            </StatusChip>
            <StatusChip v-else-if="task.id === record.active_task_id" tone="run">Em curso</StatusChip>
            <StatusChip v-else :tone="task.late ? 'bad' : 'neutral'">{{ task.late ? 'Em atraso' : 'Planeada' }}</StatusChip>
          </div>
        </div>
        <p v-if="task.result" class="line-clamp-3 whitespace-pre-line wrap-anywhere">{{ task.result }}</p>
        <p v-else-if="task.description" class="line-clamp-3 whitespace-pre-line wrap-anywhere">{{ task.description }}</p>
        <div v-if="active && !task.is_executed && record.can.service && (!record.active_task_id || task.id === record.active_task_id)" class="flex flex-wrap gap-3">
          <button v-if="!record.active_task_id" type="button" class="ds-table-action" @click="$emit('work', 'start', task)">Iniciar manutenção</button>
          <button type="button" class="ds-table-action" @click="$emit('work', 'complete', task)">Registar execução</button>
        </div>
        <button v-if="active && !record.active_task_id && task.id === record.pending_calibration_id && record.can.service" type="button" class="ds-table-action justify-self-start" @click="$emit('work', 'assess', task)">Decidir calibração</button>
        <button v-if="active && task.can_repeat && record.can.plan" type="button" class="ds-table-action justify-self-start" @click="$emit('work', 'plan', task)">
          Planear próxima · {{ formatDate(task.due_date) }}
        </button>
      </li>
    </ol>
    <button v-if="rows.length > limit" type="button" class="ds-table-action m-4" @click="limit += 12">Mostrar mais intervenções</button>
  </section>
</template>
