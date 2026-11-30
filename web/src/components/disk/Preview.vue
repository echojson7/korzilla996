<!-- Просмотр файла поверх раздела: картинки, PDF, видео, звук, текст,
     документы Office (сервер переводит их в PDF). Стрелки и ←/→ листают
     файлы папки, Esc закрывает. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { X, ChevronLeft, ChevronRight, Download } from "@lucide/vue";
import FileIcon from "./FileIcon.vue";
import { kindOf, fileUrl, previewUrl, size, canPreview, OFFICE, type DiskItem } from "../../lib/disk";

const props = defineProps<{ items: DiskItem[]; id: number }>();
const emit = defineEmits<{ close: []; go: [id: number] }>();
const list = computed(() => props.items.filter((one) => one.type === "file"));
const index = computed(() => list.value.findIndex((one) => one.id === props.id));
const item = computed(() => list.value[index.value] ?? null);
const kind = computed(() => (item.value ? kindOf(item.value) : "other"));
const text = ref<string | null>(null);
const loading = ref(false);

watch(item, async (one) => {
  text.value = null;
  if (!one || !["text", "code"].includes(kindOf(one)) || one.size > 2_000_000) return;
  loading.value = true;
  try {
    text.value = await (await fetch(fileUrl(one.id), { credentials: "same-origin" })).text();
  } catch {
    text.value = "Не получилось загрузить текст";
  } finally {
    loading.value = false;
  }
}, { immediate: true });

const step = (delta: number) => {
  const next = list.value[index.value + delta];
  if (next) emit("go", next.id);
};
const onKey = (event: KeyboardEvent) => {
  if (event.key === "Escape") {
    event.stopPropagation();
    emit("close");
  } else if (event.key === "ArrowRight") step(1);
  else if (event.key === "ArrowLeft") step(-1);
};
onMounted(() => document.addEventListener("keydown", onKey, true));
onBeforeUnmount(() => document.removeEventListener("keydown", onKey, true));
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[70] flex flex-col bg-black/85" @pointerdown.self="emit('close')">
      <header v-if="item" class="flex shrink-0 items-center gap-3 px-4 py-3 text-white">
        <FileIcon :item="item" :thumb="false" />
        <div class="min-w-0 flex-1">
          <div class="truncate font-medium">{{ item.name }}</div>
          <div class="text-xs text-white/70">{{ size(item.size) }} · {{ index + 1 }} из {{ list.length }}</div>
        </div>
        <a class="button button--secondary button--sm" :href="fileUrl(item.id, { download: true })"><Download class="size-4" /> Скачать</a>
        <button type="button" class="button button--ghost button--sm button--icon-only text-white" aria-label="Закрыть" @click="emit('close')"><X class="size-5" /></button>
      </header>
      <div v-if="item" class="relative flex min-h-0 flex-1 items-center justify-center px-14 pb-6" @pointerdown.self="emit('close')">
        <button v-if="index > 0" type="button" class="absolute left-3 rounded-full bg-white/15 p-2 text-white hover:bg-white/25" aria-label="Предыдущий" @click="step(-1)"><ChevronLeft class="size-6" /></button>
        <img v-if="kind === 'image'" :key="item.id" :src="fileUrl(item.id)" :alt="item.name" class="max-h-full max-w-full rounded-lg object-contain" />
        <video v-else-if="kind === 'video'" :key="`v${item.id}`" :src="fileUrl(item.id)" controls autoplay class="max-h-full max-w-full rounded-lg" />
        <audio v-else-if="kind === 'audio'" :key="`a${item.id}`" :src="fileUrl(item.id)" controls autoplay class="w-full max-w-xl" />
        <iframe v-else-if="kind === 'pdf'" :key="`p${item.id}`" :src="fileUrl(item.id)" class="size-full rounded-lg bg-white" :title="item.name" />
        <iframe v-else-if="OFFICE.has(item.ext)" :key="`o${item.id}`" :src="previewUrl(item.id)" class="size-full rounded-lg bg-white" :title="item.name" />
        <pre v-else-if="text !== null" class="thin-scroll size-full overflow-auto rounded-lg bg-white p-4 text-sm whitespace-pre-wrap text-black">{{ text }}</pre>
        <p v-else-if="loading" class="text-white/80">Загружаю…</p>
        <div v-else class="flex flex-col items-center gap-3 text-white">
          <FileIcon :item="item" size="sm" :thumb="false" />
          <p>{{ canPreview(item) ? "Файл слишком большой для просмотра" : "Этот файл не открыть в портале" }}</p>
          <a class="button button--primary" :href="fileUrl(item.id, { download: true })"><Download class="size-4" /> Скачать</a>
        </div>
        <button v-if="index < list.length - 1" type="button" class="absolute right-3 rounded-full bg-white/15 p-2 text-white hover:bg-white/25" aria-label="Следующий" @click="step(1)"><ChevronRight class="size-6" /></button>
      </div>
    </div>
  </Teleport>
</template>
