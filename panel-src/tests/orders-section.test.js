import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const options = await componentOptions("OrdersSection");

function location(href) {
	global.window = {
		history: {
			state: null,
			replaceState(state, title, url) {
				window.location.href = url.toString();
			}
		},
		location: { href }
	};
}

function section(get) {
	const parent = "/pages/stripe-checkout";
	const viewUrl = window.location.href;
	const drawer = {
		close() {},
		open(config) {
			this.config = config;
		},
		props: {}
	};
	const section = {
		...options.data(),
		$api: { get },
		$panel: {
			drawer,
			view: {
				props: { api: parent, tab: { name: "orders" } },
				url: () => new URL(viewUrl)
			}
		},
		$t: key => key,
		data: [],
		error: null,
		isLoading: false,
		isProcessing: false,
		name: "orders",
		options: {},
		parent,
		reload() {}
	};

	for (const [name, method] of Object.entries(options.methods)) {
		section[name] = (...args) => method.call(section, ...args);
	}

	for (const [name, computed] of Object.entries(options.computed)) {
		Object.defineProperty(section, name, {
			get: () => typeof computed === "function"
				? computed.call(section)
				: computed.get.call(section)
		});
	}

	return section;
}

test("Orders section extends Kirby's native Pages table and sends its additional filters", async () => {
	location("https://example.test/panel/stripe-checkout");
	const calls = [];
	const response = {
		data: [{ id: "order-1" }],
		error: null,
		filters: {
			attention: [],
			checkoutStatus: [],
			dispute: [],
			payment: ["pending"],
			refundStatus: []
		},
		options: { layout: "table", search: true },
		pagination: { limit: 25, offset: 50, page: 3, total: 76 }
	};
	const component = section(async (endpoint, query) => {
		calls.push({ endpoint, query });
		return response;
	});
	component.filters.payment = ["pending"];
	component.pagination.page = 3;
	component.searchterm = "ORDER-1";

	await component.load();

	assert.equal(options.extends, "k-pages-section");
	assert.deepEqual(calls, [{
		endpoint: "/pages/stripe-checkout/sections/orders",
		query: {
			attention: "",
			checkoutStatus: "",
			dispute: "",
			payment: "pending",
			refundStatus: "",
			page: 3,
			searchterm: "ORDER-1"
		}
	}]);
	assert.deepEqual(component.data, response.data);
	assert.deepEqual(component.options, response.options);
	assert.equal(component.isLoading, false);
	const query = new URL(window.location.href).searchParams;
	assert.equal(query.get("tab"), "orders");
	assert.equal(query.get("checkoutStatus"), null);
	assert.equal(query.get("payment"), "pending");
	assert.equal(query.get("search"), "ORDER-1");
	assert.equal(query.get("page"), "3");
});

test("Orders section restores shareable state and keeps request failures generic", async () => {
	location("https://example.test/panel/stripe-checkout?tab=orders&checkoutStatus=&payment=unpaid,failed&attention=failed_hooks&search=ORDER-2&page=2");
	const component = section(async () => {
		throw new Error("Storage details must not be exposed");
	});

	assert.deepEqual(component.filters.checkoutStatus, []);
	assert.deepEqual(component.filters.payment, ["unpaid", "failed"]);
	assert.deepEqual(component.filters.attention, ["failed_hooks"]);
	assert.equal(component.searching, true);
	assert.equal(component.searchterm, "ORDER-2");
	assert.equal(component.pagination.page, 2);

	await component.load();

	assert.equal(component.error, "programmatordev.stripe-checkout.orders.index.error");
	assert.equal(component.isLoading, false);
});

test("an older Orders response cannot replace the latest results, filters or URL", async () => {
	location("https://example.test/panel/stripe-checkout?tab=orders");
	const pendingResponse = Promise.withResolvers();
	const paidResponse = Promise.withResolvers();
	const component = section((endpoint, { payment }) => payment === "pending"
		? pendingResponse.promise
		: paidResponse.promise);
	component.filters.payment = ["pending"];
	component.pagination.page = 2;
	const pendingLoad = component.load(true);
	component.filters.payment = ["paid"];
	component.pagination.page = 1;
	const paidLoad = component.load(true);

	paidResponse.resolve({
		data: [{ id: "paid-order" }],
		filters: { ...component.filters, payment: ["paid"] },
		options: {},
		pagination: { page: 1 }
	});
	await paidLoad;
	pendingResponse.resolve({
		data: [{ id: "pending-order" }],
		filters: { ...component.filters, payment: ["pending"] },
		options: {},
		pagination: { page: 2 }
	});
	await pendingLoad;

	assert.deepEqual(component.data, [{ id: "paid-order" }]);
	assert.deepEqual(component.filters.payment, ["paid"]);
	assert.equal(component.pagination.page, 1);
	assert.equal(window.location.href, "https://example.test/panel/stripe-checkout?tab=orders&payment=paid");
});

test("an older Orders failure cannot interrupt a newer load", async () => {
	location("https://example.test/panel/stripe-checkout?tab=orders");
	const olderResponse = Promise.withResolvers();
	const newerResponse = Promise.withResolvers();
	const component = section((endpoint, { searchterm }) => searchterm === "older"
		? olderResponse.promise
		: newerResponse.promise);
	component.searchterm = "older";
	const olderLoad = component.load();
	component.searchterm = "newer";
	const newerLoad = component.load();

	olderResponse.reject(new Error("Earlier search failed"));
	await olderLoad;

	assert.equal(component.error, null);
	assert.equal(component.isProcessing, true);
	assert.equal(component.isLoading, true);

	newerResponse.resolve({
		data: [],
		filters: component.filters,
		options: {},
		pagination: { page: 1 }
	});
	await newerLoad;
	assert.equal(component.isProcessing, false);
	assert.equal(component.isLoading, false);
});

test("an Orders response leaves the URL alone after Panel navigation", async t => {
	const ordersUrl = "https://example.test/panel/stripe-checkout?tab=orders";
	const diagnosticsUrl = "https://example.test/panel/stripe-checkout?tab=diagnostics";
	const navigations = [
		{ name: "browser history changes before Kirby updates the view", url: diagnosticsUrl },
		{ name: "Kirby has opened another tab", url: diagnosticsUrl, tab: "diagnostics" },
		{ name: "Kirby opens a new Orders view at the same URL", url: ordersUrl, tab: "orders" }
	];

	for (const { name, url, tab } of navigations) {
		await t.test(name, async () => {
			location(ordersUrl);
			const response = Promise.withResolvers();
			const component = section(() => response.promise);
			component.searchterm = "ORDER-1";
			const load = component.load(true);

			window.location.href = url;
			if (tab) {
				component.$panel.view.props = { api: component.parent, tab: { name: tab } };
			}
			response.resolve({ data: [], filters: component.filters, options: {}, pagination: { page: 1 } });
			await load;

			assert.equal(window.location.href, url);
		});
	}
});

test("an Orders search starting during browser navigation respects the destination", async t => {
	const ordersUrl = "https://example.test/panel/stripe-checkout?tab=orders";
	const destinations = [
		{ name: "another tab", url: "https://example.test/panel/stripe-checkout?tab=diagnostics" },
		{ name: "the default tab", url: "https://example.test/panel/stripe-checkout" },
		{ name: "another page with the same tab name", url: "https://example.test/panel/pages/archive?tab=orders" }
	];

	for (const { name, url } of destinations) {
		await t.test(name, async () => {
			location(ordersUrl);
			const component = section(async () => ({
				data: [],
				filters: component.filters,
				options: {},
				pagination: { page: 1 }
			}));
			component.searchterm = "ORDER-1";

			// Back updates the address bar while Kirby is still loading the destination.
			window.location.href = url;
			await component.load(true);

			assert.equal(window.location.href, url);
		});
	}
});

test("Orders section clears changed filters to its unfiltered default", () => {
	location("https://example.test/panel/stripe-checkout?tab=orders");
	const component = section(async () => ({}));
	let reloads = 0;
	component.reload = () => reloads++;
	component.filters.attention = ["failed_hooks"];
	component.filters.checkoutStatus = [];
	component.filters.payment = ["pending"];
	component.pagination.page = 3;

	component.clearFilters();

	assert.deepEqual(component.filters, {
		attention: [],
		checkoutStatus: [],
		dispute: [],
		payment: [],
		refundStatus: []
	});
	assert.equal(component.pagination.page, 1);
	assert.equal(reloads, 1);
});

test("Orders section exposes complete multiselect filters on its native controls", () => {
	location("https://example.test/panel/stripe-checkout?tab=orders");
	const component = section(async () => ({}));

	assert.equal(component.activeFilterCount, 0);
	assert.deepEqual(component.buttons.map(button => button.text), [
		"programmatordev.stripe-checkout.orders.index.search.label",
		"programmatordev.stripe-checkout.orders.index.filters"
	]);
	assert.equal(component.buttons[1].badge, undefined);
	assert.equal(component.buttons.length, 2);
	assert.equal(component.filterFields.checkoutStatus.type, "multiselect");
	assert.equal(component.filterFields.payment.type, "multiselect");
	assert.equal(component.filterFields.refundStatus.type, "multiselect");
	assert.equal(component.filterFields.dispute.type, "multiselect");
	assert.equal(component.filterFields.attention.type, "multiselect");
	assert.equal(
		component.filterFields.payment.options.some(option => option.value === "unpaid"),
		true
	);
	assert.equal(
		component.filterFields.payment.options.some(option => option.value === "successful"),
		false
	);
	assert.equal(component.filterFields.refundStatus.options.length, 5);
	assert.equal(component.filterFields.dispute.options.length, 6);

	component.filters.payment = ["pending"];
	component.filters.refundStatus = ["partial", "full"];

	assert.equal(component.activeFilterCount, 2);
	assert.deepEqual(component.buttons[1].badge, { text: 2, theme: "notice" });
	assert.equal(component.buttons[2].icon, "cancel");
	assert.equal(
		component.buttons[2].title,
		"programmatordev.stripe-checkout.orders.index.clearFilters"
	);
	assert.equal(
		component.buttons[2].text,
		"programmatordev.stripe-checkout.orders.index.clearFilters"
	);
	assert.equal(component.buttons[2].responsive, true);
});
