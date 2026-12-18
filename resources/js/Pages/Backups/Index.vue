<script setup>
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatDate, laboratoryTimeZone } from '@/Utils/presentation.mjs'
import { router, useForm, usePoll } from '@inertiajs/vue3'
import { Archive, DatabaseBackup, Download, RefreshCw, ShieldCheck, Trash2, TriangleAlert } from '@lucide/vue'
import { computed, ref } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({ monitor: { type: Object, required: true }, canManage: Boolean })
const { decision, confirm: ask } = useConfirmation()
const form = useForm({ option: '' })
const creating = ref(false)
const updating = ref(false)
const stale = ref(false)
const clock = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, timeStyle: 'medium' })
const selected = computed(() => props.monitor.statuses.find(target =>
  target.name === props.monitor.name && target.disk === props.monitor.disk))
const busy = computed(() => form.processing || updating.value)
const options = [
  { id: '', title: 'Completa', detail: 'Base de dados e ficheiros' },
  { id: 'only-db', title: 'Apenas base de dados', detail: 'Registos sem os ficheiros associados' },
  { id: 'only-files', title: 'Apenas ficheiros', detail: 'Ficheiros sem os registos da base de dados' },
]

function interrupted() {
  stale.value = true
  return false
}

const refresh = {
  only: ['monitor', 'canManage'],
  onBefore: () => !busy.value && !decision.value && !creating.value,
  onStart: () => { updating.value = true },
  onSuccess: () => { stale.value = false },
  onNetworkError: interrupted,
  onHttpException: interrupted,
  onError: interrupted,
  onFinish: () => { updating.value = false },
}
usePoll(30000, refresh)

function selectDisk(disk) {
  router.get(route('systembackups.backups'), { disk }, { ...refresh, preserveState: true, preserveScroll: true })
}

const mutation = {
  preserveScroll: true,
  onSuccess: () => form.reset(),
  onNetworkError: interrupted,
  onHttpException: interrupted,
}

function queue() {
  creating.value = false
  form.post(route('systembackups.create'), mutation)
}

async function remove(file) {
  const { disk } = props.monitor
  if (!await ask({
    title: 'Eliminar esta cópia?',
    description: `A cópia ${file.path} será eliminada do destino ${disk}. Esta acção é irreversível.`,
    variant: 'danger', confirm: 'Eliminar cópia',
  })) return
  form.delete(route('systembackups.destroy', { disk, path: file.path }), mutation)
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Cópias de segurança" lede="Verifique os destinos e consulte os ficheiros disponíveis para restauro.">
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" :disabled="busy" @click="router.reload(refresh)">
          <RefreshCw aria-hidden="true" />Actualizar
        </button>
        <button v-if="canManage && monitor.disks.length" type="button" class="ds-button ds-button-primary"
          :disabled="busy || stale" @click="form.option = ''; creating = true">
          <DatabaseBackup aria-hidden="true" />Criar cópia
        </button>
      </template>
    </PageHeader>

    <p v-if="stale" role="alert" class="pl-banner pl-banner-bad">
      <TriangleAlert aria-hidden="true" />
      Não foi possível confirmar o estado das cópias. Actualize os dados antes de continuar.
    </p>
    <p v-if="form.hasErrors" role="alert" class="pl-banner pl-banner-bad">{{ Object.values(form.errors)[0] }}</p>

    <section class="space-y-3">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="targets" class="pl-d3">Destinos monitorizados</h2>
        <p class="pl-muted text-sm">Última consulta às <time class="pl-num" :datetime="monitor.checkedAt">{{ clock.format(new Date(monitor.checkedAt)) }}</time> · Luanda</p>
      </div>
      <div v-if="monitor.statuses.length" class="pl-panel" role="region" aria-labelledby="targets" tabindex="0">
        <DataTable aria-labelledby="targets">
          <thead><tr>
            <th scope="col">Destino</th><th scope="col">Estado</th><th scope="col">Última cópia</th>
            <th scope="col" class="text-right">Cópias</th><th scope="col" class="text-right">Espaço usado</th>
          </tr></thead>
          <tbody>
            <tr v-for="target in monitor.statuses" :key="target.name + '/' + target.disk">
              <td><strong class="block whitespace-normal wrap-anywhere">{{ target.name }}</strong><span class="pl-muted">{{ target.disk }}</span></td>
              <td>
                <StatusChip v-if="!target.reachable" tone="bad">Inacessível</StatusChip>
                <StatusChip v-else-if="!target.amount" tone="bad">Sem cópias</StatusChip>
                <StatusChip v-else-if="!target.healthy" tone="bad">Requer atenção</StatusChip>
                <StatusChip v-else tone="ok">Em dia</StatusChip>
              </td>
              <td>{{ target.reachable && target.amount ? target.newest : '—' }}</td>
              <td class="pl-num text-right">{{ target.reachable ? target.amount : '—' }}</td>
              <td class="pl-num text-right">{{ target.reachable ? target.usedStorage : '—' }}</td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <p v-else class="pl-banner">Nenhum destino monitorizado. Peça ao administrador que configure a monitorização.</p>
    </section>

    <section class="space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="archive" class="pl-d3">Cópias disponíveis</h2>
        <div v-if="monitor.disks.length > 1" class="w-full sm:w-64">
          <BaseSelect id="backup-disk" label="Destino" :options="monitor.disks" :model-value="monitor.disk"
            :disabled="busy" @update:model-value="selectDisk" />
        </div>
        <span v-else-if="monitor.disk" class="pl-muted">Destino · {{ monitor.disk }}</span>
      </div>
      <p v-if="!monitor.disk" class="pl-banner">Configure um destino antes de pedir uma cópia.</p>
      <p v-else-if="selected && !selected.reachable" class="pl-banner pl-banner-bad">Não foi possível consultar o destino {{ monitor.disk }}.</p>
      <div v-else-if="monitor.files.length" class="pl-panel" role="region" aria-labelledby="archive" tabindex="0">
        <DataTable aria-labelledby="archive">
          <thead><tr>
            <th scope="col">Ficheiro</th><th scope="col">Criação em Luanda</th><th scope="col">Tamanho</th>
            <th scope="col" class="text-right">Acções</th>
          </tr></thead>
          <tbody>
            <tr v-for="file in monitor.files" :key="file.path">
              <td><span class="block whitespace-normal wrap-anywhere">{{ file.path }}</span></td>
              <td>{{ formatDate(file.date, true) }}</td><td class="pl-num">{{ file.size }}</td>
              <td>
                <div class="flex justify-end gap-2">
                  <a class="ds-icon-button" :href="route('systembackups.download', { disk: monitor.disk, path: file.path })"
                    :aria-label="'Descarregar ' + file.path" title="Descarregar" download><Download aria-hidden="true" /></a>
                  <button v-if="canManage" type="button" class="ds-icon-button" :aria-label="'Eliminar ' + file.path"
                    :disabled="busy || stale" title="Eliminar" @click="remove(file)"><Trash2 aria-hidden="true" /></button>
                </div>
              </td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="pl-panel grid justify-items-center gap-2 px-4 py-8 text-center">
        <Archive class="pl-muted mb-1 size-6" aria-hidden="true" />
        <strong>Ainda não há cópias neste destino</strong>
        <p class="pl-muted">A primeira cópia aparecerá aqui.</p>
      </div>
      <p class="pl-muted text-sm">Consulta automática a cada 30 segundos.</p>
    </section>

    <aside aria-label="Teste de restauro" class="pl-banner">
      <ShieldCheck aria-hidden="true" />
      <p><strong>Teste de restauro</strong> · Verifique periodicamente se consegue recuperar os registos e ficheiros. Guarde a data, o responsável e o resultado do teste.</p>
    </aside>

    <ConfirmDialog v-if="creating" title="Criar cópia de segurança" variant="question" confirm="Pedir cópia" :disabled="busy"
      @confirmed="queue" @canceled="creating = false">
      <fieldset class="grid gap-2">
        <legend class="mb-3 text-sm">Seleccione o conteúdo a enviar para {{ monitor.disks.join(', ') }}.</legend>
        <label v-for="choice in options" :key="choice.id" class="pl-panel flex cursor-pointer items-center gap-3 p-3">
          <RadioInput v-model="form.option" name="scope" class="shrink-0" :value="choice.id" />
          <span><strong>{{ choice.title }}</strong><span class="pl-muted block text-sm">{{ choice.detail }}</span></span>
        </label>
      </fieldset>
    </ConfirmDialog>
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>
