import { test, describe, beforeEach } from "@e2e-dev/web";
import { expect } from "e2e";
import { PAGES, completedOrder, errorNotice, fake, okNotice, openOnlyInvoice, resetWorld, script, seam, signInAdmin, waitForStatus } from "./support.ts";

// Error monitoring card on the notifications tab: the DSN points at the fake sink (POST /api/3/envelope/ on the fake Mat Bao server), so the
// test event really leaves WordPress and the test reads it back from the fake. Exact steps only: the outcome is the
// event ID in the notice and the envelope the sink recorded, not a flow an agent should improvise.

const SINK_DSN = "http://e2ekey@127.0.0.1:8099/3";

/** Every JSON line of every envelope the sink logged (`body.envelope` is itself a JSON-lines string). */
function envelopeItems(requests: { body: { envelope: string } }[]): any[] {
	return requests.flatMap((request) =>
		request.body.envelope
			.split("\n")
			.filter((line) => line.trim() !== "")
			.map((line) => {
				try {
					return JSON.parse(line);
				} catch {
					return {};
				}
			}),
	);
}

describe("monitoring card", { serial: false, agent: "admin" }, () => {
	beforeEach(async (ctx) => {
		await resetWorld(ctx);
		await signInAdmin(ctx);
		await ctx.app.open(PAGES.notifications);
	});

	test("shows the form without a stored DSN", async ({ screen }) => {
		await expect(screen.getByRole("heading", "Giám sát lỗi (Sentry)")).toBeVisible();
		await expect(screen.getByRole("button", "Gửi event thử")).toBeVisible();
	});

	test("keeps the request path sample rate saved from the form", async ({ screen, app }) => {
		await screen.getByLabel("Tỉ lệ lấy mẫu checkout/lưu đơn").fill("0.3");
		await screen.getByRole("button", "Lưu cấu hình").tap();
		await expect(okNotice(screen)).toContainText("Đã lưu cấu hình giám sát lỗi.");

		await app.open(PAGES.notifications);
		await expect(screen.getByLabel("Tỉ lệ lấy mẫu checkout/lưu đơn")).toHaveValue("0.3");
	});

	test("shows the request path rate from wp-config as read only", async ({ screen, app }) => {
		await seam({ app }, "/monitoring/constants", { constants: { EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE: 0.5 } });
		await app.open(PAGES.notifications);
		await expect(screen.getByLabel("Tỉ lệ lấy mẫu checkout/lưu đơn")).toHaveValue("0.5");
		await expect(screen.getByText("Đặt trong wp-config", { exact: false })).toBeVisible();
	});

	test("refuses a test event while monitoring is off", async ({ screen }) => {
		await screen.getByRole("button", "Gửi event thử").tap();
		await expect(errorNotice(screen)).toContainText("Cần bật giám sát và nhập DSN hợp lệ");
		expect(await fake("requests?endpoint=sentry-envelope")).toHaveLength(0);
	});

	test("saves the DSN, never renders it back and sends a test event to the sink", async ({ screen, app }) => {
		await screen.getByLabel("DSN").fill(SINK_DSN);
		await screen.getByLabel("Bật gửi lỗi, hiệu năng và log lên máy chủ Sentry").tap();
		await screen.getByRole("button", "Lưu cấu hình").tap();
		await expect(okNotice(screen)).toContainText("Đã lưu cấu hình giám sát lỗi.");

		await app.open(PAGES.notifications);
		await expect(screen.getByText("127.0.0.1 · project 3", { exact: false })).toBeVisible();
		await expect(screen.getByText("e2ekey", { exact: false })).toHaveCount(0);

		await screen.getByRole("button", "Gửi event thử").tap();
		await expect(okNotice(screen)).toContainText("Đã gửi event thử (ID:");
		const received = await fake("requests?endpoint=sentry-envelope");
		expect(received.length).toBeGreaterThan(0);
		expect(JSON.stringify(received)).toContain("einvoice-matbao test event");
	});

	test("reports a failed status check to the sink", async ({ screen, app }) => {
		// An invoice that is not draft_created, so the check reaches Mat Bao's lookup instead of the sync service.
		await script("create-invoice", Array.from({ length: 8 }, () => ({ http: 503 })));
		const orderId = await completedOrder({ app });
		await waitForStatus({ app }, orderId, "needs_attention", true);

		await app.open(PAGES.notifications);
		await screen.getByLabel("DSN").fill(SINK_DSN);
		await screen.getByLabel("Bật gửi lỗi, hiệu năng và log lên máy chủ Sentry").tap();
		await screen.getByRole("button", "Lưu cấu hình").tap();
		await expect(okNotice(screen)).toContainText("Đã lưu cấu hình giám sát lỗi.");
		await fake("reset", {}); // forgets the create-invoice script and the envelopes sent so far
		await script("invoice-detail-batch", [{ http: 503 }]);

		await app.open(PAGES.invoices);
		await openOnlyInvoice(screen);
		await screen.getByRole("button", "Kiểm tra trạng thái").tap();
		await expect(errorNotice(screen)).toContainText("Không tra cứu được trạng thái trên Mắt Bão.");
		const warning = envelopeItems(await fake("requests?endpoint=sentry-envelope")).find((item) => item.level === "warning");
		expect(warning?.tags?.route).toBe("invoices.check_status");
		expect(warning?.tags?.component).toBe("admin");
		expect((await seam({ app }, `/invoice/${orderId}`)).invoice.status).toBe("needs_attention");
	});
});
