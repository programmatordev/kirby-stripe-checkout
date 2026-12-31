import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const options = await componentOptions("OptionsField");
const picker = await componentOptions("CataloguePickerDialog");

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((success, failure) => {
		resolve = success;
		reject = failure;
	});
	return { promise, resolve, reject };
}

function optionsField(priceSource, get) {
	const field = {
		...options.methods,
		value: { options: [], variants: [] },
		$helper: {
			field: { subfields: (_, fields) => fields },
			object: { clone: structuredClone }
		},
		$t: key => key,
		$emit: (_, value) => options.watch.value.handler.call(field, value),
		endpoints: { field: "/field" },
		priceSource,
		pricesReadable: true,
		automaticTax: true,
		taxCodesReadable: true,
		$api: { get }
	};
	Object.assign(field, options.data.call(field));
	for (const key of ["taxCodeEnabled", "variantPages", "variantPagination", "visibleVariants", "variantCatalogue", "visibleCatalogueIds"]) {
		Object.defineProperty(field, key, { get: options.computed[key] });
	}
	field.refreshVariantPreview = field.refreshVariantPreview.bind(field);
	field.reloadVariantPreviews = field.reloadVariantPreviews.bind(field);
	return field;
}

for (const olderMissing of [false, true]) {
	test(`Variant previews ignore older ${olderMissing ? "missing" : "metadata"} responses without dropping unrelated IDs`, async () => {
		const older = deferred();
		const newer = deferred();
		let reads = 0;
		const field = optionsField("stripe", () => (++reads === 1 ? older.promise : newer.promise));
		const oldRead = field.hydrateVariantPreviews(["price_test", "price_other"]);
		const newRead = field.hydrateVariantPreviews(["price_test"]);
		const current = { id: "price_test", text: "Current metadata", warning: "Current warning" };
		newer.resolve({ data: [current] });
		await newRead;
		const other = { id: "price_other", text: "Other page item" };
		older.resolve({ data: olderMissing ? [other] : [{ id: "price_test", text: "Old metadata" }, other] });
		await oldRead;

		assert.equal(field.localStripePriceItems.price_test, current);
		assert.equal(field.localStripePriceItems.price_other, other);
	});
}

test("an older variant preview cannot restore details removed by a newer read", async () => {
	const older = deferred();
	const newer = deferred();
	let reads = 0;
	const field = optionsField("stripe", () => (++reads === 1 ? older.promise : newer.promise));
	const oldRead = field.hydrateVariantPreviews(["price_test"]);
	const newRead = field.hydrateVariantPreviews(["price_test"]);
	newer.resolve({ data: [] });
	await newRead;
	older.resolve({ data: [{ id: "price_test", text: "Removed details" }] });
	await oldRead;
	assert.equal(Object.hasOwn(field.localStripePriceItems, "price_test"), false);
});

test("variant previews retain details after a failed read but remove confirmed missing details", async () => {
	const saved = { id: "price_test", text: "Last-known details" };
	const field = optionsField("stripe", async () => { throw new Error("Cache read failed"); });
	field.localStripePriceItems.price_test = saved;
	await field.hydrateVariantPreviews(["price_test"]);
	assert.equal(field.localStripePriceItems.price_test, saved);
	field.$api.get = async () => ({ data: [] });
	await field.hydrateVariantPreviews(["price_test"]);
	assert.equal(Object.hasOwn(field.localStripePriceItems, "price_test"), false);
});

test("a failed preview read still supersedes earlier successful metadata", async () => {
	const older = deferred();
	const newer = deferred();
	let reads = 0;
	const field = optionsField("stripe", () => (++reads === 1 ? older.promise : newer.promise));
	const oldRead = field.hydrateVariantPreviews(["price_test"]);
	const saved = { id: "price_test", text: "Last-known details" };
	field.localStripePriceItems.price_test = saved;
	const newRead = field.hydrateVariantPreviews(["price_test"]);
	newer.reject(new Error("New read failed"));
	await newRead;
	older.resolve({ data: [{ id: "price_test", text: "Earlier details" }] });
	await oldRead;
	assert.equal(field.localStripePriceItems.price_test, saved);
});

const catalogues = [
	{
		name: "Tax Code",
		priceSource: "kirby",
		reference: "taxCode",
		path: "tax-codes",
		query: "taxCodes",
		items: "localTaxCodeItems",
		id: "txcd_test",
		otherId: "txcd_other"
	},
	{
		name: "Stripe Price",
		priceSource: "stripe",
		reference: "stripePriceId",
		path: "prices",
		query: "prices",
		items: "localStripePriceItems",
		id: "price_test",
		otherId: "price_other"
	}
];

for (const { name, priceSource, reference, path, query, items, id, otherId } of catalogues) {
	test(`${name} refresh updates visible previews without changing the selection and reloads other pages on demand`, async () => {
		const queries = [];
		const field = optionsField(priceSource, async (_, params) => {
			queries.push(params[query]);
			return { data: [{ id: params[query], text: "Updated" }] };
		});
		field.variantPageSize = 1;
		field.localValue.variants = [{ [reference]: id }, { [reference]: otherId }];
		field[items][id] = { id, text: "Old" };
		field[items][otherId] = { id: otherId, text: "Old" };

		await field.variantFields()[reference].onRefreshed();
		assert.equal(field[items][id].text, "Updated");
		assert.equal(field.localValue.variants[0][reference], id);
		assert.deepEqual(queries, [id]);

		field.variantPage = 2;
		await options.watch.visibleCatalogueIds.handler.call(field, field.visibleCatalogueIds, [id]);
		assert.deepEqual(queries, [id, otherId]);
		assert.equal(field[items][otherId].text, "Updated");
	});

	test(`${name} previews reload on selection but not on unrelated edits or paging back`, async () => {
		const calls = [];
		const field = optionsField(priceSource, async (endpoint, params) => {
			calls.push({ endpoint, params });
			return { data: [{ id: params[query], text: `Preview ${calls.length}` }] };
		});
		const variant = { id: "first", [reference]: id, enabled: true };
		field.localValue.variants = [variant, { ...variant, id: "second" }];
		const visible = previous => options.watch.visibleCatalogueIds.handler.call(field, field.visibleCatalogueIds, previous);
		await visible();
		assert.deepEqual(calls, [{ endpoint: `/field/${path}`, params: { [query]: id, view: "selected" } }]);

		const select = field.variantFields()[reference].onInput;
		const form = field.variantFormValue(variant);
		field.updateVariantFromForm(variant, { ...form, sku: "SKU" });
		field.updateVariantRows([{ _id: variant.id, enabled: false }]);
		await visible([id]);
		await visible([]);
		assert.equal(calls.length, 1);

		await select(id);
		assert.equal(field[items][id].text, "Preview 2");

		await select(otherId);
		field.updateVariantFromForm(variant, { ...form, [reference]: otherId });
		await visible([id]);
		assert.equal(field[items][otherId].text, "Preview 3");

		await select("");
		field.updateVariantFromForm(variant, { ...form, [reference]: "" });
		await visible([otherId, id]);
		assert.equal(field.localValue.variants[0][reference], null);
		assert.equal(calls.length, 3);
	});
}

test("translated variants can preview the active catalogue when reading is permitted", () => {
	const field = optionsField("stripe", () => {});
	field.localValue.variants = [{ stripePriceId: "price_test", taxCode: "txcd_test" }];
	field.technicalLocked = true;
	assert.deepEqual(field.visibleCatalogueIds, ["price_test"]);
	field.pricesReadable = false;
	assert.deepEqual(field.visibleCatalogueIds, []);
	field.priceSource = "kirby";
	field.taxCodesReadable = false;
	assert.deepEqual(field.visibleCatalogueIds, []);
	field.taxCodesReadable = true;
	field.automaticTax = false;
	assert.deepEqual(field.visibleCatalogueIds, []);
	field.automaticTax = true;
	assert.deepEqual(field.visibleCatalogueIds, ["txcd_test"]);
});

function dialog(get, queryParameter = "price", value = "") {
	const emitted = [];
	const errors = [];
	const field = {
		...picker.methods,
		queryParameter,
		translationPrefix: queryParameter === "price" ? "prices" : "taxCodes",
		value,
		endpoint: "/field",
		get showProducts() {
			return picker.computed.showProducts.call(this);
		},
		get canSubmit() {
			return picker.computed.canSubmit.call(this);
		},
		$api: {
			post: async () => ({ catalogue: { status: "ready" } }),
			get
		},
		$panel: {
			error: error => errors.push(error),
			notification: {
				success: () => {},
				error: message => errors.push(message)
			}
		},
		$t: key => key,
		$emit: (...args) => emitted.push(args)
	};
	Object.assign(field, picker.data.call(field));
	return { field, emitted, errors };
}

test("a late Product search cannot replace Prices or submit a Product ID", async () => {
	const search = deferred();
	const { field, emitted } = dialog((_, query) => {
		if (query.view === "products") {
			return search.promise;
		}

		assert.equal(query.product, "prod_test");
		return { data: [{ id: "price_saved" }] };
	}, "price", "price_saved");
	const pending = field.fetch();
	field.submit();
	assert.deepEqual(emitted, []);
	await field.navigate({ id: "prod_test" });
	search.resolve({ data: [{ id: "prod_other" }] });
	await pending;

	assert.deepEqual(field.items, [{ id: "price_saved" }]);
	field.submit();
	assert.deepEqual(emitted.at(-1), ["submit", "price_saved"]);
	await field.navigate();
	assert.equal(field.selectedId, "");
});

test("Price navigation keeps the current view until its replacement loads", async () => {
	const prices = deferred();
	const products = deferred();
	const product = { id: "prod_book" };
	const price = { id: "price_saved" };
	const { field, errors } = dialog((_, query) => {
		return query.view === "prices" ? prices.promise : products.promise;
	}, "price", price.id);
	field.items = [product];
	field.pagination = { page: 2 };
	field.query = "book";

	const open = field.navigate(product);
	assert.equal(field.showProducts, true);
	assert.deepEqual(field.items, [product]);
	assert.equal(field.pagination.page, 2);
	assert.equal(field.query, "book");

	prices.resolve({ data: [price], pagination: { page: 1 } });
	await open;
	assert.equal(field.product, product);
	assert.deepEqual(field.items, [price]);
	assert.equal(field.query, "");

	const back = field.navigate();
	assert.equal(field.canSubmit, false);
	products.reject(new Error("Cannot load products"));
	await back;
	assert.equal(errors.length, 1);
	assert.equal(field.product, product);
	assert.deepEqual(field.items, [price]);
	assert.equal(field.selectedId, price.id);
	assert.equal(field.canSubmit, true);
});

test("a search with no matches does not imply the Product has no Prices", () => {
	const { field } = dialog();
	field.product = { id: "prod_book" };
	field.query = "hardcover";
	assert.equal(picker.computed.empty.call(field).text, "search.results.none");

	field.query = "";
	assert.equal(picker.computed.empty.call(field).text, "prices.emptyProductPrices");
});

test("a new search supersedes the pending request before the debounce ends", async () => {
	const pending = deferred();
	const { field, errors } = dialog(() => pending.promise, "taxCode");
	const first = field.fetch();
	field.search("books");
	pending.reject(new Error("Late error"));
	await first;
	assert.deepEqual(errors, []);
	assert.equal(field.loading, true);
	picker.beforeUnmount.call(field);
});

test("closing the picker ignores outstanding requests", async () => {
	const pending = deferred();
	const { field, emitted, errors } = dialog(() => pending.promise);
	const request = field.fetch();
	picker.beforeUnmount.call(field);
	pending.resolve({ data: [{ id: "prod_old" }] });
	await request;
	assert.deepEqual(emitted, []);
	assert.deepEqual(errors, []);
});

for (const removed of [false, true]) {
	test(`Price refresh ${removed ? "clears a removed selection" : "keeps a selection outside the current results"}`, async () => {
		const queries = [];
		const { field, emitted, errors } = dialog(async (_, query) => {
			queries.push(query);
			return { data: query.view === "selected" && !removed ? [{ id: "price_chosen" }] : [] };
		});
		field.product = { id: "prod_test" };
		field.query = "filtered search";
		field.selectedId = "price_chosen";
		await field.refresh();
		assert.deepEqual(queries, [
			{ page: 1, product: "prod_test", search: "filtered search", view: "prices" },
			{ price: "price_chosen", view: "selected" }
		]);
		field.submit();
		assert.deepEqual(emitted.filter(([event]) => event === "submit"), removed ? [] : [["submit", "price_chosen"]]);
		assert.deepEqual(errors, []);
	});
}

test("a failed refresh reports stale data without losing the cached Prices or selection", async () => {
	const { field, emitted, errors } = dialog(async () => ({ data: [] }));
	field.product = { id: "prod_book" };
	field.items = [{ id: "price_book" }];
	field.selectedId = "price_book";
	field.$api.post = async () => ({ catalogue: { status: "stale" } });

	await field.refresh();

	assert.deepEqual(errors, ["prices.stale"]);
	assert.deepEqual(field.items, [{ id: "price_book" }]);
	field.submit();
	assert.deepEqual(emitted.at(-1), ["submit", "price_book"]);
});

test("a failed refresh without cached Tax Codes reports the error in the dialog", async () => {
	const { field, errors } = dialog(async () => ({ data: [] }), "taxCode");
	field.$api.post = async () => ({ catalogue: { status: "error" } });

	await field.refresh();

	assert.deepEqual(errors, ["taxCodes.error"]);
	assert.equal(field.canSubmit, false);
});

test("Product navigation waits for the catalogue refresh to finish", async () => {
	const pending = deferred();
	const product = { id: "prod_book" };
	const views = [];
	const { field } = dialog(async (_, query) => {
		views.push(query.view);
		return { data: query.view === "products" ? [product] : [{ id: "price_book" }] };
	});
	field.items = [product];
	field.$api.post = () => pending.promise;

	const refresh = field.refresh();
	await field.navigate(product);
	assert.deepEqual(views, []);

	pending.resolve({ catalogue: { status: "ready" } });
	await refresh;
	await field.navigate(product);
	assert.deepEqual(views, ["products", "prices"]);
	assert.equal(field.product, product);
});

test("old Prices cannot be picked while the refreshed list is loading", async () => {
	const pending = deferred();
	const { field } = dialog(() => pending.promise);
	field.product = { id: "prod_test" };
	field.items = [{ id: "price_removed" }];

	const refresh = field.refresh();
	await Promise.resolve();
	assert.deepEqual(field.items, []);

	pending.resolve({ data: [{ id: "price_current" }] });
	await refresh;
	assert.deepEqual(field.items, [{ id: "price_current" }]);
});

test("Tax Code pagination preserves the selection and cannot suppress a refresh check", async () => {
	const pending = deferred();
	const queries = [];
	const { field } = dialog((_, query) => {
		queries.push(query);
		return query.view === "selected" ? pending.promise : { data: [], pagination: { page: query.page } };
	}, "taxCode", "txcd_saved");
	const refresh = field.refresh();
	await Promise.resolve();
	await field.fetch(2);
	assert.equal(field.selectedId, "txcd_saved");
	assert.deepEqual(queries.at(-1), { page: 2, search: "" });
	assert.deepEqual(queries[1], { view: "selected", taxCode: "txcd_saved" });
	pending.resolve({ data: [] });
	await refresh;
	assert.equal(field.selectedId, "");
});

test("failed selected-ID lookup preserves the choice and reports the error", async () => {
	const { field, errors } = dialog(async (_, query) => {
		if (query.view === "selected") {
			throw new Error("Selected cache read failed");
		}

		return { data: [] };
	}, "taxCode", "txcd_saved");
	await field.refresh();
	assert.equal(field.selectedId, "txcd_saved");
	assert.equal(errors.length, 1);
	assert.equal(field.canSubmit, true);
});

test("a refresh blocks submission and cannot clear a newer selection", async () => {
	const pending = deferred();
	const { field, emitted } = dialog((_, query) => {
		return query.view === "selected" ? pending.promise : { data: [] };
	}, "taxCode", "txcd_saved");
	const refresh = field.refresh();
	field.submit();
	assert.equal(emitted.some(([event]) => event === "submit"), false);
	await Promise.resolve();
	field.selectedId = "txcd_other";
	pending.resolve({ data: [] });
	await refresh;
	assert.equal(field.selectedId, "txcd_other");
});

test("refresh without a choice makes no selected-ID request", async () => {
	const queries = [];
	const { field, emitted } = dialog(async (_, query) => {
		queries.push(query);
		return { data: [] };
	});
	await field.refresh();
	assert.deepEqual(emitted[0], ["refreshed", { status: "ready" }]);
	assert.deepEqual(queries, [{ page: 1, search: "", view: "products" }]);
	assert.equal(field.canSubmit, false);
});
