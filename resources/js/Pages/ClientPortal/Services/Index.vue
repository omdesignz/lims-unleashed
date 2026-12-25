<script setup>
import PageHeader from '@/Components/plano/PageHeader.vue'
import LaboratoryContacts from '@/Components/portal/LaboratoryContacts.vue'
import { computed, ref } from 'vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import { Link } from '@inertiajs/vue3'
import { ArrowRight, ArrowUpRight, Banknote, FileCheck2, FileText, FlaskConical, History, MessagesSquare, ShieldAlert, Truck } from '@lucide/vue'

defineOptions({ layout: PortalLayout })
const props = defineProps({ services: { type: Array, required: true }, laboratories: Array })
const search = ref('')
const normalize = text => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
const results = computed(() => props.services.filter(service =>
  normalize([service.title, service.label, service.description].join(' ')).includes(normalize(search.value.trim())),
))

const icons = {
  beaker: FlaskConical, truck: Truck, certificate: FileCheck2, document: FileText,
  currency: Banknote, shield: ShieldAlert, support: MessagesSquare,
}
const resources = [
  ['Histórico de colheitas', 'portal.collections'],
  ['Certificados disponíveis', 'portal.qualitycertificates'],
  ['Conta corrente', 'portal.invoices'],
]
</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Serviços disponíveis" lede="Escolha um serviço para abrir o formulário. Pode rever os dados antes de enviar.">
      <template #actions>
        <Link :href="route('portal.requests.index')" class="ds-button ds-button-secondary">
          <History aria-hidden="true" />Histórico de pedidos
        </Link>
      </template>
    </PageHeader>

    <div class="grid items-start gap-8 lg:grid-cols-[minmax(0,1fr)_18rem]">
      <nav aria-label="Escolher serviço" class="border-t border-[var(--pl-line)]">
        <div class="py-4">
          <BaseInput v-model="search" label="Procurar serviço" type="search" placeholder="Análise, certificado, factura…" />
        </div>
        <div v-if="!results.length" class="space-y-3 py-4 text-sm">
          <p role="status">Não encontrámos esse serviço. A equipa pode orientar o seu pedido.</p>
          <Link :href="route('portal.requests.index', { new: 1, service: 'general_support', title: search.trim().slice(0, 255) })" class="ds-button ds-button-secondary">Perguntar ao laboratório</Link>
        </div>
        <Link v-for="service in results" :key="service.type"
          :href="route('portal.requests.index', { service: service.type, new: 1 })"
          class="portal-shortcut group py-4 sm:px-3">
          <component :is="icons[service.icon]" aria-hidden="true" class="size-5 shrink-0 self-start" />
          <span class="min-w-0">
            <strong class="block text-base">{{ service.title }}</strong>
            <span class="pl-muted mt-1 block font-normal">{{ service.description }}</span>
          </span>
          <ArrowRight aria-hidden="true" class="ml-auto size-5 shrink-0" />
        </Link>
      </nav>

      <aside aria-label="Apoio ao cliente" class="space-y-6">
        <LaboratoryContacts :laboratories="laboratories" />
        <section class="bg-[var(--ink)] p-5 text-[var(--paper)]">
          <svg viewBox="0 0 248 88" class="mb-5 w-full" fill="none" stroke="currentColor" aria-hidden="true">
            <path d="M0 66h248M0 77h248M15 19h62M186 19h62M11 14v10m-5-5h10m220 0h10m-5-5v10" opacity=".33"/>
            <g fill="var(--ink)" stroke-linejoin="round" stroke-width="1.5">
              <path d="m56 40 69-32 69 32v25l-69 22-69-22Z" fill="var(--action)"/>
              <path d="m56 40 69 23 69-23m-69 23v24M66 57l19 6m-19-1 12 4"/>
              <path d="m71 38 54-25 53 25-53 19Z"/>
              <path d="M74 30 127 5l54 21-54 22Z"/>
              <path d="m93 29 26-12m-17 15 25-11m-16 14 17-7m7 7 9-4" opacity=".7"/>
              <circle cx="174" cy="24" r="17" fill="var(--success)"/>
              <path d="m167 24 5 5 10-11" stroke-width="2.5"/>
            </g>
          </svg>
          <h2 class="pl-d3">Antes de enviar</h2>
          <p class="mt-2 leading-6">Confirme o laboratório destinatário e o contacto para a resposta. Se o laboratório não aparecer, peça um convite à equipa.</p>
        </section>

        <nav aria-labelledby="portal-resources">
          <h2 id="portal-resources" class="pl-d3 border-b border-[var(--pl-line)] pb-3">Recursos da conta</h2>
          <Link v-for="[label, target] in resources" :key="target" :href="route(target)" class="portal-shortcut">
            {{ label }}<ArrowUpRight aria-hidden="true" class="ml-auto size-4" />
          </Link>
        </nav>
      </aside>
    </div>
  </div>
</template>
