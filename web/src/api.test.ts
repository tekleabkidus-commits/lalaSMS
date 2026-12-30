import { expect, test } from "vitest";
import { duration, local, parts } from "./api";

test("counts SMS parts for English and Amharic", () => {
  expect(parts("a".repeat(160)).count).toBe(1);
  expect(parts("a".repeat(161)).count).toBe(2);
  expect(parts("ሰ".repeat(70)).count).toBe(1);
  expect(parts("ሰ".repeat(71)).count).toBe(2);
  expect(parts("€".repeat(81)).count).toBe(2);
});
test("shows local numbers and times", () => {
  expect(local("+251911223344")).toBe("0911 22 33 44");
  expect(local("+14155550100")).toBe("+14155550100");
  expect(duration(0.2)).toBe("about a minute");
  expect(duration(300)).toBe("about 5 hours");
});
