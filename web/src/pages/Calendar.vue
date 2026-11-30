<!-- Календарь как в Битрикс24: месяц, неделя, день. Слева — календари:
     мой (личные), компании и отделов, коллеги рядом (по правам); сроки
     задач — отдельным флажком. Щелчок по пустому месту — новое событие,
     по событию — карточка справа. В адресе: ?view=month|week|day,
     ?date=ГГГГ-ММ-ДД, ?open=<id>|new (&at=дата повтора, &start, &deal…).
     Данные — с сервера (lib/calendar.ts), живые через real-time. -->
<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from "vue";
import { Plus, ChevronLeft, ChevronRight, CalendarDays, Columns3, Square, ListChecks, Repeat, Lock, UserPlus, X, Settings2, Trash2 } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SidePanel from "../components/SidePanel.vue";
import Checkbox from "../components/Checkbox.vue";
import Popover from "../components/Popover.vue";
import UiSelect from "../components/UiSelect.vue";
import UserPick from "../components/tasks/UserPick.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import EventCard from "../components/calendar/EventCard.vue";
import { auth } from "../lib/session";
import { local } from "../lib/prefs";
import { pageRoute, setQuery, href } from "../lib/router";
import { toast } from "../lib/toast";
import { ApiError } from "../lib/api";
import { person, nameOf } from "../lib/tasks";
import {
  cal, calendarEnabled, sectionById, startCalendar, loadSections, loadFeed, createSection, updateSection, deleteSection,
  dayKey, parseDay, spanOf, addDays, startOfWeek, localInput, type CalEvent, type CalSection,
} from "../lib/calendar";

const route = pageRoute();

type View = "month" | "week" | "day";
const savedView = local<View>("calendar.view", "week");
const view = computed<View>(() => {
  const asked = route.value.query.get("view");
  return asked === "month" || asked === "week" || asked === "day" ? asked : savedView.value;
});
watch(view, (next) => (savedView.value = next));
const VIEWS = [
  { key: "day", label: "День", icon: Square },
  { key: "week", label: "Неделя", icon: Columns3 },
  { key: "month", label: "Месяц", icon: CalendarDays },
];

const today = ref(new Date());
setInterval(() => (today.value = new Date()), 60_000);
const anchor = computed(() => {
  const asked = route.value.query.get("date");
  return asked && /^\d{4}-\d{2}-\d{2}$/.test(asked) ? parseDay(asked) : new Date(today.value.getFullYear(), today.value.getMonth(), today.value.getDate());
});
const range = computed<[Date, Date]>(() => {
  const a = anchor.value;
  if (view.value === "day") return [a, addDays(a, 1)];
  if (view.value === "week") {
    const s = startOfWeek(a);
    return [s, addDays(s, 7)];
  }
  const s = startOfWeek(new Date(a.getFullYear(), a.getMonth(), 1));
  return [s, addDays(s, 42)];
});
const days = computed(() => {
  const [s, e] = range.value;
  const out: Date[] = [];
  for (let d = s; d < e; d = addDays(d, 1)) out.push(d);
  return out;
});
const monthFmt = new Intl.DateTimeFormat("ru-RU", { month: "long", year: "numeric" });
const dayFmt = new Intl.DateTimeFormat("ru-RU", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
const shortFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short" });
const timeFmt = new Intl.DateTimeFormat("ru-RU", { hour: "2-digit", minute: "2-digit" });
const title = computed(() => {
  const [s, e] = range.value;
  if (view.value === "day") return dayFmt.format(anchor.value);
  if (view.value === "week") return `${shortFmt.format(s)} — ${shortFmt.format(addDays(e, -1))} ${addDays(e, -1).getFullYear()}`;
  const text = monthFmt.format(anchor.value).replace(" г.", "");
  return text[0].toUpperCase() + text.slice(1);
});
function step(dir: number) {
  const a = anchor.value;
  const next = view.value === "day" ? addDays(a, dir) : view.value === "week" ? addDays(a, 7 * dir) : new Date(a.getFullYear(), a.getMonth() + dir, 1);
  setQuery({ date: dayKey(next) });
}
const goToday = () => setQuery({ date: null });

/* ---------- Какие календари показывать ---------- */

const hidden = local<number[]>("calendar.hidden", []);
const colleagues = local<number[]>("calendar.people", []);
const showTasks = local<boolean>("calendar.tasks", true);
const showMine = local<boolean>("calendar.mine", true);
const isShown = (id: number) => !hidden.value.includes(id);
function toggleSection(id: number, on: boolean) {
  hidden.value = on ? hidden.value.filter((one) => one !== id) : [...hidden.value, id];
}
const mySections = computed(() => cal.sections.filter((one) => one.type === "user"));
const groupSections = computed(() => [
  { title: "Компания", list: cal.sections.filter((one) => one.type === "company") },
  { title: "Отделы", list: cal.sections.filter((one) => one.type === "dept") },
].filter((one) => one.list.length));
const shownPeople = computed(() => colleagues.value.filter((id) => cal.people.includes(id)));
function setPeople(ids: number[]) {
  colleagues.value = ids.filter((id) => id !== cal.me && cal.people.includes(id));
}
/* Цвет коллеги — свой оттенок, чтобы отличать от своих событий. */
const PALETTE = ["#0ea5e9", "#a855f7", "#f97316", "#14b8a6", "#e11d48", "#84cc16", "#6366f1", "#d97706"];
const colleagueColor = (id: number) => PALETTE[shownPeople.value.indexOf(id) % PALETTE.length];

const query = computed(() => ({
  from: range.value[0], to: range.value[1],
  sections: cal.sections.filter((one) => one.type !== "user" && isShown(one.id)).map((one) => one.id),
  users: [...(showMine.value ? [cal.me] : []), ...shownPeople.value],
  tasks: showTasks.value,
}));
watch(() => [cal.loaded, JSON.stringify(query.value)] as const, ([ready]) => ready && loadFeed(query.value).catch(() => undefined), { immediate: true });

onMounted(() => {
  startCalendar();
  loadSections().catch((error) => (cal.error = error instanceof Error ? error.message : "Не загрузилось"));
});
watch(calendarEnabled, (on) => on && startCalendar());

/* ---------- Что рисовать ---------- */

interface Item { key: string; ev: CalEvent; start: Date; end: Date; allDay: boolean; color: string; date: string }
const items = computed<Item[]>(() => {
  const out: Item[] = [];
  for (const one of cal.items) {
    const ev = cal.events.get(one.id);
    if (!ev) continue;
    const section = sectionById.value.get(ev.sectionId);
    /* Свой личный календарь выключен флажком — не показываем (кроме приглашений из чужих). */
    if (section && !isShown(section.id)) continue;
    const owner = section?.type === "user" ? section.ownerId : null;
    const fromColleague = !section && owner == null ? ev.attendees.find((a) => shownPeople.value.includes(a.userId))?.userId : null;
    const [start, end] = spanOf(one, ev.allDay);
    if (!showMine.value && section?.mine) continue;
    out.push({
      key: `${one.id}:${one.start}`, ev, start, end, allDay: ev.allDay || end.getTime() - start.getTime() >= 86_400_000,
      color: section ? section.color : fromColleague ? colleagueColor(fromColleague) : ev.color ?? "#64748b",
      date: ev.allDay ? one.start : dayKey(new Date(one.start)),
    });
  }
  return out.sort((a, b) => Number(b.allDay) - Number(a.allDay) || a.start.getTime() - b.start.getTime() || (b.end.getTime() - b.start.getTime()) - (a.end.getTime() - a.start.getTime()));
});
const onDay = (day: Date, list = items.value) => {
  const s = day.getTime();
  const e = addDays(day, 1).getTime();
  return list.filter((one) => one.start.getTime() < e && one.end.getTime() > s);
};
const tasksOn = (day: Date) => {
  const key = dayKey(day);
  return showTasks.value ? cal.tasks.filter((t) => dayKey(new Date(t.deadline)) === key) : [];
};
const isToday = (d: Date) => dayKey(d) === dayKey(today.value);
const inMonth = (d: Date) => d.getMonth() === anchor.value.getMonth();
const declined = (one: Item) => one.ev.myStatus === "declined";
const pending = (one: Item) => one.ev.myStatus === "pending";

/* Неделя и день: события со временем по колонкам, пересекающиеся — рядом. */
const HOUR = 48;
interface Placed { item: Item; top: number; height: number; left: number; width: number }
function placed(day: Date): Placed[] {
  const s = day.getTime();
  const e = addDays(day, 1).getTime();
  const list = onDay(day).filter((one) => !one.allDay).sort((a, b) => a.start.getTime() - b.start.getTime());
  const out: Placed[] = [];
  let cluster: { item: Item; col: number }[] = [];
  let cols: number[] = [];
  let clusterEnd = 0;
  const flush = () => {
    const n = cols.length || 1;
    for (const one of cluster) {
      const from = Math.max(one.item.start.getTime(), s);
      const to = Math.min(one.item.end.getTime(), e);
      out.push({ item: one.item, top: ((from - s) / 3_600_000) * HOUR, height: Math.max(((to - from) / 3_600_000) * HOUR, 20), left: one.col / n, width: 1 / n });
    }
    cluster = [];
    cols = [];
  };
  for (const item of list) {
    const start = item.start.getTime();
    if (cluster.length && start >= clusterEnd) flush();
    let col = cols.findIndex((end) => end <= start);
    if (col < 0) {
      col = cols.length;
      cols.push(0);
    }
    cols[col] = Math.max(item.end.getTime(), start + 20 * 60_000);
    cluster.push({ item, col });
    clusterEnd = Math.max(clusterEnd, cols[col]);
  }
  flush();
  return out;
}
const nowTop = computed(() => ((today.value.getHours() * 60 + today.value.getMinutes()) / 60) * HOUR);
const grid = ref<HTMLElement | null>(null);
watch(view, async (next) => {
  if (next === "month") return;
  await nextTick();
  if (grid.value) grid.value.scrollTop = 8 * HOUR - 8;
}, { immediate: true });

/* ---------- Открытие и новое событие ---------- */

const openParam = computed(() => route.value.query.get("open"));
const isNew = computed(() => openParam.value === "new");
const openedId = computed(() => (openParam.value && /^\d+$/.test(openParam.value) ? Number(openParam.value) : null));
const preset = computed(() => {
  const q = route.value.query;
  const num = (key: string) => (q.get(key) ? Number(q.get(key)) : undefined);
  return { start: q.get("start") ?? undefined, allDay: q.get("allday") === "1", sectionId: num("section"), deal: num("deal"), lead: num("lead"), contact: num("contact"), company: num("company") };
});
const occurrence = computed(() => route.value.query.get("at"));
const open = (one: Item) => setQuery({ open: one.ev.id, at: one.ev.rrule ? one.date : null }, { replace: false });
const close = () => setQuery({ open: null, at: null, start: null, allday: null, section: null, deal: null, lead: null, contact: null, company: null });
function newAt(start?: Date, allDay = false) {
  if (!canCreate.value) return;
  setQuery({ open: "new", start: start ? (allDay ? dayKey(start) : localInput(start)) : null, allday: allDay ? 1 : null }, { replace: false });
}
const canCreate = computed(() => cal.sections.some((one) => one.canAdd));
function clickGrid(day: Date, event: MouseEvent) {
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect();
  const minutes = Math.floor((((event.clientY - box.top) / HOUR) * 60) / 30) * 30;
  newAt(new Date(day.getFullYear(), day.getMonth(), day.getDate(), 0, minutes));
}
function clickDay(day: Date) {
  newAt(new Date(day.getFullYear(), day.getMonth(), day.getDate(), 10));
}
const toDay = (day: Date) => setQuery({ view: "day", date: dayKey(day) });

/* ---------- Свои календари: завести, переименовать, удалить ---------- */

const COLORS = ["#3b82f6", "#22c55e", "#f59e0b", "#ef4444", "#a855f7", "#0ea5e9", "#14b8a6", "#64748b"];
const draft = ref({ type: "user" as CalSection["type"], title: "", color: COLORS[1] });
const addPop = ref<{ close: () => void } | null>(null);
const typeOptions = computed(() => [
  { value: "user", label: "Личный" },
  ...(cal.canManage ? [{ value: "company", label: "Компании" }] : []),
  ...(cal.canManage && cal.myDepartment ? [{ value: "dept", label: `Отдела: ${cal.myDepartment.name}` }] : []),
]);
async function addSection() {
  if (!draft.value.title.trim()) return toast("Назовите календарь", "danger");
  try {
    await createSection({ ...draft.value, title: draft.value.title.trim() });
    draft.value = { type: "user", title: "", color: COLORS[1] };
    addPop.value?.close();
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
async function recolor(one: CalSection, color: string) {
  try {
    await updateSection(one.id, { color });
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
async function rename(one: CalSection, title: string) {
  if (!title.trim() || title === one.title) return;
  try {
    await updateSection(one.id, { title: title.trim() });
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
async function removeSection(one: CalSection) {
  if (!confirm(`Удалить календарь «${one.title}» вместе со всеми его событиями?`)) return;
  try {
    await deleteSection(one.id);
    toast("Календарь удалён", "success");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
const WEEK = ["Пн", "Вт", "Ср", "Чт", "Пт", "Сб", "Вс"];
const hours = Array.from({ length: 24 }, (_, h) => h);
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Календарь" :sub="calendarEnabled ? title : ''">
      <template #actions>
        <button v-if="canCreate" type="button" class="button button--primary" @click="newAt()"><Plus class="size-4" />Событие</button>
      </template>
      <template #toolbar>
        <button type="button" class="glass-btn" @click="goToday">Сегодня</button>
        <div class="flex items-center gap-1">
          <button type="button" class="glass-btn px-2!" aria-label="Назад" @click="step(-1)"><ChevronLeft class="size-4" /></button>
          <button type="button" class="glass-btn px-2!" aria-label="Вперёд" @click="step(1)"><ChevronRight class="size-4" /></button>
        </div>
        <span class="on-photo hidden text-base font-semibold sm:inline">{{ title }}</span>
        <span class="flex-1" />
        <div class="toggle-button-group toggle-button-group--horizontal" role="radiogroup" aria-label="Вид">
          <button v-for="one in VIEWS" :key="one.key" type="button" role="radio" class="toggle-button toggle-button--sm gap-1.5" :aria-checked="view === one.key" :data-selected="view === one.key ? 'true' : undefined" @click="setQuery({ view: one.key })">
            <component :is="one.icon" class="size-4" />{{ one.label }}
          </button>
        </div>
      </template>
    </PageHead>

    <div class="flex min-h-0 flex-1 gap-3 px-3 pb-3 md:px-5">
      <p v-if="auth.ready && !calendarEnabled" class="on-photo flex-1 py-12 text-center">Календарь работает с сервером портала — войдите в портал на стенде.</p>
      <template v-else>
        <!-- Календари -->
        <aside class="sheet hidden w-60 shrink-0 flex-col overflow-y-auto rounded-2xl p-3 thin-scroll lg:flex">
          <div class="flex items-center gap-2 px-1 pb-1">
            <p class="flex-1 text-xs font-semibold text-muted uppercase">Мои календари</p>
            <Popover ref="addPop" align="left" width="w-72">
              <template #trigger="{ toggle }">
                <button type="button" class="button button--ghost button--sm button--icon-only" title="Новый календарь" aria-label="Новый календарь" @click="toggle"><Plus class="size-4" /></button>
              </template>
              <form class="flex flex-col gap-2 p-2" @submit.prevent="addSection">
                <p class="text-sm font-semibold">Новый календарь</p>
                <input v-model="draft.title" class="input input--full-width h-9 text-sm" placeholder="Название" maxlength="160" autofocus />
                <UiSelect v-if="typeOptions.length > 1" v-model="draft.type" size="sm" :options="typeOptions" aria-label="Чей календарь" />
                <div class="flex gap-1.5">
                  <button v-for="c in COLORS" :key="c" type="button" class="size-6 rounded-full ring-offset-2 ring-offset-overlay" :class="draft.color === c ? 'ring-2 ring-accent' : ''" :style="{ background: c }" :aria-label="`Цвет ${c}`" @click="draft.color = c" />
                </div>
                <button type="submit" class="button button--primary button--sm">Добавить</button>
              </form>
            </Popover>
          </div>
          <Checkbox :model-value="showMine" class="cal-row" @update:model-value="(on) => (showMine = on)"><span class="text-sm font-medium">{{ auth.me?.name ?? "Я" }}</span></Checkbox>
          <div v-for="one in mySections" v-show="showMine" :key="one.id" class="group flex items-center gap-1 pl-5">
            <Checkbox :model-value="isShown(one.id)" class="cal-row min-w-0 flex-1" @update:model-value="(on) => toggleSection(one.id, on)">
              <span class="size-2.5 shrink-0 rounded-full" :style="{ background: one.color }" /><span class="truncate text-sm">{{ one.title }}</span>
            </Checkbox>
            <Popover v-if="one.canManage" align="left" width="w-64">
              <template #trigger="{ toggle }">
                <button type="button" class="button button--ghost button--sm button--icon-only opacity-0 group-hover:opacity-100 focus:opacity-100" :aria-label="`Настроить «${one.title}»`" @click="toggle"><Settings2 class="size-3.5" /></button>
              </template>
              <div class="flex flex-col gap-2 p-2">
                <input :value="one.title" class="input input--full-width h-9 text-sm" maxlength="160" aria-label="Название" @change="rename(one, ($event.target as HTMLInputElement).value)" />
                <div class="flex gap-1.5">
                  <button v-for="c in COLORS" :key="c" type="button" class="size-6 rounded-full ring-offset-2 ring-offset-overlay" :class="one.color === c ? 'ring-2 ring-accent' : ''" :style="{ background: c }" :aria-label="`Цвет ${c}`" @click="recolor(one, c)" />
                </div>
                <button type="button" class="menu-item w-full text-danger" @click="removeSection(one)"><Trash2 class="size-4" />Удалить календарь</button>
              </div>
            </Popover>
          </div>

          <template v-for="group in groupSections" :key="group.title">
            <p class="px-1 pt-4 pb-1 text-xs font-semibold text-muted uppercase">{{ group.title }}</p>
            <div v-for="one in group.list" :key="one.id" class="group flex items-center gap-1">
              <Checkbox :model-value="isShown(one.id)" class="cal-row min-w-0 flex-1" @update:model-value="(on) => toggleSection(one.id, on)">
                <span class="size-2.5 shrink-0 rounded-full" :style="{ background: one.color }" />
                <span class="min-w-0"><span class="block truncate text-sm">{{ one.title }}</span><span v-if="one.department" class="block truncate text-xs text-muted">{{ one.department }}</span></span>
              </Checkbox>
              <Popover v-if="one.canManage" align="left" width="w-64">
                <template #trigger="{ toggle }">
                  <button type="button" class="button button--ghost button--sm button--icon-only opacity-0 group-hover:opacity-100 focus:opacity-100" :aria-label="`Настроить «${one.title}»`" @click="toggle"><Settings2 class="size-3.5" /></button>
                </template>
                <div class="flex flex-col gap-2 p-2">
                  <input :value="one.title" class="input input--full-width h-9 text-sm" maxlength="160" aria-label="Название" @change="rename(one, ($event.target as HTMLInputElement).value)" />
                  <div class="flex gap-1.5">
                    <button v-for="c in COLORS" :key="c" type="button" class="size-6 rounded-full ring-offset-2 ring-offset-overlay" :class="one.color === c ? 'ring-2 ring-accent' : ''" :style="{ background: c }" :aria-label="`Цвет ${c}`" @click="recolor(one, c)" />
                  </div>
                  <button type="button" class="menu-item w-full text-danger" @click="removeSection(one)"><Trash2 class="size-4" />Удалить календарь</button>
                </div>
              </Popover>
            </div>
          </template>

          <template v-if="cal.people.length">
            <div class="flex items-center gap-2 px-1 pt-4 pb-1">
              <p class="flex-1 text-xs font-semibold text-muted uppercase">Коллеги</p>
              <Popover align="left" width="w-72">
                <template #trigger="{ toggle }">
                  <button type="button" class="button button--ghost button--sm button--icon-only" title="Показать календарь коллеги" aria-label="Показать календарь коллеги" @click="toggle"><UserPlus class="size-4" /></button>
                </template>
                <UserPick :model-value="shownPeople" @update:model-value="setPeople" />
              </Popover>
            </div>
            <div v-for="id in shownPeople" :key="id" class="group flex items-center gap-2 rounded-lg px-1 py-1">
              <span class="size-2.5 shrink-0 rounded-full" :style="{ background: colleagueColor(id) }" />
              <ChatFace :user="person(id)" size="xs" />
              <span class="min-w-0 flex-1 truncate text-sm">{{ nameOf(id) }}</span>
              <button type="button" class="button button--ghost button--sm button--icon-only opacity-0 group-hover:opacity-100" :aria-label="`Убрать ${nameOf(id)}`" @click="setPeople(shownPeople.filter((one) => one !== id))"><X class="size-3.5" /></button>
            </div>
            <p v-if="!shownPeople.length" class="px-1 text-xs text-muted">Добавьте коллегу, чтобы видеть его занятость рядом со своей.</p>
          </template>

          <p class="px-1 pt-4 pb-1 text-xs font-semibold text-muted uppercase">Ещё</p>
          <Checkbox :model-value="showTasks" class="cal-row" @update:model-value="(on) => (showTasks = on)"><ListChecks class="size-4 text-muted" /><span class="text-sm">Сроки задач</span></Checkbox>
        </aside>

        <!-- Сетка -->
        <section class="sheet flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl">
          <p v-if="cal.error && !cal.items.length" class="py-12 text-center text-muted">{{ cal.error }}</p>

          <!-- Месяц -->
          <div v-else-if="view === 'month'" class="flex min-h-0 flex-1 flex-col">
            <div class="grid grid-cols-7 border-b border-separator text-xs font-medium text-muted">
              <div v-for="w in WEEK" :key="w" class="px-2 py-2">{{ w }}</div>
            </div>
            <div class="grid min-h-0 flex-1 grid-cols-7 grid-rows-6">
              <div
                v-for="day in days"
                :key="dayKey(day)"
                class="month-cell flex min-h-0 flex-col gap-0.5 overflow-hidden border-r border-b border-separator p-1"
                :class="{ 'bg-default/40': !inMonth(day) }"
                @click.self="clickDay(day)"
              >
                <button type="button" class="day-num" :data-today="isToday(day) ? 'true' : undefined" :class="{ 'text-muted': !inMonth(day) }" @click="toDay(day)">{{ day.getDate() }}</button>
                <template v-for="(one, i) in onDay(day)" :key="one.key">
                  <button v-if="i < 3" type="button" class="chip-ev" :data-all="one.allDay ? 'true' : undefined" :data-declined="declined(one) ? 'true' : undefined" :data-pending="pending(one) ? 'true' : undefined" :style="{ '--c': one.color }" :title="one.ev.title" @click="open(one)">
                    <span v-if="!one.allDay" class="tabular-nums opacity-70">{{ timeFmt.format(one.start) }}</span>
                    <Repeat v-if="one.ev.rrule" class="size-3 shrink-0 opacity-70" /><Lock v-if="one.ev.private" class="size-3 shrink-0 opacity-70" />
                    <span class="truncate">{{ one.ev.title }}</span>
                  </button>
                </template>
                <a v-for="t in tasksOn(day).slice(0, Math.max(0, 3 - onDay(day).length))" :key="`t${t.id}`" :href="href('/tasks', { tab: 'all', open: t.id })" class="chip-task" :data-done="t.status === 'done' ? 'true' : undefined" :title="t.title">
                  <ListChecks class="size-3 shrink-0" /><span class="truncate">{{ t.title }}</span>
                </a>
                <button v-if="onDay(day).length + tasksOn(day).length > 3" type="button" class="px-1.5 text-left text-xs text-muted hover:text-foreground" @click="toDay(day)">ещё {{ onDay(day).length + tasksOn(day).length - 3 }}</button>
              </div>
            </div>
          </div>

          <!-- Неделя и день -->
          <div v-else class="flex min-h-0 flex-1 flex-col">
            <div class="flex border-b border-separator">
              <div class="w-14 shrink-0" />
              <div v-for="day in days" :key="dayKey(day)" class="min-w-0 flex-1 border-l border-separator px-2 py-1.5">
                <button type="button" class="flex items-baseline gap-1.5 text-left" @click="toDay(day)">
                  <span class="text-xs text-muted uppercase">{{ WEEK[(day.getDay() + 6) % 7] }}</span>
                  <span class="day-num day-num--big" :data-today="isToday(day) ? 'true' : undefined">{{ day.getDate() }}</span>
                </button>
              </div>
            </div>
            <!-- Весь день и сроки задач -->
            <div class="flex max-h-32 overflow-y-auto border-b border-separator thin-scroll">
              <div class="w-14 shrink-0 px-1 py-1.5 text-right text-[11px] text-muted">весь день</div>
              <div v-for="day in days" :key="dayKey(day)" class="flex min-h-9 min-w-0 flex-1 flex-col gap-0.5 border-l border-separator p-1" @click.self="newAt(day, true)">
                <button v-for="one in onDay(day).filter((x) => x.allDay)" :key="one.key" type="button" class="chip-ev" data-all="true" :data-declined="declined(one) ? 'true' : undefined" :data-pending="pending(one) ? 'true' : undefined" :style="{ '--c': one.color }" :title="one.ev.title" @click="open(one)">
                  <Repeat v-if="one.ev.rrule" class="size-3 shrink-0 opacity-70" /><span class="truncate">{{ one.ev.title }}</span>
                </button>
                <a v-for="t in tasksOn(day)" :key="`t${t.id}`" :href="href('/tasks', { tab: 'all', open: t.id })" class="chip-task" :data-done="t.status === 'done' ? 'true' : undefined" :title="`Срок задачи: ${t.title}`">
                  <ListChecks class="size-3 shrink-0" /><span class="tabular-nums">{{ timeFmt.format(new Date(t.deadline)) }}</span><span class="truncate">{{ t.title }}</span>
                </a>
              </div>
            </div>
            <div ref="grid" class="relative min-h-0 flex-1 overflow-y-auto thin-scroll">
              <div class="flex" :style="{ height: `${24 * HOUR}px` }">
                <div class="relative w-14 shrink-0">
                  <span v-for="h in hours" v-show="h" :key="h" class="absolute right-2 -translate-y-1/2 text-[11px] text-muted tabular-nums" :style="{ top: `${h * HOUR}px` }">{{ String(h).padStart(2, "0") }}:00</span>
                </div>
                <div v-for="day in days" :key="dayKey(day)" class="hour-col relative min-w-0 flex-1 border-l border-separator" :style="{ '--h': `${HOUR}px` }" @click.self="clickGrid(day, $event)">
                  <div v-if="isToday(day)" class="pointer-events-none absolute right-0 left-0 z-10 h-0.5 bg-danger" :style="{ top: `${nowTop}px` }"><span class="absolute -top-1 -left-1 size-2.5 rounded-full bg-danger" /></div>
                  <button
                    v-for="p in placed(day)"
                    :key="p.item.key"
                    type="button"
                    class="ev-block"
                    :data-declined="declined(p.item) ? 'true' : undefined"
                    :data-pending="pending(p.item) ? 'true' : undefined"
                    :style="{ top: `${p.top}px`, height: `${p.height}px`, left: `calc(${p.left * 100}% + 2px)`, width: `calc(${p.width * 100}% - 4px)`, '--c': p.item.color }"
                    :title="p.item.ev.title"
                    @click="open(p.item)"
                  >
                    <span class="block truncate font-medium"><Lock v-if="p.item.ev.private" class="-mt-0.5 mr-0.5 inline size-3" /><Repeat v-if="p.item.ev.rrule" class="-mt-0.5 mr-0.5 inline size-3" />{{ p.item.ev.title }}</span>
                    <span v-if="p.height > 34" class="block truncate opacity-75 tabular-nums">{{ timeFmt.format(p.item.start) }}–{{ timeFmt.format(p.item.end) }}{{ p.item.ev.location ? ` · ${p.item.ev.location}` : "" }}</span>
                  </button>
                </div>
              </div>
            </div>
          </div>
        </section>
      </template>
    </div>

    <SidePanel :open="isNew || openedId != null" :title="isNew ? 'Новое событие' : 'Событие'" :sub="isNew ? 'Новое событие · организатор — вы' : ''" @close="close">
      <template #title><div id="event-panel-title" class="min-w-0" /></template>
      <template #footer><div id="event-panel-footer" class="flex min-w-0 flex-1 flex-wrap items-center gap-2" /></template>
      <EventCard
        v-if="cal.loaded && (isNew || openedId != null)"
        :key="isNew ? `new:${route.query.get('start') ?? ''}` : openedId!"
        :event-id="isNew ? null : openedId"
        :preset="preset"
        :occurrence="occurrence"
        @close="close"
        @saved="(id) => setQuery({ open: id, at: null, start: null, allday: null, section: null, deal: null, lead: null, contact: null, company: null })"
      />
    </SidePanel>
  </div>
</template>

<style scoped>
.glass-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  height: 2.375rem;
  padding: 0 0.75rem;
  border-radius: 0.75rem;
  font-size: 0.875rem;
  font-weight: 500;
  background: color-mix(in oklab, var(--surface) 88%, transparent);
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
  box-shadow: var(--surface-shadow);
}
.glass-btn:hover { background: var(--surface); }
.cal-row { padding: 0.3rem 0.25rem; border-radius: 0.5rem; }
.day-num {
  align-self: flex-start;
  min-width: 1.5rem;
  height: 1.5rem;
  padding: 0 0.3rem;
  border-radius: 999px;
  font-size: 0.8125rem;
  font-weight: 500;
  font-variant-numeric: tabular-nums;
}
.day-num--big { font-size: 1.125rem; height: 1.75rem; min-width: 1.75rem; }
.day-num:hover { background: var(--default); }
.day-num[data-today] { background: var(--accent); color: var(--accent-foreground); }
.month-cell:nth-child(7n) { border-right: 0; }
.chip-ev {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  min-width: 0;
  height: 1.375rem;
  padding: 0 0.375rem;
  border-radius: 0.375rem;
  font-size: 0.75rem;
  text-align: left;
  color: var(--foreground);
  background: color-mix(in oklab, var(--c) 16%, transparent);
  border-left: 3px solid var(--c);
}
.chip-ev[data-all] { background: var(--c); color: white; border-left-color: transparent; }
.chip-ev:hover { filter: brightness(0.96); }
.chip-ev[data-pending] { background: repeating-linear-gradient(135deg, color-mix(in oklab, var(--c) 18%, transparent) 0 6px, transparent 6px 12px); color: var(--foreground); }
.chip-ev[data-declined] { opacity: 0.5; text-decoration: line-through; }
.chip-task {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  min-width: 0;
  height: 1.375rem;
  padding: 0 0.375rem;
  border-radius: 0.375rem;
  font-size: 0.75rem;
  color: var(--foreground);
  border: 1px dashed color-mix(in oklab, var(--foreground) 30%, transparent);
}
.chip-task:hover { background: var(--default); }
.chip-task[data-done] { opacity: 0.55; text-decoration: line-through; }
.hour-col {
  background-image: linear-gradient(to bottom, var(--separator) 1px, transparent 1px);
  background-size: 100% var(--h);
}
.ev-block {
  position: absolute;
  overflow: hidden;
  padding: 0.125rem 0.375rem;
  border-radius: 0.375rem;
  font-size: 0.75rem;
  line-height: 1.25;
  text-align: left;
  color: var(--foreground);
  background: color-mix(in oklab, var(--c) 20%, var(--surface));
  border-left: 3px solid var(--c);
  box-shadow: 0 0 0 1px var(--surface);
}
.ev-block:hover { background: color-mix(in oklab, var(--c) 30%, var(--surface)); z-index: 5; }
.ev-block[data-pending] { background: repeating-linear-gradient(135deg, color-mix(in oklab, var(--c) 22%, var(--surface)) 0 6px, var(--surface) 6px 12px); }
.ev-block[data-declined] { opacity: 0.5; text-decoration: line-through; }
</style>
