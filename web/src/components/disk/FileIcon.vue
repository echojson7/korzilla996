<!-- Значок файла или папки: у картинок — миниатюра с сервера. -->
<script setup lang="ts">
import { computed, ref, type Component } from "vue";
import { Folder, FileText, FileImage, FileVideo, FileAudio, FileSpreadsheet, Presentation, FileArchive, FileCode, File } from "@lucide/vue";
import { kindOf, HUE, THUMB, thumbUrl, type DiskItem, type Kind } from "../../lib/disk";

const props = withDefaults(defineProps<{ item: Pick<DiskItem, "type" | "ext"> & Partial<DiskItem>; size?: "sm" | "lg"; thumb?: boolean }>(), { size: "sm", thumb: true });
const ICONS: Record<Kind, Component> = { folder: Folder, image: FileImage, video: FileVideo, audio: FileAudio, pdf: FileText, word: FileText, excel: FileSpreadsheet, slides: Presentation, archive: FileArchive, text: FileText, code: FileCode, other: File };
const kind = computed(() => kindOf(props.item));
const broken = ref(false);
const showThumb = computed(() => props.thumb && !broken.value && props.item.id && props.item.type === "file" && THUMB.has(props.item.ext));
</script>

<template>
  <span
    class="hue-soft relative flex shrink-0 items-center justify-center overflow-hidden"
    :class="size === 'lg' ? 'size-full rounded-2xl' : 'size-8 rounded-lg'"
    :style="{ '--hue': HUE[kind] }"
  >
    <img v-if="showThumb" :src="thumbUrl(item as DiskItem)" alt="" loading="lazy" class="size-full object-cover" @error="broken = true" />
    <component :is="ICONS[kind]" v-else :class="size === 'lg' ? 'size-10' : 'size-4'" :fill="kind === 'folder' ? 'currentColor' : 'none'" :fill-opacity="kind === 'folder' ? 0.25 : 0" />
    <span v-if="!showThumb && size === 'lg' && item.ext" class="absolute bottom-2 rounded bg-white/70 px-1 text-[10px] font-semibold uppercase">{{ item.ext }}</span>
  </span>
</template>
