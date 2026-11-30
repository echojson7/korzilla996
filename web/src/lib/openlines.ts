/* Открытые линии: типы, счётчик меню (диалоги в очереди и предложенные
   мне) и подписка на real-time. Сервер — App\Http\Controllers\OpenlineController. */

import { ref, watch } from "vue";
import { api } from "./api";
import { auth } from "./session";
import { can } from "./access";
import { on, startRealtime } from "./realtime";

export type SessionStatus = "new" | "queued" | "active" | "closed";

export interface LineBrief {
  id: number;
  title: string;
  active: boolean;
  color: string;
  operators: number[];
}

export interface SessionBrief {
  id: number;
  lineId: number;
  lineTitle: string | null;
  status: SessionStatus;
  source: string;
  visitor: string;
  visitorId: number;
  phone: string | null;
  operatorId: number | null;
  offeredTo: number | null;
  offeredAt: string | null;
  last: { from: string; text: string } | null;
  lastAt: string | null;
  unread: boolean;
  answerSeconds: number | null;
  rating: "like" | "dislike" | null;
  leadId: number | null;
  contactId: number | null;
  dealId: number | null;
  createdAt: string | null;
  closedAt: string | null;
}

export interface OlFile { id: number; name: string; size: number; mime: string | null; image: boolean; width: number | null; height: number | null; url: string }

export interface OlMessage {
  id: number;
  from: "visitor" | "operator" | "bot" | "system";
  userId: number | null;
  name?: string | null;
  body: string | null;
  vote: boolean;
  files: OlFile[];
  at: string | null;
}

export interface CrmRef { id: number; title: string; stage?: string | null }

export interface SessionFull {
  session: SessionBrief;
  visitor: {
    id: number; name: string | null; phone: string | null; email: string | null; page: string | null; referrer: string | null;
    utm: Record<string, string> | null; ip: string | null; userAgent: string | null; since: string | null; sessions: number;
  };
  crm: { lead: CrmRef | null; contact: CrmRef | null; deal: CrmRef | null };
  messages: OlMessage[];
  hasMore: boolean;
  canAnswer: boolean;
}

export interface LineFull {
  id: number;
  bitrixId: number | null;
  title: string;
  active: boolean;
  queue_type: "all" | "evenly" | "strictly";
  queue_time: number;
  crm_mode: "none" | "lead";
  sites: string[];
  operators: number[];
  texts: Record<string, string>;
  widget: { color: string; title: string; subtitle: string; button: string; position: "left" | "right"; operator_name: string; ask_contacts: boolean };
  options: { welcome: boolean; vote: boolean; auto_close_time: number; no_answer_time?: number };
  worktime: { enabled: boolean; from: string; to: string; timezone: string; dayoff: string[]; holidays: string[] };
  telegram: { connected: boolean; bot: string | null; error: string | null };
  snippet: string;
  sessions: number;
}

export const STATUS_LABEL: Record<SessionStatus, string> = { new: "Новый", queued: "В очереди", active: "В работе", closed: "Закрыт" };
export const QUEUE_LABEL = { all: "Всем операторам сразу", evenly: "Равномерно", strictly: "Строго по очереди" } as const;

/* ---------- Счётчик меню ---------- */

export const openlinesWaiting = ref(0);
let started = false;
let timer: ReturnType<typeof setTimeout> | undefined;

export function refreshOpenlines() {
  clearTimeout(timer);
  timer = setTimeout(() => {
    api<{ counts: { new: number; mine: number; offered: number } }>("GET", "openlines")
      .then((out) => (openlinesWaiting.value = out.counts.new))
      .catch(() => undefined);
  }, 300);
}

function start() {
  if (started) return;
  started = true;
  refreshOpenlines();
  on("openline", refreshOpenlines);
  on("reset", refreshOpenlines);
  startRealtime();
}

watch(() => !!auth.me && !auth.demo, (yes) => yes && can("openlines", "view") && start(), { immediate: true });

/* ---------- Мелочи ---------- */

export const since = (iso: string | null) => {
  if (!iso) return "";
  const date = new Date(iso);
  const today = new Date();
  return date.toDateString() === today.toDateString()
    ? date.toLocaleTimeString("ru-RU", { hour: "2-digit", minute: "2-digit" })
    : date.toLocaleDateString("ru-RU", { day: "numeric", month: "short" });
};

export const duration = (seconds: number | null) => {
  if (seconds == null) return "—";
  if (seconds < 60) return `${seconds} с`;
  if (seconds < 3600) return `${Math.round(seconds / 60)} мин`;
  return `${Math.floor(seconds / 3600)} ч ${Math.round((seconds % 3600) / 60)} мин`;
};
