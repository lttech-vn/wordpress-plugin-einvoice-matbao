import { describe, expect, test } from "bun:test";
import { visibleRows } from "./admin-order-rules";

describe("visibleRows", () => {
	test("hides everything when no invoice is requested", () => {
		expect(visibleRows(false, "business")).toEqual({ fields: false, business: false, individual: false });
	});

	test("shows only the type picker while no type is chosen", () => {
		expect(visibleRows(true, "")).toEqual({ fields: true, business: false, individual: false });
	});

	test("shows the rows of the chosen type only", () => {
		expect(visibleRows(true, "individual")).toEqual({ fields: true, business: false, individual: true });
		expect(visibleRows(true, "business")).toEqual({ fields: true, business: true, individual: false });
	});
});
