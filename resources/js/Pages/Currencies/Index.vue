<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)

const extraFields = [
  { key: 'symbol', label: 'Símbolo', required: true, monospace: true, placeholder: 'Ex.: Kz' },
  { key: 'thousand_separator', label: 'Separador de milhares', required: true, monospace: true, placeholder: 'Ex.: .' },
  { key: 'decimal_separator', label: 'Separador decimal', required: true, monospace: true, placeholder: 'Ex.: ,' },
  { key: 'swap_currency_symbol', label: 'Símbolo após o valor', type: 'toggle', defaultValue: false, help: 'Apresenta o símbolo depois do montante.' },
]
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="currencies" route-parameter="currency" permission-key="currencies" title="Moedas" kicker="Configuração financeira" description="Códigos, símbolos e formatação monetária para documentos e pagamentos recebidos." entity-label="Moeda" new-entity-label="Nova moeda" name-label="Nome" code-label="Código ISO" description-label="Notas" :supports-name="true" :extra-fields="extraFields" create-description="Adicione uma moeda suportada pelos fluxos comerciais." form-description="Use o código monetário reconhecido e configure separadores consistentes para impressão." />
</template>
