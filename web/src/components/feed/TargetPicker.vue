<!-- Кому адресована запись: «Всем сотрудникам», отделы, группы, люди —
     как строка «Кому» в Битрикс24. Чипы выбранных и «+ Добавить». -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { Plus, X, Users, Building2, FolderKanban, Search, Globe } from "@lucide/vue";
import Popover from "../Popover.vue";
import ChatFace from "../messenger/ChatFace.vue";
import { people } from "../../lib/messenger";
import type { FeedTargets, TargetKind } from "../../lib/feed";

export interface PickedTarget { kind: TargetKind; id: number; name: string }
const props = defineProps<{ modelValue: PickedTarget[]; options: FeedTargets | null; label?: string }>();
const emit = defineEmits<{ "update:modelValue": [PickedTarget[]] }>();

const tab = ref<"user" | "dept" | "group">("user");
const q = ref("");
const has = (kind: TargetKind, id: number) => props.modelValue.some((one) => one.kind === kind && one.id === id);
function toggle(kind: TargetKind, id: number, name: string) {
  const next = has(kind, id) ? props.modelValue.filter((one) => !(one.kind === kind && one.id === id)) : [...props.modelValue, { kind, id, name }];
  emit("update:modelValue", next);
}
const list = computed(() => {
  const words = q.value.trim().toLowerCase();
  const match = (text: string) => !words || text.toLowerCase().includes(words);
  if (tab.value === "user") return [...people.values()].filter((one) => one.active && match(`${one.name} ${one.position ?? ""} ${one.department ?? ""}`)).sort((a, b) => a.name.localeCompare(b.name, "ru")).map((one) => ({ id: one.id, name: one.name, sub: one.position ?? one.department ?? "", user: one }));
  if (tab.value === "dept") return (props.options?.departments ?? []).filter((one) => match(one.name)).map((one) => ({ id: one.id, name: one.name, sub: "", user: null }));
  return (props.options?.groups ?? []).filter((one) => match(one.name)).map((one) => ({ id: one.id, name: one.name, sub: "", user: null }));
});
const icon = { all: Globe, user: Users, dept: Building2, group: FolderKanban };
</script>

<template>
  <div class="flex flex-wrap items-center gap-1.5">
    <span class="text-sm text-muted">{{ label ?? "Кому:" }}</span>
    <span v-for="one in modelValue" :key="`${one.kind}:${one.id}`" class="chip chip--sm gap-1" :class="one.kind === 'all' ? 'chip--accent' : ''">
      <component :is="icon[one.kind]" class="size-3" />
      {{ one.name }}
      <button type="button" :aria-label="`Убрать ${one.name}`" @click="emit('update:modelValue', modelValue.filter((x) => x !== one))"><X class="size-3" /></button>
    </span>
    <Popover align="left" width="w-80">
      <template #trigger="{ toggle: open }">
        <button type="button" class="button button--ghost button--sm gap-1" @click="open"><Plus class="size-3.5" /> Добавить</button>
      </template>
      <template #default>
        <button v-if="options?.can.all" type="button" class="menu-row w-full" @click="toggle('all', 0, 'Всем сотрудникам')">
          <Globe class="size-4" /> Всем сотрудникам <span v-if="has('all', 0)" class="ml-auto text-accent">✓</span>
        </button>
        <div class="my-1 flex gap-1 px-1">
          <button v-for="t in ([['user', 'Сотрудники'], ['dept', 'Отделы'], ['group', 'Группы']] as const)" :key="t[0]" type="button" class="chip chip--sm" :class="tab === t[0] ? 'chip--accent' : ''" @click="tab = t[0]">{{ t[1] }}</button>
        </div>
        <label class="mx-1 flex h-8 items-center gap-2 rounded-lg border border-separator bg-field px-2">
          <Search class="size-3.5 text-muted" />
          <input v-model="q" type="search" class="min-w-0 flex-1 bg-transparent text-sm outline-none" placeholder="Поиск" aria-label="Поиск адресата" />
        </label>
        <div class="mt-1 max-h-64 overflow-y-auto thin-scroll">
          <button v-for="one in list" :key="one.id" type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-sm hover:bg-default" @click="toggle(tab, one.id, one.name)">
            <ChatFace v-if="one.user" :user="one.user" size="xs" />
            <component :is="icon[tab]" v-else class="size-4 text-muted" />
            <span class="min-w-0 flex-1">
              <span class="block truncate">{{ one.name }}</span>
              <span v-if="one.sub" class="block truncate text-xs text-muted">{{ one.sub }}</span>
            </span>
            <span v-if="has(tab, one.id)" class="text-accent">✓</span>
          </button>
          <p v-if="!list.length" class="py-4 text-center text-sm text-muted">{{ tab === "group" ? "Вы не состоите в группах" : "Ничего не нашлось" }}</p>
        </div>
      </template>
    </Popover>
  </div>
</template>
