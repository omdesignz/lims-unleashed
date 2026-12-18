<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="faqcategories" route-parameter="category" permission-key="faq_categories" title="Categorias de perguntas frequentes" kicker="Base de conhecimento" description="Organização controlada dos temas de suporte apresentados aos utilizadores e clientes." entity-label="Categoria de FAQ" new-entity-label="Nova categoria" name-label="Nome" description-label="Âmbito do tema" :supports-name="true" :supports-code="false" create-description="Adicione um tema reutilizável na organização das perguntas frequentes." form-description="Defina um nome reconhecível e descreva os assuntos que pertencem a categoria." />
</template>
