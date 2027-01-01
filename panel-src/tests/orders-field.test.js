import assert from "node:assert/strict";
import { EventEmitter } from "node:events";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const options = await componentOptions("OrdersField");

function ordersField(search = "ORDER-2") {
	const field = {
		$events: new EventEmitter(),
		$helper: {
			debounce(callback) {
				return (...args) => {
					field.flushSearch = () => callback.apply(field, args);
				};
			}
		},
		$panel: {
			isLoading: false,
			view: { props: { tab: { link: "/stripe-checkout?tab=orders" } } },
			drawer: {
				open(config) { this.config = config; },
				close() { this.config = null; }
			}
		},
		async $go(link, { query }) {
			this.$panel.view.abortController = new AbortController();
			this.navigation = { link, query };
		},
		$t: key => key,
		filters: { payment: ["paid", "no_payment_required"], attention: [] },
		search,
		...options.methods
	};

	Object.assign(field, options.data.call(field));
	options.created.call(field);

	for (const [name, get] of Object.entries(options.computed)) {
		Object.defineProperty(field, name, { get });
	}

	return field;
}

function delayNavigation(field) {
	const pending = Promise.withResolvers();
	const controller = new AbortController();
	field.$go = () => {
		field.$panel.view.abortController = controller;
		return pending.promise;
	};

	return { controller, resolve: pending.resolve };
}

test("typing applies the latest search after a pause and resets pagination without losing filters", async () => {
	const field = ordersField();
	await field.navigate({ page: 3 });
	field.updateSearch("Ana");
	field.updateSearch("  Ana & John  ");

	assert.deepEqual(field.navigation, {
		link: "/stripe-checkout?tab=orders",
		query: { page: 3, payment: "paid,no_payment_required", search: "ORDER-2" }
	});

	await field.flushSearch();
	assert.deepEqual(field.navigation.query, { payment: "paid,no_payment_required", search: "Ana & John" });
});

test("clearing the input keeps search open and removes only the query term", async () => {
	const field = ordersField();
	field.updateSearch("");
	await field.flushSearch();
	assert.deepEqual(field.navigation.query, { payment: "paid,no_payment_required" });
	field.search = "";
	options.watch["$panel.view.props"].call(field);
	assert.equal(field.searching, true);
});

test("closing search discards queued edits and clears the applied search", async () => {
	const field = ordersField();
	field.updateSearch("new");
	await field.toggleSearch();
	await field.flushSearch();
	assert.equal(field.searching, false);
	assert.deepEqual(field.navigation.query, { payment: "paid,no_payment_required" });
});

test("a delayed search cannot override navigation in progress or a different tab", () => {
	const field = ordersField();
	field.updateSearch("new");
	field.$panel.isLoading = true;
	field.flushSearch();
	assert.equal(field.navigation, undefined);

	field.$panel.isLoading = false;
	field.updateSearch("another");
	field.$panel.view.props = { tab: { link: "/stripe-checkout?tab=settings" } };
	field.flushSearch();
	assert.equal(field.navigation, undefined);
});

test("Back discards unfinished input even when the previous URL has the same search term", () => {
	const field = ordersField();
	field.updateSearch("unfinished");
	field.filters = {};
	options.watch["$panel.view.props"].call(field);
	field.flushSearch();

	assert.equal(field.searchInput, "ORDER-2");
	assert.equal(field.navigation, undefined);
});

test("an unchanged search does not reload the listing", () => {
	const field = ordersField();
	field.updateSearch("ORDER-2 ");
	field.flushSearch();
	assert.equal(field.navigation, undefined);
});

test("Back cancels only the pending Orders navigation and leaves subsequent views alone", async () => {
	const field = ordersField();
	const pending = delayNavigation(field);
	const other = new AbortController();

	const navigation = field.navigate({ page: 2 });
	field.$panel.view.abortController = other;
	field.$events.emit("popstate");
	assert.equal(pending.controller.signal.aborted, true);
	assert.equal(other.signal.aborted, false);

	pending.resolve();
	await navigation;
	assert.equal(field.$events.listenerCount("popstate"), 0);
});

test("applying and clearing drawer filters keep the search and omit empty categories", () => {
	const field = ordersField();
	assert.equal(field.activeFilterCount, 1);
	field.openFilters();
	const drawer = field.$panel.drawer;
	assert.deepEqual(drawer.config.props.value, field.filters);
	drawer.config.on.submit({ payment: [], attention: ["failed_hooks"] });

	assert.equal(drawer.config, null);
	assert.deepEqual(field.navigation.query, { attention: "failed_hooks", search: "ORDER-2" });

	field.buttons.find(button => button.text.endsWith(".clearFilters")).click();
	assert.deepEqual(field.navigation.query, { search: "ORDER-2" });
});

test("returning to the first page omits stale pagination and empty search parameters", () => {
	const field = ordersField("");
	field.filters = {};
	field.navigate({ page: 1 });

	assert.deepEqual(field.navigation, { link: "/stripe-checkout?tab=orders", query: {} });
});

test("search pauses during pagination and filter changes even with a queued edit", async () => {
	const field = ordersField();
	field.updateSearch("ORDER-3");

	for (const change of [{ page: 2 }, { filters: {} }]) {
		const pending = delayNavigation(field);
		const navigation = field.navigate(change);
		field.$panel.isLoading = true;
		assert.equal(field.searchDisabled, true);

		pending.resolve();
		await navigation;
		field.$panel.isLoading = false;
		assert.equal(field.searchDisabled, false);
	}
});

test("editing or closing an initial search cancels its pending results", async () => {
	const field = ordersField("");
	field.toggleSearch();
	field.updateSearch("ORD");
	const first = delayNavigation(field);
	const initial = field.flushSearch();
	field.$panel.isLoading = true;
	assert.equal(field.searchDisabled, false);
	field.updateSearch("ORDER-2");
	assert.equal(first.controller.signal.aborted, true);
	field.$panel.isLoading = false;

	const second = delayNavigation(field);
	const next = field.flushSearch();
	first.resolve();
	await initial;
	field.toggleSearch();

	assert.equal(second.controller.signal.aborted, true);
	assert.equal(field.searching, false);
	second.resolve();
	await next;
});
