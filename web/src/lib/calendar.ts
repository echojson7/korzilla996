/* Календарь с сервера (как в Битрикс24): календари (личные, компании,
   отделов), события периода с развёрнутыми повторами, сроки задач,
   приглашения. Живой: по событию calendar (и task — сроки) из общего
   канала (lib/realtime.ts) открытый период грузится заново. */

import { computed, reactive } from "vue";
import { api } from "./api";
import { auth } from "./session";
import { can } from "./access";
import { on, startRealtime } from "./realtime";
import { people, loadPeople } from "./messenger";
import type { Status } from "./tasks";

export interface CalSection {
  id: number;
  type: "user" | "company" | "dept";
  ownerId: number | null;
  title: string;
  color: string;
  department: string | null;
  mine: boolean;
  canAdd: boolean;
  canManage: boolean;
}
export type Freq = "daily" | "weekly" | "monthly" | "yearly";
export interface RRule { freq: Freq; interval?: number; byday?: string[]; until?: string; count?: number }
export type AttendeeStatus = "host" | "accepted" | "declined" | "pending";
export interface CrmLink { id: number; title: string | null }
export interface CalEvent {
  id: number;
  sectionId: number;
  title: string;
  description: string | null;
  location: string | null;
  /* Со временем — ISO в UTC; «весь день» — ГГГГ-ММ-ДД (конец — последний день). */
  start: string;
  end: string;
  allDay: boolean;
  rrule: RRule | null;
  exdates: string[];
  private: boolean;
  masked: boolean;
  importance: "low" | "normal" | "high";
  color: string | null;
  organizerId: number | null;
  attendees: { userId: number; status: AttendeeStatus }[];
  myStatus: AttendeeStatus | null;
  deal: CrmLink | null;
  lead: CrmLink | null;
  contact: CrmLink | null;
  company: CrmLink | null;
  can: { edit: boolean };
}
export interface CalItem { id: number; start: string; end: string }
export interface CalTask { id: number; title: string; deadline: string; status: Status; responsibleId: number | null }
export interface EventInput {
  section_id?: number;
  title?: string;
  description?: string | null;
  location?: string | null;
  all_day?: boolean;
  start?: string;
  end?: string;
  rrule?: RRule | null;
  private?: boolean;
  importance?: "low" | "normal" | "high";
  attendees?: number[];
  deal_id?: number | null;
  lead_id?: number | null;
  contact_id?: number | null;
  company_id?: number | null;
}

export const STATUS_LABEL: Record<AttendeeStatus, string> = { host: "Организатор", accepted: "Придёт", declined: "Не придёт", pending: "Ждёт ответа" };
export const FREQ_LABEL: Record<Freq, string> = { daily: "Каждый день", weekly: "Каждую неделю", monthly: "Каждый месяц", yearly: "Каждый год" };
export const WEEKDAYS = [
  { id: "MO", label: "Пн" }, { id: "TU", label: "Вт" }, { id: "WE", label: "Ср" }, { id: "TH", label: "Чт" },
  { id: "FR", label: "Пт" }, { id: "SA", label: "Сб" }, { id: "SU", label: "Вс" },
];

export const calendarEnabled = computed(() => !!auth.me && !auth.demo && can("calendar", "view", "own"));

export const cal = reactive({
  loaded: false,
  error: "",
  me: 0,
  sections: [] as CalSection[],
  people: [] as number[],
  canManage: false,
  canCreate: false,
  myDepartment: null as { id: number; name: string } | null,
  /* Открытый период и что в нём. */
  events: new Map<number, CalEvent>(),
  items: [] as CalItem[],
  tasks: [] as CalTask[],
  loading: false,
});

export const sectionById = computed(() => new Map(cal.sections.map((one) => [one.id, one])));

export async function loadSections() {
  const state = await api<{ sections: CalSection[]; me: number; people: number[]; canManage: boolean; canCreate: boolean; myDepartment: { id: number; name: string } | null }>("GET", "calendar/sections");
  Object.assign(cal, { sections: state.sections, me: state.me, people: state.people, canManage: state.canManage, canCreate: state.canCreate, myDepartment: state.myDepartment, loaded: true });
  if (!people.size) loadPeople().catch(() => undefined);
}

export interface FeedQuery { from: Date; to: Date; sections: number[]; users: number[]; tasks: boolean }
let last: FeedQuery | null = null;
let seq = 0;

export async function loadFeed(query: FeedQuery = last!) {
  if (!query) return;
  last = query;
  const mine = ++seq;
  cal.loading = true;
  const params = new URLSearchParams({
    from: query.from.toISOString(), to: query.to.toISOString(),
    sections: query.sections.join(","), users: query.users.join(","), tasks: query.tasks ? "1" : "0",
  });
  try {
    const state = await api<{ events: Record<string, CalEvent> | CalEvent[]; items: CalItem[]; tasks: CalTask[] }>("GET", `calendar/feed?${params}`);
    if (mine !== seq) return;
    cal.events = new Map(Object.values(state.events).map((one) => [one.id, one]));
    cal.items = state.items;
    cal.tasks = state.tasks;
    cal.error = "";
  } catch (error) {
    if (mine === seq) cal.error = error instanceof Error ? error.message : "Не загрузилось";
  } finally {
    if (mine === seq) cal.loading = false;
  }
}

export const getEvent = (id: number) => api<CalEvent>("GET", `calendar/events/${id}`);
export const crmEvents = (key: "deal" | "lead" | "contact" | "company", id: number) => api<CalEvent[]>("GET", `calendar/events?${key}=${id}`);

async function after<T>(promise: Promise<T>) {
  const out = await promise;
  loadFeed().catch(() => undefined);
  return out;
}
export const createEvent = (input: EventInput) => after(api<CalEvent>("POST", "calendar/events", input));
export const updateEvent = (id: number, input: EventInput) => after(api<CalEvent>("PATCH", `calendar/events/${id}`, input));
export const deleteEvent = (id: number, date?: string) => after(api<null>("DELETE", `calendar/events/${id}${date ? `?date=${date}` : ""}`));
export const answerEvent = (id: number, status: "accepted" | "declined") => after(api<CalEvent>("POST", `calendar/events/${id}/answer`, { status }));

export async function createSection(input: { type: CalSection["type"]; title: string; color: string; department_id?: number }) {
  const one = await api<CalSection>("POST", "calendar/sections", input);
  await loadSections();
  return one;
}
export async function updateSection(id: number, input: { title?: string; color?: string }) {
  await api<CalSection>("PATCH", `calendar/sections/${id}`, input);
  await loadSections();
}
export async function deleteSection(id: number) {
  await api<null>("DELETE", `calendar/sections/${id}`);
  await loadSections();
}

/* Подписчики: CRM-карточки слушают изменения событий. */
const listeners = new Set<() => void>();
export function onCalendarChange(fn: () => void) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

let started = false;
let timer = 0;
export function startCalendar() {
  if (started || !calendarEnabled.value) return;
  started = true;
  startRealtime();
  const refresh = () => {
    clearTimeout(timer);
    timer = window.setTimeout(() => {
      loadFeed().catch(() => undefined);
      for (const fn of listeners) fn();
    }, 250);
  };
  on("calendar", (event) => {
    /* id 0 — поменялся состав календарей. */
    if (event.ids?.includes(0)) loadSections().catch(() => undefined);
    refresh();
  });
  on("task", refresh);
  on("reset", () => {
    loadSections().catch(() => undefined);
    refresh();
  });
}

/* ---------- Даты ---------- */

const pad = (n: number) => String(n).padStart(2, "0");
/* Местная дата ГГГГ-ММ-ДД. */
export const dayKey = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
/* «ГГГГ-ММ-ДДTчч:мм» для UiDate (местное время). */
export const localInput = (d: Date) => `${dayKey(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
export const parseDay = (key: string) => {
  const [y, m, d] = key.slice(0, 10).split("-").map(Number);
  return new Date(y, m - 1, d);
};
/* Начало и конец повтора как местные Date: у «весь день» — полночь начала и конец последнего дня. */
export function spanOf(item: { start: string; end: string }, allDay: boolean): [Date, Date] {
  if (allDay) {
    const end = parseDay(item.end);
    end.setDate(end.getDate() + 1);
    return [parseDay(item.start), end];
  }
  return [new Date(item.start), new Date(item.end)];
}
export const addDays = (d: Date, n: number) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n, d.getHours(), d.getMinutes());
export const startOfWeek = (d: Date) => addDays(new Date(d.getFullYear(), d.getMonth(), d.getDate()), -((d.getDay() + 6) % 7));
