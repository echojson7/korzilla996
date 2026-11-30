<!-- Доступ к папке, файлу или всему диску: кому (сотрудник, отдел, роль,
     все сотрудники) и уровень. Унаследованное от папок выше — серым. -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { Plus, X, Users, Building2, Shield, Globe } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import Popover from "../Popover.vue";
import UserPick from "../tasks/UserPick.vue";
import ChatFace from "../messenger/ChatFace.vue";
import { getRights, saveRights, LEVEL_LABEL, type Right, type RightsView } from "../../lib/disk";
import { person, nameOf } from "../../lib/tasks";
import { ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";

const props = defineProps<{ objectId: number; isRoot: boolean }>();
const view = ref<RightsView | null>(null);
const own = ref<Right[]>([]);
const dirty = ref(false);
const saving = ref(false);
getRights(props.objectId).then((out) => {
  view.value = out;
  own.value = out.own.map((one) => ({ ...one }));
}).catch((error) => toast(error instanceof ApiError ? error.first : "Не получилось загрузить доступ", "danger"));

const levels = Object.entries(LEVEL_LABEL).map(([value, label]) => ({ value, label }));
function label(one: Right) {
  if (one.subject === "all") return "Все сотрудники";
  if (one.subject === "user") return nameOf(Number(one.id));
  if (one.subject === "dept") return `Отдел «${view.value?.departments.find((d) => String(d.id) === one.id)?.name ?? one.id}»`;
  return `Роль «${view.value?.roles.find((r) => r.key === one.id)?.title ?? one.id}»`;
}
function add(subject: Right["subject"], id: string) {
  if (own.value.some((one) => one.subject === subject && one.id === id)) return;
  own.value.push({ subject, id, level: "read" });
  dirty.value = true;
}
const users = computed(() => own.value.filter((one) => one.subject === "user").map((one) => Number(one.id)));
function setUsers(ids: number[]) {
  own.value = own.value.filter((one) => one.subject !== "user" || ids.includes(Number(one.id)));
  ids.forEach((id) => add("user", String(id)));
  dirty.value = true;
}
async function save() {
  saving.value = true;
  try {
    const out = await saveRights(props.objectId, own.value);
    view.value = out;
    own.value = out.own.map((one) => ({ ...one }));
    dirty.value = false;
    toast("Доступ сохранён");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось сохранить", "danger");
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div v-if="view" class="flex flex-col gap-2 text-sm">
    <p v-if="view.owner" class="flex items-center gap-2 text-muted"><ChatFace :user="person(view.owner)" size="xs" />{{ nameOf(view.owner) }} — владелец, полный доступ</p>
    <div v-for="(one, i) in own" :key="`${one.subject}${one.id}`" class="flex items-center gap-2">
      <ChatFace v-if="one.subject === 'user'" :user="person(Number(one.id))" size="xs" />
      <Globe v-else-if="one.subject === 'all'" class="size-4 text-muted" />
      <Building2 v-else-if="one.subject === 'dept'" class="size-4 text-muted" />
      <Shield v-else class="size-4 text-muted" />
      <span class="min-w-0 flex-1 truncate">{{ label(one) }}</span>
      <UiSelect class="w-40" size="sm" :options="levels" :model-value="one.level" aria-label="Уровень" @update:model-value="(v) => { one.level = v; dirty = true; }" />
      <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Убрать" @click="own.splice(i, 1); dirty = true"><X class="size-4" /></button>
    </div>
    <p v-if="!own.length" class="text-muted">{{ isRoot ? "Отдельно доступ к диску никому не выдан." : "Здесь доступ не выдавался — действует доступ папок выше." }}</p>
    <div class="flex flex-wrap gap-1.5">
      <Popover align="left" width="w-72">
        <template #trigger="{ toggle }"><button type="button" class="button button--secondary button--sm" @click="toggle"><Users class="size-4" /> Сотрудники</button></template>
        <UserPick :model-value="users" @update:model-value="setUsers" />
      </Popover>
      <Popover align="left" width="w-72">
        <template #trigger="{ toggle }"><button type="button" class="button button--secondary button--sm" @click="toggle"><Building2 class="size-4" /> Отдел</button></template>
        <div class="thin-scroll max-h-72 overflow-y-auto p-1">
          <button v-for="d in view.departments" :key="d.id" type="button" class="block w-full rounded-lg px-2.5 py-1.5 text-left hover:bg-default" @click="add('dept', String(d.id))">{{ d.name }}</button>
        </div>
      </Popover>
      <Popover align="left" width="w-64">
        <template #trigger="{ toggle }"><button type="button" class="button button--secondary button--sm" @click="toggle"><Shield class="size-4" /> Роль</button></template>
        <div class="p-1">
          <button v-for="r in view.roles" :key="r.key" type="button" class="block w-full rounded-lg px-2.5 py-1.5 text-left hover:bg-default" @click="add('role', r.key)">{{ r.title }}</button>
        </div>
      </Popover>
      <button type="button" class="button button--secondary button--sm" @click="add('all', '')"><Plus class="size-4" /> Все сотрудники</button>
    </div>
    <div v-if="view.inherited.length" class="mt-1 flex flex-col gap-1 border-t border-separator pt-2 text-muted">
      <span class="text-xs">Действует от папок выше:</span>
      <span v-for="one in view.inherited" :key="`i${one.subject}${one.id}`" class="flex justify-between gap-2"><span class="truncate">{{ label(one) }}</span><span>{{ LEVEL_LABEL[one.level] }}</span></span>
    </div>
    <div class="flex justify-end">
      <button type="button" class="button button--primary button--sm" :disabled="!dirty || saving" @click="save">Сохранить доступ</button>
    </div>
  </div>
  <p v-else class="py-4 text-center text-muted">Загружаю…</p>
</template>
