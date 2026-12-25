<script setup>
import { computed } from 'vue'
import VerificationPage from './VerificationPage.vue'
import { formatDate } from '@/Utils/presentation.mjs'

/** What someone sees after scanning the code on a certificate or a label. No results: those are the customer's. */
defineOptions({ layout: false })

const props = defineProps({ certificate: { type: Object, default: null } })
const state = computed(() => {
  const certificate = props.certificate
  if (!certificate) return { tone: 'bad', chip: 'Não encontrado', title: 'Este código não corresponde a nenhum certificado', text: 'Confirme o endereço com o laboratório que emitiu o documento.' }
  if (!certificate.intact) return { tone: 'bad', chip: 'A confirmar', title: 'Contacte o laboratório', text: 'O registo deste certificado não passou na verificação. Não o use sem confirmação do laboratório.' }
  if (certificate.status === 'review') return { tone: 'wait', chip: 'Em análise', title: 'Utilização suspensa', text: 'O laboratório está a verificar a rastreabilidade deste certificado. Contacte o emissor antes de o utilizar.' }
  if (certificate.status === 'voided') return { tone: 'bad', chip: 'Anulado', title: 'Este certificado foi anulado', text: 'Não serve como prova de calibração. Fale com o laboratório.' }
  if (certificate.status === 'replaced') return { tone: 'wait', chip: 'Substituído', title: 'Este certificado foi substituído', text: certificate.replaced_by ? `Está em vigor o certificado ${certificate.replaced_by}. Peça-o ao laboratório.` : 'Peça ao laboratório a versão em vigor.' }
  return { tone: 'ok', chip: 'Válido', title: 'Certificado emitido por este laboratório', text: 'Compare o número de série com o do instrumento.' }
})
const facts = computed(() => (props.certificate ? [
  ['Certificado', props.certificate.number], ['Laboratório', props.certificate.laboratory], ['Instrumento', props.certificate.instrument], ['N.º de série', props.certificate.serial_number],
  ['Calibrado em', props.certificate.calibrated_at && formatDate(props.certificate.calibrated_at)], ['Emitido em', props.certificate.issued_at && formatDate(props.certificate.issued_at)],
  ['Próxima calibração', props.certificate.next_calibration_at && formatDate(props.certificate.next_calibration_at)],
].filter(([, value]) => value) : []))
</script>

<template>
  <VerificationPage :title="certificate ? certificate.number : 'Verificação'" :state="state" :facts="facts" note="Os resultados da calibração estão no certificado entregue ao cliente." />
</template>
