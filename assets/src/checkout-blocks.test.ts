import { beforeAll, describe, expect, test } from "bun:test";

// WooCommerce Blocks styles its checkbox and radio controls by fixed markup; anything else falls
// back to raw inputs (overlapping label, tiny radios). Render the component with stub globals and
// check the markup matches what the WooCommerce stylesheet targets.

interface Node {
	type: string;
	props: Record<string, any>;
	children: unknown[];
}

const h = (type: string, props: Record<string, any> | null, ...children: unknown[]): Node => ({ type, props: props ?? {}, children: children.flat() });
let component: (props: unknown) => Node;

beforeAll(async () => {
	(globalThis as any).window = {
		wp: {
			// The ticked state shows the buyer-type radios.
			element: { createElement: h, useState: (initial: unknown) => [initial === false ? true : initial, () => {}], useEffect: () => {} },
			i18n: { __: (text: string) => text },
			data: { useSelect: () => ({}), useDispatch: () => ({ setValidationErrors: () => {}, clearValidationError: () => {} }) },
		},
		wc: {
			wcSettings: { getSetting: () => ({ messages: {}, encryptionAvailable: true }) },
			blocksCheckout: { registerCheckoutBlock: ({ component: c }: { component: typeof component }) => (component = c) },
		},
	};
	await import("./checkout-blocks");
});

const nodes = (root: unknown): Node[] =>
	root && typeof root === "object" && "type" in root ? [root as Node, ...(root as Node).children.flatMap(nodes)] : [];
const classes = (node: Node | undefined): string[] => String(node?.props.className ?? "").split(" ");
const parentOf = (root: Node, child: Node): Node | undefined => nodes(root).find((n) => n.children.includes(child));

describe("invoice request block markup", () => {
	test("request checkbox uses the WooCommerce checkbox control structure", () => {
		const root = component({ checkoutExtensionData: { setExtensionData: () => {} } });
		const input = nodes(root).find((n) => n.type === "input" && n.props.type === "checkbox")!;
		const label = parentOf(root, input)!;
		expect(classes(input)).toContain("wc-block-components-checkbox__input");
		expect(label.type).toBe("label");
		expect(classes(parentOf(root, label))).toContain("wc-block-components-checkbox");
		expect(label.children.some((n) => (n as Node).type === "svg" && classes(n as Node).includes("wc-block-components-checkbox__mark"))).toBe(true);
	});

	test("buyer-type radios use the WooCommerce radio control structure", () => {
		const root = component({ checkoutExtensionData: { setExtensionData: () => {} } });
		const radios = nodes(root).filter((n) => n.type === "input" && n.props.type === "radio");
		expect(radios).toHaveLength(2);
		for (const radio of radios) {
			const option = parentOf(root, radio)!;
			expect(classes(radio)).toContain("wc-block-components-radio-control__input");
			expect(classes(option)).toContain("wc-block-components-radio-control__option");
			expect(classes(parentOf(root, option))).toContain("wc-block-components-radio-control");
			expect(nodes(option).some((n) => classes(n).includes("wc-block-components-radio-control__label"))).toBe(true);
		}
	});
});
