/* Заявки (отпуск, командировка, наличные, счёт, исходящие документы):
   типы, запросы к API и счётчик меню «ждут моего решения».

   Счётчик лёгкий (GET requests/counter) и живёт в главном куске: меню
   показывает его на любом разделе. Обновляется по real-time (событие
   request) и при возврате связи. */

import { ref, watch } from "vue";
import { api, upload } from "./api";
import { auth } from "./session";
import { on, startRealtime } from "./realtime";
import { can } from "./access";

export type RequestStatus = "draft" | "pending" | "approved" | "rejected" | "withdrawn";
export type FieldType = "string" | "text" | "number" | "money" | "date" | "datetime" | "select" | "user" | "file" | "bool";

export interface RequestField {
  key: string;
  label: string;
  type: FieldType;
  required?: boolean;
  options?: { value: string; label: string }[];
  help?: string;
  step?: boolean;
  wide?: boolean;
  after?: string;
  default?: unknown;
}
export interface RouteStepDef { title: string; kind: "approve" | "review" | "info"; mode: "any" | "all"; onReject: "reject" | "back"; who: string; note: string | null; fields: string[] }
export interface RequestRole { key: string; title: string; hint: string | null; users: number[] }
export interface RequestTypeDef {
  id: number;
  key: string;
  title: string;
  description: string | null;
  icon: string | null;
  active: boolean;
  fields: RequestField[];
  route: RouteStepDef[];
  roles: RequestRole[];
}
export interface RequestRow {
  id: number;
  typeId: number;
  title: string;
  status: RequestStatus;
  stage: string | null;
  authorId: number | null;
  waiting: number[];
  myTurn: boolean;
  createdAt: string | null;
  submittedAt: string | null;
  finishedAt: string | null;
  updatedAt: string | null;
}
export interface RequestFileItem { id: number; name: string; size: number; mime: string | null; userId: number | null; url: string; external: boolean; at: string | null }
export interface StepPerson { userId: number; decision: "approved" | "rejected" | "done" | null; comment: string | null; at: string | null }
export interface RequestStepItem {
  id: number;
  title: string;
  kind: "approve" | "review" | "info";
  mode: "any" | "all";
  onReject: "reject" | "back";
  status: "waiting" | "active" | "done" | "rejected" | "cancelled";
  fields: string[];
  startedAt: string | null;
  finishedAt: string | null;
  people: StepPerson[];
}
export interface RequestEventItem { id: number; userId: number | null; action: string; comment: string | null; data: Record<string, any> | null; at: string | null }
export interface RequestFull extends Omit<RequestRow, "waiting" | "myTurn" | "updatedAt"> {
  departmentId: number | null;
  values: Record<string, any>;
  external: boolean;
  type: RequestTypeDef;
  steps: RequestStepItem[];
  events: RequestEventItem[];
  can: { edit: boolean; submit: boolean; delete: boolean; withdraw: boolean; decide: string[]; stepFields: string[] };
}

export const STATUSES: { id: RequestStatus; label: string; tone: string }[] = [
  { id: "draft", label: "Черновик", tone: "default" },
  { id: "pending", label: "На согласовании", tone: "warning" },
  { id: "approved", label: "Утверждена", tone: "success" },
  { id: "rejected", label: "Отклонена", tone: "danger" },
  { id: "withdrawn", label: "Отозвана", tone: "default" },
];
export const STATUS = Object.fromEntries(STATUSES.map((one) => [one.id, one])) as Record<RequestStatus, (typeof STATUSES)[number]>;

export const getTypes = () => api<{ types: RequestTypeDef[]; canSettings: boolean; canCreate: boolean }>("GET", "requests/types");
export const updateType = (id: number, patch: { title?: string; description?: string | null; active?: boolean; roles?: Record<string, number[]> }) =>
  api<RequestTypeDef>("PATCH", `requests/types/${id}`, patch);
export const getRequest = (id: number) => api<RequestFull>("GET", `requests/${id}`);
export const createRequest = (type: number, values: Record<string, unknown>, submit: boolean) => api<RequestFull>("POST", "requests", { type, values, submit });
export const saveDraft = (id: number, values: Record<string, unknown>) => api<RequestFull>("PATCH", `requests/${id}`, { values });
export const submitRequest = (id: number, values?: Record<string, unknown>) => api<RequestFull>("POST", `requests/${id}/submit`, values ? { values } : {});
export const deleteRequest = (id: number) => api<null>("DELETE", `requests/${id}`);
export const decide = (id: number, decision: string, comment: string, values?: Record<string, unknown>) =>
  api<RequestFull>("POST", `requests/${id}/decide`, { decision, comment, values: values ?? {} });
export const withdraw = (id: number, comment: string) => api<RequestFull>("POST", `requests/${id}/withdraw`, { comment });
export const comment = (id: number, text: string) => api<RequestFull>("POST", `requests/${id}/comments`, { text });
export const deleteFile = (file: number) => api<null>("DELETE", `request-files/${file}`);
export function addFiles(id: number, field: string, files: File[], onProgress?: (part: number) => void) {
  const form = new FormData();
  form.append("field", field);
  for (const file of files) form.append("files[]", file);
  return upload<RequestFileItem[]>(`requests/${id}/files`, form, onProgress);
}

/* ---------- Счётчик меню ---------- */

export const requestsWaiting = ref(0);
let started = false;
let timer: ReturnType<typeof setTimeout> | undefined;

export function refreshCounter() {
  clearTimeout(timer);
  timer = setTimeout(() => {
    api<{ approve: number }>("GET", "requests/counter").then((out) => (requestsWaiting.value = out.approve)).catch(() => undefined);
  }, 150);
}

function start() {
  if (started) return;
  started = true;
  refreshCounter();
  on("request", refreshCounter);
  on("reset", refreshCounter);
  startRealtime();
}

watch(() => !!auth.me && !auth.demo, (yes) => yes && can("requests", "view") && start(), { immediate: true });
