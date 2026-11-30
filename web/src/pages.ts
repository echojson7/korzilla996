/* Разделы портала. Каждый — отдельный кусок сборки; preload() тянет его
   заранее, при наведении на пункт меню, поэтому переход мгновенный.
   Новый раздел — строка здесь и файл в pages/. */

import { defineAsyncComponent, type Component } from "vue";
import { House, Newspaper, FolderKanban, HardDrive, CalendarDays, Clock3, FileSignature, Briefcase, Building2, Magnet, Layers, ListChecks, Users, Workflow, MessagesSquare, UserRound, Settings, ClipboardCheck, Phone, Headset } from "@lucide/vue";
import { can, isManager } from "./lib/access";

export interface PageDef {
  id: string;
  path: string;
  title: string;
  icon: Component;
  group: string;
  /* Не пункт меню: открывается ссылкой (профиль). */
  hidden?: boolean;
  /* Доступен ли раздел по правам роли (сервер проверяет сам). */
  allowed?: () => boolean;
  load: () => Promise<{ default: Component }>;
}

const once = (load: () => Promise<{ default: Component }>) => {
  let promise: Promise<{ default: Component }> | null = null;
  return () => (promise ??= load());
};

export const PAGES: PageDef[] = [
  { id: "overview", path: "/", title: "Обзор", icon: House, group: "", load: once(() => import("./pages/Overview.vue")) },
  { id: "feed", path: "/feed", title: "Лента", icon: Newspaper, group: "", allowed: () => can("feed", "view"), load: once(() => import("./pages/Feed.vue")) },
  { id: "messenger", path: "/messenger", title: "Мессенджер", icon: MessagesSquare, group: "", load: once(() => import("./pages/Messenger.vue")) },
  { id: "openlines", path: "/openlines", title: "Открытые линии", icon: Headset, group: "CRM", allowed: () => can("openlines", "view"), load: once(() => import("./pages/Openlines.vue")) },
  { id: "leads", path: "/leads", title: "Лиды", icon: Magnet, group: "CRM", allowed: () => can("crm", "view"), load: once(() => import("./pages/Leads.vue")) },
  { id: "deals", path: "/deals", title: "Сделки", icon: Briefcase, group: "CRM", allowed: () => can("crm", "view"), load: once(() => import("./pages/Deals.vue")) },
  { id: "clients", path: "/clients", title: "Компании и контакты", icon: Building2, group: "CRM", allowed: () => can("crm", "view"), load: once(() => import("./pages/Clients.vue")) },
  { id: "calls", path: "/calls", title: "Звонки", icon: Phone, group: "CRM", allowed: () => can("telephony", "view"), load: once(() => import("./pages/Calls.vue")) },
  { id: "documents", path: "/documents", title: "Документы", icon: FileSignature, group: "CRM", allowed: () => can("crm", "view"), load: once(() => import("./pages/Documents.vue")) },
  { id: "smart", path: "/smart", title: "Смарт-процессы", icon: Layers, group: "CRM", allowed: () => can("crm", "view"), load: once(() => import("./pages/Smart.vue")) },
  { id: "tasks", path: "/tasks", title: "Задачи", icon: ListChecks, group: "Работа", allowed: () => can("tasks", "view"), load: once(() => import("./pages/Tasks.vue")) },
  { id: "groups", path: "/groups", title: "Группы", icon: FolderKanban, group: "Работа", allowed: () => can("groups", "view"), load: once(() => import("./pages/Groups.vue")) },
  { id: "calendar", path: "/calendar", title: "Календарь", icon: CalendarDays, group: "Работа", allowed: () => can("calendar", "view"), load: once(() => import("./pages/Calendar.vue")) },
  { id: "requests", path: "/requests", title: "Заявки", icon: ClipboardCheck, group: "Работа", allowed: () => can("requests", "view"), load: once(() => import("./pages/Requests.vue")) },
  { id: "disk", path: "/disk", title: "Диск", icon: HardDrive, group: "Работа", allowed: () => can("disk", "use", "all"), load: once(() => import("./pages/Disk.vue")) },
  { id: "worktime", path: "/worktime", title: "Рабочее время", icon: Clock3, group: "Работа", allowed: () => can("timeman", "use", "all") || can("timeman", "view"), load: once(() => import("./pages/Worktime.vue")) },
  { id: "staff", path: "/staff", title: "Сотрудники", icon: Users, group: "Компания", allowed: () => can("staff", "view"), load: once(() => import("./pages/Staff.vue")) },
  { id: "profile", path: "/profile", title: "Профиль", icon: UserRound, group: "Компания", hidden: true, load: once(() => import("./pages/Profile.vue")) },
  { id: "processes", path: "/processes", title: "Бизнес-процессы", icon: Workflow, group: "Компания", allowed: () => can("processes", "view"), load: once(() => import("./pages/Processes.vue")) },
  { id: "settings", path: "/settings", title: "Настройки", icon: Settings, group: "Компания", allowed: isManager, load: once(() => import("./pages/Settings.vue")) },
];

export const views = new Map(PAGES.map((one) => [one.path, defineAsyncComponent({ loader: one.load, delay: 120 })]));
/* Раздел по адресу; закрытый для роли — как неизвестный: обзор. */
export const isAllowed = (one: PageDef) => !one.allowed || one.allowed();
export const pageOf = (path: string) => PAGES.find((one) => one.path === path && isAllowed(one)) ?? PAGES[0];

/* После первого кадра, в простое, подтягиваем все разделы: их мало, и
   любой следующий переход уже не ждёт сеть. */
export function warmUp() {
  const idle = (window as { requestIdleCallback?: (cb: () => void) => void }).requestIdleCallback ?? ((cb: () => void) => setTimeout(cb, 400));
  idle(() => PAGES.forEach((one) => one.load()));
}
