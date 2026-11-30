<!-- Текст записи или комментария ленты: Markdown (как пишет редактор) в
     HTML без сырой разметки, упоминания — ссылками на профиль. -->
<script setup lang="ts">
import { computed } from "vue";
import { markdown } from "../../lib/markdown";
import type { Mention } from "../../lib/feed";

const props = defineProps<{ text: string; mentions?: Mention[] }>();
const html = computed(() => markdown(props.text ?? "", props.mentions ?? []));
</script>

<template>
  <div class="md" v-html="html" />
</template>
