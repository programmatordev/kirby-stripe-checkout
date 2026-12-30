import assert from "node:assert/strict";
import test from "node:test";

import { resolveStableId, stableId } from "../src/synchronized-structure.js";
import { componentOptions } from "./support/component-options.js";

test("generates compact stable identifiers without collisions", () => {
	const ids = Array.from({ length: 100 }, stableId);

	assert.ok(ids.every(id => /^[a-z0-9]{16}$/.test(id)));
	assert.equal(new Set(ids).size, ids.length);
});

test("maps temporary Structure identifiers to stable plugin identifiers", () => {
	const ids = new Map([["existing", "existing"]]);
	let generated = 0;
	const createId = () => `generated-${++generated}`;

	assert.equal(resolveStableId("existing", ids, createId), "existing");
	assert.equal(resolveStableId("temporary", ids, createId), "generated-1");
	assert.equal(resolveStableId("temporary", ids, createId), "generated-1");
	assert.equal(generated, 1);
});

const editors = [
	["OptionsField", "openOption"],
	["CustomFieldsField", "open"],
	["ShippingZonesField", "open"]
];

for (const [component, open] of editors) {
	test(`${component} navigates between rows and only offers removal for existing editable rows`, async () => {
		const { methods } = await componentOptions(component);
		const rows = ["first", "last"].map(id => ({ id, label: id, name: id, values: [], options: [] }));
		let drawer;
		let removal;
		const field = {
			...methods,
			localValue: component === "OptionsField" ? { options: rows } : rows,
			disabled: false,
			technicalLocked: false,
			$t: key => ({ prev: "Anterior", next: "Próximo", delete: "Eliminar" })[key],
			fields: () => ({}),
			optionFields: () => ({}),
			requestRemoval: id => { removal = id; },
			$panel: { drawer: { open: config => { drawer = config; } } }
		};
		const button = icon => drawer.props.options.find(option => option.icon === icon);

		field[open](rows[0]);
		assert.equal(button("angle-left").title, "Anterior");
		assert.equal(button("angle-right").title, "Próximo");
		assert.equal(button("trash").title, "Eliminar");
		assert.equal(button("angle-left").disabled, true);
		assert.equal(button("angle-right").disabled, false);
		button("angle-right").click();
		assert.equal(drawer.replace, true);
		assert.equal(drawer.props.title, "last");
		assert.equal(button("angle-left").disabled, false);
		assert.equal(button("angle-right").disabled, true);
		button("trash").click();
		assert.equal(removal, "last");
		button("angle-left").click();
		assert.equal(drawer.props.title, "first");

		field[open]({ ...rows[0], id: "draft" });
		assert.equal(button("trash"), undefined);
		assert.equal(button("angle-left").disabled, true);
		assert.equal(button("angle-right").disabled, true);

		for (const lock of ["disabled", "technicalLocked"]) {
			field[lock] = true;
			field[open](rows[0]);
			assert.equal(button("trash"), undefined);
			assert.equal(button("angle-right").disabled, false);
			field[lock] = false;
		}
	});
}

test("generated variants can be browsed without offering removal", async () => {
	const { methods } = await componentOptions("OptionsField");
	const variants = [{ id: "red", sku: "R" }, { id: "blue", sku: "B" }];
	let drawer;
	const field = {
		...methods,
		localValue: { options: [], variants },
		$t: key => key,
		variantFields: () => ({}),
		$panel: { drawer: { open: config => { drawer = config; } } }
	};

	field.openVariant(variants[0]);
	assert.equal(drawer.props.options.some(option => option.icon === "trash"), false);
	drawer.props.options.find(option => option.icon === "angle-right").click();
	assert.equal(drawer.props.value.sku, "B");
	assert.equal(drawer.replace, true);
});

test("fixed nested rows retain Structure navigation without offering removal", async () => {
	const { methods } = await componentOptions("SynchronizedStructureRowsField");
	const items = [{ _id: "first" }, { _id: "last" }];
	let drawer;
	let destination;
	const field = {
		...methods,
		items,
		$t: key => key,
		findIndex: item => items.indexOf(item),
		form: () => ({}),
		stopSelecting() {},
		navigate: (item, offset) => { destination = items[items.indexOf(item) + offset]; },
		$panel: { drawer: { open: config => { drawer = config; } } }
	};

	field.open(items[1]);
	assert.equal(drawer.props.options.some(option => option.icon === "trash"), false);
	drawer.props.options.find(option => option.icon === "angle-left").click();
	assert.equal(destination, items[0]);
});
