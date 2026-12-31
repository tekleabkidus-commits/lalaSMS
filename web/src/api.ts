export type Me = {
  id: number;
  name: string;
  email: string;
  account: string | null;
  abilities: ("view" | "send" | "manage" | "tenants")[];
  mfa: boolean;
  /** The platform owner is working inside this tenant's account. */
  visiting: boolean;
  timezone?: string;
  quiet_start: number | null;
  quiet_end: number | null;
};
export type SimState =
  "ready" | "resting" | "offline" | "paused" | "problem" | "off" | "new";
export type Sim = {
  id: number;
  slot: number;
  operator: string;
  network: "ethio" | "safaricom" | "other";
  phone: string | null;
  enabled: boolean;
  signal: number | null;
  rate: number;
  max_rate: number;
  state: SimState;
  note: string;
  today: number;
  minute: number;
};
export type Phone = {
  id: number;
  name: string;
  model: string;
  last_seen: string | null;
  paused: boolean;
  battery: number | null;
  charging: boolean | null;
  default_app: boolean | null;
  online: boolean;
  sims: Sim[];
};
export type Send = {
  id: number;
  body: string;
  segments: number;
  status: "sending" | "scheduled" | "paused" | "done" | "cancelled";
  audience: string;
  total: number;
  blocked: number;
  sent: number;
  failed: number;
  unconfirmed: number;
  waiting: number;
  cancelled: number;
  starts_at: string;
  finished_at: string | null;
  created_at: string;
  sender: string | null;
  notice?: string | null;
  tenant?: string;
  tenant_id?: number;
};
export type Group = { id: number; name: string; numbers: number };
export type Check = {
  valid: number;
  duplicates: number;
  invalid: number;
  examples: string[];
  ethio: number;
  safaricom: number;
  other: number;
};

export type Totals = Pick<
  Send,
  | "total"
  | "sent"
  | "failed"
  | "unconfirmed"
  | "waiting"
  | "blocked"
  | "cancelled"
>;

/** The tenant the platform owner is looking at. Its number is added to every address. */
let looking: number | undefined;
export const lookAt = (tenant?: number) => {
  looking = tenant;
};
export const address = (path: string) =>
  looking && path.startsWith("/console/") && !/[?&]tenant=/.test(path)
    ? path + (path.includes("?") ? "&" : "?") + "tenant=" + looking
    : path;
export const page = (path: string) =>
  "#/" + (looking ? `t/${looking}/` : "") + path;

export class SignedOut extends Error {}

let csrf = "";
export async function request<T = any>(
  path: string,
  data?: Record<string, unknown> | FormData,
): Promise<T> {
  if (data && !csrf) csrf = (await request("/csrf")).token;
  const form = data instanceof FormData;
  let res: Response;
  try {
    res = await fetch(address(path), {
      method: data ? "POST" : "GET",
      headers: {
        Accept: "application/json",
        ...(data && !form && { "Content-Type": "application/json" }),
        ...(data && { "X-CSRF-TOKEN": csrf }),
      },
      body: form ? data : data && JSON.stringify(data),
    });
  } catch {
    throw Error("No connection. Check your internet and try again.");
  }
  const body: any = await res.json().catch(() => ({}));
  if (res.status === 419) {
    csrf = "";
    throw Error("Your session was renewed. Please try again.");
  }
  if (res.status === 401 && path !== "/login")
    throw new SignedOut("Please sign in again.");
  if (!res.ok) {
    const first = body.errors && (Object.values(body.errors)[0] as string[])[0];
    throw Error(
      first ||
        body.message ||
        (res.status === 413
          ? "This file is too large."
          : `Something went wrong (${res.status}). Try again.`),
    );
  }
  if (body.token) csrf = body.token;
  return body;
}

const basic =
  "@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
const extended = "\f^{}\\[~]|€";
/** The same SMS part count the server uses. */
export function parts(body: string) {
  const chars = [...body];
  const unicode = chars.some((c) => !(basic + extended).includes(c));
  const size = (c: string) =>
    unicode ? c.length : extended.includes(c) ? 2 : 1;
  const total = chars.reduce((n, c) => n + size(c), 0);
  const single = unicode ? 70 : 160;
  const limit = unicode ? 67 : 153;
  let count = 1;
  if (total > single) {
    let used = 0;
    for (const c of chars) {
      if (used + size(c) > limit) {
        count++;
        used = 0;
      }
      used += size(c);
    }
  }
  return { count, total, single, unicode };
}

export const number = (n: number) => n.toLocaleString("en");
export function plural(n: number, one: string, many = one + "s") {
  return `${number(n)} ${n === 1 ? one : many}`;
}
export function duration(minutes: number) {
  if (minutes < 1.5) return "about a minute";
  if (minutes < 90) return `about ${Math.round(minutes)} minutes`;
  if (minutes < 60 * 36) return `about ${Math.round(minutes / 60)} hours`;
  return `about ${Math.round(minutes / 60 / 24)} days`;
}
export function when(iso: string) {
  const d = new Date(iso);
  const today = new Date().toDateString() === d.toDateString();
  return d.toLocaleString("en-GB", {
    ...(!today && { day: "numeric", month: "short" }),
    hour: "2-digit",
    minute: "2-digit",
  });
}
/** +251911223344 as people write it: 0911 22 33 44 */
export function local(phone: string) {
  const m = phone.match(/^\+251(\d{3})(\d\d)(\d\d)(\d\d)$/);
  return m ? `0${m[1]} ${m[2]} ${m[3]} ${m[4]}` : phone;
}
export const networks = {
  ethio: "Ethio telecom",
  safaricom: "Safaricom",
  other: "Other network",
} as const;
