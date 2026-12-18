<script setup>
import RadioInput from '@/Components/base/RadioInput.vue'
import { animateEntrance, animateReflow } from '@/Support/motion'
import { useForm } from '@inertiajs/vue3'
import { computed, nextTick, reactive, useId } from 'vue'

/**
 * How many people sign the laboratory's records off: results and the test
 * report, non-conformities, procurement needs. Each choice is shown as the
 * sign-offs the record will carry.
 */
const props = defineProps({
  lab: { type: Object, required: true },
  settings: { type: Object, required: true },
})

const id = useId()
const flows = computed(() => props.settings.flows ?? [])
const inForce = () => Object.fromEntries(flows.value.map((flow) => [flow.key, flow.value]))

const form = useForm({ flows: inForce() })
const shown = reactive(inForce())
const rows = {}

const changed = computed(() => flows.value.some((flow) => form.flows[flow.key] !== flow.value))
const selectedOption = (flow) => flow.options.find((option) => option.value === shown[flow.key]) ?? flow.options[0]
const signoffs = (flow) => selectedOption(flow)?.signoffs ?? []

/** The preview follows the choice: sign-offs slide to their new places, a new one arrives. */
async function choose(flow, value) {
  form.flows[flow.key] = value
  const boxes = () => [...(rows[flow.key]?.querySelectorAll('[data-signoff]') ?? [])]
  const before = new Set(boxes().map((box) => box.dataset.signoff))

  await animateReflow(boxes, async () => {
    shown[flow.key] = value
    await nextTick()
  })
  boxes().filter((box) => !before.has(box.dataset.signoff)).forEach((box) => animateEntrance(box, { y: 6 }))
}

function reset() {
  flows.value.forEach((flow) => choose(flow, flow.value))
}

function save() {
  form.put(route('lab-approval-chain.update', props.lab.id), { preserveScroll: true })
}
</script>

<template>
  <section class="ds-panel overflow-hidden" :aria-labelledby="`${id}-title`">
    <header class="border-b border-[var(--ds-border)] px-5 py-4">
      <p class="ds-kicker">Sistema de qualidade</p>
      <h2 :id="`${id}-title`" class="ds-heading mt-1 text-base">Fluxos de aprovação</h2>
    </header>

    <form class="pl-chain" @submit.prevent="save">
      <p class="pl-chain-help">
        Escolha quantas pessoas assinam cada registo, como o seu procedimento define. Cada aprovação fica registada com quem a deu e quando.
      </p>

      <fieldset
        v-for="flow in flows"
        :key="flow.key"
        class="pl-chain-flow"
        :disabled="!settings.can_manage || form.processing"
        :aria-describedby="`${id}-${flow.key}-note`"
      >
        <legend class="pl-chain-flow-title">
          <span>{{ flow.title }}</span>
          <span class="pl-k pl-faint">{{ flow.reference }}</span>
        </legend>

        <div class="pl-chain-options">
          <label v-for="option in flow.options" :key="option.value" class="pl-chain-option" :data-checked="form.flows[flow.key] === option.value || undefined">
            <RadioInput
              :model-value="form.flows[flow.key]"
              :value="option.value"
              :name="`${id}-${flow.key}`"
              class="pl-chain-radio"
              @update:model-value="(value) => choose(flow, value)"
            />
            <span class="pl-chain-option-body">
              <span class="pl-chain-option-title">
                {{ option.label }}
                <span v-if="option.value === flow.value" class="pl-k pl-faint">Em vigor</span>
              </span>
              <span class="pl-chain-option-text">{{ option.description }}</span>
              <span class="pl-chain-steps" aria-label="Etapas">
                <template v-for="(step, index) in option.steps" :key="step">
                  <span v-if="index" aria-hidden="true" class="pl-chain-arrow">→</span>
                  <span>{{ step }}</span>
                </template>
              </span>
            </span>
          </label>
        </div>

        <figure class="pl-chain-preview">
          <figcaption class="pl-k pl-faint">{{ flow.record }} · {{ signoffs(flow).length }}</figcaption>
          <ol :ref="(element) => { rows[flow.key] = element }" class="pl-chain-signatures">
            <li v-for="signoff in signoffs(flow)" :key="signoff.key" :data-signoff="signoff.key" class="pl-chain-signature">
              <span class="pl-chain-signature-line" aria-hidden="true"></span>
              <span class="pl-chain-signature-name">{{ signoff.line }}</span>
              <span class="pl-chain-signature-role">{{ signoff.role }}</span>
            </li>
          </ol>
        </figure>

        <p :id="`${id}-${flow.key}-note`" class="pl-chain-note">{{ flow.note }}</p>
        <p v-if="form.errors[`flows.${flow.key}`]" class="ds-field-error" role="alert">{{ form.errors[`flows.${flow.key}`] }}</p>
      </fieldset>

      <p v-if="form.errors.flows" class="ds-field-error" role="alert">{{ form.errors.flows }}</p>

      <div class="pl-chain-actions">
        <p v-if="!settings.can_manage" class="pl-chain-note">Só quem gere as definições deste laboratório pode alterar os fluxos.</p>
        <template v-else>
          <button type="button" class="ds-button ds-button-secondary" :disabled="!changed || form.processing" @click="reset">Repor</button>
          <button type="submit" class="ds-button ds-button-primary" :disabled="!changed || form.processing">
            {{ form.processing ? 'A guardar…' : 'Guardar fluxos' }}
          </button>
        </template>
      </div>
    </form>
  </section>
</template>
