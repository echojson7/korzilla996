/* Документы из шаблонов, реквизиты и реестр договоров (сервер —
   DocumentController, RequisiteController, DocSettingsController). */

import { api } from "./api";

export type DocStatus = "review" | "approved" | "rejected";
export const STATUS_TITLES: Record<DocStatus, string> = { review: "На регистрации", approved: "Зарегистрирован", rejected: "Отклонён" };
export const STATUS_HUES: Record<DocStatus, number> = { review: 60, approved: 145, rejected: 15 };

export interface DocRow {
  id: number;
  title: string;
  number: string | null;
  template: string | null;
  kind: string | null;
  generated: boolean;
  file: { name: string; mime: string; size: number } | null;
  docx: boolean;
  createdAt: string | null;
  creatorId: number | null;
  status: DocStatus | null;
  registeredBy: number | null;
  registeredAt: string | null;
  reviewedBy: number | null;
  reviewedAt: string | null;
  reviewComment: string | null;
  sentAt: string | null;
  sentTo: string | null;
  myCompany: string | null;
  owner?: { type: string; id: number } | null;
  deal?: { id: number; title: string; company: string | null; companyId: number | null; amount: number; currency: string; responsibleId: number | null } | null;
  log?: { id: number; userId: number | null; action: string; text: string | null; at: string | null }[];
}

export interface BankDetail { id: number; name: string | null; bankName: string | null; bankAddress: string | null; bik: string | null; account: string | null; corAccount: string | null; swift: string | null; comments: string | null }
export interface Requisite {
  id: number; preset: "company" | "ip" | "person"; isDefault: boolean;
  name: string | null; companyName: string | null; companyFullName: string | null; inn: string | null; kpp: string | null; ogrn: string | null; ogrnip: string | null; okpo: string | null;
  director: string | null; directorPost: string | null; basis: string | null; accountant: string | null; lastName: string | null; firstName: string | null; secondName: string | null;
  addressLegal: string | null; addressActual: string | null; fields: Record<string, unknown>; banks: BankDetail[]; owner?: string;
}
export interface RequisiteField { code: string; title: string; type: string }
export const PRESETS: Record<Requisite["preset"], string> = { company: "Организация", ip: "ИП", person: "Физ. лицо" };

export interface DocTemplate { id: number; name: string; kind: string; myCompanyId: number | null; withStamps: boolean; next: string | null }
export interface DocOptions {
  templates: DocTemplate[];
  myCompanies: { id: number; title: string; stamp: boolean; sign: boolean }[];
  defaultMyCompanyId: number | null;
  payment: string | null;
  requisites: Requisite[];
  kinds: Record<string, string>;
  can: { create: boolean };
}

export const docOptions = (dealId: number) => api<DocOptions>("GET", `crm/deals/${dealId}/doc-options`);
export const createDocument = (dealId: number, body: { template_id: number; my_company_id: number | null; requisite_id: number | null; bank_id: number | null; stamps: boolean }) =>
  api<DocRow>("POST", `crm/deals/${dealId}/documents`, body);
export const documentEmails = (id: number) => api<{ emails: string[]; subject: string; text: string; mailReady: boolean }>("GET", `crm/documents/${id}/emails`);
export const sendDocument = (id: number, body: { to: string[]; subject: string; text: string; format: "pdf" | "docx" }) => api<DocRow>("POST", `crm/documents/${id}/send`, body);
export const registerDocument = (id: number, comment: string) => api<DocRow>("POST", `crm/documents/${id}/register`, { comment });
export const decideDocument = (id: number, ok: boolean, comment: string) => api<DocRow>("POST", `crm/documents/${id}/${ok ? "approve" : "reject"}`, { comment });
export const deleteDocument = (id: number) => api<null>("DELETE", `crm/documents/${id}`);
export const getDocument = (id: number) => api<DocRow>("GET", `crm/documents/${id}`);

export const LOG_TITLES: Record<string, string> = {
  created: "Создан", sent: "Отправлен клиенту", review: "Отправлен на регистрацию", approved: "Зарегистрирован", rejected: "Отклонён",
};
