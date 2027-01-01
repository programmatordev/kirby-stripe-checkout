import assert from "node:assert/strict";
import test from "node:test";

import {
	optionCombinationKey,
	combinations,
	importPreset,
	reconcile
} from "../src/product-options.js";
import { formatAmount } from "../src/money.js";

const options = [
	{
		id: "colour",
		label: "Colour",
		values: [
			{ id: "red", label: "Red" },
			{ id: "blue", label: "Blue" }
		]
	},
	{
		id: "size",
		label: "Size",
		values: [
			{ id: "small", label: "Small" },
			{ id: "large", label: "Large" }
		]
	}
];

test("formats table amounts with the currency's standard decimal digits", () => {
	assert.equal(formatAmount("16", "EUR"), "16.00");
	assert.equal(formatAmount("16", "JPY"), "16");
	assert.equal(formatAmount("16", "KWD"), "16.000");
	assert.equal(formatAmount("16.5", "EUR"), "16.50");
	assert.equal(formatAmount("16", null), "16");
});

test("generates the Cartesian product of option values", () => {
	assert.deepEqual(combinations(options), [
		{ colour: "red", size: "small" },
		{ colour: "red", size: "large" },
		{ colour: "blue", size: "small" },
		{ colour: "blue", size: "large" }
	]);
});

test("generates unique combinations across representative matrix shapes", () => {
	const cases = [
		{ sizes: [], expected: 0 },
		{ sizes: [1], expected: 1 },
		{ sizes: [3], expected: 3 },
		{ sizes: [2, 3], expected: 6 },
		{ sizes: [2, 3, 4], expected: 24 },
		{ sizes: [10, 5], expected: 50 },
		{ sizes: [3, 0, 2], expected: 0 }
	];

	for (const { sizes, expected } of cases) {
		const matrixOptions = sizes.map((size, optionIndex) => ({
			id: `option-${optionIndex}`,
			label: `Option ${optionIndex}`,
			values: Array.from({ length: size }, (_, valueIndex) => ({
				id: `value-${optionIndex}-${valueIndex}`,
				label: `Value ${valueIndex}`
			}))
		}));
		const generated = combinations(matrixOptions);

		assert.equal(generated.length, expected, sizes.join("×") || "empty");
		assert.equal(new Set(generated.map(optionCombinationKey)).size, expected);
	}
});

test("reconciliation preserves matching merchant data and creates only missing variants", () => {
	const existing = [{
		id: "kept-variant",
		selectedOptions: { size: "small", colour: "red" },
		enabled: false,
		sku: "RED-S",
		price: "20.00",
		stripePriceId: null,
		taxCode: "txcd_test",
		requiresShipping: "yes"
	}];
	let nextId = 0;
	const variants = reconcile(options, existing, () => `new-${++nextId}`);

	assert.equal(variants.length, 4);
	assert.deepEqual(variants[0], existing[0]);
	assert.deepEqual(variants.slice(1).map(variant => variant.id), ["new-1", "new-2", "new-3"]);

	for (const variant of variants.slice(1)) {
		assert.equal(variant.enabled, true);
		assert.equal(variant.price, null);
		assert.equal(variant.stripePriceId, null);
		assert.equal(variant.taxCode, null);
		assert.equal(variant.requiresShipping, "inherit");
	}
});

test("reconciliation preserves identities through reorder, addition, and removal", () => {
	let nextId = 0;
	const initial = reconcile(options, [], () => `variant-${++nextId}`);
	const initialIds = new Map(initial.map(variant => [optionCombinationKey(variant.selectedOptions), variant.id]));
	const reorderedOptions = [
		{ ...options[1], values: [...options[1].values].reverse() },
		{ ...options[0], values: [...options[0].values].reverse() }
	];
	const reordered = reconcile(reorderedOptions, initial, () => {
		throw new Error("Reordering must not create variants");
	});

	assert.deepEqual(
		new Map(reordered.map(variant => [optionCombinationKey(variant.selectedOptions), variant.id])),
		initialIds
	);

	const expandedOptions = [
		{
			...options[0],
			values: [...options[0].values, { id: "green", label: "Green" }]
		},
		options[1]
	];
	const expanded = reconcile(expandedOptions, initial, () => `variant-${++nextId}`);

	assert.equal(expanded.length, 6);
	assert.equal(expanded.filter(variant => initialIds.has(optionCombinationKey(variant.selectedOptions))).length, 4);

	const reducedOptions = [
		{ ...options[0], values: [options[0].values[0]] },
		options[1]
	];
	const reduced = reconcile(reducedOptions, expanded, () => {
		throw new Error("Removing values must not create variants");
	});

	assert.equal(reduced.length, 2);
	assert.ok(reduced.every(variant => variant.selectedOptions.colour === "red"));
	assert.ok(reduced.every(variant => initialIds.get(optionCombinationKey(variant.selectedOptions)) === variant.id));
});

test("each preset imports one independent option with fresh IDs", () => {
	const preset = { label: "Size", values: ["0", "38", "40"] };
	let id = 0;
	const createId = () => `local-${++id}`;
	const size = importPreset(preset, createId);
	const colour = importPreset({ label: "Colour", values: ["Red", "Blue, matte"] }, createId);

	assert.equal(size.label, "Size");
	assert.deepEqual(size.values.map(value => value.label), ["0", "38", "40"]);
	assert.equal(reconcile([size, colour], [], createId).length, 6);

	size.values[0].label = "XS";
	const copy = importPreset(preset, createId);
	assert.equal(copy.values[0].label, "0");
	assert.notEqual(size.id, copy.id);
	assert.notEqual(size.values[0].id, copy.values[0].id);
});
