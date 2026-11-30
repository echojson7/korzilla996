<!-- Звонки: журнал телефонии портала — входящие, исходящие, пропущенные,
     с фильтрами по сотруднику, линии и датам и поиском по номеру. Строка —
     кто звонил (карточка CRM), сотрудник, длительность, запись разговора.
     Живой: новый звонок появляется сам (событие call). В адресе: ?dir,
     ?status, ?user, ?line, ?from, ?to, ?q. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Phone } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SearchBox from "../components/SearchBox.vue";
import Segmented from "../components/Segmented.vue";
import UiSelect from "../components/UiSelect.vue";
import UiDate from "../components/UiDate.vue";
import CallLine from "../components/telephony/CallLine.vue";
import { api, ApiError } from "../lib/api";
import { can, isManager } from "../lib/access";
import { on } from "../lib/realtime";
import { staffList } from "../lib/tasks";
import { plural } from "../lib/format";
import { pageRoute, setQuery, href } from "../lib/router";
import { toast } from "../lib/toast";
import type { CallRow } from "../lib/telephony";

const route = pageRoute();
const tab = computed(() => route.value.query.get("status") === "missed" ? "missed" : route.value.query.get("dir") || "");
const user = computed(() => Number(route.value.query.get("user")) || 0);
const line = computed(() => Number(route.value.query.get("line")) || 0);
const from = computed(() => route.value.query.get("from") || "");
const to = computed(() => route.value.query.get("to") || "");
const text = computed({ get: () => route.value.query.get("q") ?? "", set: (q) => setQuery({ q }) });

const rows = ref<CallRow[]>([]);
const total = ref(0);
const lines = ref<{ id: number; title: string }[]>([]);
const page = ref(1);
const loading = ref(false);
let asked = 0;
async function load(reset: boolean) {
  const ticket = ++asked;
  if (reset) page.value = 1;
  loading.value = true;
  try {
    const q = new URLSearchParams({ page: String(page.value) });
    if (tab.value === "missed") q.set("status", "missed");
    else if (tab.value) q.set("direction", tab.value);
    if (user.value) q.set("user", String(user.value));
    if (line.value) q.set("line", String(line.value));
    if (from.value) q.set("from", from.value);
    if (to.value) q.set("to", to.value);
    if (text.value.trim()) q.set("q", text.value.trim());
    const out = await api<{ rows: CallRow[]; total: number; lines: { id: number; title: string }[] }>("GET", `telephony/calls?${q}`);
    if (ticket !== asked) return;
    rows.value = reset ? out.rows : [...rows.value, ...out.rows];
    total.value = out.total;
    lines.value = out.lines;
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось загрузить звонки", "danger");
  } finally {
    if (ticket === asked) loading.value = false;
  }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch([tab, user, line, from, to, text], (_, prev) => {
  clearTimeout(timer);
  timer = setTimeout(() => load(true), prev && prev[5] !== text.value ? 250 : 0);
}, { immediate: true });
/* Новый или законченный звонок — освежить первую страницу. */
let liveTimer: ReturnType<typeof setTimeout> | undefined;
const off = on("call", () => {
  clearTimeout(liveTimer);
  liveTimer = setTimeout(() => page.value === 1 && load(true), 800);
});
onBeforeUnmount(off);

const tabs = [
  { key: "", label: "Все" },
  { key: "in", label: "Входящие" },
  { key: "out", label: "Исходящие" },
  { key: "missed", label: "Пропущенные" },
];
const userOptions = computed(() => [{ value: 0, label: "Все сотрудники" }, ...staffList.value.map((one) => ({ value: one.id, label: one.name }))]);
const lineOptions = computed(() => [{ value: 0, label: "Все линии" }, ...lines.value.map((one) => ({ value: one.id, label: one.title }))]);
const sub = computed(() => plural(total.value, "звонок", "звонка", "звонков"));
const settingsHref = href("/settings", { tab: "telephony" });
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Звонки" :sub="sub">
      <template #toolbar>
        <Segmented :model-value="tab" label="Звонки" :items="tabs" @update:model-value="(key) => setQuery({ dir: key === 'in' || key === 'out' ? key : null, status: key === 'missed' ? 'missed' : null })" />
        <UiSelect v-if="can('telephony', 'view', 'dept')" :model-value="user" :options="userOptions" size="sm" aria-label="Сотрудник" class="w-48" @update:model-value="(value) => setQuery({ user: value || null })" />
        <UiSelect v-if="lines.length" :model-value="line" :options="lineOptions" size="sm" aria-label="Линия" class="w-48" @update:model-value="(value) => setQuery({ line: value || null })" />
        <span class="flex items-center gap-1 text-sm on-photo">с <UiDate :model-value="from" size="sm" class="w-36" aria-label="С даты" @update:model-value="(value) => setQuery({ from: value || null })" />
          по <UiDate :model-value="to" size="sm" class="w-36" aria-label="По дату" @update:model-value="(value) => setQuery({ to: value || null })" /></span>
        <SearchBox v-model="text" placeholder="Номер телефона" class="w-full min-w-0 sm:w-auto sm:flex-1" />
      </template>
    </PageHead>

    <div class="min-h-0 flex-1 overflow-y-auto px-3 pb-4 md:px-5 photo-scroll">
      <section class="sheet rounded-2xl px-4 py-1 shadow-surface">
        <div class="divide-y divide-separator">
          <CallLine v-for="one in rows" :key="one.id" :call="one" show-client />
        </div>
        <div v-if="!rows.length && !loading" class="flex flex-col items-center gap-2 px-4 py-12 text-center text-muted">
          <Phone class="size-8" />
          <p>Звонков пока нет.</p>
          <p class="max-w-md text-xs">Звонки появляются здесь, когда АТС присылает события в портал.<template v-if="isManager()"> Подключение — <a :href="settingsHref" class="link">«Настройки» → «Телефония»</a>.</template></p>
        </div>
        <p v-if="loading && !rows.length" class="px-4 py-10 text-center text-muted">Загружаю…</p>
      </section>
      <div v-if="rows.length < total" class="mt-3 flex justify-center">
        <button type="button" class="button button--secondary" :disabled="loading" @click="page++; load(false)">Показать ещё</button>
      </div>
    </div>
  </div>
</template>
