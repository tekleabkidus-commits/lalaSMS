import {
  Activity,
  Smartphone,
  Building2,
  LayoutDashboard,
  Wallet,
  Users,
  Contact,
  ScrollText,
  KeyRound,
  Megaphone,
  BookOpen,
  MessagesSquare,
  ChartColumn,
  Settings2,
  ShieldCheck,
  CardSim,
  FileText,
  Unplug,
  ListChecks,
  Ban,
  FileClock,
  Webhook,
  Radio,
  type LucideIcon,
} from "lucide-react";
import type { User } from "./api";
type Page = [string, LucideIcon, string, string?, string?];
export const pages: Record<string, Page> = {
  overview: ["Overview", LayoutDashboard, "overview"],
  tenants: [
    "Tenants",
    Building2,
    "tenants",
    "Add tenant",
    "name email password",
  ],
  campaigns: [
    "Campaigns",
    Megaphone,
    "reports",
    "New campaign",
    "name assignment_id phones? group_name? body scheduled_at?",
  ],
  messages: ["Messages", MessagesSquare, "reports"],
  receipts: ["Delivery events", Activity, "reports"],
  attempts: ["Attempts", ListChecks, "reports"],
  segment_results: ["SMS segments", ListChecks, "reports"],
  usage: ["Usage reports", ChartColumn, "reports"],
  notifications: ["Notifications", Activity, "reports"],
  invoices: ["Invoices", FileText, "billing"],
  inbox: ["Business replies", MessagesSquare, "contacts"],
  contacts: [
    "Contacts",
    Contact,
    "contacts",
    "Add contact",
    "phone name group_name?",
  ],
  templates: ["Templates", BookOpen, "contacts", "New template", "name body"],
  groups: ["Contact groups", Users, "contacts"],
  pools: ["SIM pools", CardSim, "devices"],
  releases: [
    "App releases",
    Smartphone,
    "devices",
    "Record release",
    "version sha256 notes",
  ],
  settings: [
    "Settings",
    Settings2,
    "staff",
    "Quiet hours",
    "timezone quiet_start quiet_end",
  ],
  consents: ["Consent log", ShieldCheck, "contacts"],
  suppressions: ["Opt-outs", Ban, "contacts"],
  senders: ["Sender numbers", Radio, "campaigns"],
  devices: ["Devices", Smartphone, "devices", "Enroll device", "name"],
  sims: ["SIM cards", CardSim, "devices"],
  assignments: [
    "SIM assignments",
    Unplug,
    "devices",
    "Assign SIM",
    "sim_id tenant_id",
  ],
  billing: ["Wallets", Wallet, "billing"],
  ledger: ["Transactions", FileClock, "billing"],
  staff: ["Staff", Users, "staff", "Add staff", "name email password role"],
  roles: ["Roles", Settings2, "staff", "Create role", "name abilities"],
  tokens: [
    "API credentials",
    KeyRound,
    "tokens",
    "Issue token",
    "name abilities days",
  ],
  hooks: ["Webhooks", Webhook, "tokens", "Add endpoint", "url"],
  deliveries: ["Webhook history", FileText, "tokens"],
  security: ["Security", ShieldCheck, "overview"],
  audit: ["Audit log", ScrollText, "audit"],
};
export function navigation(user: User) {
  return Object.keys(pages).filter(
    (k) =>
      (k !== "settings" || user.tenant_id !== null) &&
      user.abilities.includes(pages[k][2]),
  );
}
export type Dialog = {
  title: string;
  path: string;
  fields?: string;
  fixed?: Record<string, unknown>;
  key: string;
};
export const help: Record<string, string> = {
  email: "Account email",
  password: "At least 14 characters",
  assignment_id: "ID from Sender numbers",
  phones: "Registered numbers, separated by commas",
  group_name: "Contact group",
  body: "Use {{name}} to insert the recipient’s name",
  file: "CSV or XLSX columns in order — phone, name, group",
  price: "Minor units per segment",
  days: "1–90",
  scheduled_at: "Local time. Leave empty to activate on approval.",
  source: "Document the consent or opt-out source",
  evidence: "Operator approval reference",
  confirmation:
    "Type SEND REAL SMS to allow one reviewed send on the paired test phone. Carrier charges may apply.",
  shared: "Permit more than one tenant",
  timezone: "IANA time zone, e.g. Africa/Addis_Ababa",
  quiet_start: "Local hour 0–23",
  quiet_end: "Hour 0–23. Matching start and end disables quiet hours.",
  per_minute: "Approved segments per minute. Zero disables use.",
};
