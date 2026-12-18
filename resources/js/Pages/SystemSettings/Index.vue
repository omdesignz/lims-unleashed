<template>
  <div class="pl-page settings-page space-y-5">
    <Head title="Configurações gerais" />
    <fieldset :disabled="form.processing" :aria-busy="form.processing" class="min-w-0 space-y-5 border-0 p-0">
    <PageHeader title="Definições gerais" lede="Identidade, assinatura de documentos e mensagens do laboratório.">
      <template #badges>
        <span v-if="editSettings" class="ds-chip">Edição em curso</span>
      </template>
      <template #actions>
        <button v-if="canEdit && !editSettings" ref="editAction" type="button" :disabled="logoBusy" class="ds-button ds-button-primary" @click="toggleEdit">
          <PencilSquareIcon class="size-4" aria-hidden="true" />
          Editar definições
        </button>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Marca</dt>
        <dd class="pl-cell-text">{{ settings.app_name || 'Não configurada' }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Assinatura</dt>
        <dd class="pl-cell-text">{{ securitySummary.signature_ready ? 'Verificada' : 'Pendente' }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Validação</dt>
        <dd class="pl-cell-text">{{ settings.app_agt_validation_number || 'Sem número' }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Dois factores</dt>
        <dd class="pl-cell-text">{{ securitySummary.two_factor_supported ? 'Disponível' : 'Indisponível' }}</dd>
      </div>
    </dl>

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-[17rem_minmax(0,1fr)]">
      <aside class="min-w-0 xl:sticky xl:top-24 xl:self-start">
        <nav class="settings-nav ds-panel" aria-label="Secções das definições">
          <button v-for="tab in tabs" :key="tab.href" type="button" class="ds-settings-tab group"
            :class="{ 'ds-settings-tab-active': selectedTab === tab.href }" :aria-current="selectedTab === tab.href ? 'location' : undefined"
            @click="selectedTab = tab.href">
            <component :is="tab.icon" class="size-4 shrink-0 xl:mt-1" aria-hidden="true" />
            <span class="min-w-0 flex-1">
              <span class="block text-sm font-semibold">{{ tab.name }}</span>
              <span class="mt-1 hidden text-sm text-[var(--pl-muted)] xl:block">{{ tab.description }}</span>
            </span>
          </button>
        </nav>
      </aside>

      <div class="min-w-0 space-y-4">
        <template v-if="selectedTab === '#general'">
          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-5 py-4">
              <Cog6ToothIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Identificação da aplicação</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Nome e contactos usados nos documentos e nas mensagens.</p>
              </div>
            </div>

            <div class="grid gap-4 p-5 md:grid-cols-2">
              <SettingsField
                v-for="field in identityFields"
                :key="field.key"
                v-model="form[field.key]"
                :label="field.label"
                :type="field.type || 'text'"
                :editing="editSettings"
                :display-value="settings[field.key]"
                :error="form.errors[field.key]"
              />

            </div>
          </section>

          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] px-5 py-4">
              <BuildingOfficeIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Informação institucional do laboratório</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Identificação externa usada em portal, certificados e propostas.</p>
              </div>
            </div>

            <div class="grid gap-4 p-5 md:grid-cols-2">
              <SettingsField
                v-for="field in organizationFields"
                :key="field.key"
                v-model="form[field.key]"
                :label="field.label"
                :type="field.type || 'text'"
                :editing="editSettings"
                :display-value="settings[field.key]"
                :error="form.errors[field.key]"
              />
            </div>

            <div class="border-t border-[color:var(--ds-border)] p-5">
              <h3 class="ds-field-label">Logótipo dos documentos</h3>
              <div class="mt-3">
                <DocumentLogoField :logo-url="documentLogoUrl" :can-edit="canEdit && !editSettings" :revision="settingsRevision" @busy="logoBusy = $event" />
                <p v-if="editSettings" class="ds-field-hint mt-2">Termine a edição para alterar o logótipo em separado.</p>
              </div>
            </div>
          </section>

          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] px-5 py-4">
              <CreditCardIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Dados bancários e palavras-chave</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Informação financeira e palavras-chave usadas nos documentos emitidos.</p>
              </div>
            </div>

            <div class="grid gap-4 p-5 md:grid-cols-2">
              <SettingsField
                v-for="field in bankingFields"
                :key="field.key"
                v-model="form[field.key]"
                :label="field.label"
                :editing="editSettings"
                :display-value="settings[field.key]"
                :multiline="field.multiline"
                :wide="field.multiline"
                :placeholder="field.placeholder"
                :error="form.errors[field.key]"
              />
            </div>
          </section>

          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-5 py-4">
              <PhotoIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Marca e experiência de entrada</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Logótipo e mensagem da página inicial e do início de sessão.</p>
              </div>
            </div>

            <div class="grid gap-5 p-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
              <div class="grid content-start gap-4">
                <SettingsField v-model="form.app_logo_url" label="URL do logótipo" :editing="editSettings" :display-value="settings.app_logo_url" :error="form.errors.app_logo_url" placeholder="https://.../logo.svg" />
                <SettingsField v-model="form.app_login_headline" label="Título do início de sessão" :editing="editSettings" :display-value="settings.app_login_headline" :error="form.errors.app_login_headline" />
                <SettingsField v-model="form.app_login_subheadline" label="Subtítulo do início de sessão" :editing="editSettings" :display-value="settings.app_login_subheadline" :error="form.errors.app_login_subheadline" multiline :rows="3" />
              </div>

              <div class="border border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] p-4">
                <p class="ds-kicker">Pré-visualização</p>
                <div class="mt-4 flex items-center gap-3 border-b border-[color:var(--ds-border)] pb-4">
                  <div class="flex h-14 w-14 shrink-0 items-center justify-center border border-[color:var(--ds-border)] bg-[color:var(--ds-panel)] p-2">
                    <img v-if="form.app_logo_url || settings.app_logo_url" :src="form.app_logo_url || settings.app_logo_url" alt="Logótipo" class="max-h-full max-w-full object-contain" />
                    <SwatchIcon v-else class="h-6 w-6 text-[color:var(--ds-text-soft)]" />
                  </div>
                  <div class="min-w-0">
                    <p class="truncate text-sm font-bold text-[color:var(--ds-text)]">{{ form.app_name || settings.app_name || 'LIMS Unleashed' }}</p>
                    <p class="mt-1 line-clamp-2 text-xs leading-5 text-[color:var(--ds-text-soft)]">{{ form.app_slogan || settings.app_slogan || 'Rastreabilidade e conformidade laboratorial.' }}</p>
                  </div>
                </div>
                <div class="mt-4 border-l-4 p-4" :style="brandPreview.band">
                  <p class="text-xs font-bold uppercase opacity-75">Área interna</p>
                  <h3 class="mt-2 text-lg font-bold">{{ form.app_login_headline || settings.app_login_headline || 'Bem-vindo de volta' }}</h3>
                  <p class="mt-2 text-xs leading-5 opacity-85">{{ form.app_login_subheadline || settings.app_login_subheadline || 'Aceda à operação e mantenha o laboratório sob controlo.' }}</p>
                </div>
              </div>
            </div>
          </section>

          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] px-5 py-4">
              <LanguageIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Apresentação e modo operacional</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Idioma, cores da instituição e utilização do portal.</p>
              </div>
            </div>

            <div class="grid gap-5 p-5 md:grid-cols-2">
              <div class="ds-command-toolbar p-4">
                <p class="text-xs font-bold uppercase text-[color:var(--ds-text-soft)]">Idioma de sessão</p>
                <p class="mt-2 text-sm font-bold text-[color:var(--ds-text)]">{{ currentLanguage }}</p>
              </div>
              <div class="ds-command-toolbar p-4">
                <p class="text-xs font-bold uppercase text-[color:var(--ds-text-soft)]">Formato de data</p>
                <p class="mt-2 font-mono text-sm font-bold text-[color:var(--ds-text)]">DD-MM-YYYY</p>
              </div>

              <div class="ds-field-group md:col-span-2">
                <label class="ds-field-label">Paleta da marca</label>
                <p class="text-xs leading-5 text-[color:var(--ds-text-soft)]">Escolha uma paleta pronta ou defina as cores do laboratório. Botões, ligações e destaques da aplicação, do início de sessão, do portal e dos documentos passam a usá-las; o contraste é ajustado automaticamente nos temas claro e escuro.</p>
                <div v-if="editSettings" class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3" role="radiogroup" aria-label="Paleta da marca">
                  <button
                    v-for="palette in props.brandPalettes"
                    :key="palette.value"
                    type="button"
                    role="radio"
                    :aria-checked="activeBrandPalette === palette.value"
                    class="flex items-center gap-3 border px-3 py-2 text-left transition"
                    :class="activeBrandPalette === palette.value ? 'border-[color:var(--pl-accent)] bg-[color:var(--ds-panel-subtle)]' : 'border-[color:var(--ds-border)] hover:border-[color:var(--ds-border-strong)]'"
                    @click="applyBrandPalette(palette)"
                  >
                    <span class="flex shrink-0" aria-hidden="true">
                      <span v-for="colour in [palette.primary, palette.secondary, palette.accent]" :key="colour" class="h-7 w-5 border-y border-r border-[color:var(--ds-border-strong)] first:border-l" :style="{ backgroundColor: colour }"></span>
                    </span>
                    <span class="text-sm font-semibold text-[color:var(--ds-text)]">{{ palette.label }}</span>
                  </button>
                  <div
                    class="flex items-center gap-3 border px-3 py-2"
                    :class="activeBrandPalette === 'custom' ? 'border-[color:var(--pl-accent)] bg-[color:var(--ds-panel-subtle)]' : 'border-dashed border-[color:var(--ds-border)]'"
                  >
                    <span class="flex shrink-0" aria-hidden="true">
                      <span v-for="(colour, index) in brandColours" :key="index" class="h-7 w-5 border-y border-r border-[color:var(--ds-border-strong)] first:border-l" :style="{ backgroundColor: colour }"></span>
                    </span>
                    <span class="text-sm font-semibold text-[color:var(--ds-text)]">Cores próprias</span>
                  </div>
                </div>
                <div v-else class="mt-3 flex min-h-11 items-center gap-3 border border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-3 py-2">
                  <span class="flex shrink-0" aria-hidden="true">
                    <span v-for="(colour, index) in brandColours" :key="index" class="h-7 w-5 border-y border-r border-[color:var(--ds-border-strong)] first:border-l" :style="{ backgroundColor: colour }"></span>
                  </span>
                  <span class="text-sm font-semibold text-[color:var(--ds-text)]">{{ selectedThemePreset }}</span>
                </div>
                <p v-if="form.errors.app_theme_preset" class="ds-field-error">{{ form.errors.app_theme_preset }}</p>
              </div>

              <div v-for="(field, index) in colourFields" :key="field.key" class="min-w-0 space-y-2">
                <template v-if="editSettings">
                  <label class="ds-field-label" :for="field.key">{{ field.label }}</label>
                  <div class="flex min-w-0 items-center gap-2">
                    <ColorInput v-model="form[field.key]" :aria-label="'Escolher ' + field.label.toLowerCase()" />
                    <BaseInput :id="field.key" v-model="form[field.key]" class="ds-field min-w-0 flex-1 font-mono"
                      :placeholder="field.fallback" spellcheck="false" maxlength="7" :aria-invalid="!!form.errors[field.key]"
                      :aria-describedby="form.errors[field.key] ? field.key + '-error' : undefined" />
                  </div>
                  <p v-if="form.errors[field.key]" :id="field.key + '-error'" class="ds-field-error">{{ form.errors[field.key] }}</p>
                </template>
                <dl v-else class="space-y-2">
                  <dt class="text-sm text-[var(--pl-muted)]">{{ field.label }}</dt>
                  <dd class="flex items-center gap-2 font-mono text-sm">
                    <span class="size-6 border border-[var(--pl-line-strong)]" :style="{ backgroundColor: brandColours[index] }" />
                    {{ brandColours[index] }}
                  </dd>
                </dl>
              </div>

              <div class="ds-field-group">
                <BaseSelect v-if="editSettings" v-model="form.app_operation_mode" label="Modo operacional" :options="operationModes"
                  :error="form.errors.app_operation_mode" />
                <span v-if="!editSettings" class="ds-field-label">Modo operacional</span>
                <div v-if="!editSettings" class="min-h-11 border border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-3 py-2 text-sm font-semibold text-[color:var(--ds-text)]">{{ selectedOperationMode }}</div>
              </div>
            </div>

            <div class="border-t border-[color:var(--ds-border)] p-5">
              <p class="text-xs font-bold uppercase text-[color:var(--ds-text-soft)]">Pré-visualização · {{ selectedThemePreset }}</p>
              <div class="mt-3 flex flex-wrap items-center gap-4 border border-[color:var(--ds-border)] bg-[color:var(--ds-panel)] p-4">
                <span class="inline-flex min-h-10 items-center px-4 text-sm font-semibold" :style="brandPreview.button">Guardar</span>
                <span class="text-sm font-semibold text-[var(--pl-accent-text)] underline" :style="brandPreview.link">Ligação de exemplo</span>
                <span class="inline-flex min-h-10 flex-1 items-center px-4 text-xs font-bold uppercase" :style="brandPreview.band">{{ form.app_name || 'LIMS Unleashed' }} · {{ selectedOperationMode }}</span>
              </div>
              <p class="mt-2 text-xs leading-5 text-[color:var(--ds-text-soft)]">As cores aplicam-se a toda a aplicação depois de guardar.</p>
            </div>
          </section>
        </template>

        <template v-else-if="selectedTab === '#messaging'">
          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-5 py-4">
              <EnvelopeIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Correio electrónico e notificações</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Reveja o remetente e os textos que acompanham cada aviso.</p>
              </div>
            </div>

            <div class="grid gap-6 p-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
              <div class="space-y-6">
                <section>
                  <div class="flex items-center gap-2 border-b border-[color:var(--ds-border)] pb-3">
                    <EnvelopeIcon class="h-4 w-4 text-primary-700 dark:text-primary-300" />
                    <h3 class="ds-heading text-sm">Modelo de correio electrónico</h3>
                  </div>
                  <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <SettingsField v-model="form.app_mail_greeting" label="Saudação principal" :editing="editSettings" :display-value="settings.app_mail_greeting" :error="form.errors.app_mail_greeting" wide />
                    <SettingsField v-model="form.app_mail_footer" label="Rodapé contextual" :editing="editSettings" :display-value="settings.app_mail_footer" :error="form.errors.app_mail_footer" multiline wide />
                    <SettingsField v-model="form.app_mail_salutation" label="Fecho do correio electrónico" :editing="editSettings" :display-value="settings.app_mail_salutation" :error="form.errors.app_mail_salutation" multiline />
                    <SettingsField v-model="form.app_mail_signature_name" label="Nome da assinatura" :editing="editSettings" :display-value="settings.app_mail_signature_name" :error="form.errors.app_mail_signature_name" />
                    <SettingsField v-model="form.app_mail_subcopy" label="Texto auxiliar do botão ou ligação" :editing="editSettings" :display-value="settings.app_mail_subcopy" :error="form.errors.app_mail_subcopy" multiline wide />
                  </div>
                </section>

                <section>
                  <div class="flex items-center gap-2 border-b border-[color:var(--ds-border)] pb-3">
                    <BellIcon class="h-4 w-4 text-primary-700 dark:text-primary-300" />
                    <h3 class="ds-heading text-sm">Texto das notificações</h3>
                  </div>
                  <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <SettingsField v-model="form.app_notification_sender_alias" label="Nome do remetente" :editing="editSettings" :display-value="settings.app_notification_sender_alias" :error="form.errors.app_notification_sender_alias" wide />
                    <SettingsField v-model="form.app_notification_default_title" label="Título padrão" :editing="editSettings" :display-value="settings.app_notification_default_title" :error="form.errors.app_notification_default_title" />
                    <SettingsField v-model="form.app_notification_default_message" label="Mensagem padrão" :editing="editSettings" :display-value="settings.app_notification_default_message" :error="form.errors.app_notification_default_message" multiline />
                    <SettingsField v-model="form.app_notification_email_intro" label="Introdução do correio electrónico de notificação" :editing="editSettings" :display-value="settings.app_notification_email_intro" :error="form.errors.app_notification_email_intro" multiline wide />
                    <SettingsField v-model="form.app_notification_email_outro" label="Fecho do correio electrónico de notificação" :editing="editSettings" :display-value="settings.app_notification_email_outro" :error="form.errors.app_notification_email_outro" multiline wide />
                  </div>
                </section>
              </div>

              <aside class="space-y-4">
                <section class="border border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] p-4">
                  <p class="ds-kicker">Pré-visualização do correio electrónico</p>
                  <div class="mt-4 border border-[color:var(--ds-border)] bg-[color:var(--ds-panel)] p-4">
                    <p class="text-lg font-bold text-[color:var(--ds-text)]">{{ form.app_mail_greeting || settings.app_mail_greeting || 'Olá!' }}</p>
                    <p class="ds-copy mt-4 text-xs">{{ form.app_notification_email_intro || settings.app_notification_email_intro || 'Recebeu uma nova notificação no sistema.' }}</p>
                    <div class="ds-command-toolbar mt-4 p-3">
                      <p class="text-sm font-bold text-[color:var(--ds-text)]">{{ form.app_notification_default_title || settings.app_notification_default_title || 'Notificação do sistema' }}</p>
                      <p class="mt-1 text-xs leading-5 text-[color:var(--ds-text-soft)]">{{ form.app_notification_default_message || settings.app_notification_default_message || 'Existe uma actualização importante disponível para si.' }}</p>
                    </div>
                    <p class="ds-copy mt-4 text-xs">{{ form.app_notification_email_outro || settings.app_notification_email_outro || 'Aceda ao sistema para acompanhar o detalhe completo.' }}</p>
                    <p class="mt-4 whitespace-pre-line text-xs font-semibold text-[color:var(--ds-text)]">
                      {{ form.app_mail_salutation || settings.app_mail_salutation || 'Com os melhores cumprimentos,' }}
                      <br>
                      {{ form.app_mail_signature_name || settings.app_mail_signature_name || form.app_name || settings.app_name || 'LIMS Unleashed' }}
                    </p>
                  </div>
                </section>

                <section class="ds-command-surface p-4">
                  <p class="ds-kicker">Aplicação</p>
                  <ul class="mt-3 space-y-3 text-xs leading-5 text-[color:var(--ds-text-soft)]">
                    <li class="border-l-4 border-primary-500 pl-3">O modelo define a saudação, o rodapé e a assinatura.</li>
                    <li class="border-l-4 border-blue-500 pl-3">Os avisos usam estes textos quando não há uma mensagem própria.</li>
                    <li class="border-l-4 border-emerald-500 pl-3">A pré-visualização é local. Nenhum aviso será enviado.</li>
                  </ul>
                </section>
              </aside>
            </div>
          </section>
        </template>

        <template v-else>
          <section class="ds-panel overflow-hidden">
            <div class="flex items-start gap-3 border-b border-[color:var(--ds-border)] bg-[color:var(--ds-panel-subtle)] px-5 py-4">
              <ShieldCheckIcon class="mt-1 h-5 w-5 text-primary-700 dark:text-primary-300" />
              <div>
                <h2 class="ds-heading text-base">Assinatura e validação documental</h2>
                <p class="mt-1 text-xs font-semibold text-[color:var(--ds-text-soft)]">Chaves de assinatura de facturas, proformas, recibos e notas de crédito.</p>
              </div>
            </div>

            <div class="grid gap-3 border-b border-[color:var(--ds-border)] p-5 sm:grid-cols-2">
              <article
                v-for="status in securityCards"
                :key="status.label"
                class="border-l-4 bg-[color:var(--ds-panel-subtle)] p-4"
                :class="status.ready ? 'border-emerald-500' : 'border-amber-500'"
              >
                <div class="flex items-center justify-between gap-3">
                  <p class="text-xs font-bold uppercase text-[color:var(--ds-text-soft)]">{{ status.label }}</p>
                  <span class="lims-status-dot" :class="status.ready ? 'lims-status-dot-release' : 'lims-status-dot-hold'" />
                </div>
                <p class="mt-3 text-sm font-bold text-[color:var(--ds-text)]">{{ status.ready ? 'Configurado' : 'Pendente' }}</p>
                <p class="mt-1 text-xs leading-5 text-[color:var(--ds-text-soft)]">{{ status.description }}</p>
              </article>
            </div>

            <div class="grid gap-4 p-5 md:grid-cols-2">
              <SettingsField v-model="form.app_agt_valid_name" label="Entidade validante" :editing="editSettings" :display-value="settings.app_agt_valid_name" :error="form.errors.app_agt_valid_name" />
              <SettingsField v-model="form.app_agt_validation_number" label="Número de validação" :editing="editSettings" :display-value="settings.app_agt_validation_number" :error="form.errors.app_agt_validation_number" />
              <SettingsField v-model="form.app_public_key" :label="editSettings ? 'Chave pública' : 'Impressão digital da chave pública · SHA-256'" :editing="editSettings" :display-value="securitySummary.public_key_sha256 || (securitySummary.public_key_configured ? 'Par de chaves por verificar' : 'Não configurada')" :error="form.errors.app_public_key" multiline monospace wide :rows="5" placeholder="Cole aqui a chave pública usada para validação." />
              <div class="md:col-span-2">
                <SettingsField v-model="form.app_private_key" label="Substituir chave privada" :editing="editSettings" :display-value="securitySummary.private_key_configured ? 'Configurada — conteúdo protegido' : 'Não configurada'" :error="form.errors.app_private_key" multiline monospace :rows="7" placeholder="Cole uma nova chave apenas para substituir a chave existente." />
                <p class="ds-copy mt-2 text-xs">A chave guardada nunca é apresentada. Deixe vazio para a manter. Após uma falha, volte a introduzir a nova chave antes de tentar novamente.</p>
              </div>
            </div>
          </section>
        </template>

      </div>
    </div>
    <div v-if="Object.keys(form.errors).length" role="alert" ref="issues" tabindex="-1" class="border-l-4 border-[var(--pl-bad)] pl-4">
      <ul class="space-y-1">
        <li v-for="(error, field) in form.errors" :key="field" class="ds-field-error">{{ error }}</li>
      </ul>
    </div>
    <div v-if="editSettings" class="pl-nextbar pl-nextbar-inline">
      <p class="pl-nextbar-text hidden md:block">{{ form.isDirty ? 'Alterações por guardar' : 'Sem alterações' }}</p>
      <div class="pl-nextbar-actions ml-auto">
        <button type="button" class="ds-button ds-button-secondary" @click="discard">
          {{ form.errors.settings_revision ? 'Descartar rascunho' : 'Cancelar' }}
        </button>
        <button type="button" class="ds-button ds-button-primary" :disabled="!form.isDirty || form.processing || Boolean(form.errors.settings_revision)" @click="submit">
          <Save class="size-4" aria-hidden="true" />
          {{ form.processing ? 'A guardar…' : 'Guardar' }}<span class="sr-only"> alterações</span>
        </button>
      </div>
    </div>
    </fieldset>
    <DraftGuard :dirty="form.isDirty" />
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { contrastingText, hexColour } from '@/Utils/brandingPalette'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { Head, useForm, usePage } from '@inertiajs/vue3'
import { useConfirmation } from '@/Composables/useConfirmation'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import {
  Save,
  Bell as BellIcon,
  Building as BuildingOfficeIcon,
  Settings as Cog6ToothIcon,
  CreditCard as CreditCardIcon,
  Mail as EnvelopeIcon,
  Languages as LanguageIcon,
  SquarePen as PencilSquareIcon,
  Image as PhotoIcon,
  ShieldCheck as ShieldCheckIcon,
  Palette as SwatchIcon,
} from '@lucide/vue'
import DocumentLogoField from '@/Components/settings/DocumentLogoField.vue'
import SettingsField from '@/Components/settings/SettingsField.vue'
import { generalSettingsFormData, generalSettingsPayload } from '@/Composables/useGeneralSettingsForm'

const props = defineProps({
  canEdit: { type: Boolean, default: false },
  brandPalettes: { type: Array, default: () => [] },
  settingsRevision: { type: String, required: true },
  documentLogoUrl: { type: String, default: null },
  settings: {
    type: Object,
    required: true,
  },
  securitySummary: {
    type: Object,
    default: () => ({}),
  },
})

const page = usePage()
const editSettings = ref(false)
const logoBusy = ref(false)
const issues = ref(null)
const editAction = ref(null)
const { decision, confirm } = useConfirmation()
const selectedTab = ref(new URLSearchParams(page.url.split('?')[1]).get('area') === 'seguranca' ? '#security' : '#general')

const tabs = [
  {
    name: 'Geral',
    href: '#general',
    description: 'Identidade, marca e dados bancários.',
    icon: Cog6ToothIcon,
  },
  {
    name: 'Segurança',
    href: '#security',
    description: 'Chaves e assinatura de documentos.',
    icon: ShieldCheckIcon,
  },
  {
    name: 'Mensagens',
    href: '#messaging',
    description: 'Correio electrónico e notificações.',
    icon: EnvelopeIcon,
  },
]

const identityFields = [
  { key: 'app_name', label: 'Nome da aplicação' },
  { key: 'app_version', label: 'Versão da aplicação' },
  { key: 'app_slogan', label: 'Slogan' },
  { key: 'app_nif', label: 'NIF' },
  { key: 'app_contact', label: 'Contacto' },
  { key: 'app_email', label: 'Correio electrónico', type: 'email' },
]

const organizationFields = [
  { key: 'app_client_name', label: 'Nome da organização' },
  { key: 'app_client_nif', label: 'NIF da organização' },
  { key: 'app_client_address', label: 'Morada' },
  { key: 'app_client_contact', label: 'Contacto institucional' },
  { key: 'app_client_email', label: 'Correio electrónico institucional', type: 'email' },
  { key: 'app_client_lab_name', label: 'Nome do laboratório' },
  { key: 'app_client_lab_address', label: 'Morada do laboratório' },
  { key: 'app_client_lab_province', label: 'Província' },
  { key: 'app_client_lab_director', label: 'Direcção técnica' },
  { key: 'app_client_lab_slogan', label: 'Slogan do laboratório' },
  { key: 'app_client_lab_accreditation_body', label: 'Organismo de acreditação' },
  { key: 'app_client_lab_accreditation_number', label: 'N.º do certificado de acreditação' },
]

const bankingFields = [
  { key: 'app_bank_name', label: 'Banco', placeholder: 'Banco emissor ou banco beneficiário' },
  { key: 'app_bank_account_name', label: 'Titular da conta', placeholder: 'Nome legal do titular' },
  { key: 'app_bank_account_number', label: 'Número de conta', placeholder: 'Conta bancária local' },
  { key: 'app_bank_iban', label: 'IBAN', placeholder: 'AO06...' },
  { key: 'app_bank_swift', label: 'SWIFT/BIC', placeholder: 'Código SWIFT/BIC, quando aplicável' },
  {
    key: 'app_bank_details',
    label: 'Observações bancárias',
    placeholder: 'Instruções de pagamento, referência obrigatória, moeda e comprovativo.',
    multiline: true,
  },
  {
    key: 'app_document_keywords',
    label: 'Palavras-chave documentais',
    placeholder: 'ISO 17025, rastreabilidade, controlo documental, ensaios laboratoriais',
    multiline: true,
  },
]

const form = useForm(generalSettingsFormData(props.settings, props.settingsRevision))

const operationModes = [
  { value: 'client_only', label: 'Apenas clientes' },
  { value: 'internal_only', label: 'Apenas interno' },
  { value: 'hybrid', label: 'Híbrido' },
]

const currentLanguage = computed(() => {
  const current = page.props.languages?.data?.find(language => language.value === page.props.language)

  return current?.label || page.props.language || 'Português'
})

const settingsFallback = computed(() => ({
  app_theme_preset: props.settings.app_theme_preset || 'corporate',
  app_operation_mode: props.settings.app_operation_mode || 'client_only',
}))

const colourFields = [
  { key: 'app_primary_color', label: 'Cor principal', fallback: '#0757b5' },
  { key: 'app_secondary_color', label: 'Cor secundária', fallback: '#061f46' },
  { key: 'app_accent_color', label: 'Cor de destaque', fallback: '#0757b5' },
]
const brandColours = computed(() => colourFields.map(field => hexColour(form[field.key], field.fallback)))

const activeBrandPalette = computed(() => {
  const [primary, secondary, accent] = brandColours.value

  return props.brandPalettes.find((palette) => palette.primary === primary && palette.secondary === secondary && palette.accent === accent)?.value ?? 'custom'
})

const selectedThemePreset = computed(() => {
  return props.brandPalettes.find((palette) => palette.value === activeBrandPalette.value)?.label ?? 'Cores próprias'
})

watch(activeBrandPalette, (palette) => {
  if (editSettings.value) {
    form.app_theme_preset = palette
  }
})

const applyBrandPalette = (palette) => {
  form.app_primary_color = palette.primary
  form.app_secondary_color = palette.secondary
  form.app_accent_color = palette.accent
  form.app_theme_preset = palette.value
}

const selectedOperationMode = computed(() => {
  return operationModes.find(mode => mode.value === (form.app_operation_mode || settingsFallback.value.app_operation_mode))?.label ?? 'Apenas clientes'
})

const brandPreview = computed(() => {
  const [primary, secondary, accent] = brandColours.value
  const link = contrastingText(primary) === '#ffffff' ? primary : `color-mix(in srgb, ${primary} 32%, var(--ink))`

  return {
    button: { backgroundColor: primary, color: contrastingText(primary) },
    link: { color: `light-dark(${link}, color-mix(in srgb, ${accent} 32%, var(--paper)))` },
    band: { backgroundColor: secondary, borderColor: accent, color: contrastingText(secondary) },
  }
})

const securityCards = computed(() => [
  {
    label: 'Assinatura de teste',
    ready: Boolean(props.securitySummary.signature_ready),
    description: props.securitySummary.signature_ready
      ? 'A chave pública verificou a assinatura de teste.'
      : 'Confirme o par de chaves RSA em formato PEM. A emissão em produção exige uma assinatura válida.',
  },
  {
    label: 'Chave privada',
    ready: Boolean(props.securitySummary.private_key_configured),
    description: 'Necessária para assinatura criptográfica dos documentos emitidos.',
  },
  {
    label: 'Chave pública',
    ready: Boolean(props.securitySummary.public_key_configured),
    description: 'Usada para validação e consulta posterior da assinatura.',
  },
  {
    label: 'Referência de validação',
    ready: Boolean(props.securitySummary.validation_number_configured),
    description: 'Aparece nos documentos emitidos e reforça a rastreabilidade externa.',
  },
])

watch(() => editSettings.value || form.processing, busy => {
  if (!busy) editAction.value?.focus()
}, { flush: 'post' })

watch(() => form.processing ? null : Object.keys(form.errors)[0], async field => {
  if (!field) return
  if (/^app_(private_key|public_key|agt_)/.test(field)) selectedTab.value = '#security'
  else if (/^app_(mail|notification)_/.test(field)) selectedTab.value = '#messaging'
  else if (field.startsWith('app_')) selectedTab.value = '#general'
  await nextTick()
  const invalid = document.querySelector('.settings-page [aria-invalid="true"]')
  const target = invalid || issues.value
  target?.focus({ preventScroll: true })
  target?.scrollIntoView({ block: 'center', behavior: 'instant' })
})

async function discard() {
  if (!form.isDirty || await confirm({
    title: 'Descartar alterações?', description: 'Os valores guardados serão repostos nas três secções.',
    confirm: 'Descartar', cancel: 'Continuar a editar',
  })) toggleEdit()
}

const toggleEdit = () => {
  if (!props.canEdit || form.processing) return
  editSettings.value = !editSettings.value

  form.defaults(generalSettingsFormData(props.settings, props.settingsRevision))
  form.reset()
  form.clearErrors()
}

const submit = () => {
  if (!props.canEdit || form.processing || form.errors.settings_revision) return
  form.clearErrors()
  form.transform(generalSettingsPayload)
  form.post(route('generalsettings.update'), {
    preserveScroll: true,
    onSuccess: (response) => {
      form.defaults(generalSettingsFormData(response.props.settings, response.props.settingsRevision))
      form.reset()
      editSettings.value = false
    },
    onError: () => { form.app_private_key = '' },
    onHttpException: () => { return recoverSave('O servidor não confirmou a gravação. Reveja os valores e tente novamente.') },
    onNetworkError: () => { return recoverSave('A ligação foi interrompida. Reveja os valores e tente novamente.') },
    onCancel: () => { recoverSave('A gravação não foi confirmada. Reveja os valores antes de repetir.') },
  })
}

function recoverSave(message) {
  form.app_private_key = ''
  form.setError('request', message)
  return false
}
</script>

<style scoped>
.settings-nav { display: grid; gap: 4px; padding: 8px; }
.settings-nav .ds-settings-tab { min-width: 0; text-align: left; }
.settings-nav .ds-settings-tab-active { background: var(--pl-layer); border-color: var(--pl-accent); }
@media (width < 80rem) {
  .settings-nav { grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 0; gap: 0; }
  .settings-nav .ds-settings-tab {
    flex-direction: column;
    align-items: center;
    border-left: 0;
    border-bottom: 2px solid transparent;
    padding: 12px 4px;
    text-align: center;
    overflow-wrap: anywhere;
  }
  .settings-nav .ds-settings-tab-active { border-bottom-color: var(--pl-accent); }
}
</style>
