<script setup>
import { Link } from '@inertiajs/vue3'
import { Mail, MessageSquareText, Phone } from '@lucide/vue'

defineProps({ laboratories: { type: Array, required: true } })
</script>

<template>
  <section aria-labelledby="contact-labs">
    <h2 id="contact-labs" class="pl-d3 border-b border-[var(--pl-line)] pb-3">Contactar o laboratório</h2>
    <div v-for="lab in laboratories" :key="lab.id" class="border-b border-[var(--pl-line)] py-4 text-sm wrap-anywhere">
      <h3 class="font-bold">{{ lab.name }}</h3>
      <a v-if="lab.contact" class="flex min-h-10 items-center gap-2 hover:underline" :href="'tel:' + lab.contact.replace(/[^+0-9]/g, '')">
        <Phone class="size-4 shrink-0" aria-hidden="true" />{{ lab.contact }}{{ lab.extension ? ' · Ext. ' + lab.extension : '' }}
      </a>
      <a v-if="lab.email" class="flex min-h-10 items-center gap-2 hover:underline" :href="'mailto:' + lab.email">
        <Mail class="size-4 shrink-0" aria-hidden="true" />{{ lab.email }}
      </a>
      <Link :href="route('portal.requests.index', { service: 'general_support', new: 1, lab: lab.id, title: 'Pedido de informação' })" class="ds-link mt-1 inline-flex min-h-10 items-center gap-2">
        <MessageSquareText class="size-4 shrink-0" aria-hidden="true" />Pedir informação<span class="sr-only"> a {{ lab.name }}</span>
      </Link>
    </div>
    <p v-if="!laboratories.length" class="pl-muted py-4 text-sm leading-6">No primeiro contacto, peça à equipa um convite para o e-mail deste local. Os convites válidos aparecem ao abrir um novo pedido.</p>
    <Link :href="route('portal.faqs')" class="portal-shortcut">Perguntas frequentes</Link>
  </section>
</template>
