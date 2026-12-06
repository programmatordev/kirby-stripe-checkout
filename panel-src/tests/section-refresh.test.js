import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const sections = [
	{
		component: "OverviewSection",
		response: label => ({
			sections: { recentOrders: { rows: [{ id: label }] } },
			stats: [{ label }]
		}),
		errorKey: "hasError",
		noError: false
	},
	{
		component: "DiagnosticsSection",
		response: label => ({
			sections: [{ name: label }],
			summary: { headline: label, reports: [] }
		}),
		errorKey: "issue",
		noError: null
	}
];

for (const { component, response, errorKey, noError } of sections) {
	const options = await componentOptions(component);

	test(`${component} keeps the newer data when the initial load finishes last`, async () => {
		const initial = Promise.withResolvers();
		const refreshed = Promise.withResolvers();
		const section = { ...options.data(), load: () => initial.promise };
		const initialLoad = options.methods.fetch.call(section);
		section.load = () => refreshed.promise;
		const refresh = options.methods.fetch.call(section);

		const current = response("Current");
		refreshed.resolve(current);
		await refresh;
		initial.resolve(response("Previous"));
		await initialLoad;

		for (const [key, value] of Object.entries(current)) {
			assert.deepEqual(section[key], value);
		}
		assert.equal(section.isLoading, false);
	});

	test(`${component} ignores an initial load failure while a refresh is pending`, async () => {
		const initial = Promise.withResolvers();
		const refreshed = Promise.withResolvers();
		const section = { ...options.data(), load: () => initial.promise };
		const initialLoad = options.methods.fetch.call(section);
		section.load = () => refreshed.promise;
		const refresh = options.methods.fetch.call(section);

		initial.reject(new Error("Earlier load failed"));
		await initialLoad;
		assert.equal(section[errorKey], noError);
		assert.equal(section.isLoading, true);

		refreshed.resolve(response("Current"));
		await refresh;
		assert.equal(section.isLoading, false);
	});
}
