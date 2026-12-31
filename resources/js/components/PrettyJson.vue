<template>
  <div class="pretty-json bg-gray-100 rounded-md px-4 py-2 text-gray-800">
      <vue-json-pretty :data="json" />
  </div>
</template>

<script setup>
  import VueJsonPretty from 'vue-json-pretty';
  import { computed } from 'vue'
  import 'vue-json-pretty/lib/styles.css';

  const props = defineProps({
    json: {
      type: Object,
      required: true,
    }
  })

  const json = computed(() => props.json)
</script>

<style>
  /* The default colors of vue-json-pretty do not pass WCAG AA on gray-100. */
  .pretty-json .vjs-value-string { color: #0c8140; }
  .pretty-json .vjs-value-number,
  .pretty-json .vjs-value-boolean { color: #1874b9; }
  .pretty-json .vjs-value-null,
  .pretty-json .vjs-value-undefined { color: #ba29c5; }
</style>
