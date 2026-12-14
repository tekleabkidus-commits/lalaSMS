import { useState, useEffect, useRef, type FormEvent } from "react";
import { MessageSquareText, X, ArrowRight, LockKeyhole } from "lucide-react";
import { label, request, type Row, type User } from "./api";
import { type Dialog, help } from "./pages";
export function Brand() {
  return (
    <div className="brand">
      <i>
        <MessageSquareText size={22} />
      </i>
      LalaSMS
    </div>
  );
}
export function Login({ reload }: { reload: () => void }) {
  const query = new URLSearchParams(location.search);
  const [mode, set] = useState(query.has("token") ? "reset" : "login");
  const [error, show] = useState(""),
    [busy, wait] = useState(false);
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    wait(true);
    show("");
    const d: Row = Object.fromEntries(new FormData(e.currentTarget));
    try {
      if (mode === "reset") {
        d.password_confirmation = d.password;
        d.token = query.get("token");
      }
      await request("/" + mode, d);
      if (mode === "login") reload();
      else {
        show(
          mode === "reset"
            ? "Password updated. Sign in below."
            : "If registered, you will receive a reset link.",
        );
        history.replaceState({}, "", "/");
        set("login");
      }
    } catch (err) {
      show((err as Error).message);
    } finally {
      wait(false);
    }
  }
  return (
    <main className="auth">
      <section className="welcome">
        <Brand />
        <div>
          <span className="eyebrow">Messaging console</span>
          <h1>
            Stay in touch.
            <br />
            Stay in control.
          </h1>
          <p>
            Manage campaigns, consent and gateway activity across your
            organization.
          </p>
        </div>
        <div className="signal" aria-hidden>
          {Array.from({ length: 40 }, (_, i) => (
            <b
              key={i}
              style={{
                height:
                  18 +
                  Math.abs(Math.sin(i * 0.27)) *
                    Math.abs(Math.cos(0.13 * i)) *
                    88 +
                  "%",
              }}
            />
          ))}
        </div>
      </section>
      <section className="login">
        <form onSubmit={submit}>
          <Brand />
          <h1>
            {mode === "login"
              ? "Welcome back"
              : mode === "forgot"
                ? "Reset password"
                : "New password"}
          </h1>
          <p>
            {mode === "login"
              ? "Sign in to your LalaSMS workspace."
              : "Use the email linked to your account."}
          </p>
          <label>
            Email address
            <input
              required
              name="email"
              type="email"
              autoComplete="username"
              defaultValue={query.get("email") || ""}
            />
          </label>
          {mode !== "forgot" && (
            <label>
              Password
              <input
                required
                name="password"
                type="password"
                autoComplete={
                  mode === "login" ? "current-password" : "new-password"
                }
              />
            </label>
          )}
          {mode === "login" && (
            <label>
              Authenticator code (if enabled)
              <input
                inputMode="numeric"
                autoComplete="one-time-code"
                name="otp"
              />
            </label>
          )}
          {error && <p role="alert">{error}</p>}
          <button disabled={busy} className="primary">
            {mode === "login"
              ? "Sign in"
              : mode === "forgot"
                ? "Email reset link"
                : "Save password"}
            <ArrowRight size={18} />
          </button>
          <button
            type="button"
            onClick={() => {
              set(mode === "login" ? "forgot" : "login");
              show("");
            }}
          >
            {mode === "login" ? "Forgot password?" : "Return to sign in"}
          </button>
          <small>
            <LockKeyhole size={14} /> Simulation environment · SMS disabled
          </small>
        </form>
      </section>
    </main>
  );
}
export function Editor({
  dialog: d,
  close,
  user,
  refresh,
}: {
  dialog: Dialog;
  close: () => void;
  user: User;
  refresh: () => void;
}) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    ref.current?.showModal();
  }, []);
  const [error, show] = useState(""),
    [busy, wait] = useState(false),
    [result, done] = useState(""),
    [preview, setPreview] = useState("");
  const fields = d.fields?.split(" ") || [];
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    wait(true);
    show("");
    const f = new FormData(e.currentTarget);
    const obj: Row = { ...Object.fromEntries(f), ...d.fixed };
    if (d.path === "assignments") obj.active = d.fixed?.active ?? true;
    if (d.path === "adjust") obj.key = d.key;
    if ("phones" in obj) {
      if (obj.phones)
        obj.phones = obj.phones
          .split(/[,\n]+/)
          .map((s: string) => s.trim())
          .filter(Boolean);
      else delete obj.phones;
    }
    if (obj.scheduled_at)
      obj.scheduled_at = new Date(obj.scheduled_at).toISOString();
    if (fields.includes("shared")) obj.shared = f.has("shared");
    if (fields.includes("abilities")) obj.abilities = f.getAll("abilities");
    try {
      const data = await request(
        "/console/" + d.path,
        f.has("file") ? f : obj,
        d.key,
      );
      refresh();
      if (data.code || data.credential)
        done(
          (data.code
            ? "Activation code · expires in 10 minutes"
            : "Credential · save it now") +
            "\n" +
            (data.code || data.credential),
        );
      else if (data.invalid_rows)
        done(
          "Added " +
            data.added +
            " · Duplicates " +
            data.duplicates +
            "\nInvalid rows: " +
            (data.invalid_rows.join(", ") || "None"),
        );
      else close();
    } catch (err) {
      show((err as Error).message);
    } finally {
      wait(false);
    }
  }
  return (
    <dialog ref={ref} onCancel={close}>
      <form onSubmit={submit}>
        <div className="flex justify-between items-center">
          <h2>{d.title}</h2>
          <button aria-label="Close" type="button" onClick={close}>
            <X />
          </button>
        </div>
        {result ? (
          <pre>{result}</pre>
        ) : (
          <>
            {!fields.length && (
              <p>Confirm this action for {d.path.replaceAll("/", " #")}?</p>
            )}
            {fields.map((field) => {
              const name = field.replace("?", ""),
                required = name === field;
              const type = ["file", "password", "email"].includes(name)
                ? name
                : name === "scheduled_at"
                  ? "datetime-local"
                  : name === "shared"
                    ? "checkbox"
                    : /(_id|amount|limit|segments|price|days|minute)$/.test(
                          name,
                        )
                      ? "number"
                      : "text";
              const options =
                name === "role"
                  ? Object.keys(user.roles).filter((x) => x !== "owner")
                  : name === "state"
                    ? [
                        "sent",
                        "delivered",
                        "unconfirmed",
                        "temporarily_failed",
                        "permanently_failed",
                      ]
                    : null;
              if (name === "abilities")
                return (
                  <fieldset key={name}>
                    <legend>Permissions</legend>
                    {(d.path === "tokens"
                      ? ["campaigns", "reports", "billing"]
                      : user.abilities
                    ).map((a) => (
                      <label className="check" key={a}>
                        <input type="checkbox" name={name} value={a} />
                        {label(a)}
                      </label>
                    ))}
                  </fieldset>
                );
              return (
                <label key={name}>
                  {label(name)}
                  {!required ? " (optional)" : ""}
                  {options ? (
                    <select name={name} required>
                      {options.map((x) => (
                        <option key={x} value={x}>
                          {label(x)}
                        </option>
                      ))}
                    </select>
                  ) : ["body", "phones"].includes(name) ? (
                    <textarea
                      name={name}
                      required={required}
                      onBlur={async (e) => {
                        if (name === "body" && e.target.value) {
                          try {
                            const report = await request("/console/preview", {
                              body: e.target.value,
                            });
                            setPreview(
                              report.encoding +
                                " · " +
                                report.segments +
                                " segment(s) before personalization",
                            );
                          } catch {
                            setPreview("");
                          }
                        }
                      }}
                    />
                  ) : (
                    <input
                      name={name}
                      type={type}
                      required={required && type !== "checkbox"}
                      accept={type === "file" ? ".csv,.xlsx" : undefined}
                    />
                  )}
                  {help[name] && <small>{help[name]}</small>}
                  {name === "body" && preview && <strong>{preview}</strong>}
                </label>
              );
            })}
            {error && <p role="alert">{error}</p>}
            <div className="flex gap-2 justify-end">
              <button type="button" onClick={close}>
                Cancel
              </button>
              <button className="primary" disabled={busy}>
                {fields.length ? "Save" : "Confirm"}
              </button>
            </div>
          </>
        )}
      </form>
    </dialog>
  );
}
