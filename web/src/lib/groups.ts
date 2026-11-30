/* Группы и проекты: список, карточка, участники. Обновления — событие
   groups из общего канала (lib/realtime.ts): список и открытая карточка
   перечитываются. */

import { api, apiUrl, upload } from "./api";

export type GroupRole = "owner" | "moderator" | "member" | "request" | "invite";
export interface GroupBrief {
  id: number;
  name: string;
  description: string | null;
  avatar: string | null;
  isOpen: boolean;
  isVisible: boolean;
  isProject: boolean;
  isArchived: boolean;
  dateStart: string | null;
  dateFinish: string | null;
  ownerId: number | null;
  members: number;
  role: GroupRole | null;
  activityAt: string | null;
}
export interface GroupFull extends GroupBrief {
  people: { userId: number; role: GroupRole; since: string | null }[];
  chatId: number | null;
  disk: { storageId: number; rootId: number; files: number } | null;
  tasks: { open: number; total: number } | null;
  can: { manage: boolean; feed: boolean; delete: boolean; join: boolean };
}
export interface GroupInput {
  name?: string;
  description?: string | null;
  is_open?: boolean;
  is_visible?: boolean;
  is_project?: boolean;
  is_archived?: boolean;
  date_start?: string | null;
  date_finish?: string | null;
  members?: number[];
}

export const ROLE_LABEL: Record<GroupRole, string> = { owner: "Владелец", moderator: "Модератор", member: "Участник", request: "Просится в группу", invite: "Приглашён" };

export const fetchGroups = () => api<{ groups: GroupBrief[]; can: { create: boolean } }>("GET", "groups");
export const fetchGroup = (id: number) => api<GroupFull>("GET", `groups/${id}`);
export const createGroup = (input: GroupInput) => api<GroupFull>("POST", "groups", input);
export const updateGroup = (id: number, input: GroupInput) => api<GroupFull>("PATCH", `groups/${id}`, input);
export const deleteGroup = (id: number) => api<null>("DELETE", `groups/${id}`);
export const joinGroup = (id: number) => api<GroupFull>("POST", `groups/${id}/join`);
export const leaveGroup = (id: number) => api<GroupFull | null>("POST", `groups/${id}/leave`);
export const inviteToGroup = (id: number, users: number[], add = false) => api<GroupFull>("POST", `groups/${id}/members`, { users, add });
export const setGroupRole = (id: number, userId: number, role: "owner" | "moderator" | "member") => api<GroupFull>("PATCH", `groups/${id}/members/${userId}`, { role });
export const removeFromGroup = (id: number, userId: number) => api<GroupFull>("DELETE", `groups/${id}/members/${userId}`);
export function uploadGroupAvatar(id: number, file: File) {
  const form = new FormData();
  form.append("avatar", file);
  return upload<GroupFull>(`groups/${id}/avatar`, form);
}
export const groupAvatar = (group: { avatar: string | null }) => (group.avatar ? apiUrl(group.avatar) : null);

/* Цвет обложки без картинки — по id, как у сотрудников. */
export const groupHue = (id: number) => (id * 47) % 360;
export const initialsOf = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase() || "Г";

export function period(group: GroupBrief) {
  const f = (d: string) => new Date(d).toLocaleDateString("ru-RU", { day: "numeric", month: "short", year: "numeric" });
  if (group.dateStart && group.dateFinish) return `${f(group.dateStart)} — ${f(group.dateFinish)}`;
  if (group.dateStart) return `с ${f(group.dateStart)}`;
  if (group.dateFinish) return `до ${f(group.dateFinish)}`;
  return "";
}
