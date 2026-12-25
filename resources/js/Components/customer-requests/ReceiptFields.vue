<script setup>
defineProps({
  receipt: { type: Object, required: true },
  sampleTypes: { type: Object, required: true },
  busy: Boolean,
  scanning: Boolean,
})
</script>

<template>
  <fieldset class="min-w-0 space-y-4" :disabled="busy">
    <legend class="sr-only">Condições de recepção</legend>
    <div class="ds-field-group">
      <label for="receipt-type" class="ds-field-label">Tipo de amostra</label>
      <BaseSelect id="receipt-type" v-model="receipt.sample_type" class="ds-field">
        <option v-for="(label, value) in sampleTypes" :key="value" :value="value">{{ label }}</option>
      </BaseSelect>
    </div>
    <div class="ds-field-group">
      <label for="receipt-collection" class="ds-field-label">Colheita</label>
      <BaseSelect id="receipt-collection" v-model="receipt.collection_type" class="ds-field">
        <option value="direct">Directa</option><option value="programmed">Programada</option>
      </BaseSelect>
    </div>
    <div class="ds-field-group">
      <label for="receipt-condition" class="ds-field-label">Condição na entrega</label>
      <BaseSelect id="receipt-condition" v-model="receipt.conditioning_status" class="ds-field">
        <option value="">Avaliar a entrega</option><option value="accepted">Aceite</option><option value="restricted">Aceite com restrições</option>
      </BaseSelect>
      <p class="ds-field-hint">{{ scanning ? 'Remova da lista as amostras recusadas e informe o cliente.' : 'Deixe as amostras recusadas por assinalar e informe o cliente.' }}</p>
    </div>
    <div class="ds-field-group">
      <label for="receipt-integrity" class="ds-field-label">Observações de integridade {{ receipt.conditioning_status === 'restricted' ? '(obrigatório)' : '' }}</label>
      <textarea id="receipt-integrity" v-model="receipt.integrity_observations" class="ds-field" rows="2" maxlength="2000" />
    </div>
    <div class="ds-field-group">
      <label for="receipt-chain" class="ds-field-label">Cadeia de custódia</label>
      <textarea id="receipt-chain" v-model="receipt.chain_of_custody_notes" class="ds-field" rows="2" maxlength="2000" />
    </div>
  </fieldset>
</template>
