import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const overview = await componentOptions("OverviewSection");

function response(label) {
	return {
		sections: { recentOrders: { rows: [{ id: label }] } },
		stats: [{ label }]
	};
}

test("Overview keeps the newer data when the initial load finishes last", async () => {
	const initial = Promise.withResolvers();
	const refreshed = Promise.withResolvers();
	const section = { ...overview.data(), load: () => initial.promise };
	const initialLoad = overview.methods.fetch.call(section);
	section.load = () => refreshed.promise;
	const refresh = overview.methods.fetch.call(section);

	const current = response("Current");
	refreshed.resolve(current);
	await refresh;
	initial.resolve(response("Previous"));
	await initialLoad;

	assert.deepEqual(section.sections, current.sections);
	assert.deepEqual(section.stats, current.stats);
	assert.equal(section.isLoading, false);
});

test("Overview ignores an initial load failure while a refresh is pending", async () => {
	const initial = Promise.withResolvers();
	const refreshed = Promise.withResolvers();
	const section = { ...overview.data(), load: () => initial.promise };
	const initialLoad = overview.methods.fetch.call(section);
	section.load = () => refreshed.promise;
	const refresh = overview.methods.fetch.call(section);

	initial.reject(new Error("Earlier load failed"));
	await initialLoad;
	assert.equal(section.hasError, false);
	assert.equal(section.isLoading, true);

	refreshed.resolve(response("Current"));
	await refresh;
	assert.equal(section.isLoading, false);
});
