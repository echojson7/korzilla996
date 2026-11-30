<!-- Заявки, как процессы-заявки Битрикс24: отпуск, командировка, выдача
     наличных, счёт на оплату, исходящие документы. Сверху — плитки типов
     (новая заявка в один щелчок), ниже список «Мои / Ждут моего решения /
     Все» с фильтрами, карточка справа. Маршруты и согласующие — у типов,
     владелец и администраторы правят их в «Настройках заявок».
     В адресе: ?box, ?type, ?status, ?q, ?open (заявка), ?new (ключ типа). -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch, type Component } from "vue";
import { TreePalm, Plane, Banknote, Receipt, FileOutput, ClipboardList, Settings2, Plus } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import Segmented from "../components/Segmented.vue";
import SearchBox from "../components/SearchBox.vue";
import SidePanel from "../components/SidePanel.vue";
import UiSelect from "../components/UiSelect.vue";
import Popover from "../components/Popover.vue";
import Checkbox from "../components/Checkbox.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import Modal from "../components/messenger/Modal.vue";
import UserPick from "../components/tasks/UserPick.vue";
import RequestCard from "../components/requests/RequestCard.vue";
import RequestNew from "../components/requests/RequestNew.vue";
import { api, ApiError } from "../lib/api";
import { can } from "../lib/access";
import { getTypes, updateType, refreshCounter, STATUS, STATUSES, type RequestRow, type RequestTypeDef, type RequestFull } from "../lib/requests";
import { person, nameOf } from "../lib/tasks";
import { plural } from "../lib/format";
import { on } from "../lib/realtime";
import { pageRoute, setQuery } from "../lib/router";
import { toast } from "../lib/toast";

/* Свой адрес: фоновый раздел не реагирует на чужие ?open и фильтры. */
const route = pageRoute();
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось загрузить", "danger");

const ICONS: Record<string, Component> = { palmtree: TreePalm, plane: Plane, banknote: Banknote, receipt: Receipt, "file-output": FileOutput };
const iconOf = (type?: RequestTypeDef | null) => ICONS[type?.icon ?? ""] ?? ClipboardList;
const HUES: Record<string, number> = { vacation: 150, trip: 210, cash: 95, invoice: 35, outgoing: 280 };

/* ---------- Типы ---------- */
const types = ref<RequestTypeDef[]>([]);
const canSettings = ref(false);
const canCreate = ref(false);
function loadTypes() {
  return getTypes().then((out) => {
    types.value = out.types;
    canSettings.value = out.canSettings;
    canCreate.value = out.canCreate;
  }).catch(fail);
}
loadTypes();
const typeOf = (id: number) => types.value.find((one) => one.id === id) ?? null;
const activeTypes = computed(() => types.value.filter((one) => one.active));

/* ---------- Фильтры ---------- */
const seeAll = computed(() => can("requests", "view", "dept"));
const box = computed(() => {
  const value = route.value.query.get("box") ?? "mine";
  return value === "approve" || (value === "all" && seeAll.value) ? value : "mine";
});
const typeId = computed(() => Number(route.value.query.get("type")) || 0);
const status = computed(() => route.value.query.get("status") ?? "");
const text = computed({ get: () => route.value.query.get("q") ?? "", set: (q) => setQuery({ q }) });
const counts = ref<{ mine: number; approve: number; all: number | null }>({ mine: 0, approve: 0, all: null });
const tabs = computed(() => [
  { key: "mine", label: "Мои", count: counts.value.mine },
  { key: "approve", label: "Ждут моего решения", count: counts.value.approve },
  ...(seeAll.value ? [{ key: "all", label: "Все", count: counts.value.all ?? undefined }] : []),
]);
const typeOptions = computed(() => [{ value: 0, label: "Все типы" }, ...types.value.map((one) => ({ value: one.id, label: one.title }))]);
const statusOptions = [{ value: "", label: "Любой статус" }, ...STATUSES.map((one) => ({ value: one.id, label: one.label }))];

/* ---------- Список ---------- */
const rows = ref<RequestRow[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
let asked = 0;
async function load(reset: boolean) {
  const ticket = ++asked;
  if (reset) page.value = 1;
  loading.value = true;
  try {
    const q = new URLSearchParams({ box: box.value, page: String(page.value) });
    if (typeId.value) q.set("type", String(typeId.value));
    if (status.value) q.set("status", status.value);
    if (text.value.trim()) q.set("q", text.value.trim());
    const out = await api<{ rows: RequestRow[]; total: number; counts: typeof counts.value }>("GET", `requests?${q}`);
    if (ticket !== asked) return;
    rows.value = reset ? out.rows : [...rows.value, ...out.rows];
    total.value = out.total;
    counts.value = out.counts;
  } catch (error) {
    fail(error);
  } finally {
    if (ticket === asked) loading.value = false;
  }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch([box, typeId, status, text], (_, prev) => {
  clearTimeout(timer);
  timer = setTimeout(() => load(true), prev && prev[3] !== text.value ? 250 : 0);
}, { immediate: true });
/* Живое обновление: кто-то согласовал, отклонил, подал. */
let liveTimer: ReturnType<typeof setTimeout> | undefined;
const reload = () => {
  clearTimeout(liveTimer);
  liveTimer = setTimeout(() => load(true), 300);
};
const offs = [on("request", reload), on("reset", reload)];
onBeforeUnmount(() => offs.forEach((off) => off()));

/* ---------- Карточка и новая заявка ---------- */
const openId = computed(() => Number(route.value.query.get("open")) || 0);
const newKey = computed(() => route.value.query.get("new") ?? "");
const newType = computed(() => types.value.find((one) => one.key === newKey.value && one.active) ?? null);
const opened = ref<RequestFull | null>(null);
watch(openId, () => (opened.value = null));
const panelTitle = computed(() => (newKey.value ? (newType.value ? `Новая заявка: ${newType.value.title}` : "Новая заявка") : opened.value?.title ?? "Заявка"));
const panelSub = computed(() => (opened.value && !newKey.value ? `Заявка №${opened.value.id} · ${opened.value.type.title}` : ""));
function created(id: number) {
  setQuery({ new: null, open: id, box: "mine" });
  load(true);
  refreshCounter();
}

/* ---------- Настройки типов ---------- */
const settingsOpen = ref(false);
async function patchType(type: RequestTypeDef, patch: Parameters<typeof updateType>[1]) {
  try {
    const out = await updateType(type.id, patch);
    types.value = types.value.map((one) => (one.id === out.id ? out : one));
  } catch (error) {
    fail(error);
  }
}
const setRole = (type: RequestTypeDef, key: string, ids: number[]) => patchType(type, { roles: { [key]: ids } });

const dateFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short" });
const date = (iso: string | null) => (iso ? dateFmt.format(new Date(iso)).replace(".", "") : "");
const sub = computed(() => plural(total.value, "заявка", "заявки", "заявок"));
const empty = computed(() => (box.value === "approve" ? "Ничего не ждёт вашего решения" : box.value === "mine" ? "Вы ещё не подавали заявок" : "Заявок не нашлось"));
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Заявки" :sub="sub">
      <template #actions>
        <button v-if="canSettings" type="button" class="button button--secondary button--sm" @click="settingsOpen = true"><Settings2 class="size-4" /> Настройки</button>
        <Popover v-if="canCreate && activeTypes.length" align="right" width="w-72">
          <template #trigger="{ toggle }">
            <button type="button" class="button button--primary button--sm" @click="toggle"><Plus class="size-4" /> Новая заявка</button>
          </template>
          <div class="p-1">
            <button v-for="one in activeTypes" :key="one.id" type="button" class="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-2 text-left text-sm hover:bg-default" @click="setQuery({ new: one.key, open: null })">
              <component :is="iconOf(one)" class="size-4 shrink-0 text-muted" />{{ one.title }}
            </button>
          </div>
        </Popover>
      </template>
      <template #toolbar>
        <Segmented label="Заявки" :items="tabs" :model-value="box" @update:model-value="(key) => setQuery({ box: key === 'mine' ? null : key })" />
        <UiSelect class="w-44" size="sm" :options="typeOptions" :model-value="typeId" aria-label="Тип заявки" @update:model-value="(v) => setQuery({ type: v || null })" />
        <UiSelect class="w-44" size="sm" :options="statusOptions" :model-value="status" aria-label="Статус" @update:model-value="(v) => setQuery({ status: v || null })" />
        <SearchBox v-model="text" placeholder="Название или номер" class="w-full min-w-0 sm:w-auto sm:flex-1" />
      </template>
    </PageHead>

    <div class="min-h-0 flex-1 overflow-y-auto px-3 pb-4 md:px-5 photo-scroll">
      <!-- Плитки типов: новая заявка в один щелчок -->
      <div v-if="canCreate && activeTypes.length" class="mb-3 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
        <button
          v-for="one in activeTypes"
          :key="one.id"
          type="button"
          class="sheet flex items-center gap-3 rounded-2xl p-3 text-left shadow-surface transition hover:-translate-y-0.5"
          @click="setQuery({ new: one.key, open: null })"
        >
          <span class="hue-soft flex size-10 shrink-0 items-center justify-center rounded-xl" :style="{ '--hue': HUES[one.key] ?? 220 }"><component :is="iconOf(one)" class="size-5" /></span>
          <span class="min-w-0">
            <span class="block truncate font-medium">{{ one.title }}</span>
            <span class="block truncate text-xs text-muted">Подать заявку</span>
          </span>
        </button>
      </div>

      <section class="sheet overflow-hidden rounded-2xl shadow-surface">
        <div class="hidden grid-cols-[minmax(260px,2fr)_minmax(170px,1fr)_minmax(150px,1fr)_minmax(150px,1fr)_80px] gap-3 border-b border-separator px-4 py-2 text-xs text-muted md:grid">
          <span>Заявка</span><span>Статус</span><span>Кто решает</span><span>Автор</span><span class="text-right">Подана</span>
        </div>
        <button
          v-for="one in rows"
          :key="one.id"
          type="button"
          class="grid w-full grid-cols-1 gap-x-3 gap-y-1 border-b border-separator px-4 py-2.5 text-left text-sm transition last:border-b-0 hover:bg-default/60 md:grid-cols-[minmax(260px,2fr)_minmax(170px,1fr)_minmax(150px,1fr)_minmax(150px,1fr)_80px] md:items-center"
          :class="one.myTurn ? 'bg-warning/5' : ''"
          @click="setQuery({ open: one.id, new: null })"
        >
          <span class="flex min-w-0 items-center gap-2.5">
            <span class="hue-soft flex size-8 shrink-0 items-center justify-center rounded-lg" :style="{ '--hue': HUES[typeOf(one.typeId)?.key ?? ''] ?? 220 }"><component :is="iconOf(typeOf(one.typeId))" class="size-4" /></span>
            <span class="min-w-0">
              <span class="block truncate font-medium">{{ one.title }}</span>
              <span class="block truncate text-xs text-muted">№{{ one.id }} · {{ typeOf(one.typeId)?.title ?? "Заявка" }}</span>
            </span>
          </span>
          <span class="min-w-0">
            <span class="chip chip--sm chip--soft" :class="`chip--${STATUS[one.status].tone}`"><span class="chip__label">{{ STATUS[one.status].label }}</span></span>
            <span v-if="one.stage" class="mt-0.5 block truncate text-xs text-muted">{{ one.stage }}</span>
          </span>
          <span class="flex min-w-0 items-center gap-1.5">
            <template v-if="one.waiting.length">
              <ChatFace v-for="id in one.waiting.slice(0, 3)" :key="id" :user="person(id)" size="xs" />
              <span class="truncate" :class="one.myTurn ? 'font-medium text-warning' : ''">{{ one.myTurn ? "Вы" : nameOf(one.waiting[0]) }}{{ one.waiting.length > 1 ? ` +${one.waiting.length - 1}` : "" }}</span>
            </template>
            <span v-else class="text-muted">—</span>
          </span>
          <span class="hidden min-w-0 items-center gap-2 md:flex"><template v-if="one.authorId"><ChatFace :user="person(one.authorId)" size="xs" /><span class="truncate">{{ nameOf(one.authorId) }}</span></template><span v-else class="text-muted">—</span></span>
          <span class="hidden text-right text-muted tabular-nums md:block">{{ date(one.submittedAt ?? one.createdAt) }}</span>
        </button>
        <p v-if="!rows.length && !loading" class="px-4 py-10 text-center text-muted">{{ empty }}</p>
        <p v-if="loading && !rows.length" class="px-4 py-10 text-center text-muted">Загружаю…</p>
      </section>
      <div v-if="rows.length < total" class="mt-3 flex justify-center">
        <button type="button" class="button button--secondary" :disabled="loading" @click="page++; load(false)">Показать ещё</button>
      </div>
    </div>

    <SidePanel :open="!!openId || !!newKey" :chat="null" :title="panelTitle" :sub="panelSub" @close="setQuery({ open: null, new: null })">
      <RequestNew v-if="newKey && newType" :key="`new-${newKey}`" :type="newType" @created="created" />
      <p v-else-if="newKey" class="py-10 text-center text-muted">Загружаю…</p>
      <RequestCard v-else-if="openId" :key="openId" :request-id="openId" @loaded="(one) => (opened = one)" @changed="load(true)" @close="setQuery({ open: null }); load(true)" />
    </SidePanel>

    <Modal :open="settingsOpen" title="Настройки заявок" width="max-w-2xl" @close="settingsOpen = false">
      <p class="mb-3 text-sm text-muted">Кто согласует и оформляет заявки каждого типа. Если роль пустая или сотрудники уволены, шаг уходит владельцу портала. Руководителей отделов маршрут берёт из структуры компании.</p>
      <div class="flex flex-col gap-3">
        <div v-for="type in types" :key="type.id" class="rounded-2xl border border-separator p-3">
          <div class="flex items-center gap-2.5">
            <component :is="iconOf(type)" class="size-5 text-muted" />
            <span class="min-w-0 flex-1 font-medium">{{ type.title }}</span>
            <Checkbox :model-value="type.active" label="Включён" @update:model-value="(v) => patchType(type, { active: v })" />
            <span class="text-sm text-muted">Включён</span>
          </div>
          <ol class="mt-2 flex flex-col gap-0.5 text-xs text-muted">
            <li v-for="(step, i) in type.route" :key="i">{{ i + 1 }}. {{ step.title }} — {{ step.who }}</li>
          </ol>
          <div v-for="role in type.roles" :key="role.key" class="mt-2 flex flex-wrap items-center gap-2 text-sm">
            <span class="w-40 shrink-0" :title="role.hint ?? ''">{{ role.title }}</span>
            <span v-for="id in role.users" :key="id" class="flex items-center gap-1.5 rounded-full bg-default/70 py-0.5 pr-2.5 pl-0.5" :class="person(id)?.active === false ? 'opacity-60' : ''">
              <ChatFace :user="person(id)" size="xs" />{{ nameOf(id) }}<span v-if="person(id)?.active === false" class="text-xs text-muted">(уволен)</span>
            </span>
            <span v-if="!role.users.length" class="text-muted">не назначен — владелец портала</span>
            <Popover align="left" width="w-72">
              <template #trigger="{ toggle }">
                <button type="button" class="button button--ghost button--sm" @click="toggle">Изменить</button>
              </template>
              <UserPick :model-value="role.users" @update:model-value="(ids) => setRole(type, role.key, ids)" />
            </Popover>
          </div>
        </div>
      </div>
    </Modal>
  </div>
</template>
