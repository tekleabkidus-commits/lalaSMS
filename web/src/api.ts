export type Row = Record<string, any>;
export type User = {
  name: string;
  simulation?: boolean;
  tenant_id: number | null;
  abilities: string[];
  roles: Record<string, string[]>;
  role: string;
};
let csrf = "";
export async function request(
  path: string,
  data?: Row | FormData,
  key?: string,
): Promise<Row> {
  if (data && !csrf) csrf = (await request("/csrf")).token;
  const form = data instanceof FormData;
  const res: Response = await fetch(path, {
    method: data ? "POST" : "GET",
    headers: {
      Accept: "application/json",
      ...(!form && { "Content-Type": "application/json" }),
      ...(key && { "Idempotency-Key": key }),
      "X-CSRF-TOKEN": csrf,
    },
    body: form ? data : JSON.stringify(data),
  });
  const payload: Row = await res.json().catch(() => ({}));
  if (res.status === 504 && path === "/csrf")
    throw Error(
      "Starting a secure session timed out (504). Reload the page and try again.",
    );
  if (res.status === 504 && path === "/login")
    throw Error(
      "Sign-in timed out (504). Reload the page to check whether you’re signed in.",
    );
  if (res.status === 419) csrf = "";
  if (!res.ok)
    throw Error(
      res.status === 401
        ? "Please sign in again or check your credentials."
        : payload.message || "Request failed (" + res.status + ")",
    );
  if (payload.token) csrf = payload.token;
  return payload;
}
export function csv(rows: Row[]) {
  const quote = (v: unknown) => {
    let s = String(v ?? "");
    if (/^\s*[+=@-]/.test(s)) s = "'" + s;
    return '"' + s.replaceAll('"', '""') + '"';
  };
  return [Object.keys(rows[0]), ...rows.map(Object.values)]
    .map((line) => line.map(quote).join(","))
    .join("\r\n");
}
export function label(s: string) {
  return s.replaceAll("_", " ").replace(/^./, (c) => c.toUpperCase());
}
export function display(value: unknown) {
  if (value == null) return "—";
  if (typeof value === "boolean") return value ? "Yes" : "No";
  if (typeof value === "object") return JSON.stringify(value);
  return String(value);
}
