import { useEffect, useState } from "react";
import { createRoot } from "react-dom/client";
import {
  Building2,
  ChartNoAxesColumn,
  House,
  MessageSquareText,
  Send as SendIcon,
  Settings2,
  Smartphone,
  TriangleAlert,
  UsersRound,
} from "lucide-react";
import "@fontsource-variable/plus-jakarta-sans";
import "@fontsource-variable/noto-sans-ethiopic";
import { lookAt, request, type Me } from "./api";
import { Button, Toaster } from "./ui";
import { Front } from "./Front";
import { Home } from "./Home";
import { SendPage } from "./Send";
import { Reports, SendDetail } from "./Reports";
import { GroupPage, Numbers } from "./Numbers";
import { Phones } from "./Phones";
import { Settings } from "./Settings";
import { leaveTenant, Messages, Problems, TenantPage, Tenants } from "./Owner";
import "./style.css";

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
      <Front
        hash={hash}
        done={() => {
          location.hash = "#/";
          reload();
        }}
      />
    );
  const platform = me.abilities.includes("tenants");
  const can = me.abilities.includes("send");
  const manage = me.abilities.includes("manage");
  const path = hash.replace(/^#\/?/, "").split("?")[0].split("/");
  // The platform owner's pages about one tenant start with t/ and its number.
  const tenant = platform && path[0] === "t" ? Number(path[1]) : undefined;
  if (tenant) path.splice(0, 2);
  lookAt(tenant);
  const [page = "", id] = path;
  const menu = platform
    ? ([
        ["", "Tenants", Building2],
        ["reports", "Reports", ChartNoAxesColumn],
        ["messages", "Messages", MessageSquareText],
        ["problems", "Problems", TriangleAlert],
      ] as const)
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
            location.hash = "#/";
            set(null);
          }}
        />
      );
    if (tenant && id && page === "numbers")
      return <GroupPage key={hash} id={id === "blocked" ? id : Number(id)} />;
    if (tenant && id && page === "reports")
      return <SendDetail key={hash} id={Number(id)} can={false} />;
    if (tenant)
      return (
        <TenantPage
          key={tenant}
          id={tenant}
          tab={page === "reports" ? "" : page}
        />
      );
    if (platform && page === "reports") return <Reports key="all" owner />;
    if (platform && page === "messages") return <Messages />;
    if (platform && page === "problems") return <Problems />;
    if (platform) return <Tenants />;
    if (page === "send" && can) return <SendPage key={hash} manage={manage} />;
    if (page === "numbers" && can)
      return id ? (
        <GroupPage key={id} id={id === "blocked" ? id : Number(id)} />
      ) : (
        <Numbers can />
      );
    if (page === "phones") return <Phones manage={manage} />;
    if (page === "reports")
      return id ? (
        <SendDetail key={id} id={Number(id)} can={can} />
      ) : (
        <Reports lists={can} />
      );
    return <Home can={can} manage={manage} />;
  };
  const here = tenant ? "" : page;
  const link = (key: string, name: string, Icon: typeof House) => (
    <a
      key={key}
      href={"#/" + key}
      className={here === key ? "on" : ""}
      aria-current={here === key ? "page" : undefined}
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
      <main>
        {me.visiting && (
          <div className="visiting" role="status">
            <span className="grow">
              You are in <b>{me.account}</b>
            </span>
            <Button onClick={leaveTenant}>Back to my account</Button>
          </div>
        )}
        {view()}
      </main>
      <Toaster />
    </div>
  );
}
createRoot(document.getElementById("root")!).render(<App />);
