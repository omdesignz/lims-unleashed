<template>
  <section class="pl-page mx-auto w-full max-w-3xl space-y-6 wrap-anywhere" :class="{ 'max-sm:px-0! max-sm:pt-0!': portal }">
    <Head :title="trans('gestlab.rating.title')" />
    <header>
      <p class="pl-k pl-muted">{{ trans('gestlab.rating.kicker') }}</p>
      <h1 class="pl-d1 mt-2">{{ trans('gestlab.rating.title') }}</h1>
      <p class="pl-lede mt-2">{{ portal ? 'A sua avaliação chega à equipa do laboratório. Acompanhe a resposta em Avaliações.' : trans('gestlab.rating.description') }}</p>
      <div class="mt-4 flex flex-wrap items-center gap-2 text-sm">
        <strong v-if="laboratoryName">{{ laboratoryName }}</strong>
        <span>{{ rateableLabel }}</span>
        <span v-if="ratingRequest?.expires_at" class="pl-muted">Até {{ formatDate(ratingRequest.expires_at) }}</span>
        <span v-if="ratingRequest" class="ds-chip">{{ trans(`gestlab.rating.status.${ratingRequest.status}`) }}</span>
      </div>
    </header>

    <form class="pl-panel p-4 sm:p-6" :aria-busy="form.processing" @submit.prevent="send">
      <p v-if="criteria.length === 0" class="ds-copy" role="status">
        {{ trans('gestlab.rating.empty_criteria') }}
      </p>

      <div v-else>
        <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2">
          <h2 class="font-semibold">Avalie cada aspecto do serviço</h2>
          <span class="pl-num pl-muted text-sm" role="status">{{ progress.done }} de {{ criteria.length }}</span>
        </div>
        <div class="mb-5 h-1 bg-[var(--pl-line)]" aria-hidden="true"><div class="h-full bg-[var(--pl-accent)] motion-safe:transition-[width]" :style="{ width: progress.done / criteria.length * 100 + '%' }" /></div>
        <div class="pl-muted mb-3 flex flex-wrap justify-between gap-2 text-xs"><span>1 · Muito insatisfeito</span><span>5 · Muito satisfeito</span></div>
        <div
          v-for="criterion in criteria"
          :key="criterion.id"
          class="scroll-mt-24 border-t border-[var(--pl-line)] py-5"
        >
          <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h2 :id="`criterion-${criterion.id}`" class="text-base font-semibold">
                {{ criterion.name }}
              </h2>
              <p v-if="criterion.description" class="mt-1 text-sm text-[var(--pl-muted)]">
                {{ criterion.description }}
              </p>
            </div>
            <div class="min-w-0 shrink-0">
              <div :id="`scores-${criterion.id}`" role="group" :aria-labelledby="`criterion-${criterion.id}`" class="grid shrink-0 grid-cols-5 gap-2">
                <button
                  v-for="score in [1, 2, 3, 4, 5]"
                  :key="score"
                  type="button"
                  :disabled="form.processing"
                  :aria-label="score + ' · ' + scoreLabels[score]"
                  :aria-pressed="Number(form.criteria[criterion.id]) === score"
                  class="ds-button h-12 min-w-0 justify-center px-0! sm:w-12"
                  :class="Number(form.criteria[criterion.id]) === score ? 'ds-button-primary' : 'ds-button-secondary'"
                  :aria-describedby="form.errors[`criteria.${criterion.id}`] ? `criterion-error-${criterion.id}` : undefined"
                  @click="choose(criterion.id, score)"
                >
                  {{ score }}
                </button>
              </div>
              <p class="pl-muted mt-2 text-center text-xs sm:text-right">{{ scoreLabels[form.criteria[criterion.id]] || 'Por avaliar' }}</p>
            </div>
          </div>
          <p v-if="form.errors[`criteria.${criterion.id}`]" :id="`criterion-error-${criterion.id}`" role="alert" class="ds-field-error mt-2">{{ form.errors[`criteria.${criterion.id}`] }}</p>
        </div>
      </div>

      <p v-if="form.errors.criteria" role="alert" class="mt-4 ds-field-error">
        {{ form.errors.criteria }}
      </p>

      <div class="space-y-2 border-t border-[var(--pl-line)] pt-5">
        <label for="rating-review" class="ds-field-label">
          {{ progress.low ? 'O que podemos melhorar?' : trans('gestlab.rating.review') }} <span class="pl-muted font-normal">· Opcional</span>
        </label>
        <textarea
          id="rating-review"
          v-model="form.review"
          maxlength="1000"
          :disabled="form.processing"
          :aria-invalid="Boolean(form.errors.review)"
          :aria-describedby="form.errors.review ? 'rating-review-error' : undefined"
          rows="3"
          class="ds-field block w-full"
          :placeholder="trans('gestlab.rating.review_placeholder')"
        />
        <p v-if="form.errors.review" id="rating-review-error" role="alert" class="ds-field-error">
          {{ form.errors.review }}
        </p>
      </div>

      <label v-if="portal" class="mt-5 flex cursor-pointer items-start gap-3 text-sm">
        <CheckboxInput v-model="form.reply_requested" class="ds-checkbox mt-0.5 shrink-0" :disabled="form.processing" />
        <span><strong>Quero uma resposta do laboratório</strong>
          <span class="pl-muted mt-1 block">Receberá um aviso quando a resposta estiver disponível no portal.</span>
        </span>
      </label>
      <p v-if="portal && progress.low" class="pl-banner mt-4 text-sm">A equipa vai acompanhar as pontuações de 1 ou 2. Para apresentar uma reclamação formal, abra a avaliação depois de enviar.</p>
      <p v-if="form.errors.request" class="ds-field-error mt-4" role="alert">{{ form.errors.request }}</p>
      <div class="mt-8 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Link
          :href="route(portal ? 'portal.ratings.index' : returnRoute)"
          class="ds-button ds-button-secondary"
        >
          {{ trans('gestlab.rating.cancel') }}
        </Link>
        <button
          type="submit"
          :disabled="form.processing || criteria.length === 0"
          class="ds-button ds-button-primary"
        >
          {{ form.processing ? trans('gestlab.rating.saving') : trans('gestlab.rating.submit') }}
        </button>
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, nextTick } from 'vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { scoreLabels, surveyProgress } from '@/Support/satisfaction.mjs'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import Layout from '@/Shared/Layouts/Layout.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'

defineOptions({
  layout: ({ storeRoute }) => storeRoute === 'portal.rating.store' ? PortalLayout : Layout,
})

const props = defineProps({
  criteria: {
    type: Array,
    default: () => [],
  },
  rateableType: {
    type: String,
    required: true,
  },
  rateableId: {
    type: Number,
    default: 0,
  },
  rateableLabel: {
    type: String,
    default: '',
  },
  ratingRequest: {
    type: Object,
    default: null,
  },
  laboratoryName: { type: String, default: '' },
  storeParameters: { type: Object, required: true },
  storeRoute: {
    type: String,
    default: 'rating.store',
  },
  returnRoute: {
    type: String,
    default: 'dashboard',
  },
})

const portal = props.storeRoute === 'portal.rating.store'
const form = useForm({
  criteria: Object.fromEntries(props.criteria.map((criterion) => [criterion.id, null])),
  review: '', ...(portal && { reply_requested: false }),
})
const progress = computed(() => surveyProgress(props.criteria, form.criteria))
function choose(id, value) {
  form.criteria[id] = value
  form.clearErrors('criteria.' + id, 'criteria')
}
function send() {
  if (form.processing) return
  const id = progress.value.missing
  if (id !== null) {
    form.setError('criteria.' + id, 'Escolha uma pontuação para este critério.')
    nextTick(() => document.getElementById('scores-' + id)?.querySelector('button')?.focus())
    return
  }
  submit()
}

function submit() {
  if (form.processing || props.criteria.length === 0) return
  form.post(route(props.storeRoute, props.storeParameters), {
    preserveState: 'errors',
    onNetworkError: () => { form.setError('request', 'Falha de ligação. As respostas foram mantidas.'); return false },
    onHttpException: () => { form.setError('request', 'Confirme se o convite ainda está disponível e se já respondeu.'); return false },
  })
}
</script>
