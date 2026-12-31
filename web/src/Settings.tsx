import { useState } from "react";
import { Plus } from "lucide-react";
import { request, type Me } from "./api";
import { Button, complain, Dialog, Form, Loading, toast, useLive } from "./ui";
import { Registration } from "./Owner";

const roles: Record<string, string> = {
  owner: "Owner",
  administrator: "Administrator",
  sender: "Can send",
  viewer: "Can only look",
};
const hour = (n: number) => String(n).padStart(2, "0") + ":00";

function People({ me }: { me: Me }) {
  const { data, error, load } = useLive<{
    people: {
      id: number;
      name: string;
      email: string;
      role: string;
      active: boolean;
    }[];
  }>("/console/people");
  const [add, open] = useState(false);
  return (
    <section>
      <div className="row between">
        <h2>People</h2>
        <Button onClick={() => open(true)}>
          <Plus size={17} /> Add person
        </Button>
      </div>
      {!data ? (
        <Loading error={error} />
      ) : (
        <ul className="list">
          {data.people.map((p) => (
            <li key={p.id}>
              <span className="grow">
                <b>{p.name}</b>
                <small className="muted">
                  {p.email}, {p.active ? roles[p.role] : "turned off"}
                </small>
              </span>
              {p.role !== "owner" && p.id !== me.id && (
                <Button
                  kind="quiet"
                  onClick={() =>
                    request("/console/people/" + p.id, {
                      active: !p.active,
                    }).then(load)
                  }
                >
                  {p.active ? "Turn off" : "Turn on"}
                </Button>
              )}
            </li>
          ))}
        </ul>
      )}
      {add && (
        <Dialog title="Add person" close={() => open(false)}>
          <Form
            action="Add person"
            submit={async (d) => {
              await request("/console/people", d);
              open(false);
              load();
            }}
          >
            <label className="field">
              Name
              <input name="name" required maxLength={100} autoFocus />
            </label>
            <label className="field">
              Email
              <input name="email" type="email" required />
            </label>
            <label className="field">
              Password
              <input
                name="password"
                type="password"
                minLength={10}
                required
                autoComplete="new-password"
              />
              <small className="muted">At least 10 characters</small>
            </label>
            <label className="field">
              Access
              <select name="role" defaultValue="sender">
                <option value="sender">Can send SMS and edit groups</option>
                <option value="administrator">
                  Everything, including phones
                </option>
                <option value="viewer">Can only look</option>
              </select>
            </label>
          </Form>
        </Dialog>
      )}
    </section>
  );
}

function Quiet({ me, reload }: { me: Me; reload: () => void }) {
  const on = me.quiet_start != null;
  const [from, setFrom] = useState(me.quiet_start ?? 22);
  const [to, setTo] = useState(me.quiet_end ?? 7);
  const save = async (next: boolean, a = from, b = to) => {
    await request("/console/quiet", { on: next, from: a, to: b });
    reload();
  };
  const pick = (label: string, value: number, set: (n: number) => void) => (
    <select
      aria-label={label}
      value={value}
      onChange={(e) => {
        const n = Number(e.target.value);
        set(n);
        save(true, label === "From" ? n : from, label === "To" ? n : to).catch(
          complain,
        );
      }}
    >
      {Array.from({ length: 24 }, (_, i) => (
        <option key={i} value={i}>
          {hour(i)}
        </option>
      ))}
    </select>
  );
  return (
    <section>
      <h2>Night sending</h2>
      <div className="pills">
        <button
          className={on ? "" : "on"}
          aria-pressed={!on}
          onClick={() => save(false).catch(complain)}
        >
          Send day and night
        </button>
        <button
          className={on ? "on" : ""}
          aria-pressed={on}
          onClick={() => save(true).catch(complain)}
        >
          Stop at night
        </button>
      </div>
      {on && (
        <p className="row">
          No SMS from {pick("From", from, setFrom)} to {pick("To", to, setTo)}
        </p>
      )}
      <p className="muted">
        When the night ends, waiting messages continue by themselves.
      </p>
    </section>
  );
}

function Account({ me, reload }: { me: Me; reload: () => void }) {
  const [open, set] = useState<"password" | "steps">();
  const [secret, setSecret] = useState("");
  return (
    <section>
      <h2>Your sign-in</h2>
      <p className="muted">{me.email}</p>
      <div className="row">
        <Button onClick={() => set("password")}>Change password</Button>
        <Button onClick={() => set("steps")}>
          {me.mfa ? "Turn off two-step sign-in" : "Turn on two-step sign-in"}
        </Button>
      </div>
      {open === "password" && (
        <Dialog title="Change password" close={() => set(undefined)}>
          <Form
            action="Change password"
            submit={async (d) => {
              await request("/console/password", d);
              toast("Password changed");
              set(undefined);
            }}
          >
            <label className="field">
              Current password
              <input
                name="current"
                type="password"
                required
                autoComplete="current-password"
              />
            </label>
            <label className="field">
              New password
              <input
                name="password"
                type="password"
                minLength={10}
                required
                autoComplete="new-password"
              />
              <small className="muted">At least 10 characters</small>
            </label>
          </Form>
        </Dialog>
      )}
      {open === "steps" && (
        <Dialog
          title="Two-step sign-in"
          close={() => {
            set(undefined);
            setSecret("");
          }}
        >
          {secret && (
            <p>
              Add this key to an authenticator app, then enter the 6-digit code.
              <span className="code">{secret}</span>
            </p>
          )}
          <Form
            action={me.mfa ? "Turn off" : secret ? "Turn on" : "Continue"}
            submit={async (d) => {
              const r = await request("/console/security", d);
              if (r.credential) return setSecret(r.credential);
              set(undefined);
              setSecret("");
              reload();
            }}
          >
            <label className="field">
              Your password
              <input
                name="password"
                type="password"
                required
                autoComplete="current-password"
              />
            </label>
            {(secret || me.mfa) && (
              <label className="field">
                6-digit code
                <input
                  name="otp"
                  inputMode="numeric"
                  pattern="\d{6}"
                  required
                  autoComplete="one-time-code"
                />
              </label>
            )}
          </Form>
        </Dialog>
      )}
    </section>
  );
}

export function Settings({
  me,
  reload,
  leave,
}: {
  me: Me;
  reload: () => void;
  leave: () => void;
}) {
  const manage = me.abilities.includes("manage");
  return (
    <>
      <h1>Settings</h1>
      {me.abilities.includes("tenants") && <Registration />}
      {manage && <Quiet me={me} reload={reload} />}
      {manage && <People me={me} />}
      {!me.visiting && <Account me={me} reload={reload} />}
      <section>
        <Button onClick={() => request("/logout", {}).then(leave)}>
          Sign out
        </Button>
      </section>
    </>
  );
}
