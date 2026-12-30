import { useEffect, useState } from "react";
import { createRoot } from "react-dom/client";
import {
  Building2,
  ChartNoAxesColumn,
  House,
  Send as SendIcon,
  Settings2,
  Smartphone,
  UsersRound,
} from "lucide-react";
import "@fontsource-variable/plus-jakarta-sans";
import "@fontsource-variable/noto-sans-ethiopic";
import { request, type Me } from "./api";
import { Form, go, Toaster } from "./ui";
import { Home } from "./Home";
import { SendPage } from "./Send";
import { Reports, SendDetail } from "./Reports";
import { GroupPage, Numbers } from "./Numbers";
import { Phones } from "./Phones";
import { Settings, Tenants } from "./Settings";
import "./style.css";

function Login({ done }: { done: () => void }) {
  const query = new URLSearchParams(location.search);
  const token = query.get("token");
  const [mode, set] = useState<"in" | "forgot" | "sent">("in");
  return (
    <main className="login">
      <img src="/lala.svg" alt="" width={56} height={56} />
      <h1>LalaSMS</h1>
      {token ? (
        <Form
          action="Set new password"
          submit={async (d) => {
            await request("/reset", {
              ...d,
              token,
              email: query.get("email"),
              password_confirmation: d.password,
            });
            location.href = "/";
          }}
        >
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
      ) : mode === "sent" ? (
        <p>If this email has an account, a reset link is on its way.</p>
      ) : mode === "forgot" ? (
        <Form
          action="Send reset link"
          submit={async (d) => {
            await request("/forgot", d);
            set("sent");
          }}
        >
          <label className="field">
            Email
            <input name="email" type="email" required autoComplete="username" />
          </label>
        </Form>
      ) : (
        <Form
          action="Sign in"
          submit={async (d) => {
            try {
              await request("/login", d);
            } catch (e) {
              throw /unauth|401/i.test((e as Error).message)
                ? Error("Wrong email, password or code.")
                : e;
            }
            done();
          }}
        >
          <label className="field">
            Email
            <input name="email" type="email" required autoComplete="username" />
          </label>
          <label className="field">
            Password
            <input
              name="password"
              type="password"
              required
              autoComplete="current-password"
            />
          </label>
          <details>
            <summary>I use two-step sign-in</summary>
            <label className="field">
              6-digit code
              <input
                name="otp"
                inputMode="numeric"
                autoComplete="one-time-code"
              />
            </label>
          </details>
        </Form>
      )}
      {!token && mode !== "sent" && (
        <button
          className="link"
          onClick={() => set(mode === "in" ? "forgot" : "in")}
        >
          {mode === "in" ? "Forgot password?" : "Back to sign in"}
        </button>
      )}
    </main>
  );
}

function App() {
  const [me, set] = useState<Me | null>();
  const [hash, move] = useState(location.hash);
  const reload = () => request<Me>("/console/me").then(set, () => set(null));
  useEffect(() => {
    reload();
    const changed = () => {
      move(location.hash);
      scrollTo(0, 0);
    };
    addEventListener("hashchange", changed);
    return () => removeEventListener("hashchange", changed);
  }, []);
  if (me === undefined) return <p className="login muted">Loading…</p>;
  if (!me)
    return (
      <Login
        done={() => {
          go("");
          reload();
        }}
      />
    );
  const platform = me.abilities.includes("tenants");
  const can = me.abilities.includes("send");
  const manage = me.abilities.includes("manage");
  const [page = "", id] = hash.replace(/^#\/?/, "").split("?")[0].split("/");
  const menu = platform
    ? ([["", "Tenants", Building2]] as const)
    : ([
        ["", "Home", House],
        ...(can
          ? ([
              ["send", "Send", SendIcon],
              ["numbers", "Numbers", UsersRound],
            ] as const)
          : []),
        ["phones", "Phones", Smartphone],
        ["reports", "Reports", ChartNoAxesColumn],
      ] as const);
  const view = () => {
    if (page === "settings")
      return (
        <Settings
          me={me}
          reload={reload}
          leave={() => {
            go("");
            set(null);
          }}
        />
      );
    if (platform) return <Tenants />;
    if (page === "send" && can) return <SendPage key={hash} manage={manage} />;
    if (page === "numbers" && can)
      return id ? (
        <GroupPage key={id} id={id === "blocked" ? id : Number(id)} />
      ) : (
        <Numbers />
      );
    if (page === "phones") return <Phones manage={manage} />;
    if (page === "reports")
      return id ? (
        <SendDetail key={id} id={Number(id)} can={can} />
      ) : (
        <Reports />
      );
    return <Home can={can} manage={manage} />;
  };
  const link = (key: string, name: string, Icon: typeof House) => (
    <a
      key={key}
      href={"#/" + key}
      className={page === key ? "on" : ""}
      aria-current={page === key ? "page" : undefined}
    >
      <Icon size={21} aria-hidden />
      <span>{name}</span>
    </a>
  );
  return (
    <div className="app">
      <nav aria-label="Main">
        <a className="brand" href="#/">
          <img src="/lala.svg" alt="" width={34} height={34} />
          <span>{me.account || "LalaSMS"}</span>
        </a>
        {menu.map(([key, name, Icon]) => link(key, name, Icon))}
        {link("settings", "Settings", Settings2)}
      </nav>
      <main>{view()}</main>
      <Toaster />
    </div>
  );
}
createRoot(document.getElementById("root")!).render(<App />);
