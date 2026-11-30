<!-- Выбор папки «куда перенести / скопировать»: диски и папки деревом,
     вложенные подгружаются при раскрытии. -->
<script setup lang="ts">
import { reactive, ref } from "vue";
import { ChevronRight, HardDrive, Folder } from "@lucide/vue";
import Modal from "../messenger/Modal.vue";
import { subFolders, canEdit, type DiskStorage } from "../../lib/disk";

const props = defineProps<{ open: boolean; title: string; storages: DiskStorage[]; action: string; exclude?: number[] }>();
const emit = defineEmits<{ close: []; pick: [id: number] }>();
type Node = { id: number; name: string; hasChildren: boolean };
const children = reactive(new Map<number, Node[]>());
const expanded = reactive(new Set<number>());
const chosen = ref<number | null>(null);

async function toggle(id: number) {
  if (expanded.has(id)) return expanded.delete(id);
  expanded.add(id);
  if (!children.has(id)) children.set(id, await subFolders(id).catch(() => []));
}
const rows = (id: number, depth: number): { node: Node; depth: number }[] =>
  expanded.has(id) ? (children.get(id) ?? []).filter((one) => !props.exclude?.includes(one.id)).flatMap((node) => [{ node, depth }, ...rows(node.id, depth + 1)]) : [];
</script>

<template>
  <Modal :open="open" :title="title" width="max-w-lg" @close="emit('close')">
    <div class="flex flex-col gap-0.5">
      <template v-for="one in storages.filter((s) => canEdit(s.level))" :key="one.id">
        <div class="flex items-center gap-1 rounded-xl px-1 py-1 text-sm" :class="chosen === one.rootId ? 'bg-accent/15' : 'hover:bg-default'">
          <button type="button" class="rounded p-0.5 text-muted" aria-label="Раскрыть" @click="toggle(one.rootId)"><ChevronRight class="size-4 transition" :class="expanded.has(one.rootId) ? 'rotate-90' : ''" /></button>
          <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left" @click="chosen = one.rootId" @dblclick="toggle(one.rootId)"><HardDrive class="size-4 text-muted" /><span class="truncate font-medium">{{ one.name }}</span></button>
        </div>
        <div v-for="row in rows(one.rootId, 1)" :key="row.node.id" class="flex items-center gap-1 rounded-xl py-1 pr-1 text-sm" :class="chosen === row.node.id ? 'bg-accent/15' : 'hover:bg-default'" :style="{ paddingLeft: `${row.depth * 18 + 4}px` }">
          <button type="button" class="rounded p-0.5 text-muted" :class="row.node.hasChildren ? '' : 'invisible'" aria-label="Раскрыть" @click="toggle(row.node.id)"><ChevronRight class="size-4 transition" :class="expanded.has(row.node.id) ? 'rotate-90' : ''" /></button>
          <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left" @click="chosen = row.node.id" @dblclick="toggle(row.node.id)"><Folder class="size-4 text-muted" /><span class="truncate">{{ row.node.name }}</span></button>
        </div>
      </template>
    </div>
    <template #footer>
      <button type="button" class="button button--secondary" @click="emit('close')">Отмена</button>
      <button type="button" class="button button--primary" :disabled="!chosen" @click="chosen && emit('pick', chosen)">{{ action }}</button>
    </template>
  </Modal>
</template>
