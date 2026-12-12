import { test, describe, beforeEach } from "@e2e-dev/web";
import { expect } from "e2e";
import { PAGES, fake, lines, resetWorld, seam, signInAs, waitForStatus } from "./support.ts";

// Staff edit the invoice request in the Billing column of the order screen (HPOS). A Shop Manager creates and
// corrects a business request before the order completes; the invoice carries the corrected tax code. Invalid
// input is reported after the save; a stored citizen ID only ever shows as its mask; a walk-in order still saves
// after the billing editor was opened. All buyer data is synthetic.
//
// Opening the billing editor (the pencil `a.edit_address`) and the exact save (`button.save_order`) reuse the
// pattern of order-changes.army.ts: WooCommerce's address editor is a hidden panel with many identical controls.

const BUSINESS = { name: "Công ty E2E", tax_code: "0312345678" };
const CORRECTED_TAX_CODE = "0319999999";
const STORED_ID_NUMBER = "000000001234"; // made-up; only its mask may reach the page

const summary = (browser: any) => browser.locator(".einv-buyer-request-summary");
const openBillingEditor = (browser: any) => browser.locator("a.edit_address").first().tap();
const saveOrder = (browser: any) => browser.locator("button.save_order, input.save_order").first().tap();

/** A pending (not yet completed) order of the seeded service product; returns its ID. */
async function pendingOrder(ctx: { app: any }, extra: Record<string, unknown> = {}): Promise<number> {
	const order = await seam(ctx, "/order", { ...lines("E2E-SVC"), ...extra });
	return Number(order.id);
}

describe("staff edit the invoice request on the order screen", { serial: false, agent: "admin" }, () => {
	beforeEach(async (ctx) => {
		await resetWorld(ctx);
		await signInAs(ctx, "shop_manager");
	});

	test("a shop manager creates a business request, corrects the tax code and the invoice carries it", async ({ app, agent, screen, browser }) => {
		const orderId = await pendingOrder({ app });
		await app.open(PAGES.order(orderId));
		await expect(summary(browser)).toContainText("Không yêu cầu xuất hóa đơn");
		// The form sits in core's hidden editor panel until the pencil is clicked.
		await expect(screen.getByLabel("Yêu cầu xuất hóa đơn")).not.toBeVisible();

		await openBillingEditor(browser);
		await expect(screen.getByLabel("Yêu cầu xuất hóa đơn")).toBeVisible();
		await expect(summary(browser)).not.toBeVisible();
		// The field toggle hides the type rows while nothing is requested.
		await expect(screen.getByLabel("Tên doanh nghiệp")).not.toBeVisible();

		await agent.act(
			"In the Billing column of this order: 1) tick the checkbox 'Yêu cầu xuất hóa đơn', 2) choose 'Doanh nghiệp', 3) type {name} into 'Tên doanh nghiệp', 4) type {tax_code} into 'Mã số thuế', 5) click the 'Update' button of the order. Stop once the page has reloaded with the order updated.",
			{ params: BUSINESS },
		);
		await expect(summary(browser)).toContainText(`MST: ${BUSINESS.tax_code}`);
		await expect(summary(browser)).toContainText(BUSINESS.name);

		await openBillingEditor(browser);
		await expect(screen.getByLabel("Mã số thuế")).toHaveValue(BUSINESS.tax_code);
		await agent.act(
			"In the Billing column of this order: replace the value of 'Mã số thuế' with {tax_code}, then click the 'Update' button of the order. Stop once the page has reloaded with the order updated.",
			{ params: { tax_code: CORRECTED_TAX_CODE } },
		);
		await expect(summary(browser)).toContainText(`MST: ${CORRECTED_TAX_CODE}`);

		await seam({ app }, `/status/${orderId}`, { status: "completed" });
		await waitForStatus({ app }, orderId, "draft_created");
		const body = (await fake("requests?endpoint=create-invoice"))[0].body[0];
		expect(body.NMua_MST).toBe(CORRECTED_TAX_CODE);
		expect(body.NMua_Ten).toBe(BUSINESS.name);
	});

	test("an invalid tax code is reported after the save and the request is not stored", async ({ app, agent, screen, browser }) => {
		const orderId = await pendingOrder({ app });
		await app.open(PAGES.order(orderId));
		await openBillingEditor(browser);
		await expect(screen.getByLabel("Yêu cầu xuất hóa đơn")).toBeVisible();

		await agent.act(
			"In the Billing column of this order: 1) tick the checkbox 'Yêu cầu xuất hóa đơn', 2) choose 'Doanh nghiệp', 3) type {name} into 'Tên doanh nghiệp', 4) type {tax_code} into 'Mã số thuế', 5) click the 'Update' button of the order. Stop once the page has reloaded; an error notice is the expected outcome.",
			{ params: { name: BUSINESS.name, tax_code: "12" } },
		);
		await expect(screen.getByText("Chưa lưu thông tin xuất hóa đơn:", { exact: false }).first()).toBeVisible();
		await expect(screen.getByText("Mã số thuế phải gồm 10 hoặc 13 chữ số", { exact: false }).first()).toBeVisible();
		await expect(summary(browser)).toContainText("Không yêu cầu xuất hóa đơn");
	});

	test("a stored citizen ID shows only as its mask and a blank field keeps it", async ({ app, screen, browser }) => {
		const orderId = await pendingOrder({ app }, { request: { type: "individual", id_number: STORED_ID_NUMBER } });
		await app.open(PAGES.order(orderId));
		await expect(summary(browser)).toContainText("CCCD: ********1234");

		await openBillingEditor(browser);
		await expect(screen.getByText("CCCD đã lưu: ********1234", { exact: false }).first()).toBeVisible();
		await expect(screen.getByLabel("Số CCCD")).toHaveValue("");
		expect(await browser.evaluate(() => document.documentElement.outerHTML.includes("000000001234"))).toBe(false);

		// Saving with the ID field blank keeps the stored request.
		await saveOrder(browser);
		await expect(summary(browser)).toContainText("CCCD: ********1234");
		await expect(browser.locator("#message")).toBeVisible();
	});

	test("a walk-in order saves after the billing editor was opened", async ({ app, browser }) => {
		const orderId = await pendingOrder({ app });
		await app.open(PAGES.order(orderId));
		await openBillingEditor(browser);
		// Core billing inputs still show next to the request block.
		await expect(browser.locator("#_billing_first_name")).toBeVisible();
		await expect(browser.locator("#_billing_first_name")).toHaveValue("Nguyễn");

		await saveOrder(browser);
		await expect(browser.locator("#message")).toBeVisible();
		await expect(summary(browser)).toContainText("Không yêu cầu xuất hóa đơn");
		await expect(browser.locator(".order_data_column:has(.einv-buyer-request-summary) div.address").first()).toContainText("Nguyễn");
	});
});
