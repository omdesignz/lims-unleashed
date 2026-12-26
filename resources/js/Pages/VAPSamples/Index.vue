<template>
  <div class="pl-page min-w-0 space-y-6" data-template="form">
    <PageHeader
      :crumbs="[{ title: 'Fila de amostras', url: route('vap_samples.queue') }, { title: activeTab === 'entry' ? 'Recepção' : 'Descarte' }]"
      :title="activeTab === 'discard' ? 'Descarte de amostras' : editingSample?.id ? `Corrigir ${editingSample.code || 'amostra'}` : 'Receber amostra'"
    >
      <template v-if="activeTab === 'entry' && !editingSample && hasPermission('add_samples') && !page.props.impersonation" #actions>
        <Link :href="route('vap_samples.scan')" class="ds-button ds-button-primary">
          <ScanLine aria-hidden="true" />Ler etiquetas QR
        </Link>
      </template>
      <div class="pl-tabs mt-4" role="group" aria-label="Área de amostras">
        <button type="button" class="pl-tab" :aria-pressed="activeTab === 'entry'" :disabled="saving" @click="activeTab = 'entry'">Recepção</button>
        <button type="button" class="pl-tab" :aria-pressed="activeTab === 'discard'" :disabled="saving" @click="activeTab = 'discard'">
          Descarte<span class="pl-num">{{ discardableSamples.length }}</span>
        </button>
      </div>
    </PageHeader>

    <section v-if="flash.message && !editingSample" class="flex flex-wrap items-center gap-3 border-l-4 border-[var(--pl-ok)] bg-[var(--pl-layer)] p-4 text-sm"
      :class="{ 'border-[var(--pl-bad)]': flash.type === 'error' }" role="status">
      <strong>{{ flash.message }}</strong>
      <Link v-if="flash.internal_qc_id && hasPermission('view_samples')" class="ds-button ds-button-secondary" :href="route('vap_samples.internal_qc', { stage: 'all', sample: flash.internal_qc_id })">Abrir no CQ interno</Link>
      <a v-if="flash.sample_id" class="ds-button ds-button-secondary" :href="route('vap_samples.samples.pdf', flash.sample_id)" target="_blank" rel="noopener">PDF da entrada</a>
      <a v-if="flash.discard_id" class="ds-button ds-button-secondary" :href="route('vap_samples.discards.pdf', flash.discard_id)" target="_blank" rel="noopener">Certificado de descarte</a>
    </section>

    <template v-if="activeTab === 'entry'">
      <p v-if="!intakeDepartments.length && (editingSample || hasPermission('add_samples'))"
        class="border-l-4 border-[var(--pl-bad)] bg-[var(--pl-layer)] p-4 text-sm" role="status">
        <strong>Sem qualificação activa para validar a recepção.</strong>
        Pode explorar o formulário. Para registar, fale com o responsável técnico.
      </p>
      <section v-if="!editingSample && hasPermission('add_samples')" class="ds-command-surface overflow-hidden">
        <div class="grid lg:grid-cols-[minmax(0,1fr)_18rem]">
          <div class="min-w-0 p-4 sm:p-6">
            <h2 class="mb-4 text-xl font-semibold">Como pretende registar?</h2>
            <div class="grid gap-2 sm:grid-cols-2">
              <button v-for="option in intakeOptions" :key="option.label" type="button" :disabled="importForm.processing || (option.requiresQualification && !intakeDepartments.length)"
                class="group grid min-h-20 grid-cols-[auto_1fr_auto] items-center gap-3 border border-[var(--pl-line)] p-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-60 enabled:hover:border-[var(--pl-accent)] enabled:hover:bg-[var(--pl-layer)] sm:p-4"
                @click="option.select()">
                <component :is="option.icon" class="size-5 text-[var(--pl-accent)]" aria-hidden="true" />
                <span class="min-w-0">
                  <span class="block font-semibold">{{ option.label }}</span>
                  <span class="mt-1 block text-sm text-[var(--pl-muted)]">{{ option.hint }}</span>
                </span>
                <ChevronRight class="size-4 text-[var(--pl-muted)]" aria-hidden="true" />
              </button>
            </div>
            <FileInput ref="importFileInput" type="file" accept=".xlsx,.xls,.csv,.txt" class="hidden" @change="onImportFileChange" />
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-sm">
              <a class="ds-button ds-button-quiet" :href="route('vap_samples.samples.import-template')" download>
                <ArrowDownTrayIcon class="size-4" aria-hidden="true" /> Modelo Excel
              </a>
              <span role="status" class="text-[var(--pl-muted)]">
                {{ importForm.processing ? 'A importar ' + importForm.file?.name + '…' : 'XLSX, XLS, CSV ou TXT · até 10 MB' }}
              </span>
            </div>
            <div v-if="importForm.hasErrors" id="file-error" tabindex="-1" class="ds-field-error mt-2" role="alert">
              <p v-for="(message, field) in importForm.errors" :key="field">{{ message }}</p>
            </div>
          </div>
          <aside class="intake-totals" aria-label="Recepção do laboratório">
            <div class="intake-today">
              <div>
                <h2>Registos de hoje</h2>
                <strong>{{ stats.today_samples }}</strong>
              </div>
              <svg viewBox="0 0 128 92" aria-hidden="true" fill="none" stroke="currentColor" stroke-linejoin="round">
                <path opacity=".36" d="m5 65 67 24 51-19M3 80l106-38M16 30l104 38M12 20v8m-4-4h8M42 7v6m-3-3h6M113 24v8m-4-4h8M99 81v6m-3-3h6"/>
                <path fill="var(--action)" d="m13 48 54-20 46 17v19L59 84 13 67Z"/>
                <path fill="var(--ink)" d="m59 65 54-20v19L59 84Z"/>
                <path fill="var(--ink)" d="m13 48 54-20 46 17-54 20Z"/>
                <path d="m13 54 46 17 54-20M19 61l12 4m-12-1 12 4m55-4 20-7" opacity=".75"/>
                <g v-for="(point, i) in [[67,35],[49,42],[31,49],[83,41],[65,48],[47,55],[99,47],[81,54],[63,61]]"
                  :key="i" :transform="`translate(${point.join(' ')})`">
                  <ellipse rx="8" ry="3" fill="var(--action)" />
                  <g v-if="i !== 2 && i !== 7" :transform="i === 4 ? 'translate(0 -4)' : undefined">
                    <path d="M-5 0v-22H5V0C4 3-4 3-5 0Z" fill="var(--ink)" />
                    <path d="M-4-15V-4q4 2 8 0v-11q-4 2-8 0" fill="currentColor" fill-opacity=".84" stroke="none" />
                    <path d="M-6-23v4q6 4 12 0v-4" fill="var(--action)" />
                    <ellipse cy="-23" rx="6" ry="2" :fill="i === 4 ? 'currentColor' : 'var(--action)'" />
                  </g>
                </g>
              </svg>
            </div>
            <Link v-for="[label, value, href] in intakeLinks" :key="label" :href="href">
              <span>{{ label }}</span><strong>{{ value }}</strong><ChevronRight aria-hidden="true" />
            </Link>
          </aside>
        </div>
      </section>
      <p v-else-if="!editingSample" class="ds-copy">A sua conta não tem permissão para registar novas amostras.</p>

      <PortalAnalysisQueue v-if="!editingSample && hasPermission('add_samples') && page.props.portalAnalysisRequests"
        :queue="page.props.portalAnalysisRequests" :query="page.props.portalQuery" @prefill="prefillFromPortalRequest" />

      <section v-if="editingSample" class="intake-editor">
        <div class="intake-navigation">
          <div class="intake-top">
            <span class="min-w-0 font-semibold">
              {{ editingSample.id ? 'Alteração controlada' : queueEdit !== null ? 'Editar na fila' : manualBatchMode ? 'Fila manual' : 'Entrada individual' }}
            </span>
            <div class="intake-tools">
              <a v-if="manualSampleQueue.length" href="#manual-queue" class="ds-button ds-button-ghost">
                <QueueListIcon aria-hidden="true" />{{ manualSampleQueue.length }} na fila
              </a>
              <button type="button" class="ds-button ds-button-ghost" :disabled="saving" aria-label="Fechar formulário" title="Fechar formulário" @click="closeEntry">
                <X aria-hidden="true" />
              </button>
            </div>
          </div>
          <nav class="intake-steps" aria-label="Passos de recepção">
            <button v-for="(label, index) in intakeSteps" :key="label" type="button" :aria-current="intakeStep === index ? 'step' : undefined"
              :disabled="saving" @click="goToStep(index)">
              <span>{{ index + 1 }}</span> <span class="max-md:sr-only">{{ label }}</span>
            </button>
          </nav>
        </div>
        <form novalidate @submit.prevent="manualBatchMode ? addCurrentSampleToManualQueue() : submitSample()">
          <div class="intake-content">
            <div class="intake-heading">
              <h2 id="intake-title" class="pl-d3" tabindex="-1">{{ intakeSteps[intakeStep] }}</h2>
              <span class="text-sm text-[var(--pl-muted)]">{{ intakeStep + 1 }} de {{ intakeSteps.length }}</span>
            </div>
            <div v-if="repeatedPlan && isInternalRawMaterialQc && intakeStep <= 1" role="status" class="mb-4 border-l-2 border-[var(--pl-accent-text)] bg-[var(--pl-layer)] p-3 text-sm">
              <strong>Novo lote · plano de {{ repeatedPlan.source }}</strong>
              <p>Indique o nome, o lote e os dados desta recepção. Confira o fornecedor e o âmbito antes de registar.</p>
              <p v-if="repeatedPlan.scope_changed" class="mt-1 text-[var(--pl-bad)]">Não foi possível confirmar o âmbito anterior. Seleccione de novo o produto e os perfis autorizados.</p>
            </div>
            <p v-if="isIssuedIntake" id="sample-identity-help" class="ds-field-hint mb-4">Identidade e âmbito emitidos estão fixos. Pode corrigir os dados de recepção e de custódia.</p>
            <div v-if="Object.keys(form.errors).length" id="intake-errors" tabindex="-1" class="pl-banner pl-banner-bad mb-4" role="alert">
              <p v-if="!form.errors.request" class="font-semibold">A amostra não foi guardada. Reveja os dados assinalados.</p>
              <ul class="mt-2">
                <li v-for="(message, field) in form.errors" :key="field">
                  <strong v-if="field === 'request'">{{ message }}</strong>
                  <button v-else type="button" class="min-h-11 text-left underline" @click="openError(field)">{{ message }}</button>
                </li>
              </ul>
            </div>
            <fieldset :disabled="saving" class="min-w-0">
              <legend class="sr-only">{{ intakeSteps[intakeStep] }}</legend>
              <div v-show="intakeStep === 0" data-entry-step="0">
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-name">Nome da amostra <span class="ds-field-required">*</span></label>
                    <BaseInput id="sample-name" v-model="form.name" type="text" class="ds-field" :error="form.errors.name || ''" placeholder="Nome descritivo da amostra" />
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-code">Código</label>
                    <BaseInput id="sample-code" v-model="form.code" type="text" class="ds-field font-mono" :readonly="Boolean(editingSample.id)" :error="form.errors.code || ''" placeholder="Gerado automaticamente" />
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-type">Tipo <span class="ds-field-required">*</span></label>
                    <BaseSelect id="sample-type" v-model="form.sample_type" class="ds-field" :disabled="isIssuedIntake" :error="form.errors.sample_type || ''">
                      <option value="">Seleccione o tipo</option>
                      <option v-if="isIssuedIntake && !['ROTINA', 'MATERIA_PRIMA', 'PRODUTO_ACABADO', 'ESTABILIDADE', 'CONTRAPROVA', 'INTERLABORATORIAL', 'RETENCAO'].includes(form.sample_type)" :value="form.sample_type">{{ sampleTypeLabels[form.sample_type] || form.sample_type }}</option>
                      <option value="ROTINA">Rotina</option>
                      <option value="MATERIA_PRIMA">Matéria-prima</option>
                      <option value="PRODUTO_ACABADO">Produto acabado</option>
                      <option value="ESTABILIDADE">Estabilidade</option>
                      <option value="CONTRAPROVA">Contraprova</option>
                      <option value="INTERLABORATORIAL">Interlaboratorial</option>
                      <option value="RETENCAO">Retenção</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="request-origin">Origem do trabalho</label>
                    <BaseSelect id="request-origin" v-model="form.client_submitted_info.request_origin" class="ds-field" :disabled="isIssuedIntake">
                      <option value="client">Cliente</option>
                      <option value="internal">Interno</option>
                    </BaseSelect>
                    <p class="ds-field-hint">Trabalhos internos podem seguir sem proposta aceite.</p>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="collection-type">Fluxo de colheita</label>
                    <BaseSelect id="collection-type" v-model="form.client_submitted_info.collection_type" class="ds-field" :disabled="isIssuedIntake">
                      <option value="direct">Directa / recepção imediata</option>
                      <option value="programmed">Programada / recolha planeada</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-customer">Cliente <span class="ds-field-required">*</span></label>
                    <BaseSelect id="sample-customer" v-model="form.customer_id" class="ds-field" :disabled="isIssuedIntake" :error="form.errors.customer_id || ''">
                      <option value="">Seleccione o cliente</option>
                      <option v-for="customer in customers" :key="customer.id" :value="customer.id">{{ [customer.name, customer.code].filter(Boolean).join(' · ') }}</option>
                    </BaseSelect>
                  </div>

                  <div v-if="form.client_submitted_info.collection_type === 'programmed'" class="md:col-span-2 xl:col-span-3">
                    <div class="border-l-4 border-primary-500 bg-primary-50/70 p-4 dark:bg-primary-500/10">
                      <h3 class="text-sm font-bold text-primary-950 dark:text-primary-100">Colheita programada</h3>
                      <p class="mt-1 text-xs text-primary-800 dark:text-primary-200">Indique onde e por quem a recolha será executada.</p>
                      <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="collection-location">Local de colheita</label>
                          <BaseInput id="collection-location" v-model="form.client_submitted_info.collection_location" type="text" class="ds-field" placeholder="Armazém, linha, sala fria..." />
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="vehicle-reference">Viatura ou equipa</label>
                          <BaseInput id="vehicle-reference" v-model="form.client_submitted_info.vehicle_reference" type="text" class="ds-field" placeholder="Equipa externa, viatura 02..." />
                        </div>
                      </div>
                    </div>
                  </div>

                  <div v-if="isInternalRawMaterialQc" class="md:col-span-2 xl:col-span-3">
                    <div class="border-l-4 border-emerald-500 bg-emerald-50/70 p-4 dark:bg-emerald-500/10">
                      <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                          <h3 class="text-sm font-bold text-emerald-950 dark:text-emerald-100">Controlo interno de matéria-prima</h3>
                          <p class="mt-1 text-xs text-emerald-800 dark:text-emerald-200">O registo gera colheita, código laboratorial e análises no fluxo normal.</p>
                        </div>
                        <span class="ds-chip border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-400/30 dark:bg-emerald-500/10 dark:text-emerald-200">Sem proposta</span>
                      </div>
                      <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-discipline">Disciplina</label>
                          <BaseSelect id="qc-discipline" v-model="form.client_submitted_info.analysis_discipline" class="ds-field" :disabled="isIssuedIntake">
                            <option value="microbiology">Microbiologia</option>
                            <option value="chemistry">Química / físico-química</option>
                            <option value="microbiology_and_chemistry">Microbiologia + química</option>
                          </BaseSelect>
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-purpose">Objectivo</label>
                          <BaseSelect id="qc-purpose" v-model="form.client_submitted_info.quality_control_purpose" class="ds-field">
                            <option value="raw_material_release">Libertação de matéria-prima</option>
                            <option value="supplier_qualification">Qualificação de fornecedor</option>
                            <option value="process_validation">Validação de processo</option>
                            <option value="stability_follow_up">Acompanhamento de estabilidade</option>
                            <option value="investigation">Investigação interna</option>
                            <option value="other">Outro</option>
                          </BaseSelect>
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-decision">Orientação inicial</label>
                          <BaseSelect id="qc-decision" v-model="form.client_submitted_info.qc_decision" :disabled="isIssuedIntake || Boolean(editingSample?.client_submitted_info?.qc_release)" class="ds-field">
                            <option value="hold_until_release">Reter até libertação</option>
                            <option value="release_if_compliant">Liberar se conforme</option>
                            <option value="investigate_before_release">Investigar antes de liberar</option>
                            <option value="trend_only">Apenas tendência</option>
                          </BaseSelect>
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="material-category">Categoria</label>
                          <BaseSelect id="material-category" v-model="form.client_submitted_info.material_category" class="ds-field">
                            <option value="raw_material">Matéria-prima</option>
                            <option value="ingredient">Ingrediente</option>
                            <option value="packaging_material">Material de embalagem</option>
                            <option value="intermediate">Produto intermédio</option>
                            <option value="finished_product">Produto acabado</option>
                            <option value="environmental_control">Controlo ambiental</option>
                            <option value="culture_medium">Meio de cultura</option>
                            <option value="reagent">Reagente</option>
                            <option value="other">Outro</option>
                          </BaseSelect>
                        </div>
                      </div>
                      <div class="mt-4 grid gap-4 md:grid-cols-3">
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-lot">Lote</label>
                          <BaseInput id="qc-lot" v-model="form.client_submitted_info.lot" type="text" class="ds-field" :readonly="Boolean(editingSample?.inventory_batch_id)" placeholder="Lote da matéria-prima" />
                          <p v-if="editingSample?.inventory_batch_id" class="ds-field-hint">O lote e o fornecedor vêm do inventário.</p>
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-batch">Batch / OP</label>
                          <BaseInput id="qc-batch" v-model="form.client_submitted_info.batch" type="text" class="ds-field" placeholder="Batch interno ou OP" />
                        </div>
                        <div class="ds-field-group">
                          <label class="ds-field-label" for="qc-supplier">Fornecedor</label>
                          <BaseInput id="qc-supplier" v-model="form.client_submitted_info.supplier_name" type="text" class="ds-field" :readonly="Boolean(editingSample?.inventory_batch_id)" placeholder="Fornecedor ou origem interna" />
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div v-show="intakeStep === 1" data-entry-step="1" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-product">Produto</label>
                    <BaseSelect id="sample-product" v-model="form.client_submitted_info.product_id" class="ds-field" :disabled="isIssuedIntake" :error="form.errors['client_submitted_info.product_id'] || ''">
                      <option :value="null">Seleccionar depois</option>
                      <option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }}{{ product.matrix && product.matrix !== product.name ? ' · ' + product.matrix : '' }}</option>
                    </BaseSelect>
                  </div>
                  <div v-if="!isInternalRequest" class="ds-field-group">
                    <label class="ds-field-label" for="sample-proposal">Proposta aceite</label>
                    <BaseSelect id="sample-proposal" v-model="form.proposal_id" class="ds-field" :aria-invalid="Boolean(form.errors.proposal_id)">
                      <option value="">Seleccionar depois</option>
                      <option v-for="proposal in acceptedProposals" :key="proposal.id" :value="proposal.id">{{ getProposalLabel(proposal) }}</option>
                    </BaseSelect>
                    <p class="ds-field-hint">Obrigatória antes da entrada em análise.</p>
                    <p v-if="form.errors.proposal_id" class="ds-field-error">{{ form.errors.proposal_id }}</p>
                  </div>
                  <div v-else class="flex items-center border-l-4 border-emerald-500 bg-emerald-50/70 p-4 text-xs font-semibold text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-200">
                    Trabalho interno: o fluxo não depende de proposta aceite.
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-lab">Laboratório <span class="ds-field-required">*</span></label>
                    <BaseSelect id="sample-lab" v-model="form.lab_id" class="ds-field" :disabled="Boolean(editingSample.id)" :error="form.errors.lab_id || ''">
                      <option value="">Seleccione o laboratório</option>
                      <option v-for="lab in labs" :key="lab.id" :value="lab.id">{{ [lab.name, lab.code].filter(Boolean).join(' · ') }}</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-department">Departamento <span class="ds-field-required">*</span></label>
                    <BaseSelect id="sample-department" v-model="form.department_id" class="ds-field" :disabled="isIssuedIntake" :error="form.errors.department_id || ''">
                      <option value="">Seleccione o departamento</option>
                      <option v-for="department in departments" :key="department.id" :value="department.id">{{ [department.name, department.code, canValidate(department.id) ? '' : 'Sem autorização'].filter(Boolean).join(' · ') }}</option>
                    </BaseSelect>
                    <p v-if="form.department_id && !canValidate(form.department_id)" class="ds-field-error" role="status">
                      A sua qualificação não permite validar a recepção neste departamento.
                    </p>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="received-at">Data de recepção</label>
                    <DateTimePicker id="received-at" v-model="form.received_at" type="datetime-local" class="ds-field" :error="form.errors.received_at || ''" />
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="sample-packaging">Embalagem</label>
                    <BaseSelect id="sample-packaging" v-model="form.packaging_id" class="ds-field">
                      <option value="">Seleccione a embalagem</option>
                      <option v-for="packaging in packagingCategories" :key="packaging.id" :value="packaging.id">{{ [packaging.name, packaging.code].filter(Boolean).join(' · ') }}</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group col-span-full">
                    <label class="ds-field-label" for="sample-warehouse">Armazém <span class="ds-field-required">*</span></label>
                    <BaseSelect id="sample-warehouse" v-model="form.warehouse_id" class="ds-field" :disabled="isIssuedIntake" :error="form.errors.warehouse_id || ''">
                      <option value="">Seleccione o armazém</option>
                      <option v-for="warehouse in availableWarehouses" :key="warehouse.id" :value="warehouse.id">{{ [warehouse.name, warehouse.address, warehouse.code].filter(Boolean).join(' · ') || 'Local ' + warehouse.id }}</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group md:col-span-2 xl:col-span-3">
                    <label class="ds-field-label" for="sample-profiles">Perfis analíticos</label>
                    <BaseSelect id="sample-profiles" v-model="form.client_submitted_info.requested_profile_ids" multiple class="ds-field" :disabled="isIssuedIntake" :error="form.errors['client_submitted_info.requested_profile_ids'] || ''">
                      <option v-for="profile in availableProfiles" :key="profile.id" :value="profile.id">
                        {{ profile.name }}{{ profile.analysis_type ? ' · ' + profile.analysis_type : '' }}{{ profile.parameter_count ? ' · ' + profile.parameter_count + (profile.parameter_count === 1 ? ' parâmetro' : ' parâmetros') : '' }}
                      </option>
                    </BaseSelect>
                    <p v-if="isIssuedIntake" class="ds-field-hint">Perfis preservados do âmbito emitido.</p>
                    <p v-else-if="selectedProduct && form.department_id && !availableProfiles.length" class="ds-field-error" role="status">
                      Não há perfis para esta combinação. Confira o produto e o departamento.
                    </p>
                    <p v-else-if="repeatedPlan?.scope_changed && isInternalRawMaterialQc" class="ds-field-hint">Seleccione explicitamente os perfis para este novo lote.</p>
                    <p v-else-if="selectedProduct" class="ds-field-hint">Sem selecção manual, serão incluídos todos os perfis deste produto no departamento.</p>
                    <p v-else class="ds-field-hint">Seleccione os perfis pedidos. Indique o produto para criar as análises na recepção.</p>
                  </div>
                </div>

                <div v-if="selectedProduct || selectedProfileSummaries.length" class="ds-command-toolbar p-4">
                  <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <h3 class="ds-heading text-sm">Parâmetros previstos</h3>
                      <p class="mt-1 text-xs text-[color:var(--ds-text-soft)]">
                        {{ (isIssuedIntake ? form.client_submitted_info.matrix_description : selectedProduct?.matrix) || selectedProduct?.matrix || 'Matriz por confirmar' }} · {{ selectedProfileSummaries.length }} {{ selectedProfileSummaries.length === 1 ? 'perfil' : 'perfis' }} · {{ requiredParameterPreview.length }} {{ requiredParameterPreview.length === 1 ? 'parâmetro' : 'parâmetros' }}
                      </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                      <span v-for="profile in selectedProfileSummaries" :key="profile.id" class="ds-chip">{{ profile.name }}</span>
                    </div>
                  </div>
                  <div v-if="requiredParameterPreview.length" class="mt-4 grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                    <article v-for="parameter in requiredParameterPreview" :key="parameter.id" class="border-l-2 border-primary-400 bg-[color:var(--ds-panel-raised)] px-3 py-2">
                      <p class="text-sm font-bold text-[color:var(--ds-text)]">{{ parameter.name }}</p>
                      <p class="mt-1 text-xs text-[color:var(--ds-text-soft)]">{{ parameter.code || 'Sem código' }} · {{ parameter.profiles.join(', ') }}</p>
                    </article>
                  </div>
                </div>
                <section class="space-y-4 border-t border-[var(--pl-line)] pt-5" aria-labelledby="decision-rule-heading">
                  <div>
                    <h3 id="decision-rule-heading" class="font-semibold">Relatório e acordo de conformidade</h3>
                    <p class="ds-field-hint mt-1">Registe a regra acordada antes dos ensaios. A aceitação de uma proposta, por si só, não comprova este acordo.</p>
                  </div>
                  <div class="grid gap-4 md:grid-cols-2">
                    <BaseSelect id="decision-rule" v-model="form.client_submitted_info.decision_rule" label="Conteúdo do relatório" :disabled="isIssuedIntake" :error="form.errors['client_submitted_info.decision_rule']">
                      <option v-if="isIssuedIntake && !['results_only', 'simple_acceptance', 'guard_band_expanded_uncertainty'].includes(form.client_submitted_info.decision_rule)" :value="form.client_submitted_info.decision_rule">Regra histórica · {{ form.client_submitted_info.decision_rule || 'Aceitação simples por defeito' }}</option>
                      <option value="results_only">Resultados sem declaração de conformidade</option>
                      <option value="simple_acceptance">Aceitação simples</option>
                      <option value="guard_band_expanded_uncertainty">Banda de guarda igual à incerteza expandida</option>
                    </BaseSelect>
                    <DateTimePicker id="report-deadline" v-model="form.client_submitted_info.report_due_on" label="Data acordada para entrega (opcional)" type="date" :error="form.errors['client_submitted_info.report_due_on']" />
                    <BaseSelect id="entry-priority" v-model="form.client_submitted_info.priority" label="Prioridade" :options="[{ value: 'normal', label: 'Normal' }, { value: 'urgent', label: 'Urgente' }]" hint="As amostras urgentes ficam no topo da fila." :error="form.errors['client_submitted_info.priority']" />
                  </div>
                  <p v-if="form.client_submitted_info.decision_rule === 'simple_acceptance'" class="ds-field-hint">Compara o resultado directamente com os limites; a incerteza não reduz o intervalo de aceitação.</p>
                  <p v-if="form.client_submitted_info.decision_rule === 'guard_band_expanded_uncertainty'" class="ds-field-hint">Aceita apenas quando resultado ± U está dentro dos limites. Cada parâmetro apreciado exige incerteza expandida e factor de expansão.</p>
                  <template v-if="isIssuedIntake || retainedRuleAgreement">
                    <p v-if="form.client_submitted_info.decision_rule_agreement" class="ds-copy text-sm">
                      Acordo com {{ form.client_submitted_info.decision_rule_agreement.agreed_with }} em {{ form.client_submitted_info.decision_rule_agreement.agreed_on }} · Referência: {{ form.client_submitted_info.decision_rule_agreement.reference }}.
                      Registado pela recepção. Consulte a fonte original. A regra e a evidência ficam fixas após o registo LIMS.
                    </p>
                    <p v-else-if="form.client_submitted_info.decision_rule !== 'results_only'" class="ds-field-hint">Acordo histórico não registado. Consulte o responsável técnico e a documentação original; não confirme retroactivamente nesta correcção.</p>
                  </template>
                  <div v-else-if="['simple_acceptance', 'guard_band_expanded_uncertainty'].includes(form.client_submitted_info.decision_rule)" class="space-y-4">
                    <div class="grid gap-4 md:grid-cols-2">
                      <BaseInput id="rule-reference" v-model="form.client_submitted_info.decision_rule_reference" label="Referência do acordo" required maxlength="500" placeholder="Contrato, proposta com regra explícita ou mensagem do cliente" :error="form.errors['client_submitted_info.decision_rule_reference']" />
                      <BaseInput id="rule-agreed-with" v-model="form.client_submitted_info.decision_rule_agreed_with" label="Pessoa que acordou a regra" required maxlength="255" :error="form.errors['client_submitted_info.decision_rule_agreed_with']" />
                      <DateTimePicker id="rule-date" v-model="form.client_submitted_info.decision_rule_agreed_on" label="Data do acordo" type="date" required :error="form.errors['client_submitted_info.decision_rule_agreed_on']" />
                    </div>
                    <label class="flex items-start gap-3 text-sm"><CheckboxInput id="rule-confirmed" v-model="form.client_submitted_info.decision_rule_confirmed" /><span>Conferi a fonte indicada e confirmo que esta regra foi acordada para este pedido. Este registo não substitui a confirmação do cliente.</span></label>
                    <p class="ds-field-hint">Para incluir a declaração, complete os dados do acordo e assinale a confirmação antes de registar ou adicionar à fila.</p>
                    <p v-if="form.errors['client_submitted_info.decision_rule_confirmed']" class="ds-field-error" role="alert">{{ form.errors['client_submitted_info.decision_rule_confirmed'] }}</p>
                  </div>
                </section>
              </div>

              <div v-show="intakeStep === 2" data-entry-step="2">
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                  <div v-for="field in technicalIdentityFields" :key="field.key" class="ds-field-group">
                    <label class="ds-field-label" :for="'technical-' + field.key">{{ field.label }}</label>
                    <BaseInput
                      :id="'technical-' + field.key"
                      v-model="form.client_submitted_info[field.key]"
                      :type="field.type || 'text'"
                      class="ds-field"
                      :error="form.errors[`client_submitted_info.${field.key}`] || ''"
                      :placeholder="field.placeholder"
                    />
                  </div>
                  <details class="md:col-span-2 xl:col-span-3" :open="shippingIdentityFields.some(field => form.client_submitted_info[field.key] || form.errors[`client_submitted_info.${field.key}`])">
                    <summary class="cursor-pointer py-2 text-sm font-semibold text-[var(--ds-text)]">Transporte e importação <span class="font-normal text-[var(--ds-text-soft)]">· se aplicável</span></summary>
                    <div class="mt-3 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                      <div v-for="field in shippingIdentityFields" :key="field.key" class="ds-field-group">
                        <label class="ds-field-label" :for="'technical-' + field.key">{{ field.label }}</label>
                        <BaseInput :id="'technical-' + field.key" v-model="form.client_submitted_info[field.key]" type="text" class="ds-field" :error="form.errors[`client_submitted_info.${field.key}`] || ''" :placeholder="field.placeholder" />
                      </div>
                    </div>
                  </details>
                </div>
              </div>

              <div v-show="intakeStep === 3" data-entry-step="3">
                <div class="grid gap-4 md:grid-cols-2">
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="conditioning-status">Decisão de aceitação</label>
                    <BaseSelect id="conditioning-status" v-model="form.client_submitted_info.conditioning_status" class="ds-field">
                      <option :value="null">Não avaliado</option>
                      <option value="accepted">Aceite</option>
                      <option value="restricted">Aceite com restrições</option>
                      <option value="rejected">Rejeitado / quarentena</option>
                    </BaseSelect>
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="packaging-condition">Estado da embalagem</label>
                    <BaseInput id="packaging-condition" v-model="form.client_submitted_info.packaging_condition" type="text" class="ds-field" placeholder="Íntegra, húmida, violada..." />
                  </div>
                  <div class="ds-field-group">
                    <label class="ds-field-label" for="temperature-condition">Condição térmica</label>
                    <BaseInput id="temperature-condition" v-model="form.client_submitted_info.temperature_condition" type="text" class="ds-field" placeholder="2-8 °C, ambiente, congelada..." />
                  </div>
                  <div class="ds-field-group md:col-span-2">
                    <label class="ds-field-label" for="integrity-observations">Observações de integridade</label>
                    <textarea id="integrity-observations" v-model="form.client_submitted_info.integrity_observations" rows="3" class="ds-field" placeholder="Volume, lacre, identificação e desvios visuais..."></textarea>
                  </div>
                  <div class="ds-field-group md:col-span-2">
                    <label class="ds-field-label" for="custody-notes">Cadeia de custódia e condicionamento</label>
                    <textarea id="custody-notes" v-model="form.client_submitted_info.chain_of_custody_notes" rows="3" class="ds-field" placeholder="Transporte, recipiente secundário e acções correctivas..."></textarea>
                  </div>
                  <div class="ds-field-group md:col-span-2">
                    <label class="ds-field-label" for="requested-services">Serviços solicitados</label>
                    <textarea id="requested-services" v-model="form.requested_services" rows="3" class="ds-field" :readonly="isIssuedIntake" placeholder="Análises e serviços solicitados..."></textarea>
                  </div>
                  <div class="ds-field-group md:col-span-2">
                    <label class="ds-field-label" for="sample-observations">Observações gerais</label>
                    <textarea id="sample-observations" v-model="form.obs" rows="3" class="ds-field" placeholder="Notas adicionais..."></textarea>
                  </div>
                </div>
              </div>

              <div v-if="intakeStep === 4" class="intake-review">
                <div v-if="missingFields.length" class="pl-banner pl-banner-bad mb-4" role="alert">
                  <p class="font-semibold">Falta confirmar</p>
                  <button v-for="field in missingFields" :key="field.id" type="button" class="min-h-11 pr-4 underline"
                    @click="goToStep(field.step, field.id)">{{ field.label }}</button>
                </div>
                <section v-for="(section, index) in intakeReview" :key="intakeSteps[index]">
                  <button type="button" class="intake-revise" @click="goToStep(index)">
                    {{ intakeSteps[index] }}<Pencil class="size-4" aria-hidden="true" />
                  </button>
                  <dl>
                    <div v-for="[key, value] in section" :key="key">
                      <dt>{{ key }}</dt><dd>{{ value === 0 ? '0' : value || 'Por indicar' }}</dd>
                    </div>
                  </dl>
                </section>
              </div>
            </fieldset>
          </div>

          <div class="intake-actions">
            <button v-if="intakeStep > 0" type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="goToStep(intakeStep - 1)">
              <ArrowLeft aria-hidden="true" /><span class="max-[375px]:sr-only">Anterior</span>
            </button>
            <a v-if="manualSampleQueue.length && intakeStep === 0" class="ds-button ds-button-ghost" href="#manual-queue">Rever fila ({{ manualSampleQueue.length }})</a>
            <span v-if="stepMissing.length" class="intake-required" role="status">
              <button type="button" class="underline" @click="goToStep(stepMissing[0].step, stepMissing[0].id)">
                {{ stepMissing.length === 1 ? 'Falta 1 campo' : 'Faltam ' + stepMissing.length + ' campos' }}
              </button>
            </span>
            <button v-if="intakeStep < 4" type="button" class="ds-button ds-button-primary ml-auto" :disabled="saving" @click="goToStep(intakeStep + 1)">
              {{ intakeStep === 3 ? 'Rever entrada' : 'Seguinte' }}<ArrowRight aria-hidden="true" />
            </button>
            <template v-else>
              <button v-if="!editingSample.id && !manualBatchMode" type="button" class="ds-button ds-button-ghost ml-auto"
                :disabled="saving || !isFormValid || manualSampleQueue.length >= 50" @click="addCurrentSampleToManualQueue">
                <QueueListIcon aria-hidden="true" />Adicionar à fila manual
              </button>
              <button type="submit" class="ds-button ds-button-primary" :class="{ 'ml-auto': manualBatchMode || editingSample.id }"
                :disabled="saving || !isFormValid || (manualBatchMode && queueEdit === null && manualSampleQueue.length >= 50)">
                <CheckCircleIcon aria-hidden="true" />
                {{ form.processing ? 'A guardar…' : queueEdit !== null ? 'Guardar na fila' : manualBatchMode ? 'Adicionar à fila manual' : editingSample.id ? 'Actualizar amostra' : 'Registar amostra' }}
              </button>
            </template>
          </div>
        </form>
      </section>

      <section v-if="manualBatchMode || manualSampleQueue.length" id="manual-queue" tabindex="-1" class="grid gap-4">
        <article class="ds-panel overflow-hidden">
          <div class="flex items-start justify-between gap-4 border-b border-[color:var(--ds-border)] px-5 py-4">
            <div>
              <p class="ds-kicker">Fila manual</p>
              <h2 class="ds-heading mt-1 text-base">{{ manualSampleQueue.length === 1 ? '1 amostra preparada' : manualSampleQueue.length + ' amostras preparadas' }}</h2>
            </div>
            <button type="button" class="ds-button ds-button-secondary" :disabled="!manualSampleQueue.length || saving || queueEdit !== null" @click="clearingQueue = true">Limpar</button>
          </div>
          <div v-if="manualSampleQueue.length" class="divide-y divide-[color:var(--ds-border)]">
            <article v-for="(queueItem, index) in manualSampleQueue" :key="queueItem.key" class="flex flex-col gap-3 px-5 py-4 lg:flex-row lg:items-center lg:justify-between">
              <div class="min-w-0">
                <p class="text-xs font-bold uppercase text-[color:var(--ds-text-soft)]">Amostra {{ index + 1 }}</p>
                <h3 class="mt-1 break-words text-sm font-bold text-[color:var(--ds-text)]">{{ queueItem.payload.name }}</h3>
                <p class="mt-1 text-xs text-[color:var(--ds-text-muted)]">{{ [queueItem.payload.code || 'Código automático', queueItem.customer, queueItem.product, queueItem.payload.client_submitted_info.lot].filter(Boolean).join(' · ') }}</p>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="ds-button ds-button-secondary" :disabled="saving || queueItem.key === queueEdit" @click="openQueuedSample(queueItem)">
                  {{ queueItem.key === queueEdit ? 'Em edição' : 'Editar' }}
                </button>
                <button type="button" class="ds-button ds-button-ghost" v-if="!queueItem.payload.portal_request_id" :disabled="saving || manualSampleQueue.length >= 50" @click="openQueuedSample(queueItem, true)">Usar como base</button>
                <button type="button" class="ds-table-action ds-table-action-danger" title="Remover" :disabled="saving || queueItem.key === queueEdit" :aria-label="'Remover amostra '+(index + 1)" @click="removeManualQueueItem(queueItem)">
                  <TrashIcon class="h-4 w-4" />
                  <span class="sr-only">Remover</span>
                </button>
              </div>
            </article>
          </div>
          <div v-else class="p-5">
            <div class="ds-empty-state px-5 py-8 text-center text-sm text-[color:var(--ds-text-muted)]">Preencha o formulário e adicione a primeira amostra à fila.</div>
          </div>
          <div class="flex flex-col gap-3 border-t border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div v-if="bulkForm.hasErrors" class="ds-field-error" role="alert">
              <p v-for="(message, field) in bulkForm.errors" :key="field">{{ message }}</p>
            </div>
            <span v-else-if="!batchQualified" class="ds-field-error" role="status">Reveja a fila. A sua qualificação não abrange todos os departamentos.</span>
            <span v-else class="ds-copy">{{ intakeDraft ? 'Termine ou feche o formulário antes de registar a fila.' : 'Só serão registadas as amostras desta fila.' }}</span>
            <button type="button" class="ds-button ds-button-primary" :disabled="!manualSampleQueue.length || !batchQualified || saving || intakeDraft" @click="submitManualBatch">
              <CheckCircleIcon class="h-4 w-4" />
              {{ bulkForm.processing ? 'A registar...' : 'Registar fila' }}
            </button>
          </div>
        </article>

      </section>
    </template>

    <template v-else>
      <section class="grid gap-4 xl:grid-cols-[minmax(0,1.35fr)_minmax(19rem,0.65fr)]">
        <div class="space-y-4">
          <div class="flex flex-wrap gap-3">
            <button v-if="hasPermission('delete_samples') && !showDiscardForm" type="button" class="ds-button ds-button-danger"
              :disabled="!discardableSamples.length || saving" @click="prepareForDiscard()">
              <PlusCircleIcon class="size-4" aria-hidden="true" /> Novo descarte
            </button>
            <a class="ds-button ds-button-secondary" :href="route('vap_samples.discards.export', { method: discardMethodFilter || undefined })" download>
              <ArrowDownTrayIcon class="size-4" aria-hidden="true" /> Exportar registos
            </a>
          </div>
          <p v-if="!discardableSamples.length" class="ds-copy">Nenhuma amostra disponível para descarte.</p>
          <section v-if="showDiscardForm" class="ds-panel overflow-hidden">
            <div class="border-b border-[color:var(--ds-border)] bg-rose-50/70 px-5 py-4 dark:bg-rose-500/10">
              <p class="text-xs font-bold uppercase text-rose-700 dark:text-rose-300">Operação irreversível</p>
              <h2 id="discard-title" tabindex="-1" class="mt-1 text-lg font-semibold text-[var(--pl-bad)]">
                {{ selectedSample ? 'Descartar: ' + selectedSample.name : 'Registar descarte' }}
              </h2>
            </div>
            <form class="grid gap-4 p-4 sm:p-5 md:grid-cols-2" @submit.prevent="confirmingDiscard = true">
              <div v-if="discardForm.hasErrors" class="ds-field-error md:col-span-2" role="alert">
                <p v-for="(message, field) in discardForm.errors" :key="field">{{ message }}</p>
              </div>
              <div class="ds-field-group">
                <label class="ds-field-label" for="discard-sample">Amostra <span class="ds-field-required">*</span></label>
                <BaseSelect id="discard-sample" v-model="discardForm.sample_id" class="ds-field" :aria-invalid="Boolean(discardForm.errors.sample_id)">
                  <option value="">Seleccione uma amostra</option>
                  <option v-for="sample in discardableSamples" :key="sample.id" :value="sample.id">{{ sample.code }} - {{ sample.name }} ({{ sampleStatusLabels[sample.status] || sample.status }})</option>
                </BaseSelect>
                <p v-if="discardForm.errors.sample_id" class="ds-field-error">{{ discardForm.errors.sample_id }}</p>
              </div>
              <div class="ds-field-group">
                <label class="ds-field-label" for="discard-method">Método <span class="ds-field-required">*</span></label>
                <BaseSelect id="discard-method" v-model="discardForm.discard_method" class="ds-field" :aria-invalid="Boolean(discardForm.errors.discard_method)">
                  <option value="">Seleccione o método</option>
                  <option v-for="(name, key) in discardMethods" :key="key" :value="key">{{ name }}</option>
                </BaseSelect>
                <p v-if="discardForm.errors.discard_method" class="ds-field-error">{{ discardForm.errors.discard_method }}</p>
              </div>
              <div class="ds-field-group">
                <label class="ds-field-label" for="discard-quantity">Quantidade <span class="ds-field-required">*</span></label>
                <BaseInput id="discard-quantity" v-model="discardForm.qty" type="text" class="ds-field" :aria-invalid="Boolean(discardForm.errors.qty)" placeholder="250 g, 500 ml, 1 unidade" />
                <p v-if="discardForm.errors.qty" class="ds-field-error">{{ discardForm.errors.qty }}</p>
              </div>
              <div class="ds-field-group">
                <label class="ds-field-label" for="discarded-at">Data do descarte</label>
                <DateTimePicker id="discarded-at" v-model="discardForm.discarded_at" type="datetime-local" class="ds-field" />
              </div>
              <div class="flex flex-col-reverse gap-2 border-t border-[var(--ds-border)] pt-4 sm:flex-row sm:justify-end md:col-span-2">
                <button type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="closeDiscard">Cancelar</button>
                <button type="submit" class="ds-button ds-button-danger" :disabled="discardForm.processing || !isDiscardFormValid">
                  <TrashIcon class="h-4 w-4" />
                  {{ discardForm.processing ? 'A registar…' : 'Rever descarte' }}
                </button>
              </div>
            </form>
          </section>

          <section class="ds-table-shell">
            <div class="ds-table-summary flex-col items-stretch px-5 py-4 sm:flex-row sm:items-center">
              <div>
                <h2 class="ds-heading text-base">Descartes recentes</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">{{ counted(filteredDiscards.length, 'registo visível', 'registos visíveis') }}.</p>
              </div>
              <div class="sm:w-56">
                <label class="sr-only" for="discard-method-filter">Método de descarte</label>
                <BaseSelect id="discard-method-filter" v-model="discardMethodFilter" class="ds-field">
                  <option value="">Todos os métodos</option>
                  <option v-for="(name, key) in discardMethods" :key="key" :value="key">{{ name }}</option>
                </BaseSelect>
              </div>
            </div>

            <div v-if="filteredDiscards.length === 0" class="p-5">
              <div class="ds-empty-state px-5 py-10 text-center">
                <ArchiveBoxXMarkIcon class="mx-auto h-8 w-8 text-[color:var(--ds-text-soft)]" />
                <h3 class="ds-heading mt-3 text-sm">Nenhum descarte encontrado</h3>
                <p class="ds-copy mt-1 text-xs">{{ discardMethodFilter ? 'Altere o método seleccionado.' : 'Ainda não existem registos de descarte.' }}</p>
              </div>
            </div>

            <div v-else class="overflow-x-auto">
              <DataTable class="min-w-full align-middle">
                <thead class="ds-table-head">
                  <tr>
                    <th class="ds-table-heading px-5 py-3 text-left">Amostra</th>
                    <th class="ds-table-heading px-5 py-3 text-left">Método</th>
                    <th class="ds-table-heading px-5 py-3 text-left">Quantidade</th>
                    <th class="ds-table-heading px-5 py-3 text-left">Data / responsável</th>
                    <th class="ds-table-heading px-5 py-3 text-right">Evidência</th>
                  </tr>
                </thead>
                <tbody class="ds-table-body divide-y divide-[color:var(--ds-border)]">
                  <tr v-for="discard in filteredDiscards" :key="discard.id" class="ds-table-row">
                    <td class="px-5 py-3">
                      <span class="block text-sm font-bold text-[color:var(--ds-text)]">{{ discard.sample?.name || 'Amostra desconhecida' }}</span>
                      <span class="mt-1 block font-mono text-xs text-[color:var(--ds-text-soft)]">{{ discard.sample?.code || 'Sem código' }}</span>
                    </td>
                    <td class="ds-table-cell px-5 py-3">{{ discardMethods[discard.discard_method] || discard.discard_method }}</td>
                    <td class="ds-table-cell px-5 py-3">{{ discard.qty }}</td>
                    <td class="ds-table-cell px-5 py-3">
                      <span class="block">{{ sampleDate(discard.discarded_at, true) }}</span>
                      <span class="mt-1 block text-xs text-[color:var(--ds-text-soft)]">{{ discard.discarded_by?.name || 'Responsável desconhecido' }}</span>
                    </td>
                    <td class="px-5 py-3 text-right">
                      <button type="button" class="ds-table-action" title="Gerar certificado" @click="generateDiscardPdf(discard.id)">
                        <DocumentArrowDownIcon class="h-4 w-4" />
                        <span class="sr-only">Gerar certificado</span>
                      </button>
                    </td>
                  </tr>
                </tbody>
              </DataTable>
            </div>
          </section>

        </div>

        <aside class="space-y-4">
          <section class="ds-command-surface p-5">
            <h2 class="ds-heading text-base">Histórico de descarte</h2>
            <dl class="mt-5 divide-y divide-[color:var(--ds-border)] border-t border-[color:var(--ds-border)]">
              <div class="flex items-center justify-between py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Total descartado</dt>
                <dd class="text-sm font-bold text-rose-700 dark:text-rose-300">{{ stats.total_discarded || 0 }}</dd>
              </div>
              <div class="flex items-center justify-between py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Este mês</dt>
                <dd class="text-sm font-bold text-[color:var(--ds-text)]">{{ stats.discarded_this_month || 0 }}</dd>
              </div>
              <div class="flex items-center justify-between py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Incineração</dt>
                <dd class="text-sm font-bold text-[color:var(--ds-text)]">{{ getDiscardCountByMethod('incineration') }}</dd>
              </div>
              <div class="flex items-center justify-between py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Autoclave</dt>
                <dd class="text-sm font-bold text-[color:var(--ds-text)]">{{ getDiscardCountByMethod('autoclave') }}</dd>
              </div>
            </dl>
          </section>

          <section v-if="selectedSample && showDiscardForm" class="ds-card p-5">
            <div class="flex items-center gap-2">
              <InformationCircleIcon class="h-5 w-5 text-primary-700 dark:text-primary-300" />
              <h2 class="ds-heading text-base">Amostra seleccionada</h2>
            </div>
            <div class="mt-4 border-l-4 border-primary-500 pl-4">
              <h3 class="text-sm font-bold text-[color:var(--ds-text)]">{{ selectedSample.name }}</h3>
              <p class="mt-1 font-mono text-xs text-[color:var(--ds-text-soft)]">{{ selectedSample.code }}</p>
            </div>
            <dl class="mt-4 divide-y divide-[color:var(--ds-border)]">
              <div class="flex items-center justify-between gap-3 py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Estado</dt>
                <dd><StatusChip :tone="sampleStatusTones[selectedSample.status]">{{ sampleStatusLabels[selectedSample.status] || selectedSample.status }}</StatusChip></dd>
              </div>
              <div class="flex items-center justify-between gap-3 py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Tipo</dt>
                <dd class="text-right text-xs font-bold text-[color:var(--ds-text)]">{{ sampleTypeLabels[selectedSample.sample_type] || selectedSample.sample_type }}</dd>
              </div>
              <div class="flex items-center justify-between gap-3 py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Recepção</dt>
                <dd class="text-right text-xs font-bold text-[color:var(--ds-text)]">{{ sampleDate(selectedSample.received_at, true) }}</dd>
              </div>
              <div v-if="selectedSample.analysis_start_date" class="flex items-center justify-between gap-3 py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Início da análise</dt>
                <dd class="text-right text-xs font-bold text-[color:var(--ds-text)]">{{ sampleDate(selectedSample.analysis_start_date, true) }}</dd>
              </div>
              <div v-if="selectedSample.analysis_end_date" class="flex items-center justify-between gap-3 py-3">
                <dt class="text-xs font-semibold text-[color:var(--ds-text-muted)]">Fim da análise</dt>
                <dd class="text-right text-xs font-bold text-[color:var(--ds-text)]">{{ sampleDate(selectedSample.analysis_end_date, true) }}</dd>
              </div>
            </dl>
          </section>

          <section class="border-l-4 border-rose-500 bg-rose-50 p-4 dark:bg-rose-500/10">
            <div class="flex items-start gap-3">
              <ExclamationTriangleIcon class="mt-1 h-5 w-5 shrink-0 text-rose-700 dark:text-rose-300" />
              <div>
                <h2 class="text-sm font-bold text-rose-950 dark:text-rose-100">Verificação obrigatória</h2>
                <p class="mt-1 text-xs leading-5 text-rose-800 dark:text-rose-200">Confirme o código, método e quantidade. O descarte é irreversível.</p>
              </div>
            </div>
          </section>
        </aside>
      </section>
    </template>

    <DraftGuard :dirty="Boolean(intakeDraft || manualSampleQueue.length || (showDiscardForm && discardForm.isDirty))"
      description="A entrada e a fila manual ainda não registadas serão perdidas." />
    <ConfirmDialog v-if="decision" v-bind="decision" />
    <ConfirmDialog v-if="clearingQueue" title="Limpar a fila manual?" confirm="Limpar fila"
      description="As amostras preparadas serão removidas sem registo." @canceled="clearingQueue = false" @confirmed="clearManualQueue" />
    <ConfirmDialog v-if="confirmingDiscard && selectedSample" title="Confirmar descarte" confirm="Registar descarte"
      :disabled="discardForm.processing" :description="[selectedSample.code, selectedSample.name, discardForm.qty, discardMethods[discardForm.discard_method], sampleDate(discardForm.discarded_at, true)].join(' · ')"
      @canceled="confirmingDiscard = false" @confirmed="submitDiscard" />
  </div>
</template>
<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import PortalAnalysisQueue from '@/Components/customer-requests/PortalAnalysisQueue.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import { sampleDate, sampleStatusLabels, sampleStatusTones, sampleTypeLabels } from '@/Utils/samplePresentation'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { plans, purposes, disciplines } from '@/Support/internalQualityControl.mjs'
import { sampleEntryPayload, sampleTimestampInput } from '@/Utils/sampleEntryForm'
import {
  ChevronRight, ScanLine,
  ArrowLeft, ArrowRight, Pencil, X,
  Rows3 as QueueListIcon,
  CircleCheck as CheckCircleIcon,
  Trash2 as TrashIcon,
  ArchiveX as ArchiveBoxXMarkIcon,
  Info as InformationCircleIcon,
  TriangleAlert as ExclamationTriangleIcon,
  Download as ArrowDownTrayIcon,
  CloudUpload as CloudArrowUpIcon,
  Scale as ScaleIcon,
  CirclePlus as PlusCircleIcon,
  FileDown as DocumentArrowDownIcon,
} from '@lucide/vue'
import { counted } from '@/Utils/presentation.mjs'

const { hasPermission } = usePermission()
const page = usePage()
const flash = computed(() => page.props.flash || {})

// Estado reativo
const activeTab = ref('entry')
const { decision, confirm: ask } = useConfirmation()
const confirmingDiscard = ref(false)
const queueEdit = ref(null)
const copying = ref(false)
let nextKey = 0
const loadingEntry = ref(false)
const repeatedPlan = ref(null)
const intakeDraft = computed(() => Boolean(editingSample.value && (form.isDirty || copying.value || queueEdit.value !== null)))
const intakeStep = ref(0)
const intakeSteps = ['Identificação', 'Âmbito', 'Lote e origem', 'Custódia', 'Revisão']
const clearingQueue = ref(false)
const editingSample = ref(null)
const isIssuedIntake = computed(() => Boolean(editingSample.value?.id && editingSample.value?.collection_product_id))
const manualBatchMode = ref(false)
const manualSampleQueue = ref([])
const showDiscardForm = ref(false)
const discardMethodFilter = ref('')
const importFileInput = ref(null)

// Dados do controlador
const stats = computed(() => page.props.stats || {})
const intakeLinks = computed(() => [
  ['Por iniciar', stats.value.pending_analysis, route('vap_samples.queue', { status: 'POR_INICIAR' })],
  ['Em análise', stats.value.in_progress, route('vap_samples.queue', { status: 'EN_PROGRESO' })],
  ['CQ interno', stats.value.internal_qc_samples, route('vap_samples.internal_qc')],
])
const discardableSamples = computed(() => page.props.discardableSamples || [])
const recentDiscards = computed(() => page.props.recentDiscards || [])
const customers = computed(() => page.props.customers || [])
const acceptedProposals = computed(() => page.props.acceptedProposals || [])
const products = computed(() => page.props.products || [])
const profiles = computed(() => page.props.profiles || [])
const labs = computed(() => page.props.labs || [])
const departments = computed(() => page.props.departments || [])
const warehouses = computed(() => page.props.warehouses || [])
const packagingCategories = computed(() => page.props.packagingCategories || [])
const internalQualityControlPath = computed(() => page.props.internalQualityControlPath || {})

const intakeOptions = [
  { icon: PlusCircleIcon, label: 'Entrada individual', hint: 'Registar uma amostra.', select: () => newSample() },
  { icon: QueueListIcon, label: 'Fila manual', hint: 'Preparar até 50 amostras.', select: () => newSample(true) },
  { icon: CloudArrowUpIcon, requiresQualification: true, label: 'Importação em lote', hint: 'Escolher um ficheiro.', select: () => importFileInput.value?.click() },
  { icon: ScaleIcon, label: 'CQ de matéria-prima', hint: 'Controlo interno sem proposta.', select: () => newInternalQcSample('microbiology_and_chemistry') },
]

const technicalIdentityFields = [
  { key: 'lot', label: 'Lote', placeholder: 'Lote / batch do cliente' },
  { key: 'origin', label: 'Origem', placeholder: 'Fornecedor, país, linha ou unidade' },
  { key: 'location', label: 'Local de colheita', placeholder: 'Local físico ou ponto de amostragem' },
  { key: 'sampling_plan_ref', label: 'Plano de amostragem', placeholder: 'Plano, norma ou referência' },
  { key: 'quantity', label: 'Quantidade recebida', placeholder: '2 kg, 500 ml' },
  { key: 'collected_qty', label: 'Quantidade colhida', placeholder: '3 frascos' },
  { key: 'temperature_value', label: 'Temperatura', placeholder: '4 °C, ambiente' },
  { key: 'production_date', label: 'Produção', type: 'date' },
  { key: 'expiry_date', label: 'Validade', type: 'date' },
]

const shippingIdentityFields = [
  { key: 'container_no', label: 'Contentor', placeholder: 'Número do contentor' },
  { key: 'du_no', label: 'DU', placeholder: 'Documento único' },
  { key: 'term_no', label: 'Termo', placeholder: 'Número do termo' },
  { key: 'bl', label: 'BL', placeholder: 'Bill of lading' },
]

function defaultClientSubmittedInfo(overrides = {}) {
  return {
    request_origin: 'client',
    collection_type: page.props.entryWorkflowDefaults?.collection_type || 'direct',
    collection_location: '',
    vehicle_reference: '',
    product_id: null,
    matrix_id: null,
    packaging_id: null,
    requested_profile_ids: [],
    decision_rule: 'results_only',
    decision_rule_reference: '',
    decision_rule_agreed_with: '',
    decision_rule_agreed_on: '',
    decision_rule_confirmed: false,
    report_due_on: '',
    priority: 'normal',
    conditioning_status: null,
    quality_control_purpose: null,
    analysis_discipline: null,
    material_category: null,
    qc_decision: null,
    lot: '',
    batch: '',
    origin: '',
    location: '',
    quantity: '',
    collected_qty: '',
    production_date: '',
    expiry_date: '',
    temperature_value: '',
    container_no: '',
    du_no: '',
    term_no: '',
    bl: '',
    sampling_plan_ref: '',
    supplier_name: '',
    packaging_condition: '',
    temperature_condition: '',
    integrity_observations: '',
    chain_of_custody_notes: '',
    ...overrides,
  }
}

// Formulário de entrada de amostra
const form = useForm({
  name: '',
  code: '',
  sample_type: '',
  proposal_id: '',
  portal_request_id: '',
  customer_request_id: '',
  customer_id: '',
  lab_id: page.props.laboratory?.active_lab?.id ?? '',
  department_id: '',
  warehouse_id: '',
  packaging_id: '',
  received_at: '',
  requested_services: '',
  obs: '',
  status: 'POR_INICIAR',
  analysis_start_date: '',
  analysis_end_date: '',
  collected_by_lab: false,
  collected_at: '',
  client_submitted_info: defaultClientSubmittedInfo(),
})
const emptyEntry = JSON.parse(JSON.stringify(form.data()))
const availableWarehouses = computed(() => warehouses.value.filter((warehouse) => String(warehouse.customer_id) === String(form.customer_id)))

watch(() => [form.customer_id, form.warehouse_id], () => {
  if (loadingEntry.value || isIssuedIntake.value) return
  if (!availableWarehouses.value.some(warehouse => warehouse.id === Number(form.warehouse_id))) form.warehouse_id = ''
  const proposal = acceptedProposals.value.find(item => item.id === Number(form.proposal_id))
  if (proposal && (proposal.customer_id !== Number(form.customer_id)
    || (proposal.warehouse_id && proposal.warehouse_id !== Number(form.warehouse_id)))) form.proposal_id = ''
})

form.transform((data) => sampleEntryPayload(data, editingSample.value?.id ? editingSample.value : null))

// Formulário de descarte
const discardForm = useForm({
  sample_id: '',
  discard_method: '',
  qty: '',
  discarded_at: '',
  lab_id: '',
  department_id: ''
})

const importForm = useForm({
  file: null,
})

const bulkForm = useForm({
  samples: [],
})

const saving = computed(() => form.processing || bulkForm.processing || importForm.processing || discardForm.processing)
const selectedSample = computed(() => discardableSamples.value.find(sample => Number(sample.id) === Number(discardForm.sample_id)))

const retainedRuleAgreement = computed(() => {
  const agreement = editingSample.value?.client_submitted_info?.decision_rule_agreement
  if (!agreement || agreement.rule !== form.client_submitted_info?.decision_rule) return null
  for (const field of ['lab_id', 'customer_id', 'warehouse_id', 'proposal_id', 'customer_request_id']) {
    if (String(agreement[field] ?? '') !== String(form[field] || '')) return null
  }
  return agreement
})

const intakeDepartments = computed(() => page.props.intakeDepartments ?? [])
const canValidate = id => intakeDepartments.value.includes(null) || intakeDepartments.value.includes(Number(id))
const batchQualified = computed(() => manualSampleQueue.value.every(row => canValidate(row.payload.department_id)))

const missingFields = computed(() => {
  const info = form.client_submitted_info
  const fields = [
    [0, 'sample-name', 'Nome da amostra', form.name?.trim()],
    [0, 'sample-type', 'Tipo', form.sample_type],
    [0, 'sample-customer', 'Cliente', form.customer_id],
    [1, 'sample-lab', 'Laboratório', form.lab_id],
    [1, 'sample-department', form.department_id ? 'Departamento com autorização' : 'Departamento', form.department_id && canValidate(form.department_id)],
    [1, 'sample-warehouse', 'Armazém', form.warehouse_id],
  ]
  if (isInternalRawMaterialQc.value && !isIssuedIntake.value) {
    fields.push([1, 'sample-product', 'Produto do controlo', info.product_id])
    if (repeatedPlan.value?.scope_changed) fields.push([1, 'sample-profiles', 'Confirmar perfis do novo plano', info.requested_profile_ids?.length])
  }
  if (!isIssuedIntake.value && info.product_id && form.department_id && !availableProfiles.value.length) {
    fields.push([1, 'sample-product', 'Produto com perfis neste departamento', false])
  }
  if (!isIssuedIntake.value && !retainedRuleAgreement.value && ['simple_acceptance', 'guard_band_expanded_uncertainty'].includes(info.decision_rule)) {
    fields.push(
      [1, 'rule-reference', 'Referência do acordo', info.decision_rule_reference?.trim()],
      [1, 'rule-agreed-with', 'Pessoa que acordou a regra', info.decision_rule_agreed_with?.trim()],
      [1, 'rule-date', 'Data do acordo', info.decision_rule_agreed_on],
      [1, 'rule-confirmed', 'Confirmação do acordo', info.decision_rule_confirmed],
    )
  }
  return fields.filter(([, , , value]) => !value).map(([step, id, label]) => ({ step, id, label }))
})
const isFormValid = computed(() => !missingFields.value.length)

const isDiscardFormValid = computed(() => {
  return selectedSample.value &&
         discardForm.discard_method &&
         discardForm.qty?.trim()
})

const filteredDiscards = computed(() => discardMethodFilter.value
  ? recentDiscards.value.filter(discard => discard.discard_method === discardMethodFilter.value)
  : recentDiscards.value)

const stepMissing = computed(() => missingFields.value.filter(field => field.step === intakeStep.value))
const intakeReview = computed(() => {
  const info = form.client_submitted_info
  const customer = customers.value.find(row => row.id === Number(form.customer_id))
  const site = availableWarehouses.value.find(row => row.id === Number(form.warehouse_id))
  const proposal = acceptedProposals.value.find(row => row.id === Number(form.proposal_id))
  const condition = { accepted: 'Aceite', restricted: 'Aceite com restrições', rejected: 'Rejeitado ou em quarentena' }
  const rule = {
    results_only: 'Sem declaração de conformidade',
    simple_acceptance: 'Aceitação simples',
    guard_band_expanded_uncertainty: 'Banda de guarda igual à incerteza expandida',
  }
  return [
    [
      ['Amostra', form.name], ['Código', form.code?.trim() || 'Gerado no registo'],
      ['Tipo', sampleTypeLabels[form.sample_type] || form.sample_type], ['Cliente', customer?.name],
      ['Origem', isInternalRequest.value ? 'Trabalho interno' : 'Pedido de cliente'],
      ['Colheita', info.collection_type === 'programmed' ? 'Programada' : 'Directa'],
    ],
    [
      ['Laboratório', labs.value.find(row => row.id === Number(form.lab_id))?.name],
      ['Departamento', departments.value.find(row => row.id === Number(form.department_id))?.name],
      ['Armazém', [site?.name, site?.address].filter(Boolean).join(' · ')],
      ['Recepção', sampleDate(form.received_at, true)],
      ['Produto', selectedProduct.value?.name],
      ...(isInternalRawMaterialQc.value ? [
        ['Disciplina', disciplines[info.analysis_discipline]], ['Objectivo', purposes[info.quality_control_purpose]],
        ['Orientação', plans[info.qc_decision]], ['Fornecedor', info.supplier_name],
      ] : []),
      ['Perfis', selectedProfileSummaries.value.map(profile => profile.name).join(', ')],
      ...(!isInternalRequest.value ? [['Proposta', proposal?.proposal_no || (form.proposal_id ? '#' + form.proposal_id : 'Sem proposta')]] : []),
      ['Relatório', rule[info.decision_rule] || 'Consultar acordo'],
      ...(info.decision_rule !== 'results_only' ? [['Referência', retainedRuleAgreement.value?.reference || info.decision_rule_reference]] : []),
      ['Entrega', info.report_due_on ? sampleDate(info.report_due_on) : 'Sem data acordada'],
      ['Prioridade', info.priority === 'urgent' ? 'Urgente' : 'Normal'],
    ],
    [
      ['Lote', info.lot], ['Quantidade recebida', info.quantity], ['Origem', info.origin], ['Local de colheita', info.location || info.collection_location],
      ...(info.sampling_plan_ref ? [['Plano de amostragem', info.sampling_plan_ref]] : []),
    ],
    [
      ['Decisão', condition[info.conditioning_status] || 'Por avaliar'],
      ['Estado da embalagem', info.packaging_condition], ['Condição térmica', info.temperature_condition],
      ['Cadeia de custódia', info.chain_of_custody_notes],
      ...(info.integrity_observations ? [['Integridade', info.integrity_observations]] : []),
      ...(form.requested_services ? [['Serviços', form.requested_services]] : []),
      ...(form.obs ? [['Observações', form.obs]] : []),
    ],
  ]
})

const selectedProduct = computed(() => products.value.find((product) => product.id === Number(form.client_submitted_info?.product_id)) || null)

const availableProfiles = computed(() => {
  if (isIssuedIntake.value && form.client_submitted_info?.resolved_profiles?.length) {
    return form.client_submitted_info.resolved_profiles
  }

  const ids = selectedProduct.value ? new Set(selectedProduct.value.profile_ids) : null
  return profiles.value.filter(profile => (!ids || ids.has(profile.id))
    && (!form.department_id || profile.department_id === Number(form.department_id)))
})

const selectedProfileIds = computed(() => {
  return (form.client_submitted_info?.requested_profile_ids || []).map((id) => Number(id))
})

const selectedProfileSummaries = computed(() => {
  return selectedProfileIds.value.length
    ? availableProfiles.value.filter((profile) => selectedProfileIds.value.includes(Number(profile.id)))
    : selectedProduct.value && form.department_id ? availableProfiles.value : []

})

const requiredParameterPreview = computed(() => {
  if (isIssuedIntake.value && Array.isArray(form.client_submitted_info?.required_parameters)) {
    return form.client_submitted_info.required_parameters
  }

  const parameterMap = new Map()

  selectedProfileSummaries.value.forEach((profile) => {
    ;(profile.parameters || []).forEach((parameter) => {
      const existing = parameterMap.get(parameter.id)

      if (existing) {
        existing.profiles = [...new Set([...existing.profiles, profile.name])]
        return
      }

      parameterMap.set(parameter.id, {
        id: parameter.id,
        name: parameter.name,
        code: parameter.code,
        profiles: [profile.name],
      })
    })
  })

  return Array.from(parameterMap.values()).sort((left, right) => left.name.localeCompare(right.name))
})

const isInternalRequest = computed(() => form.client_submitted_info?.request_origin === 'internal')
const isInternalRawMaterialQc = computed(() => isInternalRequest.value && ['MATERIA_PRIMA', 'RAW_MATERIAL'].includes(form.sample_type))

const getProposalLabel = (proposal) => {
  if (!proposal) return 'Sem proposta'
  return `${proposal.proposal_no} - ${proposal.customer || 'Cliente'}`
}

const applyAcceptedProposalLineage = (proposal) => {
  if (!proposal) return

  form.proposal_id = proposal.id
  if (isIssuedIntake.value) return
  form.customer_id = proposal.customer_id || ''
  form.warehouse_id = proposal.warehouse_id || ''
  form.department_id = proposal.department_id || ''
  form.name ||= proposal.proposal_no ? `Amostra de ${proposal.proposal_no}` : ''
  form.obs ||= proposal.service_location
    ? `Âmbito comercial aceite. Local do serviço: ${proposal.service_location}`
    : 'Âmbito comercial aceite pelo cliente.'
}

const prefillFromAcceptedProposal = (proposal) => {
  if (!proposal) return

  newSample()
  applyAcceptedProposalLineage(proposal)
}

const prefillFromPortalRequest = (request) => {
  if (!request || !request.remaining_sample_count || request.requires_review) return

  const details = request.details || {}
  const batchSample = request.next_sample_row || null

  newSample()

  form.portal_request_id = request.id
  form.customer_request_id = request.id
  form.customer_id = request.customer_id || ''
  form.warehouse_id = request.warehouse_id || ''
  form.packaging_id = batchSample?.packaging_id || details.packaging_id || ''
  form.name = batchSample?.sample_name || details.sample_name || details.product_name || request.title || ''
  form.sample_type = form.sample_type || 'ROTINA'
  form.requested_services = (request.requested_profile_names || []).join(', ')
  form.obs = [
    request.description,
    batchSample?.product_name ? `Produto declarado: ${batchSample.product_name}` : null,
    batchSample?.matrix ? `Matriz declarada: ${batchSample.matrix}` : details.matrix ? `Matriz declarada: ${details.matrix}` : null,
    batchSample?.lot ? `Lote declarado: ${batchSample.lot}` : details.lot ? `Lote declarado: ${details.lot}` : null,
    batchSample?.notes ? `Notas do cliente: ${batchSample.notes}` : details.notes ? `Notas do cliente: ${details.notes}` : null,
  ]
    .filter(Boolean)
    .join('\n')
  form.client_submitted_info = defaultClientSubmittedInfo({
    request_origin: 'client',
    request_reference: request.reference,
    request_title: request.title,
    preferred_date: request.preferred_date,
    product_id: batchSample?.product_id || details.product_id || null,
    matrix_id: batchSample?.matrix_id || details.matrix_id || null,
    packaging_id: batchSample?.packaging_id || details.packaging_id || null,
    lot: batchSample?.lot ?? details.lot ?? '',
    quantity: batchSample?.quantity ?? details.quantity ?? '',
    requested_profile_ids: details.requested_profiles || [],
    conditioning_status: null,
    packaging_condition: '',
    temperature_condition: '',
    integrity_observations: '',
    chain_of_custody_notes: '',
    batch_sample_index: batchSample?.batch_index ?? null,
    batch_sample: batchSample,
    details,
  })
}

const discardMethods = {
  incineration: 'Incineração', chemical_treatment: 'Tratamento químico', autoclave: 'Autoclave',
  landfill: 'Aterro', recycling: 'Reciclagem', return_to_client: 'Devolução ao cliente',
}
const getDiscardCountByMethod = method => recentDiscards.value.filter(row => row.discard_method === method).length

async function goToStep(index, target = 'intake-title') {
  intakeStep.value = index
  await nextTick()
  const field = document.getElementById(target)
  if (!field) return
  const details = field.closest('details')
  if (details) details.open = true
  field.focus({ preventScroll: true })

  const editor = field.closest('.intake-editor')
  const page = getComputedStyle(document.documentElement)
  const available = (window.visualViewport?.height ?? window.innerHeight)
    - (parseFloat(page.scrollPaddingTop) || 0) - (parseFloat(page.scrollPaddingBottom) || 0)
  if (target === 'intake-title' || field.getBoundingClientRect().bottom - editor.getBoundingClientRect().top <= available) {
    editor.scrollIntoView({ block: 'start', behavior: 'instant' })
  } else {
    field.scrollIntoView({ block: 'center', behavior: 'instant' })
  }
}

function openError(field) {
  const key = field.replace('client_submitted_info.', '').split('.')[0]
  const ids = {
    name: 'sample-name', code: 'sample-code', customer_id: 'sample-customer', department_id: 'sample-department',
    proposal_id: 'sample-proposal', warehouse_id: 'sample-warehouse', lab_id: 'sample-lab',
    product_id: 'sample-product', matrix_id: 'sample-product', packaging_id: 'sample-packaging',
    requested_profile_ids: 'sample-profiles', priority: 'entry-priority', report_due_on: 'report-deadline',
    decision_rule_reference: 'rule-reference', decision_rule_agreed_with: 'rule-agreed-with',
    decision_rule_agreed_on: 'rule-date', decision_rule_confirmed: 'rule-confirmed',
    obs: 'sample-observations', chain_of_custody_notes: 'custody-notes', analysis_discipline: 'qc-discipline',
    quality_control_purpose: 'qc-purpose', supplier_name: 'qc-supplier', batch: 'qc-batch',
  }
  const control = document.getElementById(ids[key] || key.replaceAll('_', '-')) || document.getElementById('technical-' + key)
  const panel = control?.closest('[data-entry-step]')
  if (panel) goToStep(Number(panel.dataset.entryStep), control.id)
  else goToStep(0)
}

const newSample = (batch = false) => {
  loadingEntry.value = true
  repeatedPlan.value = null
  queueEdit.value = null
  copying.value = false
  intakeStep.value = 0
  manualBatchMode.value = batch
  editingSample.value = {}
  form.defaults(emptyEntry)
  form.resetAndClearErrors()
  form.received_at = sampleTimestampInput(new Date())
  nextTick(() => {
    form.defaults()
    loadingEntry.value = false
    goToStep(0)
  })
}

onMounted(() => {
  const workflowProposal = page.props.entryWorkflowDefaults?.proposal

  if (workflowProposal && page.props.entryWorkflowDefaults?.open_form && hasPermission('add_samples')) {
    prefillFromAcceptedProposal(workflowProposal)
  }

  const qc = page.props.entryWorkflowDefaults?.internal_qc
  if (qc && !page.props.editingSample && !workflowProposal && hasPermission('add_samples')) {
    newInternalQcSample(qc.plan?.analysis_discipline || 'microbiology_and_chemistry', qc.source ? qc : null)
  }

  // Corrections and discards open from the sample dossier with the sample already chosen.
  if (page.props.editingSample) {
    editSample(page.props.editingSample)
  }

  const discardId = Number(new URLSearchParams(window.location.search).get('discard'))
  const discardTarget = discardId ? discardableSamples.value.find((sample) => sample.id === discardId) : null
  if (discardTarget && hasPermission('delete_samples')) {
    prepareForDiscard(discardTarget)
  }
})

const addCurrentSampleToManualQueue = () => {
  if (saving.value || !isFormValid.value || (queueEdit.value === null && manualSampleQueue.value.length >= 50)) return

  const payload = JSON.parse(JSON.stringify(form.data()))
  payload.client_submitted_info.manual_entry = true
  payload.code = payload.code?.trim() || ''
  if (payload.code && manualSampleQueue.value.some(row => row.key !== queueEdit.value && row.payload.code === payload.code)) {
    form.setError('code', 'Este código já consta da fila manual. Confirme a etiqueta antes de continuar.')
    goToStep(0, 'sample-code')
    return
  }

  bulkForm.clearErrors()
  const entry = {
    key: queueEdit.value ?? ++nextKey,
    customer: customers.value.find(customer => customer.id === Number(payload.customer_id))?.name,
    product: selectedProduct.value?.name, payload,
  }
  const at = manualSampleQueue.value.findIndex(row => row.key === entry.key)
  if (at < 0) manualSampleQueue.value.push(entry)
  else manualSampleQueue.value[at] = entry
  newSample(true)
}

const openQueuedSample = async (item, copy = false) => {
  if (saving.value || (copy && (manualSampleQueue.value.length >= 50 || item.payload.portal_request_id))) return
  if (intakeDraft.value && !await ask({
    title: 'Substituir o rascunho?', description: 'As alterações por guardar serão descartadas. A fila mantém-se intacta.',
    confirm: 'Substituir', cancel: 'Continuar a editar',
  })) return
  newSample(true)
  const payload = JSON.parse(JSON.stringify(item.payload))
  if (copy) {
    copying.value = true
    payload.code = ''
    payload.received_at = form.received_at
    payload.client_submitted_info.decision_rule_confirmed = false
  } else queueEdit.value = item.key
  Object.assign(form, payload)
}

const removeManualQueueItem = async item => {
  if (saving.value || item.key === queueEdit.value || !await ask({
    title: 'Remover da fila?', description: item.payload.name, confirm: 'Remover', cancel: 'Manter na fila',
  })) return
  bulkForm.clearErrors()
  manualSampleQueue.value = manualSampleQueue.value.filter(row => row.key !== item.key)
}

const clearManualQueue = () => {
  clearingQueue.value = false
  if (queueEdit.value !== null) return
  bulkForm.clearErrors()
  manualSampleQueue.value = []
}

const newInternalQcSample = (discipline = 'chemistry', template = null) => {
  newSample()

  const preset = internalQualityControlPath.value?.presets?.[discipline] || {}
  const disciplineLabel = discipline === 'microbiology_and_chemistry' ? 'Microbiologia e química' : discipline === 'microbiology' ? 'Microbiologia' : 'Química / físico-química'

  form.sample_type = internalQualityControlPath.value.sample_type || 'MATERIA_PRIMA'
  form.department_id = preset.department_id && canValidate(preset.department_id) ? preset.department_id : ''
  form.requested_services = preset.requested_services || `Controlo interno de matéria-prima - ${disciplineLabel}`
  form.client_submitted_info = defaultClientSubmittedInfo({
    request_origin: 'internal',
    quality_control_purpose: 'raw_material_release',
    analysis_discipline: preset.discipline || discipline,
    material_category: 'raw_material',
    qc_decision: 'hold_until_release',
    ...template?.plan,
    collection_type: 'direct',
  })
  if (template) {
    repeatedPlan.value = template
    form.customer_id = template.customer_id || ''
    form.warehouse_id = template.warehouse_id || ''
    form.department_id = template.department_id || ''
    form.client_submitted_info.requested_profile_ids = [...template.plan.requested_profile_ids]
  }
}

const editSample = (sample) => {
  newSample()
  editingSample.value = sample
  const draft = JSON.parse(JSON.stringify(sample))

  // Preencher formulário com dados da amostra
  Object.keys(form.data()).forEach(key => {
    if (draft[key] !== undefined && draft[key] !== null) {
      if (key.includes('_at') || key.includes('_date')) {
        form[key] = sampleTimestampInput(draft[key])
      } else {
        form[key] = draft[key]
      }
    }
  })

  form.client_submitted_info = defaultClientSubmittedInfo(form.client_submitted_info)
  if (sample.collection_product_id) {
    form.client_submitted_info.decision_rule = sample.client_submitted_info?.decision_rule ?? null
  }
}


const prepareForDiscard = (sample = null) => {
  activeTab.value = 'discard'
  discardForm.defaults({ sample_id: '', discard_method: '', qty: '', discarded_at: '', lab_id: '', department_id: '' })
  discardForm.resetAndClearErrors()
  discardForm.sample_id = sample?.id ?? ''
  discardForm.discarded_at = sampleTimestampInput(new Date())
  discardForm.defaults()
  showDiscardForm.value = true
  nextTick(() => document.getElementById('discard-title')?.focus())
}

const closeEntry = async () => {
  if (saving.value) return
  if (!intakeDraft.value || await ask({
    title: 'Fechar sem guardar?', description: 'Só as alterações deste formulário serão descartadas.',
    confirm: 'Fechar formulário', cancel: 'Continuar a editar',
  })) cancelEdit()
}

const cancelEdit = () => {
  queueEdit.value = null
  copying.value = false
  editingSample.value = null
  manualBatchMode.value = false
  form.reset()
  form.clearErrors()
  if (page.props.entryWorkflowDefaults?.internal_qc) {
    const url = new URL(window.location.href)
    url.searchParams.delete('repeat_qc')
    url.searchParams.delete('intake')
    router.replace({ url: url.pathname + url.search, preserveState: true, preserveScroll: true })
  }
}

const writeFeedback = (target, id) => {
  const report = message => {
    target.setError('request', message)
    nextTick(() => document.getElementById(id)?.focus())
    return false
  }
  const unconfirmed = () => report('Sem confirmação do registo. Consulte a lista antes de voltar a enviar.')
  return {
    preserveScroll: 'errors',
    onError: () => nextTick(() => document.getElementById(id)?.focus()),
    onNetworkError: unconfirmed,
    onCancel: unconfirmed,
    onHttpException: ({ status }) => {
      if (status === 403) return report('Operação recusada. Confirme o laboratório, as permissões e a sua qualificação com o responsável técnico.')
      if (status === 401 || status === 419) return report('Sessão expirada. Inicie sessão novamente antes de continuar.')
      return unconfirmed()
    },
  }
}

const submitManualBatch = async () => {
  const count = manualSampleQueue.value.length
  if (!count || !batchQualified.value || intakeDraft.value || saving.value || !await ask({
    title: count === 1 ? 'Registar 1 amostra?' : `Registar ${count} amostras?`,
    description: 'Confirme os códigos e os lotes da fila. As amostras serão registadas em conjunto.',
    confirm: 'Registar fila', cancel: 'Rever fila',
  })) return
  bulkForm.samples = manualSampleQueue.value.map(({ payload }) => sampleEntryPayload(payload))
  bulkForm.post(route('vap_samples.samples.bulk-store'), {
    ...writeFeedback(bulkForm, 'manual-queue'),
    onSuccess: () => {
      manualSampleQueue.value = []
      bulkForm.reset()
      cancelEdit()
    },
  })
}

const closeDiscard = async () => {
  if (saving.value) return
  if (!discardForm.isDirty || await ask({
    title: 'Cancelar o descarte?', description: 'Não será criado nenhum registo.', confirm: 'Descartar rascunho', cancel: 'Continuar a editar',
  })) cancelDiscard()
}

const cancelDiscard = () => {
  showDiscardForm.value = false
  discardForm.reset()
  discardForm.clearErrors()
}

const submitSample = () => {
  if (saving.value || !editingSample.value || !isFormValid.value) return
  const id = editingSample.value.id
  const options = {
    ...writeFeedback(form, 'intake-errors'),
    onSuccess: cancelEdit,
  }
  if (id) form.put(route('vap_samples.samples.update', id), options)
  else form.post(route('vap_samples.samples.store'), options)
}

const submitDiscard = () => {
  confirmingDiscard.value = false
  if (saving.value || !isDiscardFormValid.value) return
  discardForm.lab_id = selectedSample.value.lab_id
  discardForm.department_id = selectedSample.value.department_id
  discardForm.post(route('vap_samples.discards.store'), {
    ...writeFeedback(discardForm, 'discard-title'),
    onSuccess: cancelDiscard,
  })
}

const onImportFileChange = async (event) => {
  const file = event.target.files?.[0]
  if (!file || saving.value || !intakeDepartments.value.length) return
  importFileInput.value?.clear()
  importForm.clearErrors()
  if (!await ask({
    title: 'Importar as amostras?', description: `${file.name} · Confira o laboratório e o conteúdo antes de registar o lote.`,
    confirm: 'Importar lote', cancel: 'Cancelar',
  })) return
  importForm.file = file
  importForm.post(route('vap_samples.samples.import'), {
    ...writeFeedback(importForm, 'file-error'),
    forceFormData: true,
    onFinish: () => importForm.reset(),
  })
}

const generateDiscardPdf = id => window.open(route('vap_samples.discards.pdf', id), '_blank', 'noopener')

// Observadores
watch(() => activeTab.value, () => {
  discardMethodFilter.value = ''
})

watch(() => form.client_submitted_info?.request_origin, (origin) => {
  if (isIssuedIntake.value) return
  if (origin === 'internal') {
    form.proposal_id = ''
    form.portal_request_id = ''
    form.customer_request_id = ''
  }
})

watch(() => [form.customer_id, form.warehouse_id, form.proposal_id, form.portal_request_id, form.client_submitted_info?.decision_rule], () => {
  if (isIssuedIntake.value || loadingEntry.value) return
  form.client_submitted_info.decision_rule_confirmed = false
})

watch(() => form.proposal_id, (proposalId) => {
  if (isIssuedIntake.value || loadingEntry.value) return
  if (!proposalId || form.client_submitted_info?.request_origin === 'internal') {
    return
  }

  const proposal = acceptedProposals.value.find((candidate) => Number(candidate.id) === Number(proposalId))

  if (proposal) {
    applyAcceptedProposalLineage(proposal)
  }
})

watch(() => form.client_submitted_info?.product_id, (productId) => {
  if (isIssuedIntake.value) return
  const product = products.value.find((item) => item.id === Number(productId))

  if (product || !loadingEntry.value) form.client_submitted_info.matrix_id = product?.matrix_id ?? null

  if (product && !loadingEntry.value) {
    const allowedProfileIds = new Set(product.profile_ids)
    form.client_submitted_info.requested_profile_ids = (form.client_submitted_info.requested_profile_ids || [])
      .map((id) => Number(id))
      .filter((id) => allowedProfileIds.has(id))
  }
})

watch(() => form.department_id, (departmentId) => {
  if (isIssuedIntake.value) return
  if (!departmentId) {
    return
  }

  const allowedProfileIds = new Set(
    availableProfiles.value.map((profile) => Number(profile.id))
  )

  form.client_submitted_info.requested_profile_ids = (form.client_submitted_info.requested_profile_ids || [])
    .map((id) => Number(id))
    .filter((id) => allowedProfileIds.has(id))
})

</script>

<style scoped>
.intake-totals { display: grid; grid-template-rows: auto repeat(3, 1fr); background: var(--pl-layer); font-size: var(--type-body); font-variant-numeric: tabular-nums; }
.intake-today, .intake-totals a { display: flex; align-items: center; gap: 8px; padding-inline: 24px; }
.intake-today { padding-block: 12px; justify-content: space-between; background: var(--ink); color: var(--paper); }
.intake-today svg { width: 44%; max-width: 128px; height: auto; }
.intake-today h2 { color: inherit; line-height: 1.5; }
.intake-today strong { display: block; margin-top: 4px; font: 600 var(--type-display)/1 var(--pl-sans); }
.intake-totals a { min-height: 48px; border-top: 1px solid var(--pl-line); color: var(--pl-accent-text); }
.intake-totals a:hover span { text-decoration: underline; text-underline-offset: 4px; }
.intake-totals a strong { margin-left: auto; color: var(--pl-fg); font-size: var(--type-lead); }
.intake-totals a svg { width: 16px; height: 16px; }
@media (max-width: 639px) {
  .intake-today, .intake-totals a { padding-inline: 16px; }
}
.intake-editor { border: 1px solid var(--pl-line); font-size: var(--type-body); }
.intake-top, .intake-heading, .intake-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}
.intake-top { min-height: 56px; background: var(--pl-layer); padding: 4px 8px 4px 16px; }
.intake-tools { display: flex; align-items: center; gap: 8px; }
.intake-tools button { flex: none; width: 44px; height: 44px; padding: 0; }
.intake-steps { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); border-block: 1px solid var(--pl-line); }
@media (min-height: 600px) {
  .intake-content :deep(:is(input, button, textarea, [tabindex])) { scroll-margin-top: 64px; }
}
.intake-steps button {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 12px 4px;
  min-height: 52px;
  color: var(--pl-muted);
  font-weight: 600;
  cursor: pointer;
}
.intake-steps button + button { border-inline-start: 1px solid var(--pl-line); }
.intake-steps button:hover, .intake-steps button[aria-current] {
  background: color-mix(in srgb, var(--pl-accent-text) 6%, var(--pl-bg));
  color: var(--pl-accent-text);
}
.intake-steps button[aria-current] { box-shadow: inset 0 -2px currentColor; }
.intake-steps button span:first-child { display: grid; place-items: center; flex: none; width: 24px; height: 24px; font: 600 var(--type-caption)/1.5 var(--pl-mono); border: 1px solid var(--pl-line-strong); }
.intake-steps button[aria-current] span:first-child { background: var(--action); color: var(--paper); border-color: var(--action); }
@media (min-width: 1024px) {
  .intake-editor { display: grid; grid-template-columns: 13rem minmax(0, 1fr); align-items: start; }
  .intake-navigation { position: sticky; top: var(--topbar-height); }
  .intake-top { display: grid; grid-template-columns: 1fr auto; gap: 4px; }
  .intake-tools { display: contents; }
  .intake-tools a { grid-row: 2; grid-column: 1 / -1; justify-content: flex-start; }
  .intake-editor form { min-height: 100%; border-inline-start: 1px solid var(--pl-line); }
  .intake-steps { grid-template-columns: minmax(0, 1fr); }
  .intake-steps button { justify-content: flex-start; padding-inline: 16px; }
  .intake-steps button + button { border-inline-start: 0; border-top: 1px solid var(--pl-line); }
  .intake-steps button[aria-current] { box-shadow: inset 3px 0 currentColor; }
}
.intake-content { padding: 24px; }
.intake-heading { margin-bottom: 20px; }

.intake-content :deep(.ds-field-group) { min-width: 0; align-content: start; }
.intake-content :deep(textarea) { resize: vertical; }
.intake-actions {
  border-top: 1px solid var(--pl-line);
  padding: 16px 24px;
  background: var(--pl-bg);
  flex-wrap: wrap;
}
.intake-required { font-size: var(--type-body); color: var(--pl-accent-text); }
.intake-required button, .intake-revise { min-height: 44px; cursor: pointer; }
.intake-review .pl-banner, #intake-errors { display: block; overflow-wrap: anywhere; }
.intake-review .pl-banner button, #intake-errors button { max-width: 100%; white-space: normal; text-align: left; }
.intake-review section {
  display: grid;
  grid-template-columns: minmax(160px, 20%) minmax(0, 1fr);
  border-top: 1px solid var(--pl-line);
  gap: 12px;
  padding-block: 12px;
}
.intake-review section:last-child { padding-bottom: 0; }
.intake-revise { align-self: start; display: flex; gap: 12px; align-items: center; color: var(--pl-accent-text); font-weight: 600; }
.intake-revise:hover { text-decoration: underline; }
.intake-review dl { display: grid; gap: 16px; grid-template-columns: repeat(3, minmax(0, 1fr)); padding-block: 8px; }
.intake-review dt { color: var(--pl-muted); font-size: var(--type-caption); }
.intake-review dd { white-space: pre-line; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; font-weight: 600; margin-top: 4px; }

#manual-queue { scroll-margin-top: 16px; }
@media (max-width: 959px) {
  .intake-review section { display: block; }
  .intake-review dl { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 767px) {
  .intake-top { padding-inline: 16px 4px; gap: 4px; }
  .intake-top .ds-button { padding-inline: 12px; min-height: 44px; }
  .intake-content { padding: 20px 16px; }
  .intake-heading { margin-bottom: 16px; }
  .intake-actions { padding: 12px 16px; gap: 8px; }
  .intake-actions .ds-button { min-height: 44px; padding-inline: 12px; gap: 8px; }
  .intake-actions .intake-required { margin-right: auto; }
  .intake-actions .ds-button-ghost { order: 3; width: 100%; }
  .intake-actions:has(.ds-button-ghost) .ds-button-primary { margin-left: auto; }
  .intake-review dl { display: block; }
  .intake-review dl div { display: grid; grid-template-columns: 36% minmax(0, 1fr); gap: 8px; padding-block: 8px; }
  .intake-review dd { margin: 0; }
  .intake-review dt { line-height: 1.75; }
  .intake-review section { padding-block: 4px; }
  .intake-revise { width: 100%; justify-content: space-between; }
}
</style>
