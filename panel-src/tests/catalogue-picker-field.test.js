import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const component = await componentOptions("CataloguePickerField");

function priceField(get) {
	const inputs = [];
	const dialogs = [];
	const field = {
		...component.methods,
		apiEndpoint: "/prices",
		catalogueReadable: true,
		queryParameter: "price",
		selected: { id: "price_saved", text: "Book (Hardcover)" },
		sourceInactive: false,
		value: "price_saved",
		$api: { get },
		$emit: (...args) => inputs.push(args),
		$panel: {
			dialog: {
				open: dialog => dialogs.push(dialog),
				close: () => dialogs.pop()
			}
		},
		$t: key => key
	};
	Object.assign(field, component.data.call(field));
	return { field, inputs, dialogs };
}

test("browsing and cancelling leave the saved Price summary intact", async () => {
	const { field, inputs, dialogs } = priceField();
	field.localCatalogue = { status: "ready", refreshedAt: 100 };
	field.open();
	const { on, props } = dialogs[0];
	const picker = await componentOptions("CataloguePickerDialog");
	const dialog = {
		...picker.methods,
		...picker.data.call(props),
		...props,
		$api: {
			get: async () => ({
				catalogue: { status: "ready", refreshedAt: 100 },
				data: [{ id: "price_saved", text: "Hardcover" }]
			})
		},
		$emit: (event, value) => on[event](value)
	};
	await dialog.navigate({ id: "prod_book" });
	field.$panel.dialog.close();
	assert.equal(field.localCatalogue.status, "ready");
	assert.equal(field.localSelected.text, "Book (Hardcover)");
	assert.deepEqual(inputs, []);
});

test("the first automatic catalogue load restores an unavailable saved Price after cancelling", async () => {
	const saved = { id: "price_saved", text: "Book (Hardcover)" };
	const { field, dialogs, inputs } = priceField(async () => ({ data: [saved] }));
	field.localSelected = field.fallback(field.value);
	field.open();
	await dialogs[0].on.fetched({ status: "ready", refreshedAt: 100 });
	field.$panel.dialog.close();

	assert.equal(field.localSelected, saved);
	assert.deepEqual(inputs, [["refreshed"]]);
});

test("a newer catalogue warns about a missing saved Price without clearing its ID", async () => {
	const { field, dialogs, inputs } = priceField(async () => ({ data: [] }));
	field.localCatalogue = { status: "ready", refreshedAt: 100 };
	field.open();
	await dialogs[0].on.fetched({ status: "ready", refreshedAt: 200 });

	assert.equal(field.localSelected.id, "price_saved");
	assert.equal(field.localSelected.unavailable, true);
	assert.deepEqual(inputs, [["refreshed"]]);
});

test("each explicit refresh updates the saved preview once, even within the same second", async () => {
	const updated = { id: "price_saved", text: "Updated" };
	const { field, dialogs, inputs } = priceField(async () => ({ data: [updated] }));
	const catalogue = { status: "ready", refreshedAt: 100 };
	field.open();
	const { on } = dialogs[0];
	await on.refreshed(catalogue);
	await on.fetched(catalogue);
	assert.deepEqual(inputs, [["refreshed"]]);

	await on.refreshed(catalogue);
	await on.fetched(catalogue);
	field.$panel.dialog.close();

	assert.equal(field.localSelected, updated);
	assert.deepEqual(inputs, [["refreshed"], ["refreshed"]]);
});

test("confirmation commits the ID and closes before preview loading can affect another dialog", async () => {
	const pending = Promise.withResolvers();
	const { field, inputs, dialogs } = priceField(() => pending.promise);
	field.open();
	dialogs[0].on.submit("price_chosen");
	assert.deepEqual(inputs, [["input", "price_chosen"]]);
	assert.equal(dialogs.length, 0);

	field.value = "price_chosen";
	component.watch.value.call(field, field.value);
	field.open();
	pending.resolve({ data: [] });
	await pending.promise;
	assert.equal(dialogs.length, 1);
	assert.equal(field.localSelected.id, "price_chosen");
	assert.equal(field.localSelected.unavailable, true);
});

test("reselecting the same ID refreshes its preview even without a value change", async () => {
	const pending = Promise.withResolvers();
	const { field, dialogs } = priceField(() => pending.promise);
	field.open();
	dialogs[0].on.submit("price_saved");
	assert.equal(dialogs.length, 0);
	pending.resolve({ data: [{ id: "price_saved", text: "Updated" }] });
	await pending.promise;
	assert.equal(field.localSelected.text, "Updated");
});

test("a restricted picker keeps the saved reference without opening or reading the catalogue", async () => {
	let reads = 0;
	const { field, dialogs } = priceField(() => reads++);
	field.disabled = true;
	field.catalogueReadable = false;
	field.open();
	await field.hydrate("price_saved");
	assert.deepEqual(dialogs, []);
	assert.equal(reads, 0);
	assert.equal(field.localSelected.id, "price_saved");
});

test("selection warnings remain visible in read-only translations and hide for an inactive source", () => {
	const field = {
		localSelected: { warning: "A performance location is required." },
		sourceInactive: false,
		disabled: true
	};
	assert.equal(component.computed.selectionWarning.call(field), field.localSelected.warning);
	field.sourceInactive = true;
	assert.equal(component.computed.selectionWarning.call(field), null);
	field.sourceInactive = false;
	field.localSelected = null;
	assert.equal(component.computed.selectionWarning.call(field), null);
});

for (const fails of [false, true]) {
	test(`server-selected props supersede an earlier hydration ${fails ? "failure" : "response"}`, async () => {
		let resolve;
		let reject;
		const pendingResponse = new Promise((success, failure) => {
			resolve = success;
			reject = failure;
		});
		const current = { id: "txcd_current", text: "Current classification" };
		const field = {
			value: "txcd_old",
			catalogueReadable: true,
			catalogue: { status: "ready" },
			endpoint: "/field",
			get apiEndpoint() {
				return component.computed.apiEndpoint.call(this);
			},
			$api: { get: () => pendingResponse },
			fallback: () => ({ id: "txcd_old", text: "Old fallback" })
		};
		Object.assign(field, component.data.call(field));
		field.hydrate = value => component.methods.hydrate.call(field, value);
		const hydration = field.hydrate("txcd_old");
		component.watch.selected.call(field, current);
		component.watch.value.call(field, current.id);

		if (fails) {
			reject(new Error("Earlier read failed"));
		} else {
			resolve({ catalogue: { status: "stale" }, data: [{ id: "txcd_old", text: "Old classification" }] });
		}

		await hydration;
		assert.equal(field.localSelected, current);
		assert.deepEqual(field.localCatalogue, { status: "ready" });
		assert.equal(field.hydrating, false);
	});
}
