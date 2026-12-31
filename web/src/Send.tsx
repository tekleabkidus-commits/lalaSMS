import { useEffect, useMemo, useRef, useState } from "react";
import { Download, BookmarkPlus, FileUp, Trash2 } from "lucide-react";
import {
  duration,
  networks,
  number,
  parts,
  plural,
  request,
  type Check,
  type Group,
  type Phone,
} from "./api";
import {
  Button,
  complain,
  Dialog,
  go,
  Loading,
  SimPicker,
  toast,
  useLive,
} from "./ui";

/** Counts pasted or uploaded numbers as the person types. */
export function NumberInput({
  text,
  file,
  change,
  result,
}: {
  text: string;
  file?: File;
  change: (text: string, file?: File) => void;
  result: (c?: Check) => void;
}) {
  const [check, set] = useState<Check>();
  const [error, fail] = useState("");
  const pick = useRef<HTMLInputElement>(null);
  useEffect(() => {
    result(undefined);
    set(undefined);
    fail("");
    if (!text.trim() && !file) return;
    let live = true;
    const t = setTimeout(async () => {
      try {
        const c = await request<Check>(
          "/console/numbers/check",
          numbers(text, file),
        );
        if (live) {
          set(c);
          result(c);
        }
      } catch (e) {
        if (live) fail((e as Error).message);
      }
    }, 500);
    return () => {
      live = false;
      clearTimeout(t);
    };
  }, [text, file]);
  return (
    <div className="numbers">
      <textarea
        aria-label="Phone numbers"
        rows={4}
        inputMode="tel"
        placeholder={"0911223344\n0711223344"}
        value={text}
        onChange={(e) => change(e.target.value, file)}
      />
      <div className="row">
        <input
          ref={pick}
          type="file"
          hidden
          accept=".xlsx,.csv,.txt"
          aria-label="Upload a file of numbers"
          onChange={(e) => {
            change(text, e.target.files?.[0]);
            e.target.value = "";
          }}
        />
        <Button onClick={() => pick.current?.click()}>
          <FileUp size={17} /> {file ? file.name : "Upload Excel or CSV"}
        </Button>
        {file && (
          <Button kind="quiet" onClick={() => change(text)}>
            Remove file
          </Button>
        )}
        <a
          className="btn"
          href="/sample-numbers.xlsx"
          download="LalaSMS sample numbers.xlsx"
        >
          <Download size={17} /> Sample Excel
        </a>
      </div>
      <p className="muted" role="status">
        {error ? (
          <span className="bad">{error}</span>
        ) : check ? (
          <>
            <b>{plural(check.valid, "valid number")}</b>
            {check.valid > 0 &&
              ` (${(["ethio", "safaricom", "other"] as const)
                .filter((n) => check[n])
                .map((n) => `${number(check[n])} ${networks[n]}`)
                .join(", ")})`}
            {check.duplicates > 0 &&
              `. ${plural(check.duplicates, "repeat")} removed`}
            {check.invalid > 0 && (
              <span className="bad">
                {`. ${number(check.invalid)} not valid: ${check.examples.join(", ")}`}
              </span>
            )}
          </>
        ) : text.trim() || file ? (
          "Checking…"
        ) : (
          "One number per line. Names are not needed. For Excel, download the sample and put your numbers in it."
        )}
      </p>
    </div>
  );
}

export function numbers(
  text: string,
  file?: File,
  more: Record<string, string> = {},
) {
  const f = new FormData();
  Object.entries(more).forEach(([k, v]) => f.set(k, v));
  if (text.trim()) f.set("numbers", text);
  if (file) f.set("file", file);
  return f;
}

function Saved({
  use,
  close,
}: {
  use: (b: string) => void;
  close: () => void;
}) {
  const { data, error, load } = useLive<{
    messages: { id: number; body: string }[];
  }>("/console/saved");
  return (
    <Dialog title="Saved messages" close={close}>
      {!data ? (
        <Loading error={error} />
      ) : !data.messages.length ? (
        <p className="muted">
          Nothing saved yet. Write a message and tap Save to reuse it later.
        </p>
      ) : (
        <ul className="list">
          {data.messages.map((m) => (
            <li key={m.id}>
              <button
                className="grow"
                onClick={() => {
                  use(m.body);
                  close();
                }}
              >
                {m.body}
              </button>
              <button
                className="icon"
                aria-label="Delete saved message"
                onClick={() =>
                  request(`/console/saved/${m.id}`, {}).then(load, complain)
                }
              >
                <Trash2 size={17} />
              </button>
            </li>
          ))}
        </ul>
      )}
    </Dialog>
  );
}

export function SendPage({ manage }: { manage: boolean }) {
  const groups = useLive<{ groups: Group[] }>("/console/groups");
  const live = useLive<{ phones: Phone[] }>("/console/phones", 5);
  const preset = Number(
    new URLSearchParams(location.hash.split("?")[1]).get("group"),
  );
  const [to, setTo] = useState<number[]>(preset ? [preset] : []);
  const [typing, type] = useState(false);
  const [text, setText] = useState("");
  const [file, setFile] = useState<File>();
  const [check, setCheck] = useState<Check>();
  const [body, setBody] = useState(sessionStorage.draft || "");
  const [picked, pick] = useState<number[]>();
  const [later, setLater] = useState(false);
  const [at, setAt] = useState("");
  const [saved, showSaved] = useState(false);
  const [confirm, ask] = useState(false);
  const key = useRef(crypto.randomUUID());
  useEffect(() => {
    sessionStorage.draft = body;
  }, [body]);

  const phones = live.data?.phones;
  const sims = useMemo(() => phones?.flatMap((p) => p.sims) || [], [phones]);
  // Until the person chooses, every SIM that is ready takes part.
  const chosen =
    picked?.filter((id) => sims.some((s) => s.id === id)) ??
    sims.filter((s) => s.state === "ready").map((s) => s.id);
  const count = parts(body);
  const people =
    (groups.data?.groups || [])
      .filter((g) => to.includes(g.id))
      .reduce((n, g) => n + g.numbers, 0) + (typing ? check?.valid || 0 : 0);
  const speed = sims
    .filter((s) => chosen.includes(s.id) && s.state === "ready")
    .reduce((n, s) => n + s.rate, 0);
  const missing = !people
    ? "Choose who gets it"
    : !body.trim()
      ? "Write a message"
      : !chosen.length
        ? "Choose a SIM"
        : later && !at
          ? "Choose a time"
          : "";

  async function send() {
    const f = numbers(typing ? text : "", typing ? file : undefined);
    f.set("body", body);
    f.set("key", key.current);
    to.forEach((id) => f.append("groups[]", String(id)));
    chosen.forEach((id) => f.append("sims[]", String(id)));
    if (later) f.set("starts_at", new Date(at).toISOString());
    const { id } = await request("/console/sends", f);
    sessionStorage.removeItem("draft");
    toast(later ? "Scheduled" : "Sending started");
    go("reports/" + id);
  }

  return (
    <div className="send">
      <h1>Send SMS</h1>
      <section>
        <h2>Who gets it</h2>
        {!groups.data ? (
          <Loading error={groups.error} />
        ) : (
          <div className="pills">
            {groups.data.groups.map((g) => (
              <button
                key={g.id}
                className={to.includes(g.id) ? "on" : ""}
                aria-pressed={to.includes(g.id)}
                onClick={() =>
                  setTo(
                    to.includes(g.id)
                      ? to.filter((x) => x !== g.id)
                      : [...to, g.id],
                  )
                }
              >
                {g.name} <small>{number(g.numbers)}</small>
              </button>
            ))}
            <button
              className={typing ? "on" : ""}
              aria-pressed={typing}
              onClick={() => type(!typing)}
            >
              Paste or upload numbers
            </button>
          </div>
        )}
        {typing && (
          <NumberInput
            text={text}
            file={file}
            change={(t, f) => {
              setText(t);
              setFile(f);
            }}
            result={setCheck}
          />
        )}
      </section>
      <section>
        <h2>Message</h2>
        <textarea
          aria-label="Message"
          className="message"
          rows={5}
          maxLength={1000}
          placeholder="Write your message"
          value={body}
          onChange={(e) => setBody(e.target.value)}
        />
        <div className="row between">
          <span className={"muted" + (count.count > 1 ? " warn" : "")}>
            {body
              ? `${plural(count.total, "character")}, ${plural(count.count, "SMS", "SMS")} per person`
              : "160 English or 70 Amharic characters fit in one SMS"}
          </span>
          <span className="row">
            <Button kind="quiet" onClick={() => showSaved(true)}>
              Saved messages
            </Button>
            {body.trim() && (
              <Button
                kind="quiet"
                onClick={async () => {
                  await request("/console/saved", { body });
                  toast("Message saved");
                }}
              >
                <BookmarkPlus size={17} /> Save
              </Button>
            )}
          </span>
        </div>
      </section>
      <section>
        <h2>Send from</h2>
        {!phones ? (
          <Loading error={live.error} />
        ) : !sims.length ? (
          <div className="empty">
            <p>No phones are connected yet.</p>
            {manage ? (
              <Button kind="main" onClick={() => go("phones")}>
                Connect a phone
              </Button>
            ) : (
              <p>Ask your administrator to connect one.</p>
            )}
          </div>
        ) : (
          <>
            <SimPicker phones={phones} chosen={chosen} choose={pick} />
            <p className="muted">
              Numbers are shared between these SIMs. If one has a problem, the
              others carry on.
            </p>
          </>
        )}
      </section>
      <section>
        <h2>When</h2>
        <div className="pills">
          <button
            className={later ? "" : "on"}
            aria-pressed={!later}
            onClick={() => setLater(false)}
          >
            Now
          </button>
          <button
            className={later ? "on" : ""}
            aria-pressed={later}
            onClick={() => setLater(true)}
          >
            Later
          </button>
          {later && (
            <input
              type="datetime-local"
              aria-label="Send at"
              value={at}
              onChange={(e) => setAt(e.target.value)}
            />
          )}
        </div>
      </section>
      <div className="sendbar">
        <Button kind="main" disabled={!!missing} onClick={() => ask(true)}>
          {missing || `Send to ${plural(people, "number")}`}
        </Button>
      </div>
      {saved && <Saved use={setBody} close={() => showSaved(false)} />}
      {confirm && (
        <Dialog
          title={later ? "Schedule this send?" : "Send now?"}
          close={() => ask(false)}
        >
          <p className="bubble">{body}</p>
          <dl className="facts">
            <dt>Numbers</dt>
            <dd>
              {to.length + +typing > 1 ? "Up to " : ""}
              {number(people)}
            </dd>
            <dt>SMS your SIMs pay for</dt>
            <dd>{number(people * count.count)}</dd>
            <dt>SIMs</dt>
            <dd>{chosen.length}</dd>
            <dt>{later ? "Starts" : "Takes"}</dt>
            <dd>
              {later
                ? new Date(at).toLocaleString("en-GB", {
                    dateStyle: "medium",
                    timeStyle: "short",
                  })
                : speed
                  ? duration((people * count.count) / speed)
                  : "Starts when a SIM is ready"}
            </dd>
          </dl>
          <Button kind="main" className="wide" onClick={send}>
            {later ? "Schedule" : "Send now"}
          </Button>
        </Dialog>
      )}
    </div>
  );
}
