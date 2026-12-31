import { useState } from "react";
import { ArrowLeft, LogIn, Plus } from "lucide-react";
import { number, plural, request } from "./api";
import {
  Button,
  complain,
  Dialog,
  Form,
  go,
  Loading,
  Pager,
  toast,
  useLive,
} from "./ui";
import { Reports } from "./Reports";
import { Numbers } from "./Numbers";
import { Phones } from "./Phones";

type Tenant = {
  id: number;
  name: string;
  email: string;
  active: boolean;
  phones: number;
  online: number;
  sent: number;
};

const about = (t: Tenant) =>
  `${plural(t.phones, "phone")}, ${t.online} online. ${number(t.sent)} SMS in 30 days.`;

/** Start again as somebody else: the page must forget everything it loaded. */
const enter = async (path: string) => {
  await request(path, {});
  location.hash = "#/";
  location.reload();
};
export const leaveTenant = () => enter("/console/leave");

export function Tenants() {
  const [page, move] = useState(1);
  const [find, search] = useState("");
  const { data, error, load } = useLive<{ data: Tenant[]; last_page: number }>(
    `/console/tenants?page=${page}&find=${encodeURIComponent(find)}`,
  );
  const [add, open] = useState(false);
  return (
    <>
      <div className="row between top">
        <h1>Tenants</h1>
        <Button kind="main" onClick={() => open(true)}>
          <Plus size={18} /> New tenant
        </Button>
      </div>
      <input
        type="search"
        className="find"
        placeholder="Find a tenant"
        aria-label="Find a tenant"
        value={find}
        onChange={(e) => {
          search(e.target.value);
          move(1);
        }}
      />
      {!data ? (
        <Loading error={error} />
      ) : (
        <ul className="list big">
          {data.data.map((t) => (
            <li key={t.id}>
              <a className="grow" href={"#/t/" + t.id}>
                <b>{t.name}</b>
                <small className="muted">
                  {t.active ? t.email : "Suspended"}. {about(t)}
                </small>
              </a>
              <Button onClick={() => enter(`/console/tenants/${t.id}/open`)}>
                <LogIn size={17} /> Sign in
              </Button>
            </li>
          ))}
          {!data.data.length && (
            <li className="muted">
              {find
                ? "No tenant with this name."
                : "Businesses can register themselves with the registration password in Settings, or you can add them here."}
            </li>
          )}
        </ul>
      )}
      {data && <Pager page={page} last={data.last_page} move={move} />}
      {add && (
        <Dialog title="New tenant" close={() => open(false)}>
          <Form
            action="Create tenant"
            submit={async (d) => {
              await request("/console/tenants", d);
              toast("Tenant created");
              open(false);
              load();
            }}
          >
            <label className="field">
              Business name
              <input name="name" required maxLength={100} autoFocus />
            </label>
            <label className="field">
              Owner's email
              <input name="email" type="email" required />
            </label>
            <label className="field">
              Owner's password
              <input
                name="password"
                type="text"
                minLength={10}
                required
                autoComplete="off"
              />
              <small className="muted">
                At least 10 characters. They can change it later.
              </small>
            </label>
          </Form>
        </Dialog>
      )}
    </>
  );
}

const tabs = [
  ["", "Reports"],
  ["numbers", "Contact groups"],
  ["phones", "Phones"],
  ["messages", "Saved messages"],
  ["problems", "Problems"],
] as const;

/** One tenant, seen by the platform owner. */
export function TenantPage({ id, tab }: { id: number; tab: string }) {
  const { data, error, load } = useLive<{ data: Tenant[] }>(
    "/console/tenants?id=" + id,
  );
  const [suspend, ask] = useState(false);
  const t = data?.data[0];
  if (!t)
    return data ? (
      <p>This tenant does not exist.</p>
    ) : (
      <Loading error={error} />
    );
  const turn = async (active: boolean) => {
    await request("/console/tenants/" + id, { active });
    ask(false);
    load();
  };
  return (
    <>
      <a className="back" href="#/">
        <ArrowLeft size={17} /> Tenants
      </a>
      <div className="row between top">
        <h1>{t.name}</h1>
        <div className="row">
          {t.active ? (
            <Button kind="danger" onClick={() => ask(true)}>
              Suspend
            </Button>
          ) : (
            <Button onClick={() => turn(true)}>Enable</Button>
          )}
          <Button
            kind="main"
            onClick={() => enter(`/console/tenants/${id}/open`)}
          >
            <LogIn size={17} /> Sign in to this account
          </Button>
        </div>
      </div>
      <p className="muted">
        {t.email}. {about(t)}
      </p>
      {!t.active && (
        <p className="notice">
          Suspended. Its people cannot sign in and its phones do not send.
        </p>
      )}
      <div className="pills" role="tablist">
        {tabs.map(([key, name]) => (
          <button
            key={key}
            role="tab"
            aria-selected={tab === key}
            className={tab === key ? "on" : ""}
            onClick={() => go(key)}
          >
            {name}
          </button>
        ))}
      </div>
      {tab === "numbers" ? (
        <Numbers can={false} part />
      ) : tab === "phones" ? (
        <Phones manage={false} part />
      ) : tab === "messages" ? (
        <Messages tenant={id} />
      ) : tab === "problems" ? (
        <Problems tenant={id} />
      ) : (
        <Reports tenant={id} />
      )}
      {suspend && (
        <Dialog title={`Suspend ${t.name}?`} close={() => ask(false)}>
          <p>
            Its people cannot sign in and its phones stop sending until you
            enable it again. Nothing is deleted.
          </p>
          <Button kind="danger" className="wide" onClick={() => turn(false)}>
            Suspend
          </Button>
        </Dialog>
      )}
    </>
  );
}

export function Messages({ tenant }: { tenant?: number }) {
  const [page, move] = useState(1);
  const [find, search] = useState("");
  const { data, error } = useLive<{
    data: { id: number; body: string; tenant: string; tenant_id: number }[];
    last_page: number;
  }>(
    `/console/owner/messages?page=${page}&find=${encodeURIComponent(find)}${tenant ? "&tenant=" + tenant : ""}`,
  );
  return (
    <>
      {!tenant && <h1 className="top">Saved messages</h1>}
      <input
        type="search"
        className="find"
        placeholder="Find words in a message"
        aria-label="Find words in a message"
        value={find}
        onChange={(e) => {
          search(e.target.value);
          move(1);
        }}
      />
      {!data ? (
        <Loading error={error} />
      ) : (
        <ul className="list">
          {data.data.map((m) => (
            <li key={m.id}>
              <span className="grow">
                {!tenant && (
                  <a href={"#/t/" + m.tenant_id}>
                    <b>{m.tenant}</b>
                  </a>
                )}
                <span className="saved">{m.body}</span>
              </span>
              <Button
                kind="quiet"
                onClick={() =>
                  navigator.clipboard
                    .writeText(m.body)
                    .then(() => toast("Copied"), complain)
                }
              >
                Copy
              </Button>
            </li>
          ))}
          {!data.data.length && (
            <li className="muted">
              {find ? "No message with these words." : "No saved messages yet."}
            </li>
          )}
        </ul>
      )}
      {data && <Pager page={page} last={data.last_page} move={move} />}
    </>
  );
}

export function Problems({ tenant }: { tenant?: number }) {
  const { data, error } = useLive<{
    problems: {
      tenant_id: number;
      tenant: string;
      level: "bad" | "warn";
      text: string;
      help: string;
      send: number | null;
    }[];
  }>("/console/owner/problems" + (tenant ? "?tenant=" + tenant : ""), 20);
  return (
    <>
      {!tenant && <h1 className="top">Problems</h1>}
      {!data ? (
        <Loading error={error} />
      ) : !data.problems.length ? (
        <p className="notice good">Everything is working.</p>
      ) : (
        <ul className="list">
          {data.problems.map((p, i) => (
            <li key={i}>
              <span className={"lamp " + p.level} aria-hidden />
              <span className="grow">
                {!tenant && (
                  <a href={`#/t/${p.tenant_id}/problems`}>
                    <b>{p.tenant}</b>
                  </a>
                )}{" "}
                {p.text}
                <small className="muted">{p.help}</small>
              </span>
              {p.send ? (
                <a href={`#/t/${p.tenant_id}/reports/${p.send}`}>Report</a>
              ) : null}
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

/** The one password a business must know to register itself. */
export function Registration() {
  const { data, error, load } = useLive<{ password: string | null }>(
    "/console/registration",
  );
  const [change, open] = useState(false);
  if (!data) return <Loading error={error} />;
  const save = async (password: string | null) => {
    await request("/console/registration", { password });
    toast(password ? "Registration password saved" : "Registration closed");
    open(false);
    load();
  };
  return (
    <section>
      <h2>Registration</h2>
      {data.password ? (
        <p>
          Businesses register themselves on the sign-in page. They need this
          password:
          <span className="code">{data.password}</span>
        </p>
      ) : (
        <p>Registration is closed. Only you can add tenants.</p>
      )}
      <div className="row">
        <Button onClick={() => open(true)}>
          {data.password ? "Change password" : "Open registration"}
        </Button>
        {data.password && (
          <Button kind="danger" onClick={() => save(null)}>
            Close registration
          </Button>
        )}
      </div>
      {change && (
        <Dialog title="Registration password" close={() => open(false)}>
          <Form action="Save" submit={(d) => save(d.password)}>
            <label className="field">
              New registration password
              <input
                name="password"
                minLength={6}
                maxLength={100}
                required
                autoFocus
                autoComplete="off"
              />
              <small className="muted">
                Tenants that already registered are not affected.
              </small>
            </label>
          </Form>
        </Dialog>
      )}
    </section>
  );
}
