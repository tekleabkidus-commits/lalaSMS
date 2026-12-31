import { useState } from "react";
import { ArrowLeft, Download } from "lucide-react";
import {
  address,
  local,
  number,
  page as place,
  plural,
  request,
  when,
  type Group,
  type Phone,
  type Send,
  type Sim,
  type Totals,
} from "./api";
import {
  Button,
  Dialog,
  go,
  Loading,
  Pager,
  SimPicker,
  toast,
  useLive,
} from "./ui";

const words: Record<string, string> = {
  sending: "Sending",
  scheduled: "Scheduled",
  paused: "Paused",
  done: "Finished",
  cancelled: "Stopped",
  waiting: "Waiting",
  queued: "Waiting",
  sent: "Sent",
  failed: "Failed",
  unconfirmed: "Unconfirmed",
  blocked: "Blocked",
};

export function Bar({ send: s }: { send: Totals }) {
  const total = Math.max(1, s.total - s.blocked);
  return (
    <div
      className="bar"
      role="img"
      aria-label={`${s.sent} sent, ${s.failed} failed, ${s.unconfirmed} unconfirmed, ${s.waiting} waiting`}
    >
      {(["sent", "unconfirmed", "failed"] as const).map((k) => (
        <i
          key={k}
          className={k}
          style={{ width: (100 * s[k]) / total + "%" }}
        />
      ))}
    </div>
  );
}

export function SendRow({ send: s, owner }: { send: Send; owner?: boolean }) {
  return (
    <a
      className="sendrow"
      href={
        owner ? `#/t/${s.tenant_id}/reports/${s.id}` : place("reports/" + s.id)
      }
    >
      <span className="text">{s.body}</span>
      <span className={"tag " + s.status}>{words[s.status]}</span>
      <Bar send={s} />
      <span className="muted">
        {s.status === "scheduled"
          ? `${plural(s.total, "number")}, starts ${when(s.starts_at)}`
          : `${number(s.sent)} of ${number(s.total - s.blocked)} sent${s.failed ? `, ${number(s.failed)} failed` : ""}`}
      </span>
      <span className="muted right">
        {owner && `${s.tenant}: `}
        {s.audience}, {when(s.created_at)}
      </span>
    </a>
  );
}

const day = (ago: number) => {
  const d = new Date();
  d.setDate(d.getDate() - ago);
  return d.toLocaleDateString("en-CA");
};
const periods: [string, string, () => string][] = [
  ["today", "Today", () => day(0)],
  ["7", "Last 7 days", () => day(6)],
  ["30", "Last 30 days", () => day(29)],
  ["all", "All time", () => ""],
  ["dates", "Choose dates", () => day(6)],
];

type Line = Totals & { id: number; name: string };

/** Totals of a tenant or contact group, one line each. */
function Lines({
  title,
  lines,
  pick,
}: {
  title: string;
  lines: Line[];
  pick: (id: number) => void;
}) {
  return (
    <section>
      <h2>{title}</h2>
      <div className="table">
        <table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Sent</th>
              <th>Failed</th>
              <th>Unconfirmed</th>
              <th>Waiting</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            {lines.map((l) => (
              <tr key={l.id}>
                <td>
                  <button className="link" onClick={() => pick(l.id)}>
                    {l.name}
                  </button>
                </td>
                <td>{number(l.sent)}</td>
                <td className={l.failed ? "bad" : ""}>{number(l.failed)}</td>
                <td className={l.unconfirmed ? "warn" : ""}>
                  {number(l.unconfirmed)}
                </td>
                <td>{number(l.waiting)}</td>
                <td>{number(l.total)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

function GroupFilter({
  tenant,
  value,
  choose,
}: {
  tenant?: number;
  value: string;
  choose: (id: string) => void;
}) {
  const { data } = useLive<{ groups: Group[] }>(
    "/console/groups" + (tenant ? "?tenant=" + tenant : ""),
  );
  return (
    <select
      aria-label="Contact group"
      value={value}
      onChange={(e) => choose(e.target.value)}
    >
      <option value="">All contact groups</option>
      {data?.groups.map((g) => (
        <option key={g.id} value={g.id}>
          {g.name}
        </option>
      ))}
    </select>
  );
}

/** A tenant's own reports, or, for the platform owner, those of every tenant or one. */
export function Reports({
  owner,
  tenant: fixed,
  lists = true,
}: {
  owner?: boolean;
  tenant?: number;
  lists?: boolean;
}) {
  const [page, move] = useState(1);
  const [picked, pickTenant] = useState("");
  const [group, pickGroup] = useState("");
  const [period, setPeriod] = useState("30");
  const [from, setFrom] = useState(day(29));
  const [to, setTo] = useState("");
  const tenant = fixed ?? (picked ? Number(picked) : undefined);
  const query = new URLSearchParams({ page: String(page) });
  if (tenant) query.set("tenant", String(tenant));
  if (group) query.set("group", group);
  if (from) query.set("from", from);
  if (to) query.set("to", to);
  const { data, error } = useLive<{
    totals: Totals;
    tenants: Line[];
    groups: Line[];
    sends: { data: Send[]; last_page: number };
  }>(
    (owner || fixed ? "/console/owner/reports?" : "/console/reports?") + query,
    8,
  );
  const all = useLive<{ data: { id: number; name: string }[] }>(
    owner ? "/console/tenants?all=1" : "/console/me",
  ).data;
  const t = data?.totals;
  return (
    <>
      {!fixed && <h1>Reports</h1>}
      <div className="filters">
        {owner && (
          <select
            aria-label="Tenant"
            value={picked}
            onChange={(e) => {
              pickTenant(e.target.value);
              pickGroup("");
              move(1);
            }}
          >
            <option value="">All tenants</option>
            {all?.data?.map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </select>
        )}
        {lists && (!owner || tenant) && (
          <GroupFilter
            key={tenant}
            tenant={tenant}
            value={group}
            choose={(id) => {
              pickGroup(id);
              move(1);
            }}
          />
        )}
        <select
          aria-label="Period"
          value={period}
          onChange={(e) => {
            setPeriod(e.target.value);
            setFrom(periods.find(([k]) => k === e.target.value)![2]());
            setTo(e.target.value === "dates" ? day(0) : "");
            move(1);
          }}
        >
          {periods.map(([key, name]) => (
            <option key={key} value={key}>
              {name}
            </option>
          ))}
        </select>
        {period === "dates" && (
          <>
            <input
              type="date"
              aria-label="From"
              value={from}
              max={to}
              onChange={(e) => {
                setFrom(e.target.value);
                move(1);
              }}
            />
            <input
              type="date"
              aria-label="To"
              value={to}
              min={from}
              onChange={(e) => {
                setTo(e.target.value);
                move(1);
              }}
            />
          </>
        )}
      </div>
      {!data || !t ? (
        <Loading error={error} />
      ) : !t.total ? (
        <div className="empty">
          <p>
            {owner || fixed || group || period !== "30"
              ? "Nothing was sent in this period."
              : "Your sends will appear here with the result for every number."}
          </p>
          {!owner && !fixed && (
            <Button kind="main" onClick={() => go("send")}>
              Send SMS
            </Button>
          )}
        </div>
      ) : (
        <>
          <div className="totals">
            <p className="figure">
              {number(t.sent)}{" "}
              <small>of {number(t.total - t.blocked)} SMS sent</small>
            </p>
            <Bar send={t} />
            <p className="counts">
              {t.waiting > 0 && <span>{number(t.waiting)} waiting</span>}
              {t.failed > 0 && (
                <span className="bad">{number(t.failed)} failed</span>
              )}
              {t.unconfirmed > 0 && (
                <span className="warn">
                  {number(t.unconfirmed)} unconfirmed
                </span>
              )}
              {t.blocked > 0 && (
                <span>{number(t.blocked)} blocked numbers skipped</span>
              )}
              {t.cancelled > 0 && <span>{number(t.cancelled)} not sent</span>}
            </p>
          </div>
          {data.tenants.length > 0 && (
            <Lines
              title="By tenant"
              lines={data.tenants}
              pick={(id) => {
                pickTenant(String(id));
                move(1);
              }}
            />
          )}
          {data.groups.length > 0 && (
            <Lines
              title="By contact group"
              lines={data.groups}
              pick={(id) => {
                pickGroup(String(id));
                move(1);
              }}
            />
          )}
          <section>
            <h2>Sends</h2>
            <div className="rows">
              {data.sends.data.map((s) => (
                <SendRow key={s.id} send={s} owner={owner} />
              ))}
            </div>
          </section>
          <Pager page={page} last={data.sends.last_page} move={move} />
        </>
      )}
    </>
  );
}

type Detail = {
  send: Send;
  sims: (Sim & {
    device: string;
    chosen: boolean;
    sent: number;
    failed: number;
    speed: number;
  })[];
  reasons: { status: string; error: string; n: number }[];
};

function NumberList({ id, send }: { id: number; send: Send }) {
  const [status, filter] = useState("");
  const [find, search] = useState("");
  const [page, move] = useState(1);
  const { data, error } = useLive<{
    data: {
      id: number;
      phone: string;
      status: string;
      tries: number;
      error: string | null;
      updated_at: string;
      operator: string | null;
      device: string | null;
    }[];
    last_page: number;
  }>(
    `/console/sends/${id}/numbers?page=${page}&status=${status}&find=${encodeURIComponent(find)}`,
    send.waiting ? 6 : 0,
  );
  const tabs = (
    [
      "",
      "sent",
      "waiting",
      "failed",
      "unconfirmed",
      "blocked",
      "cancelled",
    ] as const
  ).filter((k) => !k || send[k]);
  return (
    <section>
      <div className="row between">
        <h2>Numbers</h2>
        <a className="btn" href={address(`/console/sends/${id}/export`)}>
          <Download size={17} /> Download list
        </a>
      </div>
      <div className="pills">
        {tabs.map((k) => (
          <button
            key={k}
            className={status === k ? "on" : ""}
            aria-pressed={status === k}
            onClick={() => {
              filter(k);
              move(1);
            }}
          >
            {k ? (k === "cancelled" ? "Not sent" : words[k]) : "All"}{" "}
            <small>{number(k ? send[k] : send.total)}</small>
          </button>
        ))}
        <input
          type="search"
          placeholder="Find a number"
          aria-label="Find a number"
          value={find}
          onChange={(e) => {
            search(e.target.value);
            move(1);
          }}
        />
      </div>
      {!data ? (
        <Loading error={error} />
      ) : (
        <ul className="list">
          {data.data.map((t) => (
            <li key={t.id}>
              <b className="num">{local(t.phone)}</b>
              <span className="grow muted">
                {t.error ||
                  (t.status === "sent" && t.device
                    ? `${t.device}, ${t.operator}, ${when(t.updated_at)}`
                    : "")}
              </span>
              <span className={"tag " + t.status}>
                {t.status === "cancelled"
                  ? "Not sent"
                  : t.status === "sending"
                    ? "Sending"
                    : words[t.status]}
              </span>
            </li>
          ))}
          {!data.data.length && <li className="muted">No numbers here.</li>}
        </ul>
      )}
      {data && <Pager page={page} last={data.last_page} move={move} />}
    </section>
  );
}

export function SendDetail({ id, can }: { id: number; can: boolean }) {
  const { data, error, load } = useLive<Detail>("/console/sends/" + id, 3);
  const [stop, askStop] = useState(false);
  const [resend, askResend] = useState(false);
  const [change, setChange] = useState<number[]>();
  const act = async (action: string, more = {}, note = "") => {
    await request("/console/sends/" + id, { action, ...more });
    if (note) toast(note);
    await load();
  };
  if (!data) return <Loading error={error} />;
  const s = data.send;
  const open = ["sending", "scheduled", "paused"].includes(s.status);
  const speed = data.sims.reduce((n, x) => n + x.speed, 0);
  const used = data.sims.filter((x) => x.chosen || x.sent || x.failed);
  return (
    <>
      <a className="back" href={place("reports")}>
        <ArrowLeft size={17} /> Reports
      </a>
      <div className="row between top">
        <h1>
          {number(s.sent)} <small>of {number(s.total - s.blocked)} sent</small>
        </h1>
        <span className={"tag " + s.status}>{words[s.status]}</span>
      </div>
      <Bar send={s} />
      <p className="counts">
        {s.status === "scheduled" && <span>Starts {when(s.starts_at)}</span>}
        {s.waiting > 0 && s.status !== "scheduled" && (
          <span>{number(s.waiting)} waiting</span>
        )}
        {s.status === "sending" && speed > 0 && (
          <span>{speed} a minute now</span>
        )}
        {s.failed > 0 && <span className="bad">{number(s.failed)} failed</span>}
        {s.unconfirmed > 0 && (
          <span className="warn">{number(s.unconfirmed)} unconfirmed</span>
        )}
        {s.blocked > 0 && (
          <span>{number(s.blocked)} blocked numbers skipped</span>
        )}
        {s.cancelled > 0 && <span>{number(s.cancelled)} not sent</span>}
      </p>
      {s.notice && <p className="notice">{s.notice}</p>}
      {can && (
        <div className="row actions">
          {s.status === "scheduled" && (
            <Button kind="main" onClick={() => act("start_now")}>
              Start now
            </Button>
          )}
          {s.status === "sending" && (
            <Button onClick={() => act("pause")}>Pause</Button>
          )}
          {s.status === "paused" && (
            <Button kind="main" onClick={() => act("resume")}>
              Continue
            </Button>
          )}
          {open && (
            <Button
              onClick={() =>
                setChange(data.sims.filter((x) => x.chosen).map((x) => x.id))
              }
            >
              Change SIMs
            </Button>
          )}
          {s.failed > 0 && s.status !== "cancelled" && (
            <Button
              kind={open ? "" : "main"}
              onClick={() =>
                act("retry_failed", {}, "Sending the failed ones again")
              }
            >
              Resend {number(s.failed)} failed
            </Button>
          )}
          {s.unconfirmed > 0 && s.status !== "cancelled" && (
            <Button onClick={() => askResend(true)}>Resend unconfirmed</Button>
          )}
          {open && (
            <Button kind="danger" onClick={() => askStop(true)}>
              Stop
            </Button>
          )}
        </div>
      )}
      <p className="bubble">{s.body}</p>
      <p className="muted">
        To {s.audience}. {s.sender && `Sent by ${s.sender}, `}
        {when(s.created_at)}
      </p>
      {data.reasons.length > 0 && (
        <section>
          <h2>Why some did not go through</h2>
          <ul className="list">
            {data.reasons.map((r) => (
              <li key={r.status + r.error}>
                <b className="num">{number(r.n)}</b>
                <span className="grow">{r.error}</span>
                <span className={"tag " + r.status}>{words[r.status]}</span>
              </li>
            ))}
          </ul>
        </section>
      )}
      <section>
        <h2>SIMs</h2>
        <ul className="list">
          {used.map((x) => (
            <li key={x.id}>
              <span className={"dot " + x.network} />
              <span className="grow">
                <b>{x.device}</b> {x.operator}
                <small className={"state " + (x.chosen ? x.state : "off")}>
                  {!x.chosen
                    ? "Not in this send any more"
                    : x.speed && open
                      ? `${x.speed} a minute`
                      : x.note}
                </small>
              </span>
              <span className="num">
                <b>{number(x.sent)}</b> sent
              </span>
            </li>
          ))}
          {!used.length && (
            <li className="muted">These phones were disconnected.</li>
          )}
        </ul>
      </section>
      <NumberList id={id} send={s} />
      {stop && (
        <Dialog title="Stop this send?" close={() => askStop(false)}>
          <p>
            {plural(s.waiting, "number")} will not get the message. This cannot
            be continued later.
          </p>
          <Button
            kind="danger"
            className="wide"
            onClick={async () => {
              await act("cancel", {}, "Stopped");
              askStop(false);
            }}
          >
            Stop sending
          </Button>
        </Dialog>
      )}
      {resend && (
        <Dialog title="Resend unconfirmed?" close={() => askResend(false)}>
          <p>
            These {number(s.unconfirmed)} people may already have the message,
            because the phone or network never confirmed it. Some could get it
            twice.
          </p>
          <Button
            kind="main"
            className="wide"
            onClick={async () => {
              await act("resend_unconfirmed", {}, "Sending again");
              askResend(false);
            }}
          >
            Resend anyway
          </Button>
        </Dialog>
      )}
      {change && (
        <ChangeSims
          chosen={change}
          choose={setChange}
          close={() => setChange(undefined)}
          save={async () => {
            await act("sims", { sims: change }, "SIMs changed");
            setChange(undefined);
          }}
        />
      )}
    </>
  );
}

function ChangeSims({
  chosen,
  choose,
  close,
  save,
}: {
  chosen: number[];
  choose: (n: number[]) => void;
  close: () => void;
  save: () => Promise<void>;
}) {
  const { data, error } = useLive<{ phones: Phone[] }>("/console/phones", 5);
  return (
    <Dialog title="Change SIMs" close={close}>
      {!data ? (
        <Loading error={error} />
      ) : (
        <SimPicker phones={data.phones} chosen={chosen} choose={choose} />
      )}
      <Button
        kind="main"
        className="wide"
        disabled={!chosen.length}
        onClick={save}
      >
        Use {plural(chosen.length, "SIM")}
      </Button>
    </Dialog>
  );
}
