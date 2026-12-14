import { expect, it } from "vitest";
import { csv } from "./api";
import { navigation } from "./pages";
it("escapes spreadsheet formulas and embedded quotes", () =>
  expect(csv([{ name: "=cmd", body: 'a"b' }])).toContain('"\'=cmd","a""b"'));
it("limits navigation by capability", () =>
  expect(
    navigation({
      name: "A",
      role: "analyst",
      tenant_id: 1,
      roles: {},
      abilities: ["overview", "reports"],
    }),
  ).toEqual([
    "overview",
    "campaigns",
    "messages",
    "receipts",
    "attempts",
    "segment_results",
    "usage",
    "notifications",
    "security",
  ]));
