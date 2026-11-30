<!-- Событие календаря в боковой панели: просмотр (когда, где, кто, ответ
     на приглашение, связь с CRM) и форма (новое событие или правка).
     Повтор — день / неделя (по дням) / месяц / год, до даты или N раз.
     У повторяющегося события удалить можно один повтор (occurrence) или
     всю серию. -->
<script setup lang="ts">
import { computed, reactive, ref, watch } from "vue";
import { MapPin, Repeat, Users, Briefcase, Magnet, Building2, UserRound, Lock, Plus, X, Trash2, Pencil, Check, CalendarDays, Flame, ListChecks } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import UiDate from "../UiDate.vue";
import Checkbox from "../Checkbox.vue";
import Popover from "../Popover.vue";
import CardBlock from "../tasks/CardBlock.vue";
import UserPick from "../tasks/UserPick.vue";
import ChatFace from "../messenger/ChatFace.vue";
import { person, nameOf } from "../../lib/tasks";
import { href } from "../../lib/router";
import { toast } from "../../lib/toast";
import { ApiError } from "../../lib/api";
import {
  cal, sectionById, getEvent, createEvent, updateEvent, deleteEvent, answerEvent, localInput, parseDay, dayKey, addDays,
  STATUS_LABEL, FREQ_LABEL, WEEKDAYS, type CalEvent, type EventInput, type Freq, type RRule,
} from "../../lib/calendar";

const props = defineProps<{
  eventId: number | null;
  /* Для нового: начало (ГГГГ-ММ-ДДTчч:мм или ГГГГ-ММ-ДД), календарь, CRM. */
  preset?: { start?: string; allDay?: boolean; sectionId?: number; deal?: number; lead?: number; contact?: number; company?: number };
  /* Дата открытого повтора (ГГГГ-ММ-ДД) — удалить только его. */
  occurrence?: string | null;
}>();
const emit = defineEmits<{ close: []; saved: [id: number] }>();

const event = ref<CalEvent | null>(null);
const failed = ref("");
const editing = ref(props.eventId == null);
const saving = ref(false);

async function load() {
  if (props.eventId == null) return;
  try {
    event.value = await getEvent(props.eventId);
    failed.value = "";
  } catch (error) {
    failed.value = error instanceof ApiError && error.status === 403 ? "Нет доступа к событию" : error instanceof ApiError && error.status === 404 ? "Событие удалено" : "Не загрузилось";
  }
}
load();
/* Поменялось на сервере (real-time перегрузил период) — освежить и карточку. */
watch(() => props.eventId != null && cal.events.get(props.eventId), (fresh) => fresh && !editing.value && load());

const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");

/* ---------- Просмотр ---------- */

const fmtDay = new Intl.DateTimeFormat("ru-RU", { weekday: "short", day: "numeric", month: "long", year: "numeric" });
const fmtTime = new Intl.DateTimeFormat("ru-RU", { hour: "2-digit", minute: "2-digit" });
function whenText(one: { start: string; end: string; allDay: boolean }) {
  if (one.allDay) {
    const s = parseDay(one.start);
    const e = parseDay(one.end);
    return one.start === one.end ? `${fmtDay.format(s)}, весь день` : `${fmtDay.format(s)} — ${fmtDay.format(e)}`;
  }
  const s = new Date(one.start);
  const e = new Date(one.end);
  return dayKey(s) === dayKey(e) ? `${fmtDay.format(s)}, ${fmtTime.format(s)}–${fmtTime.format(e)}` : `${fmtDay.format(s)}, ${fmtTime.format(s)} — ${fmtDay.format(e)}, ${fmtTime.format(e)}`;
}
function ruleText(rule: RRule | null) {
  if (!rule) return "";
  const every = (rule.interval ?? 1) > 1 ? `Раз в ${rule.interval} ${{ daily: "дн.", weekly: "нед.", monthly: "мес.", yearly: "г." }[rule.freq]}` : FREQ_LABEL[rule.freq];
  const days = rule.freq === "weekly" && rule.byday?.length ? `: ${rule.byday.map((d) => WEEKDAYS.find((w) => w.id === d)?.label).join(", ")}` : "";
  const end = rule.until ? `, до ${new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "long", year: "numeric" }).format(parseDay(rule.until))}` : rule.count ? `, ${rule.count} раз` : "";
  return every + days + end;
}
const section = computed(() => (event.value ? sectionById.value.get(event.value.sectionId) : null));
const crmLinks = computed(() => {
  const one = event.value;
  if (!one) return [];
  return [
    one.deal && { icon: Briefcase, label: "Сделка", title: one.deal.title, href: href("/deals", { open: one.deal.id }) },
    one.lead && { icon: Magnet, label: "Лид", title: one.lead.title, href: href("/leads", { open: one.lead.id }) },
    one.company && { icon: Building2, label: "Компания", title: one.company.title, href: href("/clients", { tab: "companies", open: `company:${one.company.id}` }) },
    one.contact && { icon: UserRound, label: "Контакт", title: one.contact.title, href: href("/clients", { tab: "contacts", open: `contact:${one.contact.id}` }) },
  ].filter(Boolean) as { icon: unknown; label: string; title: string | null; href: string }[];
});
const counts = computed(() => {
  const list = event.value?.attendees ?? [];
  return { yes: list.filter((a) => a.status === "accepted" || a.status === "host").length, no: list.filter((a) => a.status === "declined").length, wait: list.filter((a) => a.status === "pending").length };
});

async function answer(status: "accepted" | "declined") {
  if (!event.value) return;
  try {
    event.value = await answerEvent(event.value.id, status);
    toast(status === "accepted" ? "Вы придёте — организатор узнает" : "Вы отказались — организатор узнает", "success");
  } catch (error) {
    fail(error);
  }
}

const delPop = ref<{ close: () => void } | null>(null);
async function remove(only: boolean) {
  if (!event.value) return;
  delPop.value?.close();
  try {
    await deleteEvent(event.value.id, only ? props.occurrence ?? undefined : undefined);
    toast(only ? "Повтор удалён" : "Событие удалено", "success");
    emit("close");
  } catch (error) {
    fail(error);
  }
}

/* ---------- Форма ---------- */

type Ends = "never" | "until" | "count";
const form = reactive({
  title: "",
  sectionId: 0,
  allDay: false,
  start: "",
  end: "",
  freq: "" as Freq | "",
  interval: 1,
  byday: [] as string[],
  ends: "never" as Ends,
  until: "",
  count: 10,
  location: "",
  description: "",
  attendees: [] as number[],
  private: false,
  importance: "normal" as "low" | "normal" | "high",
  deal: null as { id: number; title: string | null } | null,
  lead: null as { id: number; title: string | null } | null,
  contact: null as { id: number; title: string | null } | null,
  company: null as { id: number; title: string | null } | null,
});
const addable = computed(() => cal.sections.filter((one) => one.canAdd || one.id === event.value?.sectionId));
const sectionOptions = computed(() => addable.value.map((one) => ({ value: one.id, label: one.type === "user" ? one.title : `${one.title} · ${one.type === "company" ? "компании" : one.department ?? "отдела"}` })));

function fillForm() {
  const one = event.value;
  if (one) {
    Object.assign(form, {
      title: one.title, sectionId: one.sectionId, allDay: one.allDay,
      start: one.allDay ? one.start : localInput(new Date(one.start)),
      end: one.allDay ? one.end : localInput(new Date(one.end)),
      freq: one.rrule?.freq ?? "", interval: one.rrule?.interval ?? 1, byday: one.rrule?.byday ?? [],
      ends: one.rrule?.until ? "until" : one.rrule?.count ? "count" : "never", until: one.rrule?.until ?? "", count: one.rrule?.count ?? 10,
      location: one.location ?? "", description: one.description ?? "",
      attendees: one.attendees.filter((a) => a.status !== "host").map((a) => a.userId),
      private: one.private, importance: one.importance,
      deal: one.deal, lead: one.lead, contact: one.contact, company: one.company,
    });
    return;
  }
  const p = props.preset ?? {};
  const mine = cal.sections.find((s) => s.mine);
  const allDay = !!p.allDay;
  let start = p.start ? (allDay ? parseDay(p.start) : new Date(p.start)) : new Date();
  if (!p.start) start = new Date(start.getFullYear(), start.getMonth(), start.getDate(), start.getHours() + 1);
  Object.assign(form, {
    sectionId: (p.sectionId && sectionById.value.get(p.sectionId)?.canAdd ? p.sectionId : mine?.id) ?? 0,
    allDay,
    start: allDay ? dayKey(start) : localInput(start),
    end: allDay ? dayKey(start) : localInput(new Date(start.getTime() + 3_600_000)),
    deal: p.deal ? { id: p.deal, title: null } : null,
    lead: p.lead ? { id: p.lead, title: null } : null,
    contact: p.contact ? { id: p.contact, title: null } : null,
    company: p.company ? { id: p.company, title: null } : null,
  });
}
watch(() => [editing.value, event.value?.id] as const, ([on]) => on && fillForm(), { immediate: true });

/* Весь день и обратно: даты сохраняем, время — 10:00–11:00. */
watch(() => form.allDay, (allDay, was) => {
  if (allDay === was || !form.start) return;
  if (allDay) {
    form.start = form.start.slice(0, 10);
    form.end = (form.end || form.start).slice(0, 10);
  } else {
    form.start = `${form.start.slice(0, 10)}T10:00`;
    form.end = `${(form.end || form.start).slice(0, 10)}T11:00`;
  }
});
/* Сдвинули начало — конец едет следом, длина та же. */
let lastStart = "";
watch(() => form.start, (next) => {
  if (lastStart && next && form.end) {
    const shift = (form.allDay ? parseDay(next).getTime() - parseDay(lastStart).getTime() : new Date(next).getTime() - new Date(lastStart).getTime());
    if (shift) {
      const end = form.allDay ? parseDay(form.end) : new Date(form.end);
      const moved = new Date(end.getTime() + shift);
      form.end = form.allDay ? dayKey(moved) : localInput(moved);
    }
  }
  lastStart = next;
});

function toggleDay(id: string) {
  form.byday = form.byday.includes(id) ? form.byday.filter((one) => one !== id) : [...form.byday, id];
}

async function save() {
  if (!form.title.trim()) return toast("Назовите событие", "danger");
  if (!form.start || !form.end) return toast("Укажите начало и конец", "danger");
  const start = form.allDay ? form.start.slice(0, 10) : new Date(form.start).toISOString();
  const end = form.allDay ? form.end.slice(0, 10) : new Date(form.end).toISOString();
  if (end < start) return toast("Конец раньше начала", "danger");
  const rrule: RRule | null = form.freq
    ? { freq: form.freq, interval: form.interval || 1, ...(form.freq === "weekly" && form.byday.length ? { byday: form.byday } : {}), ...(form.ends === "until" && form.until ? { until: form.until.slice(0, 10) } : form.ends === "count" ? { count: form.count || 1 } : {}) }
    : null;
  const input: EventInput = {
    section_id: form.sectionId || undefined, title: form.title.trim(), all_day: form.allDay, start, end, rrule,
    location: form.location.trim() || null, description: form.description.trim() || null, attendees: form.attendees,
    private: form.private, importance: form.importance,
    deal_id: form.deal?.id ?? null, lead_id: form.lead?.id ?? null, contact_id: form.contact?.id ?? null, company_id: form.company?.id ?? null,
  };
  saving.value = true;
  try {
    const saved = event.value ? await updateEvent(event.value.id, input) : await createEvent(input);
    event.value = saved;
    editing.value = false;
    toast(props.eventId == null ? "Событие добавлено" : "Сохранено", "success");
    emit("saved", saved.id);
  } catch (error) {
    fail(error);
  } finally {
    saving.value = false;
  }
}
function cancel() {
  if (!event.value) return emit("close");
  editing.value = false;
}

const statusTone: Record<string, string> = { host: "text-accent", accepted: "text-success", declined: "text-danger", pending: "text-muted" };
const tomorrow = dayKey(addDays(new Date(), 1));
</script>

<template>
  <p v-if="failed" class="py-12 text-center text-muted">{{ failed }}</p>

  <!-- Просмотр -->
  <div v-else-if="event && !editing" class="-m-3 flex flex-col gap-4">
    <Teleport defer to="#event-panel-title">
      <h2 class="flex items-center gap-2 text-xl font-semibold">
        <Lock v-if="event.private" class="size-4 shrink-0 text-muted" aria-label="Личное" />
        <Flame v-if="event.importance === 'high'" class="size-5 shrink-0 text-danger" aria-label="Важное" />
        <span class="min-w-0">{{ event.title }}</span>
      </h2>
    </Teleport>

    <!-- Ответ на приглашение -->
    <section v-if="event.myStatus && event.myStatus !== 'host'" class="card card--default flex flex-row flex-wrap items-center gap-3 p-4">
      <p class="min-w-0 flex-1 text-sm">
        <template v-if="event.myStatus === 'pending'">Вас пригласил{{ event.organizerId ? ` ${nameOf(event.organizerId)}` : "и" }}. Придёте?</template>
        <template v-else-if="event.myStatus === 'accepted'">Вы ответили: <b class="text-success">приду</b></template>
        <template v-else>Вы ответили: <b class="text-danger">не приду</b></template>
      </p>
      <button type="button" class="button button--sm" :class="event.myStatus === 'accepted' ? 'button--secondary' : 'button--primary'" :disabled="event.myStatus === 'accepted'" @click="answer('accepted')"><Check class="size-4" />Приду</button>
      <button type="button" class="button button--sm button--secondary" :disabled="event.myStatus === 'declined'" @click="answer('declined')"><X class="size-4" />Не приду</button>
    </section>

    <CardBlock :icon="CalendarDays" title="Когда и где" flush>
      <dl class="props">
        <dt>Когда</dt>
        <dd>{{ whenText(event) }}</dd>
        <template v-if="event.rrule">
          <dt>Повтор</dt>
          <dd class="gap-1.5"><Repeat class="size-4 text-muted" />{{ ruleText(event.rrule) }}</dd>
        </template>
        <template v-if="event.location">
          <dt>Место</dt>
          <dd class="gap-1.5"><MapPin class="size-4 text-muted" />{{ event.location }}</dd>
        </template>
        <dt>Календарь</dt>
        <dd class="gap-2"><span class="size-2.5 rounded-full" :style="{ background: section?.color ?? event.color ?? 'var(--accent)' }" />{{ section?.title ?? "Чужой календарь" }}</dd>
      </dl>
    </CardBlock>

    <CardBlock v-if="event.description" :icon="ListChecks" title="Описание">
      <p class="text-sm whitespace-pre-wrap">{{ event.description }}</p>
    </CardBlock>

    <CardBlock v-if="!event.masked" :icon="Users" title="Участники" :count="event.attendees.length">
      <p v-if="event.attendees.length > 1" class="-mt-1 mb-2 text-xs text-muted">Придут {{ counts.yes }} · не придут {{ counts.no }} · ждём ответа {{ counts.wait }}</p>
      <ul class="flex flex-col gap-1.5">
        <li v-for="one in event.attendees" :key="one.userId" class="flex items-center gap-2 text-sm">
          <ChatFace :user="person(one.userId)" size="xs" />
          <span class="min-w-0 flex-1 truncate">{{ nameOf(one.userId) }}</span>
          <span class="text-xs" :class="statusTone[one.status]">{{ STATUS_LABEL[one.status] }}</span>
        </li>
      </ul>
    </CardBlock>

    <CardBlock v-if="crmLinks.length" :icon="Briefcase" title="CRM">
      <ul class="-mx-2">
        <li v-for="one in crmLinks" :key="one.href">
          <a :href="one.href" class="flex items-center gap-2 rounded-xl px-2 py-1.5 text-sm hover:bg-surface-secondary">
            <component :is="one.icon" class="size-4 shrink-0 text-muted" />
            <span class="text-muted">{{ one.label }}</span>
            <span class="min-w-0 flex-1 truncate">{{ one.title || "без названия" }}</span>
          </a>
        </li>
      </ul>
    </CardBlock>

    <Teleport defer to="#event-panel-footer">
      <template v-if="event.can.edit">
        <button type="button" class="button button--primary button--sm" @click="editing = true"><Pencil class="size-4" />Изменить</button>
        <Popover v-if="event.rrule && occurrence" ref="delPop" up align="left" width="w-64">
          <template #trigger="{ toggle }">
            <button type="button" class="button button--ghost button--sm text-danger" @click="toggle"><Trash2 class="size-4" />Удалить</button>
          </template>
          <div class="p-1">
            <button type="button" class="menu-item w-full" @click="remove(true)">Только этот повтор</button>
            <button type="button" class="menu-item w-full text-danger" @click="remove(false)">Всю серию</button>
          </div>
        </Popover>
        <button v-else type="button" class="button button--ghost button--sm text-danger" @click="remove(false)"><Trash2 class="size-4" />Удалить</button>
      </template>
      <span class="flex-1" />
      <button type="button" class="button button--secondary button--sm" @click="emit('close')">Закрыть</button>
    </Teleport>
  </div>

  <!-- Форма -->
  <form v-else-if="editing" class="-m-3 flex flex-col gap-4" @submit.prevent="save" @keydown.ctrl.enter="save" @keydown.meta.enter="save">
    <Teleport defer to="#event-panel-title">
      <input v-model="form.title" class="-mx-1.5 w-full rounded-lg bg-transparent px-1.5 py-0.5 text-xl font-semibold outline-none hover:bg-default/70 focus:bg-background focus:ring-2 focus:ring-accent/40" placeholder="Название события" aria-label="Название события" maxlength="255" autofocus />
    </Teleport>

    <CardBlock :icon="CalendarDays" title="Когда" flush>
      <dl class="props">
        <dt>Начало</dt>
        <dd><UiDate v-model="form.start" :type="form.allDay ? 'date' : 'datetime'" :clearable="false" size="sm" aria-label="Начало" /></dd>
        <dt>Конец</dt>
        <dd><UiDate v-model="form.end" :type="form.allDay ? 'date' : 'datetime'" :min="form.start.slice(0, 10)" :clearable="false" size="sm" aria-label="Конец" /></dd>
        <dt>Весь день</dt>
        <dd><Checkbox v-model="form.allDay"><span class="text-sm">Без времени</span></Checkbox></dd>
        <dt>Повтор</dt>
        <dd class="flex-wrap gap-2">
          <UiSelect v-model="form.freq" size="sm" aria-label="Повтор" :options="[{ value: '', label: 'Не повторять' }, ...(Object.keys(FREQ_LABEL) as Freq[]).map((f) => ({ value: f, label: FREQ_LABEL[f] }))]" />
          <label v-if="form.freq" class="flex items-center gap-1.5 text-sm text-muted">раз в <input v-model.number="form.interval" type="number" min="1" max="365" class="input h-8 w-16 text-sm" aria-label="Интервал" /></label>
        </dd>
        <template v-if="form.freq === 'weekly'">
          <dt>По дням</dt>
          <dd class="gap-1">
            <button v-for="d in WEEKDAYS" :key="d.id" type="button" class="day-btn" :data-on="form.byday.includes(d.id) ? 'true' : undefined" @click="toggleDay(d.id)">{{ d.label }}</button>
          </dd>
        </template>
        <template v-if="form.freq">
          <dt>Окончание</dt>
          <dd class="flex-wrap gap-2">
            <UiSelect v-model="form.ends" size="sm" aria-label="Окончание повтора" :options="[{ value: 'never', label: 'Без конца' }, { value: 'until', label: 'До даты' }, { value: 'count', label: 'Количество раз' }]" />
            <UiDate v-if="form.ends === 'until'" v-model="form.until" size="sm" :min="form.start.slice(0, 10)" :placeholder="tomorrow" aria-label="Повторять до" />
            <input v-if="form.ends === 'count'" v-model.number="form.count" type="number" min="1" max="1000" class="input h-8 w-20 text-sm" aria-label="Сколько раз" />
          </dd>
        </template>
      </dl>
    </CardBlock>

    <CardBlock :icon="MapPin" title="Подробности" flush>
      <dl class="props">
        <dt>Календарь</dt>
        <dd><UiSelect v-model="form.sectionId" size="sm" aria-label="Календарь" :options="sectionOptions" /></dd>
        <dt>Место</dt>
        <dd><input v-model="form.location" class="input input--full-width h-9 text-sm" placeholder="Переговорная, адрес или ссылка" maxlength="255" /></dd>
        <dt>Важность</dt>
        <dd>
          <div class="toggle-button-group toggle-button-group--horizontal" role="radiogroup" aria-label="Важность">
            <button v-for="one in ([['low', 'Низкая'], ['normal', 'Обычная'], ['high', 'Высокая']] as const)" :key="one[0]" type="button" role="radio" class="toggle-button toggle-button--sm" :aria-checked="form.importance === one[0]" :data-selected="form.importance === one[0] ? 'true' : undefined" @click="form.importance = one[0]">{{ one[1] }}</button>
          </div>
        </dd>
        <dt>Доступ</dt>
        <dd><Checkbox v-model="form.private"><span class="text-sm">Личное — коллеги видят только «Занят»</span></Checkbox></dd>
      </dl>
      <div class="px-5 pb-4">
        <textarea v-model="form.description" rows="4" class="textarea textarea--full-width text-sm" placeholder="Описание, повестка" maxlength="20000" />
      </div>
    </CardBlock>

    <CardBlock :icon="Users" title="Участники" :count="form.attendees.length || null">
      <div class="flex flex-wrap items-center gap-2">
        <span v-for="id in form.attendees" :key="id" class="chip-person">
          <ChatFace :user="person(id)" size="xs" />{{ nameOf(id) }}
          <button type="button" class="flex size-5 items-center justify-center rounded-full text-muted hover:bg-black/5 hover:text-foreground" :aria-label="`Убрать ${nameOf(id)}`" @click="form.attendees = form.attendees.filter((one) => one !== id)"><X class="size-3.5" /></button>
        </span>
        <Popover align="left" width="w-72">
          <template #trigger="{ toggle }">
            <button type="button" class="add-btn" @click="toggle"><Plus class="size-4" />Пригласить</button>
          </template>
          <UserPick :model-value="form.attendees" @update:model-value="(ids) => (form.attendees = ids.filter((id) => id !== cal.me))" />
        </Popover>
      </div>
      <p class="mt-2 text-xs text-muted">Приглашённым придёт сообщение в чат «Календарь», ответ «Приду / Не приду» — в событии.</p>
    </CardBlock>

    <CardBlock v-if="form.deal || form.lead || form.contact || form.company" :icon="Briefcase" title="CRM">
      <div class="flex flex-wrap gap-2">
        <span v-for="key in (['deal', 'lead', 'company', 'contact'] as const)" v-show="form[key]" :key="key" class="chip-person px-3!">
          {{ { deal: "Сделка", lead: "Лид", company: "Компания", contact: "Контакт" }[key] }}{{ form[key]?.title ? `: ${form[key]!.title}` : ` №${form[key]?.id}` }}
          <button type="button" class="flex size-5 items-center justify-center rounded-full text-muted hover:bg-black/5" aria-label="Отвязать" @click="form[key] = null"><X class="size-3.5" /></button>
        </span>
      </div>
    </CardBlock>

    <Teleport defer to="#event-panel-footer">
      <button type="button" class="button button--primary button--sm" :disabled="saving" @click="save">{{ event ? "Сохранить" : "Добавить" }}</button>
      <button type="button" class="button button--secondary button--sm" @click="cancel">Отмена</button>
      <span class="flex-1" />
      <span class="hidden text-xs text-muted sm:inline">Ctrl + Enter — сохранить</span>
    </Teleport>
  </form>

  <p v-else class="py-12 text-center text-muted">Загружаем…</p>
</template>

<style scoped>
.props {
  display: grid;
  grid-template-columns: minmax(104px, 140px) minmax(0, 1fr);
  padding: 0 0 0.25rem;
}
.props > dt,
.props > dd {
  display: flex;
  align-items: center;
  min-height: 3rem;
  padding-block: 0.5rem;
  font-size: 0.875rem;
  border-top: 1px solid var(--separator);
}
.props > dt {
  margin-left: 1.25rem;
  padding-right: 0.75rem;
  color: var(--muted);
  font-size: 0.8125rem;
}
.props > dd {
  min-width: 0;
  margin-right: 1.25rem;
}
.props > dt:first-of-type,
.props > dt:first-of-type + dd {
  border-top: 0;
}
.chip-person {
  display: inline-flex;
  align-items: center;
  height: 2rem;
  gap: 0.5rem;
  padding: 0 0.375rem 0 0.25rem;
  border-radius: 999px;
  background: var(--default);
  font-size: 0.8125rem;
}
.add-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  height: 2rem;
  padding: 0 0.625rem;
  border: 1px dashed var(--border);
  border-radius: 0.625rem;
  color: var(--muted);
  font-size: 0.8125rem;
}
.add-btn:hover {
  border-color: var(--accent);
  color: var(--accent);
}
.day-btn {
  width: 2.25rem;
  height: 2rem;
  border-radius: 0.625rem;
  font-size: 0.8125rem;
  background: var(--default);
}
.day-btn[data-on] {
  background: var(--accent);
  color: var(--accent-foreground);
}
</style>
