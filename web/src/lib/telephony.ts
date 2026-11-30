/* Телефония: звонки журнала и карточек, звонок из портала, событие call
   из общего канала (App\Support\Telephony на сервере). */
import { ref } from "vue";
import { api, ApiError } from "./api";
import { can } from "./access";
import { toast } from "./toast";
import { href } from "./router";

export type CallStatus = "ringing" | "talking" | "answered" | "missed";
export interface CallClient { kind: "contact" | "company" | "lead"; id: number; title: string; sub: string | null; companyId?: number; stage?: string | null; closed?: boolean }
export interface CallDeal { id: number; title: string; amount: number; currency: string; stage: string | null; color: string | null; responsibleId: number | null }
export interface CallRow {
  id: number; status: CallStatus; direction: "in" | "out"; phone: string | null; line: string | null; userId: number | null;
  startedAt: string | null; duration: number; hasRecord: boolean; leadCreated: boolean; client: CallClient | null;
  deal?: { id: number; title: string } | null; comment?: string | null; taskId?: number | null; reason?: string | null;
}
/* Карточка звонящего для всплывающего окна. */
export interface CallCard extends Omit<CallRow, "hasRecord"> { answeredAt: string | null; deals: CallDeal[] }

export const STATUS_TITLES: Record<CallStatus, string> = { ringing: "Звонит", talking: "Разговор", answered: "Состоялся", missed: "Пропущен" };

export function statusTitle(one: Pick<CallRow, "status" | "direction">) {
  if (one.status === "missed") return one.direction === "out" ? "Не дозвонились" : "Пропущен";
  return STATUS_TITLES[one.status];
}

export function clientHref(client: CallClient | null) {
  if (!client) return null;
  if (client.kind === "lead") return href("/leads", { open: client.id });
  return href("/clients", { tab: client.kind === "contact" ? "contacts" : "companies", open: `${client.kind}:${client.id}` });
}

export function duration(seconds: number) {
  if (!seconds) return "";
  const m = Math.floor(seconds / 60), s = seconds % 60;
  return m ? `${m} мин ${String(s).padStart(2, "0")} с` : `${s} с`;
}

export const canCall = () => can("telephony", "call", "all");

/* Звонок из портала: АТС сначала звонит сотруднику, потом клиенту. */
export const dialing = ref("");
export async function dial(phone: string) {
  if (dialing.value) return;
  dialing.value = phone;
  try {
    const out = await api<{ phone: string }>("POST", "telephony/dial", { phone });
    toast(`Соединяем: возьмите трубку, затем АТС наберёт ${out.phone}`, "success");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Нет связи с сервером", "danger");
  } finally {
    dialing.value = "";
  }
}

export const entityCalls = (kind: string, id: number) => api<{ rows: CallRow[]; total: number }>("GET", `telephony/entity/${kind}/${id}`);
