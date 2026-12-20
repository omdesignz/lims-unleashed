<script setup>
import { computed } from 'vue'
import VerificationPage from './VerificationPage.vue'
import { verificationState } from '@/Support/certificates.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

/** No customer, item or results here: those belong to whoever ordered the tests. */
defineOptions({ layout: false })

const props = defineProps({ certificate: { type: Object, default: null } })
const state = computed(() => verificationState(props.certificate))
const facts = computed(() => (props.certificate ? [
  ['Relatório', props.certificate.number], ['Laboratório', props.certificate.laboratory], ['Autorizado em', formatDate(props.certificate.authorised_at)],
  ['Revisão em vigor', props.certificate.withdrawn ? null : String(props.certificate.revision)],
  [props.certificate.withdrawn ? 'Retirado em' : 'Alterado em', props.certificate.revised_at && formatDate(props.certificate.revised_at)],
].filter(([, value]) => value) : []))
</script>

<template>
  <VerificationPage :title="certificate ? certificate.number : 'Verificação'" :state="state" :facts="facts" note="Os resultados estão no relatório entregue ao cliente." />
</template>
