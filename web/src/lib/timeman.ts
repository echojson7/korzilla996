/* Учёт рабочего времени (как в Битрикс24): мой день для кнопки в шапке,
   история дней, отчёт, правка дня руководителем. Живой: по событию
   timeman из общего канала день перечитывается (другая вкладка, правка
   руководителя, ночное закрытие забытого дня). */

import { computed, reactive } from "vue";
import { api } from "./api";
import { auth } from "./session";
import { can } from "./access";
import { on, startRealtime } from "./realtime";

export type DayStatus = "open" | "paused" | "closed";
export interface WorkDayItem {
  id: number;
  userId: number;
  date: string;
  status: DayStatus;
  startedAt: string;
  endedAt: string | null;
  pausedAt: string | null;
  breakSeconds: number;
  /* На момент ответа сервера, секунды. */
  worked: number;
  breaks: number;
  late: number;
  autoClosed: boolean;
  /* Не закончен, а дата уже прошла. */
  stale: boolean;
  breakList?: { startedAt: string; endedAt: string | null }[];
  edits?: { userId: number | null; reason: string; at: string | null; before: Snapshot | null; after: Snapshot }[];
}
export interface Snapshot { start: string; end: string | null; breakMinutes: number }
export interface Schedule { start: string; hours: number; tz: string }
export interface ReportRow { userId: number; name: string; departmentId: number | null; department: string | null; days: number; worked: number; breaks: number; late: number; lateMinutes: number; edited: number; autoClosed: number; avgStart: number | null }
export interface ReportDept { id: number | null; name: string; people: number; days: number; worked: number; breaks: number; late: number; lateMinutes: number }

export const timemanEnabled = computed(() => !!auth.me && !auth.demo && (can("timeman", "use", "all") || can("timeman", "view")));

export const tm = reactive({
  loaded: false,
  day: null as WorkDayItem | null,
  today: "",
  schedule: { start: "09:00", hours: 8, tz: "Europe/Moscow" } as Schedule,
  can: { use: false, view: false, edit: false },
  /* Разница часов браузера и сервера, мс: таймер считает от серверного времени. */
  skew: 0,
  /* Когда пришёл ответ (по часам браузера) — от него идёт таймер. */
  at: 0,
  busy: false,
});

interface State { day: WorkDayItem | null; today: string; schedule: Schedule; now: string; can: typeof tm.can }
function adopt(state: State) {
  Object.assign(tm, { day: state.day, today: state.today, schedule: state.schedule, can: state.can, loaded: true, skew: Date.now() - new Date(state.now).getTime(), at: Date.now() });
}

export async function loadStatus() {
  adopt(await api<State>("GET", "timeman/status"));
}
async function act(path: "start" | "pause" | "resume" | "stop") {
  tm.busy = true;
  try {
    adopt(await api<State>("POST", `timeman/${path}`));
  } finally {
    tm.busy = false;
  }
}
export const startDay = () => act("start");
export const pauseDay = () => act("pause");
export const resumeDay = () => act("resume");
export const stopDay = () => act("stop");

/* Отработано и перерывы сейчас, секунды: от ответа сервера плюс прошедшее. */
export function liveWorked(day: WorkDayItem | null, now: number): number {
  if (!day) return 0;
  return day.status === "open" ? day.worked + Math.max(0, Math.floor((now - tm.at) / 1000)) : day.worked;
}
export function liveBreaks(day: WorkDayItem | null, now: number): number {
  if (!day) return 0;
  return day.status === "paused" ? day.breaks + Math.max(0, Math.floor((now - tm.at) / 1000)) : day.breaks;
}

export const loadDays = (user: number | null, from: string, to: string) =>
  api<{ days: WorkDayItem[]; canEdit: boolean; schedule: Schedule }>("GET", `timeman/days?${new URLSearchParams({ ...(user ? { user: String(user) } : {}), from, to })}`);
export const loadReport = (from: string, to: string, department: number | null) =>
  api<{ rows: ReportRow[]; departments: ReportDept[]; departmentList: { id: number; name: string }[]; schedule: Schedule; canEdit: boolean }>("GET", `timeman/report?${new URLSearchParams({ from, to, ...(department ? { department: String(department) } : {}) })}`);
export const saveDay = (input: { id?: number; user_id?: number; date?: string; started_at: string; ended_at: string | null; break_minutes: number | null; reason: string }) =>
  api<WorkDayItem>("POST", "timeman/days", input);

/* Подписчики страницы «Рабочее время». */
const listeners = new Set<() => void>();
export function onTimemanChange(fn: () => void) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

let started = false;
let timer = 0;
export function startTimeman() {
  if (started || !timemanEnabled.value) return;
  started = true;
  startRealtime();
  loadStatus().catch(() => undefined);
  const refresh = () => {
    clearTimeout(timer);
    timer = window.setTimeout(() => {
      loadStatus().catch(() => undefined);
      for (const fn of listeners) fn();
    }, 300);
  };
  on("timeman", refresh);
  on("reset", refresh);
  /* Сменились сутки или вкладка долго спала — перечитать день. */
  document.addEventListener("visibilitychange", () => !document.hidden && loadStatus().catch(() => undefined));
}

/* ---------- Формат ---------- */

/* 7:05 — часы и минуты. */
export function hm(seconds: number) {
  const m = Math.floor(Math.max(0, seconds) / 60);
  return `${Math.floor(m / 60)}:${String(m % 60).padStart(2, "0")}`;
}
/* 7 ч 05 мин — для отчёта. */
export function hoursText(seconds: number) {
  const m = Math.round(Math.max(0, seconds) / 60);
  const h = Math.floor(m / 60);
  return h ? `${h} ч ${String(m % 60).padStart(2, "0")} мин` : `${m} мин`;
}
const timeFmt = new Intl.DateTimeFormat("ru-RU", { hour: "2-digit", minute: "2-digit" });
export const clock = (iso: string | null) => (iso ? timeFmt.format(new Date(iso)) : "—");
