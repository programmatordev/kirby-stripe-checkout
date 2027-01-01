import assert from "node:assert/strict";
import test from "node:test";
import { componentOptions } from "./support/component-options.js";

const diagnostics = await componentOptions("DiagnosticsField");

test("diagnostic actions expose the active request with Kirby's native button state", () => {
	const endpoint = "stripe-checkout/diagnostics/prices/refresh";
	const field = {
		requestingEndpoint: null,
		sections: [{
			name: "catalogues",
			items: [{
				buttons: [{
					endpoint,
					icon: "refresh",
					successMessage: "Refreshed",
					title: "Refresh"
				}]
			}]
		}],
		itemButtons(item) {
			return diagnostics.methods.itemButtons.call(this, item);
		},
		request() {}
	};

	let [button] = diagnostics.computed.displaySections.call(field)[0].items[0].buttons;
	assert.equal(button.disabled, false);
	assert.equal(button.icon, "refresh");

	field.requestingEndpoint = endpoint;
	[button] = diagnostics.computed.displaySections.call(field)[0].items[0].buttons;
	assert.equal(button.disabled, true);
	assert.equal(button.icon, "loader");

	field.requestingEndpoint = "stripe-checkout/diagnostics/tax-codes/refresh";
	[button] = diagnostics.computed.displaySections.call(field)[0].items[0].buttons;
	assert.equal(button.disabled, true);
	assert.equal(button.icon, "refresh");
});

test("a successful catalogue refresh delegates feedback and reload to Kirby once", async () => {
	const deferredRequest = Promise.withResolvers();
	const postedEndpoints = [];
	const actions = [];
	const field = {
		requestingEndpoint: null,
		$panel: {
			post(endpoint) {
				postedEndpoints.push(endpoint);
				return deferredRequest.promise;
			},
			act(action) {
				actions.push(action);
			}
		}
	};
	const endpoint = "stripe-checkout/diagnostics/prices/refresh";
	const pendingRequest = diagnostics.methods.request.call(field, endpoint, "Refreshed");

	assert.equal(field.requestingEndpoint, endpoint);

	await diagnostics.methods.request.call(
		field,
		"stripe-checkout/diagnostics/tax-codes/refresh",
		"Also refreshed"
	);
	assert.deepEqual(postedEndpoints, [endpoint]);
	assert.deepEqual(actions, []);

	deferredRequest.resolve();
	await pendingRequest;

	assert.deepEqual(actions, [{ message: "Refreshed", reload: true }]);
	assert.equal(field.requestingEndpoint, null);
});

test("failed diagnostic requests report the error and restore the actions", async () => {
	const error = new Error("Refresh failed");
	const reportedErrors = [];
	const field = {
		requestingEndpoint: null,
		$panel: {
			async post(endpoint) {
				assert.equal(endpoint, "stripe-checkout/diagnostics/tax-codes/refresh");
				throw error;
			},
			error(reportedError) {
				reportedErrors.push(reportedError);
			},
			act() {
				assert.fail("A failed catalogue request must not trigger a Panel action");
			}
		}
	};

	await diagnostics.methods.request.call(
		field,
		"stripe-checkout/diagnostics/tax-codes/refresh",
		"Refreshed"
	);

	assert.deepEqual(reportedErrors, [error]);
	assert.equal(field.requestingEndpoint, null);
});
