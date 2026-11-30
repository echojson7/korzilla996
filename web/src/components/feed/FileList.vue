<!-- Файлы записи или комментария: картинки — плиткой, остальное — строками.
     Файлы из Битрикс24 скачиваются сервером при первом открытии. -->
<script setup lang="ts">
import { computed } from "vue";
import { FileText, Download } from "@lucide/vue";
import { fileHref, sizeLabel, type FeedFile } from "../../lib/feed";

const props = defineProps<{ files: FeedFile[]; compact?: boolean }>();
const images = computed(() => props.files.filter((one) => one.image));
const others = computed(() => props.files.filter((one) => !one.image));
</script>

<template>
  <div>
    <div v-if="images.length" class="flex flex-wrap gap-1.5">
      <a v-for="one in images" :key="one.id" :href="fileHref(one, true)" target="_blank" rel="noopener" class="block overflow-hidden rounded-xl bg-default ring-1 ring-black/5" :title="one.name">
        <img :src="fileHref(one, true)" :alt="one.name" loading="lazy" decoding="async" class="block object-cover" :class="compact ? 'h-24 max-w-48' : images.length === 1 ? 'max-h-96 max-w-full' : 'h-40 max-w-64'" />
      </a>
    </div>
    <div v-if="others.length" class="mt-1.5 flex flex-col gap-1">
      <a v-for="one in others" :key="one.id" :href="fileHref(one)" class="group flex max-w-md items-center gap-2 rounded-xl px-2 py-1.5 text-sm hover:bg-default" :title="one.remote ? 'Файл из Битрикс24 — скачается при открытии' : one.name">
        <FileText class="size-5 shrink-0 text-accent" />
        <span class="min-w-0 flex-1 truncate">{{ one.name }}</span>
        <span class="shrink-0 text-xs text-muted">{{ sizeLabel(one.size) }}</span>
        <Download class="size-4 shrink-0 text-muted opacity-0 group-hover:opacity-100" />
      </a>
    </div>
  </div>
</template>
