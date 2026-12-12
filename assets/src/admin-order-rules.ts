// Order screen invoice request: which parts of the form show. Pure, no DOM access.

export interface VisibleRows {
	fields: boolean;
	business: boolean;
	individual: boolean;
}

/** Rows to show for the ticked request box and the chosen buyer type. */
export function visibleRows(requested: boolean, type: string): VisibleRows {
	return {
		fields: requested,
		business: requested && type === "business",
		individual: requested && type === "individual",
	};
}
