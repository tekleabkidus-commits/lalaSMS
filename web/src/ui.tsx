import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type ReactNode,
} from "react";
import { BatteryCharging, BatteryMedium, Check as Tick, X } from "lucide-react";
import {
  networks,
  page as place,
  request,
  SignedOut,
  type Phone,
  type Sim,
} from "./api";

export const go = (path: string) => {
  location.hash = place(path);
};

let announce: (text: string, bad?: boolean) => void = () => {};
export const toast = (text: string) => announce(text);
export const complain = (e: unknown) => {
  if (e instanceof SignedOut) return location.reload();
  announce((e as Error).message, true);
};
export function Toaster() {
  const [note, set] = useState<{ text: string; bad?: boolean }>();
  const timer = useRef(0);
  announce = (text, bad) => {
    clearTimeout(timer.current);
    set({ text, bad });
    timer.current = window.setTimeout(() => set(undefined), bad ? 7000 : 3500);
  };
  return (
    <div className="toast" role="status" aria-live="polite">
      {note && <p className={note.bad ? "bad" : ""}>{note.text}</p>}
    </div>
  );
}

/** Loads now and again every few seconds while the page is visible. */
export function useLive<T>(path: string, seconds = 0) {
  const [data, set] = useState<T>();
  const [error, fail] = useState("");
  const latest = useRef(0);
  const load = useCallback(async () => {
    const mine = ++latest.current;
    try {
      const d = await request<T>(path);
      if (mine === latest.current) {
        set(d);
        fail("");
      }
    } catch (e) {
      if (e instanceof SignedOut) location.reload();
      if (mine === latest.current) fail((e as Error).message);
    }
  }, [path]);
  useEffect(() => {
    set(undefined);
    load();
    if (!seconds) return;
    const t = setInterval(() => !document.hidden && load(), seconds * 1000);
    return () => clearInterval(t);
  }, [load, seconds]);
  useEffect(() => () => void latest.current++, []);
  return { data, error, load };
}

export function Loading({ error }: { error?: string }) {
  return error ? (
    <p className="error" role="alert">
      {error}
    </p>
  ) : (
    <p className="muted" role="status">
      Loading…
    </p>
  );
}

export function Button({
  busy,
  kind = "",
  children,
  onClick,
  ...rest
}: {
  busy?: boolean;
  kind?: "main" | "danger" | "quiet" | "";
  children: ReactNode;
  onClick?: () => unknown;
} & Omit<React.ButtonHTMLAttributes<HTMLButtonElement>, "onClick">) {
  const [working, set] = useState(false);
  return (
    <button
      type="button"
      {...rest}
      className={["btn", kind, rest.className].filter(Boolean).join(" ")}
      disabled={rest.disabled || busy || working}
      aria-busy={busy || working || undefined}
      onClick={
        onClick &&
        (async () => {
          const result = onClick();
          if (result instanceof Promise) {
            set(true);
            try {
              await result;
            } catch (e) {
              complain(e);
            } finally {
              set(false);
            }
          }
        })
      }
    >
      {children}
    </button>
  );
}

export function Dialog({
  title,
  close,
  children,
}: {
  title: string;
  close: () => void;
  children: ReactNode;
}) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    ref.current?.showModal();
  }, []);
  return (
    <dialog
      ref={ref}
      aria-label={title}
      onClose={close}
      onClick={(e) => e.target === ref.current && close()}
    >
      <div className="dialog">
        <header>
          <h2>{title}</h2>
          <button className="icon" aria-label="Close" onClick={close}>
            <X size={20} />
          </button>
        </header>
        {children}
      </div>
    </dialog>
  );
}

export function Form({
  submit,
  action,
  children,
}: {
  submit: (d: Record<string, string>) => Promise<unknown>;
  action: string;
  children: ReactNode;
}) {
  const [busy, set] = useState(false);
  const [error, fail] = useState("");
  return (
    <form
      onSubmit={async (e) => {
        e.preventDefault();
        const d = Object.fromEntries(new FormData(e.currentTarget)) as Record<
          string,
          string
        >;
        set(true);
        fail("");
        try {
          await submit(d);
        } catch (x) {
          fail((x as Error).message);
        } finally {
          set(false);
        }
      }}
    >
      {children}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      <button className="btn main wide" disabled={busy} aria-busy={busy}>
        {action}
      </button>
    </form>
  );
}

export function Signal({ level }: { level: number | null }) {
  if (level == null) return null;
  return (
    <span className="signal" role="img" aria-label={`Signal ${level} of 4`}>
      {[1, 2, 3, 4].map((n) => (
        <i key={n} className={n <= level ? "on" : ""} />
      ))}
    </span>
  );
}

export function Battery({ phone }: { phone: Phone }) {
  if (phone.battery == null) return null;
  const Icon = phone.charging ? BatteryCharging : BatteryMedium;
  return (
    <span className={"battery" + (phone.battery < 15 ? " low" : "")}>
      <Icon size={17} aria-hidden />
      {phone.battery}%
    </span>
  );
}

/** One SIM drawn as a SIM card. In a picker it can be switched on and off. */
export function SimCard({
  sim,
  device,
  chosen,
  toggle,
  children,
}: {
  sim: Sim;
  device?: string;
  chosen?: boolean;
  toggle?: () => void;
  children?: ReactNode;
}) {
  const body = (
    <>
      <span className="top">
        <b>{networks[sim.network]}</b>
        {toggle ? (
          <span className="tick">{chosen && <Tick size={15} />}</span>
        ) : (
          <Signal level={sim.signal} />
        )}
      </span>
      <span className="who">
        {[device, sim.phone || `SIM ${sim.slot}`].filter(Boolean).join(", ")}
      </span>
      <span className={"state " + sim.state}>
        {sim.state === "ready" && sim.minute
          ? `Sending ${sim.minute} a minute`
          : sim.note}
      </span>
      {children}
    </>
  );
  const name = `sim ${sim.network} ${sim.state}${chosen ? " chosen" : ""}`;
  return toggle ? (
    <button
      type="button"
      role="checkbox"
      aria-checked={chosen}
      className={name}
      onClick={toggle}
    >
      {body}
    </button>
  ) : (
    <div className={name}>{body}</div>
  );
}

export function SimPicker({
  phones,
  chosen,
  choose,
}: {
  phones: Phone[];
  chosen: number[];
  choose: (ids: number[]) => void;
}) {
  const all = phones.flatMap((p) =>
    p.sims.map((s) => ({ ...s, device: p.name })),
  );
  const set = (list: typeof all) => choose(list.map((s) => s.id));
  const same = (list: typeof all) =>
    list.length === chosen.length && list.every((s) => chosen.includes(s.id));
  const ready = all.filter((s) => s.state === "ready");
  const options: [string, typeof all][] = [
    ["All ready SIMs", ready],
    ...(["ethio", "safaricom"] as const).map(
      (n) =>
        [`Only ${networks[n]}`, ready.filter((s) => s.network === n)] as [
          string,
          typeof all,
        ],
    ),
  ];
  return (
    <>
      <div className="pills">
        {options
          .filter(([, list]) => list.length)
          .map(([text, list]) => (
            <button
              type="button"
              key={text}
              className={same(list) ? "on" : ""}
              aria-pressed={same(list)}
              onClick={() => set(list)}
            >
              {text} <small>{list.length}</small>
            </button>
          ))}
      </div>
      <div className="sims">
        {[...all]
          .sort((a, b) => +(b.state === "ready") - +(a.state === "ready"))
          .map((s) => (
            <SimCard
              key={s.id}
              sim={s}
              device={s.device}
              chosen={chosen.includes(s.id)}
              toggle={() =>
                choose(
                  chosen.includes(s.id)
                    ? chosen.filter((x) => x !== s.id)
                    : [...chosen, s.id],
                )
              }
            />
          ))}
      </div>
    </>
  );
}

export function Pager({
  page,
  last,
  move,
}: {
  page: number;
  last: number;
  move: (n: number) => void;
}) {
  if (last < 2) return null;
  return (
    <div className="pager">
      <Button disabled={page <= 1} onClick={() => move(page - 1)}>
        Previous
      </Button>
      <span>
        Page {page} of {last}
      </span>
      <Button disabled={page >= last} onClick={() => move(page + 1)}>
        Next
      </Button>
    </div>
  );
}
