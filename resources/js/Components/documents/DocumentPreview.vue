<script setup>
defineProps({
  content: { type: String, default: '' },
  title: { type: String, required: true },
})

const head = `<!doctype html><html lang="pt-AO"><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{font:1rem/1.5 system-ui;overflow-wrap:anywhere;margin:16px}
img,table{max-width:100%}img{height:auto}table{border-collapse:collapse}td,th{padding:4px}
</style>`
</script>

<template>
  <iframe class="block h-[65vh] w-full bg-[var(--paper)]" sandbox="" :title="title" referrerpolicy="no-referrer"
    :srcdoc="head + (content || '')" />
</template>
