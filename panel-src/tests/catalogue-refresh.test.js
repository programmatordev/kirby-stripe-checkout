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

function optionsField(get) {
	const field = {
		value: { options: [], variants: [] },
		$helper: { object: { clone: structuredClone } },
		endpoints: { field: "/field" },
		priceSource: "stripe",
		pricesReadable: true,
		taxCodeEnabled: true,
		taxCodesReadable: true,
		$api: { get }
	};
	Object.assign(field, options.data.call(field));
	return field;
}

const catalogues = [
	{
		name: "Tax Code",
		method: "hydrateTaxCodes",
		items: "localTaxCodeItems",
		id: "txcd_test",
		otherId: "txcd_other"
	},
	{
		name: "Stripe Price",
		method: "hydrateStripePrices",
		items: "localStripePriceItems",
		id: "price_test",
		otherId: "price_other"
	}
];

for (const { name, method, items, id, otherId } of catalogues) {
	for (const olderMissing of [false, true]) {
		test(`${name} hydration ignores older ${olderMissing ? "missing" : "metadata"} responses without dropping unrelated IDs`, async () => {
			const older = deferred();
			const newer = deferred();
			let reads = 0;
			const field = optionsField(() => (++reads === 1 ? older.promise : newer.promise));
			const oldRead = options.methods[method].call(field, [id, otherId]);
			const newRead = options.methods[method].call(field, [id]);
			const current = { id, text: "Current metadata", warning: "Current warning" };
			newer.resolve({ data: [current] });
			await newRead;
			const other = { id: otherId, text: "Other page item" };
			older.resolve({ data: olderMissing ? [other] : [{ id, text: "Old metadata" }, other] });
			await oldRead;

			assert.equal(field[items][id], current);
			assert.equal(field[items][otherId], other);
		});
	}

	test(`${name} an older response cannot restore details removed by a newer read`, async () => {
		const older = deferred();
		const newer = deferred();
		let reads = 0;
		const field = optionsField(() => (++reads === 1 ? older.promise : newer.promise));
		const oldRead = options.methods[method].call(field, [id], true);
		const newRead = options.methods[method].call(field, [id], true);
		newer.resolve({ data: [] });
		await newRead;
		older.resolve({ data: [{ id, text: "Removed details" }] });
		await oldRead;
		assert.equal(Object.hasOwn(field[items], id), false);
	});

	test(`${name} hydration removes confirmed missing details but retains them after a read failure`, async () => {
		const saved = { id, text: "Last-known details" };
		const field = optionsField(async () => { throw new Error("Cache read failed"); });
		field[items][id] = saved;
		await options.methods[method].call(field, [id], true);
		assert.equal(field[items][id], saved);
		field.$api.get = async () => ({ data: [] });
		await options.methods[method].call(field, [id], true);
		assert.equal(Object.hasOwn(field[items], id), false);
	});

	test(`${name} newer read failure still supersedes earlier successful metadata`, async () => {
		const older = deferred();
		const newer = deferred();
		let reads = 0;
		const field = optionsField(() => (++reads === 1 ? older.promise : newer.promise));
		const oldRead = options.methods[method].call(field, [id], true);
		const saved = { id, text: "Last-known details" };
		field[items][id] = saved;
		const newRead = options.methods[method].call(field, [id], true);
		newer.reject(new Error("New read failed"));
		await newRead;
		older.resolve({ data: [{ id, text: "Earlier details" }] });
		await oldRead;
		assert.equal(field[items][id], saved);
	});
}

test("saving a variant rehydrates the same Stripe Price ID while normal paging reuses its preview", async () => {
	const calls = [];
	const updated = { id: "price_test", text: "Updated product / Price" };
	const field = optionsField(async (endpoint, query) => {
		calls.push({ endpoint, query });
		return { data: [updated] };
	});
	field.localStripePriceItems.price_test = { id: "price_test", text: "Old product / Price" };
	await options.methods.hydrateStripePrices.call(field, ["price_test"]);
	assert.equal(calls.length, 0);
	const variant = { id: "variant", stripePriceId: "price_test" };
	field.localValue.variants = [variant];
	field.emit = () => {};
	let hydration;
	field.hydrateStripePrices = (...args) => {
		hydration = options.methods.hydrateStripePrices.call(field, ...args);
	};
	options.methods.updateVariantFromForm.call(field, variant, {
		enabled: true,
		stripePriceId: "price_test"
	});
	await hydration;
	assert.deepEqual(calls, [{
		endpoint: "/field/prices",
		query: { prices: "price_test", view: "selected" }
	}]);
	assert.equal(field.localStripePriceItems.price_test, updated);
});

test("table hydration respects catalogue permissions, inactive policies and empty IDs", async () => {
	const field = optionsField(() => { throw new Error("Unexpected cache read"); });
	field.pricesReadable = false;
	field.taxCodesReadable = false;
	await options.methods.hydrateStripePrices.call(field, ["price_test"], true);
	await options.methods.hydrateTaxCodes.call(field, ["txcd_test"]);
	field.pricesReadable = true;
	field.taxCodesReadable = true;
	field.priceSource = "kirby";
	field.taxCodeEnabled = false;
	await options.methods.hydrateStripePrices.call(field, ["price_test"], true);
	await options.methods.hydrateTaxCodes.call(field, ["txcd_test"]);
	field.priceSource = "stripe";
	field.taxCodeEnabled = true;
	await options.methods.hydrateStripePrices.call(field, [null, ""]);
	await options.methods.hydrateTaxCodes.call(field, [null, ""]);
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
	const { field } = dialog(async (_, query) => {
		queries.push(query);
		return { data: [] };
	});
	await field.refresh();
	assert.deepEqual(queries, [{ page: 1, search: "", view: "products" }]);
	assert.equal(field.canSubmit, false);
});
