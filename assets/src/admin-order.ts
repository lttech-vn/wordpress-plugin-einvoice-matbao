// Order screen: shows the invoice request fields that match the ticked box and chosen type.
// Without this script every field stays visible (server render hides nothing). Listeners are
// delegated from `document` so a re-rendered order screen keeps working.

import { visibleRows } from "./admin-order-rules";

const FORM = ".einv-buyer-request-form";

/** Applies the visibility rules to one form. */
function render(form: HTMLElement): void {
	const requested = form.querySelector<HTMLInputElement>('[name="einv_request_invoice"]')?.checked ?? false;
	const type = form.querySelector<HTMLInputElement>('[name="einv_buyer_type"]:checked')?.value ?? "";
	const rows = visibleRows(requested, type);
	form.querySelectorAll<HTMLElement>("[data-einv-fields]").forEach((part) => {
		part.hidden = !rows.fields;
	});
	form.querySelectorAll<HTMLElement>("[data-einv-only]").forEach((row) => {
		row.hidden = !(row.dataset.einvOnly === "business" ? rows.business : rows.individual);
	});
}

function onChange(event: Event): void {
	const target = event.target;
	if (!(target instanceof HTMLInputElement)) return;
	if (target.name !== "einv_request_invoice" && target.name !== "einv_buyer_type") return;
	const form = target.closest<HTMLElement>(FORM);
	if (form) render(form);
}

function renderAll(): void {
	document.querySelectorAll<HTMLElement>(FORM).forEach(render);
}

document.addEventListener("change", onChange);
if (document.readyState === "loading") {
	document.addEventListener("DOMContentLoaded", renderAll);
} else {
	renderAll();
}
