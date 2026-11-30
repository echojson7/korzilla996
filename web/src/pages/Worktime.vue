<!-- Рабочее время (учёт как в Битрикс24): «Дни» — история рабочих дней
     сотрудника за месяц (свои или, по правам, коллег), «Отчёт» — часы,
     опоздания и перерывы по сотрудникам и отделам за период. Руководитель
     правит день (или заводит пропущенный) с причиной — в панели справа.
     В адресе: ?tab=days|report, ?user, ?month=ГГГГ-ММ, ?from, ?to, ?dept,
     ?edit=<дата>. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { ChevronLeft, ChevronRight, CalendarDays, BarChart3, Pencil, Bot, TriangleAlert } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SidePanel from "../components/SidePanel.vue";
import UiSelect from "../components/UiSelect.vue";
import UiDate from "../components/UiDate.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import { auth } from "../lib/session";
import { pageRoute, setQuery } from "../lib/router";
import { toast } from "../lib/toast";
import { ApiError } from "../lib/api";
import { person, nameOf, staffList } from "../lib/tasks";
import { people, loadPeople } from "../lib/messenger";
import {
  tm, timemanEnabled, startTimeman, loadDays, loadReport, saveDay, onTimemanChange, hm, hoursText, clock,
  type WorkDayItem, type ReportRow, type ReportDept,
} from "../lib/timeman";
import { dayKey, localInput, parseDay } from "../lib/calendar";

const route = pageRoute();
watch(timemanEnabled, (on) => {
  if (!on) return;
  startTimeman();
  if (!people.size) loadPeople().catch(() => undefined);
}, { immediate: true });

const tab = computed(() => (route.value.query.get("tab") === "report" && tm.can.view ? "report" : "days"));
const me = computed(() => auth.me?.id ?? 0);

/* ---------- Дни ---------- */

const userId = computed(() => Number(route.value.query.get("user")) || me.value);
const month = computed(() => {
  const asked = route.value.query.get("month");
  const now = new Date();
  return asked && /^\d{4}-\d{2}$/.test(asked) ? asked : `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`;
});
const monthDays = computed(() => {
  const [y, m] = month.value.split("-").map(Number);
  const out: Date[] = [];
  for (let d = new Date(y, m - 1, 1); d.getMonth() === m - 1; d = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1)) out.push(d);
  return out;
});
const monthTitle = computed(() => {
  const text = new Intl.DateTimeFormat("ru-RU", { month: "long", year: "numeric" }).format(monthDays.value[0]).replace(" г.", "");
  return text[0].toUpperCase() + text.slice(1);
});
function stepMonth(dir: number) {
  const d = monthDays.value[0];
  const next = new Date(d.getFullYear(), d.getMonth() + dir, 1);
  setQuery({ month: `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, "0")}` });
}

const days = ref<WorkDayItem[]>([]);
const canEdit = ref(false);
const daysError = ref("");
const byDate = computed(() => new Map(days.value.map((one) => [one.date, one])));
async function fetchDays() {
  if (!timemanEnabled.value || tab.value !== "days") return;
  const list = monthDays.value;
  try {
    const state = await loadDays(userId.value === me.value ? null : userId.value, dayKey(list[0]), dayKey(list[list.length - 1]));
    days.value = state.days;
    canEdit.value = state.canEdit;
    daysError.value = "";
  } catch (error) {
    days.value = [];
    daysError.value = error instanceof ApiError ? error.first : "Не загрузилось";
  }
}
watch(() => [timemanEnabled.value, tab.value, userId.value, month.value], fetchDays, { immediate: true });

const totals = computed(() => ({
  days: days.value.length,
  worked: days.value.reduce((s, d) => s + d.worked, 0),
  breaks: days.value.reduce((s, d) => s + d.breaks, 0),
  late: days.value.filter((d) => d.late > 0).length,
  lateMinutes: days.value.reduce((s, d) => s + d.late, 0),
}));
const weekday = new Intl.DateTimeFormat("ru-RU", { weekday: "short" });
const dayFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "long" });
const isWeekend = (d: Date) => d.getDay() === 0 || d.getDay() === 6;
const isFuture = (d: Date) => dayKey(d) > dayKey(new Date());
const peopleOptions = computed(() => staffList.value.map((one) => ({ value: one.id, label: one.id === me.value ? `${one.name} (я)` : one.name })));

/* ---------- Правка дня ---------- */

const editDate = computed(() => route.value.query.get("edit"));
const editing = computed(() => (editDate.value ? byDate.value.get(editDate.value) ?? null : null));
const form = ref({ start: "", end: "", breaks: 0, reason: "" });
const saving = ref(false);
watch(() => [editDate.value, editing.value?.id] as const, ([date]) => {
  if (!date) return;
  const one = editing.value;
  form.value = one
    ? { start: localInput(new Date(one.startedAt)), end: one.endedAt ? localInput(new Date(one.endedAt)) : "", breaks: Math.round(one.breakSeconds / 60), reason: "" }
    : { start: `${date}T${tm.schedule.start}`, end: `${date}T${String(Number(tm.schedule.start.slice(0, 2)) + Math.round(tm.schedule.hours) + 1).padStart(2, "0")}${tm.schedule.start.slice(2)}`, breaks: 60, reason: "" };
}, { immediate: true });
const openEdit = (d: Date) => canEdit.value && !isFuture(d) && setQuery({ edit: dayKey(d) }, { replace: false });
const closeEdit = () => setQuery({ edit: null });
async function submit() {
  if (form.value.reason.trim().length < 3) return toast("Укажите причину правки", "danger");
  if (!form.value.start) return toast("Укажите начало", "danger");
  saving.value = true;
  try {
    await saveDay({
      ...(editing.value ? { id: editing.value.id } : { user_id: userId.value, date: editDate.value! }),
      started_at: new Date(form.value.start).toISOString(),
      ended_at: form.value.end ? new Date(form.value.end).toISOString() : null,
      break_minutes: Number(form.value.breaks) || 0,
      reason: form.value.reason.trim(),
    });
    toast("День сохранён", "success");
    closeEdit();
    fetchDays();
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  } finally {
    saving.value = false;
  }
}

/* ---------- Отчёт ---------- */

const firstOfMonth = () => {
  const n = new Date();
  return dayKey(new Date(n.getFullYear(), n.getMonth(), 1));
};
const from = computed(() => route.value.query.get("from") || firstOfMonth());
const to = computed(() => route.value.query.get("to") || dayKey(new Date()));
const dept = computed(() => Number(route.value.query.get("dept")) || null);
const rows = ref<ReportRow[]>([]);
const departments = ref<ReportDept[]>([]);
const departmentList = ref<{ id: number; name: string }[]>([]);
const reportError = ref("");
async function fetchReport() {
  if (!timemanEnabled.value || tab.value !== "report") return;
  try {
    const state = await loadReport(from.value, to.value, dept.value);
    rows.value = state.rows;
    departments.value = state.departments;
    departmentList.value = state.departmentList;
    reportError.value = "";
  } catch (error) {
    reportError.value = error instanceof ApiError ? error.first : "Не загрузилось";
  }
}
watch(() => [timemanEnabled.value, tab.value, from.value, to.value, dept.value], fetchReport, { immediate: true });
const grouped = computed(() => departments.value.map((d) => ({ dept: d, rows: rows.value.filter((r) => (r.departmentId ?? null) === d.id) })));
const PRESETS = [
  { label: "Этот месяц", range: () => [firstOfMonth(), dayKey(new Date())] },
  { label: "Прошлый месяц", range: () => { const n = new Date(); return [dayKey(new Date(n.getFullYear(), n.getMonth() - 1, 1)), dayKey(new Date(n.getFullYear(), n.getMonth(), 0))]; } },
  { label: "Эта неделя", range: () => { const n = new Date(); const s = new Date(n.getFullYear(), n.getMonth(), n.getDate() - ((n.getDay() + 6) % 7)); return [dayKey(s), dayKey(n)]; } },
];
const minutesText = (m: number | null) => (m == null ? "—" : `${String(Math.floor(m / 60)).padStart(2, "0")}:${String(m % 60).padStart(2, "0")}`);
const showUser = (id: number) => setQuery({ tab: "days", user: id, month: from.value.slice(0, 7) }, { replace: false });

const off = onTimemanChange(() => (tab.value === "days" ? fetchDays() : fetchReport()));
onBeforeUnmount(off);
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Рабочее время" :sub="timemanEnabled ? `График: начало в ${tm.schedule.start}, ${tm.schedule.hours} ч в день` : ''">
      <template #toolbar>
        <div v-if="tm.can.view" class="toggle-button-group toggle-button-group--horizontal" role="tablist">
          <button type="button" role="tab" class="toggle-button toggle-button--sm gap-1.5" :aria-selected="tab === 'days'" :data-selected="tab === 'days' ? 'true' : undefined" @click="setQuery({ tab: null })"><CalendarDays class="size-4" />Дни</button>
          <button type="button" role="tab" class="toggle-button toggle-button--sm gap-1.5" :aria-selected="tab === 'report'" :data-selected="tab === 'report' ? 'true' : undefined" @click="setQuery({ tab: 'report' })"><BarChart3 class="size-4" />Отчёт</button>
        </div>
        <template v-if="tab === 'days'">
          <UiSelect v-if="tm.can.view" :model-value="userId" class="w-64" size="sm" aria-label="Сотрудник" :options="peopleOptions" @update:model-value="(id) => setQuery({ user: id === me ? null : id })" />
          <div class="flex items-center gap-1">
            <button type="button" class="glass-btn px-2!" aria-label="Прошлый месяц" @click="stepMonth(-1)"><ChevronLeft class="size-4" /></button>
            <span class="on-photo min-w-36 text-center text-base font-semibold">{{ monthTitle }}</span>
            <button type="button" class="glass-btn px-2!" aria-label="Следующий месяц" @click="stepMonth(1)"><ChevronRight class="size-4" /></button>
          </div>
        </template>
        <template v-else>
          <UiDate :model-value="from" size="sm" :clearable="false" aria-label="С" @update:model-value="(v) => setQuery({ from: v })" />
          <span class="on-photo">—</span>
          <UiDate :model-value="to" size="sm" :clearable="false" :min="from" aria-label="По" @update:model-value="(v) => setQuery({ to: v })" />
          <button v-for="p in PRESETS" :key="p.label" type="button" class="glass-btn" @click="setQuery({ from: p.range()[0], to: p.range()[1] })">{{ p.label }}</button>
          <UiSelect :model-value="dept ?? 0" class="w-56" size="sm" aria-label="Отдел" :options="[{ value: 0, label: 'Все отделы' }, ...departmentList.map((d) => ({ value: d.id, label: d.name }))]" @update:model-value="(v) => setQuery({ dept: v || null })" />
        </template>
      </template>
    </PageHead>

    <div class="min-h-0 flex-1 overflow-y-auto px-3 pb-3 photo-scroll md:px-5">
      <p v-if="auth.ready && !timemanEnabled" class="on-photo py-12 text-center">Учёт рабочего времени работает с сервером портала, или у вашей роли нет к нему доступа.</p>

      <!-- Дни -->
      <section v-else-if="tab === 'days'" class="sheet overflow-hidden rounded-2xl">
        <header class="flex flex-wrap items-center gap-3 border-b border-separator px-5 py-3">
          <ChatFace :user="person(userId)" size="sm" />
          <div class="min-w-0 flex-1">
            <p class="truncate font-semibold">{{ nameOf(userId) }}</p>
            <p class="text-xs text-muted">{{ monthTitle }}: {{ totals.days }} раб. дн. · {{ hoursText(totals.worked) }} · опозданий {{ totals.late }}{{ totals.lateMinutes ? ` (${hm(totals.lateMinutes * 60)})` : "" }} · перерывы {{ hoursText(totals.breaks) }}</p>
          </div>
          <p v-if="canEdit" class="text-xs text-muted">Щёлкните по дню, чтобы поправить</p>
        </header>
        <p v-if="daysError" class="py-12 text-center text-muted">{{ daysError }}</p>
        <table v-else class="w-full text-sm">
          <thead class="text-left text-xs text-muted">
            <tr class="border-b border-separator">
              <th class="px-5 py-2 font-medium">День</th>
              <th class="px-3 py-2 font-medium">Начало</th>
              <th class="px-3 py-2 font-medium">Конец</th>
              <th class="px-3 py-2 font-medium">Перерывы</th>
              <th class="px-3 py-2 font-medium">Отработано</th>
              <th class="px-3 py-2 font-medium">Опоздание</th>
              <th class="px-5 py-2 font-medium">Отметки</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="d in monthDays"
              :key="dayKey(d)"
              class="border-b border-separator last:border-0"
              :class="[isWeekend(d) ? 'bg-default/40' : '', canEdit && !isFuture(d) ? 'cursor-pointer hover:bg-default/70' : '', isFuture(d) ? 'text-muted' : '']"
              @click="openEdit(d)"
            >
              <td class="px-5 py-2 whitespace-nowrap"><span class="tabular-nums">{{ dayFmt.format(d) }}</span> <span class="text-xs text-muted">{{ weekday.format(d) }}</span></td>
              <template v-if="byDate.get(dayKey(d))">
                <td class="px-3 py-2 tabular-nums">{{ clock(byDate.get(dayKey(d))!.startedAt) }}</td>
                <td class="px-3 py-2 tabular-nums">
                  <template v-if="byDate.get(dayKey(d))!.endedAt">{{ clock(byDate.get(dayKey(d))!.endedAt) }}</template>
                  <span v-else-if="byDate.get(dayKey(d))!.stale" class="inline-flex items-center gap-1 text-danger"><TriangleAlert class="size-3.5" />не закончен</span>
                  <span v-else class="text-success">идёт</span>
                </td>
                <td class="px-3 py-2 tabular-nums">{{ hm(byDate.get(dayKey(d))!.breaks) }}</td>
                <td class="px-3 py-2 font-medium tabular-nums">{{ hm(byDate.get(dayKey(d))!.worked) }}</td>
                <td class="px-3 py-2 tabular-nums"><span v-if="byDate.get(dayKey(d))!.late" class="text-danger">{{ hm(byDate.get(dayKey(d))!.late * 60) }}</span><span v-else class="text-muted">—</span></td>
                <td class="px-5 py-2">
                  <span v-if="byDate.get(dayKey(d))!.autoClosed" class="chip chip--sm chip--warning mr-1" title="Забыли закончить — день закрыт ночью автоматически"><Bot class="size-3" />авто</span>
                  <span v-if="byDate.get(dayKey(d))!.edits?.length" class="chip chip--sm chip--default" :title="byDate.get(dayKey(d))!.edits!.map((e) => `${nameOf(e.userId)}: ${e.reason}`).join('\n')"><Pencil class="size-3" />правка</span>
                </td>
              </template>
              <td v-else colspan="6" class="px-3 py-2 text-muted">{{ isFuture(d) ? "" : isWeekend(d) ? "выходной" : "нет отметки" }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <!-- Отчёт -->
      <section v-else class="sheet overflow-x-auto rounded-2xl">
        <p v-if="reportError" class="py-12 text-center text-muted">{{ reportError }}</p>
        <table v-else class="w-full min-w-[760px] text-sm">
          <thead class="text-left text-xs text-muted">
            <tr class="border-b border-separator">
              <th class="px-5 py-2 font-medium">Сотрудник</th>
              <th class="px-3 py-2 text-right font-medium">Дней</th>
              <th class="px-3 py-2 text-right font-medium">Отработано</th>
              <th class="px-3 py-2 text-right font-medium">Среднее начало</th>
              <th class="px-3 py-2 text-right font-medium">Опоздания</th>
              <th class="px-3 py-2 text-right font-medium">Перерывы</th>
              <th class="px-5 py-2 text-right font-medium">Правки / авто</th>
            </tr>
          </thead>
          <tbody v-for="g in grouped" :key="g.dept.id ?? 0">
            <tr class="border-b border-separator bg-default/60 font-semibold">
              <td class="px-5 py-2">{{ g.dept.name }} <span class="font-normal text-muted">· {{ g.dept.people }} чел.</span></td>
              <td class="px-3 py-2 text-right tabular-nums">{{ g.dept.days }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ hoursText(g.dept.worked) }}</td>
              <td class="px-3 py-2" />
              <td class="px-3 py-2 text-right tabular-nums">{{ g.dept.late }}<span v-if="g.dept.lateMinutes" class="font-normal text-muted"> · {{ hm(g.dept.lateMinutes * 60) }}</span></td>
              <td class="px-3 py-2 text-right tabular-nums">{{ hoursText(g.dept.breaks) }}</td>
              <td class="px-5 py-2" />
            </tr>
            <tr v-for="r in g.rows" :key="r.userId" class="cursor-pointer border-b border-separator last:border-0 hover:bg-default/70" @click="showUser(r.userId)">
              <td class="px-5 py-2"><span class="inline-flex items-center gap-2"><ChatFace :user="person(r.userId)" size="xs" />{{ r.name }}</span></td>
              <td class="px-3 py-2 text-right tabular-nums">{{ r.days }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ r.days ? hoursText(r.worked) : "—" }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ minutesText(r.avgStart) }}</td>
              <td class="px-3 py-2 text-right tabular-nums"><span :class="r.late ? 'text-danger' : 'text-muted'">{{ r.late }}</span><span v-if="r.lateMinutes" class="text-muted"> · {{ hm(r.lateMinutes * 60) }}</span></td>
              <td class="px-3 py-2 text-right tabular-nums">{{ r.days ? hoursText(r.breaks) : "—" }}</td>
              <td class="px-5 py-2 text-right text-muted tabular-nums">{{ r.edited }} / {{ r.autoClosed }}</td>
            </tr>
          </tbody>
        </table>
        <p v-if="!reportError && !rows.length" class="py-12 text-center text-muted">За период отметок нет.</p>
      </section>
    </div>

    <SidePanel :open="!!editDate && canEdit" :title="editDate ? `${nameOf(userId)} · ${dayFmt.format(parseDay(editDate))}` : ''" :sub="editing ? 'Правка рабочего дня' : 'Новый рабочий день (не отмечен)'" @close="closeEdit">
      <form class="flex flex-col gap-4" @submit.prevent="submit">
        <label class="flex flex-col gap-1.5 text-sm"><span class="text-muted">Начало</span><UiDate v-model="form.start" type="datetime" :clearable="false" aria-label="Начало" /></label>
        <label class="flex flex-col gap-1.5 text-sm"><span class="text-muted">Конец (пусто — день ещё идёт)</span><UiDate v-model="form.end" type="datetime" aria-label="Конец" /></label>
        <label class="flex flex-col gap-1.5 text-sm"><span class="text-muted">Перерывы, минут</span><input v-model.number="form.breaks" type="number" min="0" max="1440" class="input w-32" /></label>
        <label class="flex flex-col gap-1.5 text-sm"><span class="text-muted">Причина правки — увидит сотрудник</span><textarea v-model="form.reason" rows="3" class="textarea textarea--full-width" maxlength="500" placeholder="Например: забыл отметиться, был на встрече у клиента" /></label>
        <section v-if="editing?.edits?.length" class="flex flex-col gap-2">
          <p class="text-sm font-semibold">История правок</p>
          <div v-for="(e, i) in editing.edits" :key="i" class="rounded-xl bg-default/60 px-3 py-2 text-sm">
            <p><b>{{ nameOf(e.userId) }}</b> <span class="text-xs text-muted">{{ e.at ? new Date(e.at).toLocaleString("ru-RU") : "" }}</span></p>
            <p class="text-muted tabular-nums">
              <template v-if="e.before">{{ e.before.start }}–{{ e.before.end ?? "…" }}, перерывы {{ e.before.breakMinutes }} мин → </template>{{ e.after.start }}–{{ e.after.end ?? "…" }}, перерывы {{ e.after.breakMinutes }} мин
            </p>
            <p>{{ e.reason }}</p>
          </div>
        </section>
      </form>
      <template #footer>
        <button type="button" class="button button--primary button--sm" :disabled="saving" @click="submit">Сохранить</button>
        <button type="button" class="button button--secondary button--sm" @click="closeEdit">Отмена</button>
      </template>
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
</style>
