<template>
  <section class="pl-page mx-auto w-full max-w-3xl">
    <header class="mb-6">
      <p class="pl-k pl-muted">{{ trans('gestlab.rating.kicker') }}</p>
      <h1 class="pl-d1 mt-2">{{ trans('gestlab.rating.title') }}</h1>
      <p class="pl-lede mt-2">{{ trans('gestlab.rating.description') }}</p>
      <div class="mt-4 flex flex-wrap items-center gap-2 text-sm">
        <strong v-if="laboratoryName">{{ laboratoryName }}</strong>
        <span>{{ rateableLabel }}</span>
        <span v-if="ratingRequest" class="ds-chip">{{ trans(`gestlab.rating.status.${ratingRequest.status}`) }}</span>
      </div>
    </header>

    <form class="ds-panel p-4 sm:p-6" :aria-busy="form.processing" @submit.prevent="submit">
      <p v-if="criteria.length === 0" class="ds-copy" role="status">
        {{ trans('gestlab.rating.empty_criteria') }}
      </p>

      <div v-else>
        <p class="mb-4 text-sm text-[var(--pl-muted)]">Escolha uma nota de 1 (muito insatisfeito) a 5 (muito satisfeito) para cada critério.</p>
        <div
          v-for="criterion in criteria"
          :key="criterion.id"
          class="border-t border-[var(--pl-line)] py-4"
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
            <div role="group" :aria-labelledby="`criterion-${criterion.id}`" class="grid shrink-0 grid-cols-5 gap-2">
              <button
                v-for="score in [1, 2, 3, 4, 5]"
                :key="score"
                type="button"
                :disabled="form.processing"
                :aria-pressed="Number(form.criteria[criterion.id]) === score"
                class="ds-button min-h-12 min-w-0 justify-center px-0 sm:w-12"
                :class="Number(form.criteria[criterion.id]) === score ? 'ds-button-primary' : 'ds-button-secondary'"
                :aria-describedby="form.errors[`criteria.${criterion.id}`] ? `criterion-error-${criterion.id}` : undefined"
                @click="form.criteria[criterion.id] = score"
              >
                {{ score }}
              </button>
            </div>
          </div>
          <p v-if="form.errors[`criteria.${criterion.id}`]" :id="`criterion-error-${criterion.id}`" role="alert" class="ds-field-error mt-2">{{ form.errors[`criteria.${criterion.id}`] }}</p>
        </div>
      </div>

      <p v-if="form.errors.criteria" role="alert" class="mt-4 ds-field-error">
        {{ form.errors.criteria }}
      </p>

      <div class="mt-6 space-y-2">
        <label for="rating-review" class="ds-field-label">
          {{ trans('gestlab.rating.review') }}
        </label>
        <textarea
          id="rating-review"
          v-model="form.review"
          maxlength="1000"
          :disabled="form.processing"
          :aria-invalid="Boolean(form.errors.review)"
          :aria-describedby="form.errors.review ? 'rating-review-error' : undefined"
          rows="4"
          class="ds-field block w-full"
          :placeholder="trans('gestlab.rating.review_placeholder')"
        />
        <p v-if="form.errors.review" id="rating-review-error" role="alert" class="ds-field-error">
          {{ form.errors.review }}
        </p>
      </div>

      <div class="mt-8 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Link
          :href="route(returnRoute)"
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
import { Link, useForm } from '@inertiajs/vue3'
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

const form = useForm({
  criteria: Object.fromEntries(props.criteria.map((criterion) => [criterion.id, null])),
  review: '',
})

function submit() {
  if (form.processing || props.criteria.length === 0) return
  form.post(route(props.storeRoute, props.storeParameters), { preserveState: 'errors' })
}
</script>
